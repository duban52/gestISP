<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El número de factura es único por empresa, no en toda la base.
 *
 * El rango de habilitación de la DIAN (SETP 990000000…) es el mismo
 * para todas las empresas: la segunda en habilitarse no podía emitir.
 */
class FullNumberPorEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private function facturaDe(Company $empresa): Invoice
    {
        $sucursal = Branch::factory()->create(['company_id' => $empresa->id]);

        return Invoice::factory()->create([
            'branch_id' => $sucursal->id,
            'company_id' => $empresa->id,
            'prefix' => 'SETP',
            'number' => 990000000,
            'full_number' => 'SETP990000000',
        ]);
    }

    public function test_dos_empresas_pueden_tener_el_mismo_numero(): void
    {
        $this->facturaDe(Company::factory()->create());
        $this->facturaDe(Company::factory()->create());

        $this->assertSame(2, Invoice::withoutGlobalScopes()->where('full_number', 'SETP990000000')->count());
    }

    public function test_en_la_misma_empresa_sigue_siendo_unico(): void
    {
        $empresa = Company::factory()->create();
        $this->facturaDe($empresa);

        $this->expectException(QueryException::class);
        $this->facturaDe($empresa);
    }
}
