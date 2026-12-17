<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Cómo escribe el cliente una forma o una unidad, aprendido de lo corregido a mano (ver AprendizajeDePedidos). */
class AliasAprendido extends Model
{
    protected $table = 'alias_aprendidos';

    protected $guarded = [];

    protected $casts = ['activo' => 'boolean'];
}
