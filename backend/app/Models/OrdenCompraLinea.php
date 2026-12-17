<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un renglón de la orden de compra: qué se le compra al proveedor y a qué
 * precio. Descripción y cantidad se copian de la oferta, para que la OC se lea
 * sola aunque la oferta cambie después.
 */
class OrdenCompraLinea extends Model
{
    protected $table = 'orden_compra_lineas';

    protected $guarded = [];

    protected $casts = [
        'cantidad' => 'decimal:3',
        'precio_unitario' => 'decimal:2',
    ];

    // Ojo: la relación al padre NO se llama orden() porque hay una columna 'orden'.
    public function ordenCompra(): BelongsTo
    {
        return $this->belongsTo(OrdenCompra::class, 'orden_compra_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function forma(): BelongsTo
    {
        return $this->belongsTo(Forma::class);
    }

    public function unidad(): BelongsTo
    {
        return $this->belongsTo(Unidad::class, 'unidad_id');
    }
}
