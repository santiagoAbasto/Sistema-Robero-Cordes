<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
  Anular una cotización (cliente, 16-12-2026): «a veces uno se equivoca y emite
  una cotización, se da cuenta y se hace una revisión. Tener una forma de
  marcarla como anulada y que no aparezca en los listados, porque confunde.
  Puede quedar disponible en el cliente, pero no en listados y búsquedas».

  No se borra nada: se marca cuándo, quién y por qué, y se puede reactivar.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consultas', function (Blueprint $t) {
            $t->timestamp('anulada_el')->nullable()->index();
            $t->foreignId('anulada_por_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('motivo_anulacion', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('consultas', function (Blueprint $t) {
            $t->dropConstrainedForeignId('anulada_por_id');
            $t->dropIndex(['anulada_el']);
            $t->dropColumn(['anulada_el', 'motivo_anulacion']);
        });
    }
};
