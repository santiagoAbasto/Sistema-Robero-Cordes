<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
  El aprendizaje busca las líneas guardadas en los días después de cada lectura. Sin índice por fecha
  recorría todas las líneas de la historia por cada renglón, y la IA se puso lentísima (Roberto, 29-12-2026).
  Solo agrega un índice: no toca datos.
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('consulta_lineas', ['created_at'])) {
            Schema::table('consulta_lineas', fn (Blueprint $t) => $t->index('created_at'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('consulta_lineas', ['created_at'])) {
            Schema::table('consulta_lineas', fn (Blueprint $t) => $t->dropIndex(['created_at']));
        }
    }
};
