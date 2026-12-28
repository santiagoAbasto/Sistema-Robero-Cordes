<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El renglón tal cual lo escribió el cliente, guardado en su línea: para
 * comparar lo pedido con lo ofrecido sin subir hasta el pedido (Roberto,
 * 28-12-2026). No se imprime.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('consulta_lineas', 'renglon_cliente')) {
            Schema::table('consulta_lineas', fn (Blueprint $t) => $t->text('renglon_cliente')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('consulta_lineas', 'renglon_cliente')) {
            Schema::table('consulta_lineas', fn (Blueprint $t) => $t->dropColumn('renglon_cliente'));
        }
    }
};
