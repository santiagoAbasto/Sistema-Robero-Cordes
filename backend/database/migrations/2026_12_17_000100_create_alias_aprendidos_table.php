<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que la lectura de pedidos aprende de forma y unidad (17-12-2026).
 *
 * Cómo escribe el cliente una forma ("SOLERA" que en el catálogo es
 * PLANCHUELA) o una unidad ("3 LIBRAS" que es LB), aprendido de lo que se
 * corrigió a mano. Los nombres de material siguen en material_alias.
 * Uno mal aprendido no se borra: se deja de usar (activo = false) y no se
 * vuelve a aprender.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alias_aprendidos', function (Blueprint $table) {
            $table->id();
            $table->string('campo', 20); // forma_id o unidad_venta_id
            $table->unsignedBigInteger('valor_id'); // la forma o la unidad
            $table->string('alias', 80);
            $table->boolean('activo')->default(true);
            $table->foreignId('lectura_de_pedido_id')->nullable()->constrained('lecturas_de_pedido')->nullOnDelete();
            $table->timestamps();

            $table->unique(['campo', 'alias']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alias_aprendidos');
    }
};
