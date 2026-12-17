<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras · Módulo 4, segunda rebanada: la oferta que un proveedor responde a un
 * pedido de cotización (RFQ). Trae el precio por renglón; el proveedor, la
 * cotización de origen y los materiales salen del pedido. El comparador entre
 * ofertas y la orden de compra son las rebanadas que siguen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ofertas_proveedor', function (Blueprint $table) {
            $table->id();
            // De qué pedido es la respuesta. El proveedor es el del pedido.
            $table->foreignId('pedido_proveedor_id')->constrained('pedidos_proveedor')->cascadeOnDelete();
            // En qué moneda cotiza. Puede diferir de la del pedido.
            $table->foreignId('moneda_id')->nullable()->constrained('monedas');
            $table->date('fecha');
            // Cuántos días vale la oferta y en cuánto entrega, tal como los dice el proveedor.
            $table->unsignedSmallInteger('validez_dias')->nullable();
            $table->string('plazo_entrega', 120)->nullable();
            $table->text('observaciones')->nullable();
            $table->foreignId('usuario_id')->constrained('users');
            $table->timestamps();

            $table->index('pedido_proveedor_id');
        });

        Schema::create('oferta_proveedor_lineas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('oferta_proveedor_id')->constrained('ofertas_proveedor')->cascadeOnDelete();
            // Qué renglón del pedido contesta. Si se borra el renglón, la oferta
            // conserva su descripción y cantidad copiadas.
            $table->foreignId('pedido_proveedor_linea_id')->nullable()->constrained('pedido_proveedor_lineas')->nullOnDelete();
            $table->unsignedSmallInteger('orden')->default(0);

            // Copia de lo que se pidió, para que la oferta se lea sola.
            $table->text('descripcion')->nullable();
            $table->decimal('cantidad', 14, 2)->nullable();

            // Lo que cotiza el proveedor. El importe (cantidad × precio) se calcula.
            $table->decimal('precio_unitario', 14, 2)->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oferta_proveedor_lineas');
        Schema::dropIfExists('ofertas_proveedor');
    }
};
