<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Orden de compra (OC): el pedido en firme a un proveedor, emitido a partir de
 * una oferta elegida. El proveedor es una Empresa con relacion 'Proveedor'.
 */
class OrdenCompra extends Model
{
    protected $table = 'ordenes_compra';

    protected $guarded = [];

    protected $casts = ['fecha' => 'date'];

    /** Los estados, en el orden en que suceden. La pantalla ofrece esta lista. */
    public const ESTADOS = ['Borrador', 'Emitida', 'Recibida', 'Cerrada'];

    /** Compra en el país o importación. */
    public const ORIGENES = ['Nacional', 'Importada'];

    /** Nacional si el proveedor es de Argentina (o no tiene país cargado); si no, importada. */
    public static function origenPara(?Empresa $proveedor): string
    {
        $pais = $proveedor?->pais?->nombre;

        return $pais === null || mb_strtolower($pais) === 'argentina' ? 'Nacional' : 'Importada';
    }

    /** Le pone el número, si todavía no lo tiene. OC-2026-0001, por año. */
    public function numerar(): string
    {
        if (filled($this->numero)) {
            return $this->numero;
        }

        $anio = ($this->fecha ?? now())->format('Y');
        $prefijo = "OC-{$anio}-";

        for ($intento = 0; $intento < 5; $intento++) {
            $ultimo = static::where('numero', 'like', $prefijo.'%')->orderByDesc('numero')->value('numero');
            $siguiente = $ultimo ? ((int) substr($ultimo, strlen($prefijo))) + 1 : 1;
            $numero = sprintf('%s%04d', $prefijo, $siguiente + $intento);

            try {
                static::whereKey($this->id)->update(['numero' => $numero]);
                $this->numero = $numero;

                return $numero;
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                continue;
            }
        }

        throw new \RuntimeException('No se pudo asignar el numero de la orden de compra.');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function oferta(): BelongsTo
    {
        return $this->belongsTo(OfertaProveedor::class, 'oferta_proveedor_id');
    }

    public function consulta(): BelongsTo
    {
        return $this->belongsTo(Consulta::class);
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
        return $this->hasMany(OrdenCompraLinea::class)->orderBy('orden');
    }
}
