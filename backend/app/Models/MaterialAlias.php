<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaterialAlias extends Model
{
    protected $table = 'material_alias';

    protected $guarded = [];

    // aprendido: lo agregó solo la lectura de pedidos, a partir de una corrección (ver AprendizajeDePedidos).
    protected $casts = ['aprendido' => 'boolean'];

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
