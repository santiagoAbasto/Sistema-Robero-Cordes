<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras · Módulo 4. Guarda de qué renglón de la cotización salió cada renglón
 * del pedido, para que el comparador alinee el mismo ítem entre proveedores
 * (cada pedido copia los renglones por su cuenta, así que sin este enlace no
 * hay forma fiable de emparejarlos).
 *
 * Columna simple con índice, sin FK en la base: así el ADD COLUMN corre en
 * SQLite (pruebas) y hacia adelante en MySQL sin recrear nada. La integridad
 * la cuida la app; un id colgado (si se borra el renglón de origen) solo hace
 * que ese ítem no empareje, no rompe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedido_proveedor_lineas', function (Blueprint $table) {
            $table->unsignedBigInteger('consulta_linea_id')->nullable()->after('pedido_proveedor_id');
            $table->index('consulta_linea_id');
        });
    }

    public function down(): void
    {
        Schema::table('pedido_proveedor_lineas', function (Blueprint $table) {
            $table->dropIndex(['consulta_linea_id']);
            $table->dropColumn('consulta_linea_id');
        });
    }
};
