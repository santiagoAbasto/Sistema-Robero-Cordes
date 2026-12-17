<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Lo que el sistema propuso al leer el pedido de un cliente, para compararlo
 * después con lo que la persona guardó. Ver AprendizajeDePedidos.
 */
class LecturaDePedido extends Model
{
    protected $table = 'lecturas_de_pedido';

    protected $guarded = [];

    protected $casts = [
        'lineas' => 'array',
        'resultado' => 'array',
        'con_ia' => 'boolean',
        'revisada_el' => 'datetime',
    ];
}
