<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El número completo de facturas y notas es único POR EMPRESA, no global.
 *
 * Cada NIT tiene su propia resolución de la DIAN, y dos empresas pueden
 * tener legalmente el mismo prefijo y consecutivo. El caso real que lo
 * destapó: el rango de habilitación de la DIAN (SETP 990000000…) es EL
 * MISMO para todo el que hace el set de pruebas, así que la segunda
 * empresa en habilitarse chocaba con la primera
 * («Duplicate entry 'SETP990000000' for key invoices_full_number_unique»).
 *
 * Dentro de una empresa la unicidad se mantiene: es la que protege de
 * emitir dos veces el mismo número.
 */
return new class extends Migration
{
    private const TABLAS = ['invoices', 'credit_debit_notes'];

    public function up(): void
    {
        foreach (self::TABLAS as $tabla) {
            // Un company_id nulo dejaría pasar duplicados (en un índice
            // único NULL no choca con nada). Se rellena desde la sucursal.
            DB::statement("
                UPDATE {$tabla} t
                JOIN branches b ON b.id = t.branch_id
                SET t.company_id = b.company_id
                WHERE t.company_id IS NULL
            ");

            Schema::table($tabla, function (Blueprint $table) {
                $table->dropUnique(['full_number']);
                $table->unique(['company_id', 'full_number']);
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLAS as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropUnique(['company_id', 'full_number']);
                $table->unique(['full_number']);
            });
        }
    }
};
