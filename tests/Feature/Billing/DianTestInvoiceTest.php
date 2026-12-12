<?php

namespace Tests\Feature\Billing;

use App\Models\DianConfiguration;
use App\Models\Invoice;

/**
 * `dian:factura-prueba`: facturas electrónicas de prueba sin contrato.
 */
class DianTestInvoiceTest extends BillingTestCase
{
    use ConstruyeFacturasElectronicas;

    public function test_emite_sin_contrato_y_fuera_de_cartera(): void
    {
        $this->configuracion->update(['environment_code' => DianConfiguration::PRUEBAS]);
        $contrato = $this->contratoElectronico(precio: 1000);
        $servicio = $contrato->plan->services->first();

        $this->artisan('dian:factura-prueba', [
            '--empresa' => $this->branch->company_id,
            '--cliente' => $contrato->client->identity_number,
            '--servicio' => $servicio->id,
        ])->assertExitCode(0);

        $factura = Invoice::withoutGlobalScopes()->whereNull('contract_id')->firstOrFail();

        $this->assertSame($contrato->client_id, $factura->client_id);
        $this->assertSame('Anulada', $factura->status);
        $this->assertEquals(0, $factura->pending_invoice_amount);
        $this->assertNotNull($factura->full_number);
        $documento = $factura->electronicDocument()->withoutGlobalScopes()->first();
        $this->assertNotNull($documento);
        // El XML se arma sin contrato: sale del titular de la factura.
        $this->assertNull($documento->last_error);
        $this->assertNotSame('draft', $documento->status);
    }

    public function test_en_produccion_no_emite(): void
    {
        // Sería un documento fiscal real por un servicio que no se prestó.
        $contrato = $this->contratoElectronico();

        $this->artisan('dian:factura-prueba', [
            '--empresa' => $this->branch->company_id,
            '--cliente' => $contrato->client->identity_number,
        ])->assertExitCode(1);

        $this->assertSame(0, Invoice::withoutGlobalScopes()->whereNull('contract_id')->count());
    }
}
