<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras · Módulo 4, última rebanada: la orden de compra (OC). Cierra el
 * circuito: elegida una oferta (con el comparador), se emite la OC al proveedor
 * con los renglones y precios de esa oferta. El proveedor es una Empresa con
 * relacion 'Proveedor'; la OC guarda de qué oferta y cotización salió.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ordenes_compra', function (Blueprint $table) {
            $table->id();
            // OC-2026-0001, correlativo por año. Se asigna al crear.
            $table->string('numero', 20)->nullable()->unique();
            $table->foreignId('empresa_id')->constrained('empresas');
            // De qué oferta salió y, por ella, de qué cotización.
            $table->foreignId('oferta_proveedor_id')->nullable()->constrained('ofertas_proveedor')->nullOnDelete();
            $table->foreignId('consulta_id')->nullable()->constrained('consultas')->nullOnDelete();
            $table->foreignId('moneda_id')->nullable()->constrained('monedas');
            $table->date('fecha');
            $table->enum('estado', ['Borrador', 'Emitida', 'Recibida', 'Cerrada'])->default('Borrador');
            $table->text('observaciones')->nullable();
            $table->foreignId('usuario_id')->constrained('users');
            $table->timestamps();

            $table->index('estado');
            $table->index('empresa_id');
        });

        Schema::create('orden_compra_lineas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_compra_id')->constrained('ordenes_compra')->cascadeOnDelete();
            // De qué renglón de la oferta salió (trazabilidad).
            $table->foreignId('oferta_proveedor_linea_id')->nullable()->constrained('oferta_proveedor_lineas')->nullOnDelete();
            $table->unsignedSmallInteger('orden')->default(0);

            $table->foreignId('material_id')->nullable()->constrained('materiales');
            $table->foreignId('forma_id')->nullable()->constrained('formas');
            $table->foreignId('unidad_id')->nullable()->constrained('unidades');

            // Qué se compra y a qué precio. El importe (cantidad × precio) se calcula.
            $table->text('descripcion')->nullable();
            $table->decimal('cantidad', 14, 2)->nullable();
            $table->decimal('precio_unitario', 14, 2)->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_compra_lineas');
        Schema::dropIfExists('ordenes_compra');
    }
};
