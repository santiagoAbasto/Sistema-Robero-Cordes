<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras · Módulo 4, primera rebanada: el pedido de cotización a un proveedor
 * (RFQ). CORDES le pide precio a un proveedor por una lista de materiales, en
 * general para abastecer una cotización que ya le hizo a un cliente.
 *
 * El proveedor NO es una entidad nueva: es una Empresa con relacion 'Proveedor'
 * del Índice Telefónico (empresa_id). Las ofertas recibidas, el comparador y la
 * orden de compra son las rebanadas que siguen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pedidos_proveedor', function (Blueprint $table) {
            $table->id();
            // RFQ-2026-0001, correlativo por año. Se asigna al crear.
            $table->string('numero', 20)->nullable()->unique();
            // El proveedor: una empresa con relacion 'Proveedor'.
            $table->foreignId('empresa_id')->constrained('empresas');
            // De qué cotización al cliente salió, cuando salió de una.
            $table->foreignId('consulta_id')->nullable()->constrained('consultas')->nullOnDelete();
            $table->foreignId('contacto_id')->nullable()->constrained('contactos')->nullOnDelete();
            $table->foreignId('moneda_id')->nullable()->constrained('monedas');
            $table->date('fecha');
            $table->enum('estado', ['Borrador', 'Enviado', 'Respondido', 'Cerrado'])->default('Borrador');
            $table->text('observaciones')->nullable();
            $table->foreignId('usuario_id')->constrained('users');
            $table->timestamps();

            $table->index('estado');
            $table->index('empresa_id');
        });

        Schema::create('pedido_proveedor_lineas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pedido_proveedor_id')->constrained('pedidos_proveedor')->cascadeOnDelete();
            $table->unsignedSmallInteger('orden')->default(0);

            $table->foreignId('material_id')->nullable()->constrained('materiales');
            $table->foreignId('forma_id')->nullable()->constrained('formas');
            $table->foreignId('unidad_id')->nullable()->constrained('unidades');

            // Lo que se le pide cotizar, tal como queda escrito.
            $table->text('descripcion')->nullable();
            $table->decimal('cantidad', 14, 2)->nullable();

            // Las medidas de sección, como en las líneas de la cotización.
            $table->decimal('diametro_mm', 12, 2)->nullable();
            $table->decimal('espesor_mm', 12, 2)->nullable();
            $table->decimal('ancho_mm', 12, 2)->nullable();
            $table->decimal('largo_mm', 12, 2)->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedido_proveedor_lineas');
        Schema::dropIfExists('pedidos_proveedor');
    }
};
