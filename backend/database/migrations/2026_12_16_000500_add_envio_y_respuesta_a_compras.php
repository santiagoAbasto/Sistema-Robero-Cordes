<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras · Módulo 4. El correo con que se le pidió precio al proveedor y el
 * texto con que contestó.
 *
 * Se guarda el correo tal cual salió (a quién, asunto, cuerpo, cuándo y si fue
 * de prueba) para poder mostrarlo después: mientras no esté conectado Outlook,
 * el envío es simulado y no le llega a nadie, y la pantalla tiene que decirlo.
 * La respuesta original del proveedor queda pegada a su oferta: nada se borra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos_proveedor', function (Blueprint $table) {
            $table->string('enviado_a')->nullable()->after('observaciones');
            $table->dateTime('enviado_el')->nullable()->after('enviado_a');
            $table->boolean('envio_simulado')->nullable()->after('enviado_el');
            $table->string('correo_asunto')->nullable()->after('envio_simulado');
            $table->text('correo_cuerpo')->nullable()->after('correo_asunto');
        });

        Schema::table('ofertas_proveedor', function (Blueprint $table) {
            $table->text('respuesta_original')->nullable()->after('observaciones');
        });
    }

    public function down(): void
    {
        Schema::table('ofertas_proveedor', function (Blueprint $table) {
            $table->dropColumn('respuesta_original');
        });

        Schema::table('pedidos_proveedor', function (Blueprint $table) {
            $table->dropColumn(['enviado_a', 'enviado_el', 'envio_simulado', 'correo_asunto', 'correo_cuerpo']);
        });
    }
};
