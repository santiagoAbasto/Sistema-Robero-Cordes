<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El plazo de entrega de cada ítem, además del general de la oferta: un
 * proveedor puede tener los caños en stock y las bridas a 60 días (Roberto,
 * 28-12-2026). Texto corto, como lo escribe el proveedor.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('oferta_proveedor_lineas', 'plazo')) {
            Schema::table('oferta_proveedor_lineas', fn (Blueprint $t) => $t->string('plazo', 60)->nullable()->after('precio_unitario'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('oferta_proveedor_lineas', 'plazo')) {
            Schema::table('oferta_proveedor_lineas', fn (Blueprint $t) => $t->dropColumn('plazo'));
        }
    }
};
