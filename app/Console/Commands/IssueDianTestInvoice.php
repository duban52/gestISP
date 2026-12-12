<?php

namespace App\Console\Commands;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\InvoiceType;
use App\Billing\Events\InvoiceIssued;
use App\Billing\Services\ElectronicInvoicingDecider;
use App\Billing\Services\InvoiceNumerator;
use App\Models\Client;
use App\Models\Company;
use App\Models\DianConfiguration;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Service;
use App\Services\Audit\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Emite una factura electrónica de PRUEBA, sin contrato.
 *
 *     php artisan dian:factura-prueba --empresa=4 --cliente=1152457197
 *     php artisan dian:factura-prueba --empresa=4 --cliente=1152457197 --servicio=12 --valor=1000
 *
 * PARA QUÉ
 * --------
 * Probar la facturación electrónica contra el ambiente de pruebas de la
 * DIAN sin crear contratos que después hay que borrar. Sale por el mismo
 * camino que una factura de verdad: numeración del rango, XML, firma y
 * transmisión (o el set, si la empresa sigue en él).
 *
 * SOLO EN AMBIENTE DE PRUEBAS
 * ---------------------------
 * En producción esto emitiría un documento fiscal real, con valor ante
 * la DIAN, por un servicio que no se prestó. Se niega.
 *
 * NO ENTRA A CARTERA
 * ------------------
 * Nace ANULADA: sin saldo pendiente, fuera de cobros, cortes y
 * recaudo. En el ambiente de pruebas no tiene valor fiscal, así que
 * no hay nada que anular ante la DIAN.
 */
class IssueDianTestInvoice extends Command
{
    protected $signature = 'dian:factura-prueba
                            {--empresa= : La empresa que emite}
                            {--cliente= : Número de documento del cliente (ya creado en el sistema)}
                            {--servicio= : Id del servicio que se factura (por defecto, el primero con código de producto)}
                            {--valor= : Precio antes de IVA (por defecto, el del servicio)}';

    protected $description = 'Emite una factura electrónica de prueba sin contrato (solo ambiente de pruebas)';

    public function handle(InvoiceNumerator $numerador, AuditLogger $trazabilidad): int
    {
        $empresa = Company::withoutGlobalScopes()->find($this->option('empresa'));

        if (!$empresa) {
            $this->error('Indique una empresa existente: --empresa=ID');

            return self::FAILURE;
        }

        if ($empresa->dianConfiguration?->environment_code !== DianConfiguration::PRUEBAS) {
            $this->error('La empresa no está en ambiente de PRUEBAS: aquí sería un documento fiscal real. No se emite.');

            return self::FAILURE;
        }

        $cliente = Client::withoutGlobalScopes()
            ->where('company_id', $empresa->id)
            ->where('identity_number', (string) $this->option('cliente'))
            ->first();

        if (!$cliente) {
            $this->error('No hay ningún cliente de esta empresa con ese documento. Créelo primero (sin contrato).');

            return self::FAILURE;
        }

        $servicio = Service::withoutGlobalScopes()
            ->where('company_id', $empresa->id)
            ->when(
                $this->option('servicio'),
                fn ($q, $id) => $q->whereKey($id),
                fn ($q) => $q->whereNotNull('product_code')->orderBy('id'),
            )
            ->first();

        if (!$servicio) {
            $this->error('No hay ningún servicio de esta empresa con código de producto que facturar.');

            return self::FAILURE;
        }

        $branchId = $cliente->branch_id
            ?? $empresa->branches()->withoutGlobalScopes()->orderBy('id')->value('id');

        $base = round((float) ($this->option('valor') ?? $servicio->base_price), 2);
        $iva = $servicio->tax_percentage > 0 ? round($base * $servicio->tax_percentage / 100, 2) : 0.0;

        $factura = DB::transaction(function () use ($empresa, $cliente, $servicio, $branchId, $base, $iva, $numerador) {
            $factura = Invoice::withoutGlobalScopes()->create([
                'company_id' => $empresa->id,
                'branch_id' => $branchId,
                'client_id' => $cliente->id,
                'document_kind' => ElectronicInvoicingDecider::ELECTRONICO,
                'type' => InvoiceType::Manual->value,
                'issue_date' => now(),
                'due_date' => now(),
                'subtotal' => $base,
                'discount' => 0,
                'tax' => $iva,
                'total' => $base + $iva,
                'pending_invoice_amount' => 0,
                'status' => InvoiceStatus::Anulada->value,
            ]);

            InvoiceItem::create([
                'invoice_id' => $factura->id,
                'description' => $servicio->name . ' (prueba DIAN)',
                'product_code' => $servicio->product_code,
                'product_code_type' => $servicio->product_code_type,
                'unit_measure_code' => $servicio->unit_measure_code,
                'tax_classification' => $servicio->clasificacion()->value,
                'quantity' => 1,
                'unit_price' => $base,
                'discount' => 0,
                'percentage_tax' => $servicio->tax_percentage,
                'tax' => $iva,
                'total' => $base + $iva,
            ]);

            return $numerador->assign($factura);
        });

        // Genera el XML, lo firma y lo encola: el mismo camino que una
        // factura de la corrida.
        InvoiceIssued::dispatch($factura);

        $trazabilidad->action(
            'dian.factura_prueba',
            sprintf('Emitió la factura de prueba %s a %s', $factura->full_number, $cliente->identity_number),
            ['factura' => $factura->id, 'cliente' => $cliente->id, 'servicio' => $servicio->id],
            $factura,
            'facturacion',
        );

        $documento = $factura->electronicDocument()->withoutGlobalScopes()->first();

        $this->info(sprintf('Factura de prueba %s emitida por %s.', $factura->full_number, number_format($base + $iva, 2)));
        $this->line('Documento electrónico: ' . ($documento?->status ?? 'no se generó') . ($documento?->last_error ? ' — ' . $documento->last_error : ''));
        $this->line('Su estado ante la DIAN se ve en Facturación DIAN › Documentos.');

        return self::SUCCESS;
    }
}
