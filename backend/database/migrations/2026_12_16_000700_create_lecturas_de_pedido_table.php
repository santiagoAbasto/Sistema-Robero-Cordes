<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aprendizaje de la lectura de pedidos (reunión con Roberto, 16-12-2026).
 *
 * Cada vez que se pega el pedido de un cliente, queda lo que propuso el sistema.
 * Después se compara con lo que la persona guardó (las líneas corregidas a mano
 * son las correctas): de ahí sale en qué se equivoca y qué aprende. Lo que
 * aprende son nombres de material que no conocía ("INCO 625" es INCONEL 625):
 * se agregan como alias, marcados como aprendidos, para revisarlos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lecturas_de_pedido', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('texto');
            $table->json('lineas'); // lo que propuso el sistema
            $table->boolean('con_ia')->default(false);
            // Al compararla: con qué cotización y qué salió (campos que hubo que corregir).
            $table->dateTime('revisada_el')->nullable();
            $table->foreignId('consulta_id')->nullable()->constrained('consultas')->nullOnDelete();
            $table->json('resultado')->nullable();
            $table->timestamps();

            $table->index('revisada_el');
        });

        Schema::table('material_alias', function (Blueprint $table) {
            $table->boolean('aprendido')->default(false)->after('alias');
            $table->foreignId('lectura_de_pedido_id')->nullable()->after('aprendido')->constrained('lecturas_de_pedido')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('material_alias', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lectura_de_pedido_id');
            $table->dropColumn('aprendido');
        });
        Schema::dropIfExists('lecturas_de_pedido');
    }
};
