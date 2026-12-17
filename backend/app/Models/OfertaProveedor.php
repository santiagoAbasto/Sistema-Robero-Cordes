<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * La oferta que un proveedor responde a un pedido de cotización (RFQ).
 *
 * El proveedor y la cotización de origen salen del pedido; acá viven los
 * precios por renglón, la moneda, la validez y el plazo de entrega.
 */
class OfertaProveedor extends Model
{
    protected $table = 'ofertas_proveedor';

    protected $guarded = [];

    protected $casts = ['fecha' => 'date', 'validez_dias' => 'integer'];

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(PedidoProveedor::class, 'pedido_proveedor_id');
    }

    public function moneda(): BelongsTo
    {
        return $this->belongsTo(Moneda::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    public function lineas(): HasMany
    {
        return $this->hasMany(OfertaProveedorLinea::class)->orderBy('orden');
    }
}
