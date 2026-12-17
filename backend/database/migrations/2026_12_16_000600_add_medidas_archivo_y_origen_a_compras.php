<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras · lo que salió de la reunión con Roberto (16-12-2026).
 *
 * - Pedido: en qué medidas se le escribe al proveedor. A Europa se le pide en
 *   milímetros; a Estados Unidos en pulgadas y pies (50 mm se pide como 2").
 * - Oferta: el archivo con que contestó el proveedor (foto, PDF o Excel). Se
 *   guarda tal cual: nada se borra.
 * - Orden de compra: si es una compra nacional o una importación.
 *
 * Texto y no enum: las pruebas corren en SQLite, que no ve los enum de MySQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos_proveedor', function (Blueprint $table) {
            $table->string('medidas', 10)->nullable()->after('observaciones'); // 'mm' o 'pulgadas'
        });

        Schema::table('ofertas_proveedor', function (Blueprint $table) {
            $table->string('respuesta_archivo')->nullable()->after('respuesta_original');
            $table->string('respuesta_archivo_nombre')->nullable()->after('respuesta_archivo');
        });

        Schema::table('ordenes_compra', function (Blueprint $table) {
            $table->string('origen', 12)->nullable()->after('estado'); // 'Nacional' o 'Importada'
        });
    }

    public function down(): void
    {
        Schema::table('ordenes_compra', fn (Blueprint $table) => $table->dropColumn('origen'));
        Schema::table('ofertas_proveedor', fn (Blueprint $table) => $table->dropColumn(['respuesta_archivo', 'respuesta_archivo_nombre']));
        Schema::table('pedidos_proveedor', fn (Blueprint $table) => $table->dropColumn('medidas'));
    }
};
