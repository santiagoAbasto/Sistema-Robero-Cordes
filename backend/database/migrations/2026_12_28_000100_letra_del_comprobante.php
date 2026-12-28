<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La letra del comprobante: A, Crédito A o B (Roberto, 28-12-2026). Cada una
 * tiene su numerador, así que sin la letra el PDF de la red podía ser el de
 * otro cliente con el mismo número.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('consulta_comprobantes', 'letra')) {
            Schema::table('consulta_comprobantes', fn (Blueprint $t) => $t->string('letra', 3)->nullable()->after('tipo'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('consulta_comprobantes', 'letra')) {
            Schema::table('consulta_comprobantes', fn (Blueprint $t) => $t->dropColumn('letra'));
        }
    }
};
