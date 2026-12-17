<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un renglón de la oferta: el precio que el proveedor pone a un renglón del
 * pedido. Material, forma y medidas se leen del renglón del pedido (pedidoLinea);
 * acá se copian descripción y cantidad para que la oferta se lea sola.
 */
class OfertaProveedorLinea extends Model
{
    protected $table = 'oferta_proveedor_lineas';

    protected $guarded = [];

    protected $casts = [
        'cantidad' => 'decimal:3',
        'precio_unitario' => 'decimal:2',
    ];

    public function oferta(): BelongsTo
    {
        return $this->belongsTo(OfertaProveedor::class, 'oferta_proveedor_id');
    }

    public function pedidoLinea(): BelongsTo
    {
        return $this->belongsTo(PedidoProveedorLinea::class, 'pedido_proveedor_linea_id');
    }
}
