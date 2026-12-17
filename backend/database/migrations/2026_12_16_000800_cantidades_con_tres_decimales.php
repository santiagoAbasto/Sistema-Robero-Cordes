<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
  Cantidades con 3 decimales (pedido del cliente, 16-12-2026): «la cantidad a
  entregar redondea a 2 decimales, pasar a 3». 0,125 m quedaba en 0,13.

  Solo se agranda la columna: un decimal más, con la misma parte entera (15,3
  en vez de 14,2). Lo guardado no cambia.
*/
return new class extends Migration
{
    private const COLUMNAS = [
        'consulta_lineas' => ['cantidad', 'cantidad_pedida', 'cantidad_facturar'],
        'consulta_linea_opciones' => ['cantidad'],
        'pedido_proveedor_lineas' => ['cantidad'],
        'oferta_proveedor_lineas' => ['cantidad'],
        'orden_compra_lineas' => ['cantidad'],
    ];

    public function up(): void
    {
        $this->cambiar(15, 3);
    }

    public function down(): void
    {
        $this->cambiar(14, 2);
    }

    private function cambiar(int $total, int $decimales): void
    {
        foreach (self::COLUMNAS as $tabla => $columnas) {
            Schema::table($tabla, function (Blueprint $t) use ($columnas, $total, $decimales) {
                foreach ($columnas as $columna) {
                    $t->decimal($columna, $total, $decimales)->nullable()->change();
                }
            });
        }
    }
};
