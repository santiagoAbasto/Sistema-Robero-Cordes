<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los archivos que mandó el cliente —su pedido, su orden de compra— guardados
 * con la cotización para consultarlos cuando haga falta (Roberto, 28-12-2026).
 * Nada se borra: se agregan, no se reemplazan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consulta_archivos', function (Blueprint $tabla) {
            $tabla->id();
            $tabla->foreignId('consulta_id')->constrained('consultas');
            $tabla->string('nombre', 200);
            $tabla->string('ruta');
            $tabla->foreignId('user_id')->nullable()->constrained('users');
            $tabla->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consulta_archivos');
    }
};
