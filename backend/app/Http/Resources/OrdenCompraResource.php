<?php

namespace App\Http\Resources;

use App\Models\OrdenCompraLinea;
use Illuminate\Http\Resources\Json\JsonResource;

class OrdenCompraResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'numero' => $this->numero,
            'estado' => $this->estado,
            'origen' => $this->origen,
            'fecha' => optional($this->fecha)->format('Y-m-d'),
            'observaciones' => $this->observaciones,
            'proveedor' => $this->proveedor?->nombre,
            'proveedor_id' => $this->empresa_id,
            'oferta_id' => $this->oferta_proveedor_id,
            'consulta_id' => $this->consulta_id,
            'consulta_numero' => $this->consulta?->numero,
            'moneda' => $this->moneda?->simbolo(),
            'usuario' => $this->usuario?->name,
            'lineas_cuenta' => $this->lineas_count
                ?? ($this->relationLoaded('lineas') ? $this->lineas->count() : null),
            'total' => $this->whenLoaded('lineas', fn () => (float) $this->lineas->sum(
                fn (OrdenCompraLinea $l) => (float) ($l->cantidad ?? 0) * (float) ($l->precio_unitario ?? 0),
            )),
            'lineas' => $this->whenLoaded('lineas', fn () => $this->lineas->map(fn (OrdenCompraLinea $l) => [
                'id' => $l->id,
                'material' => $l->material?->nombre,
                'forma' => $l->forma?->nombre,
                'descripcion' => $l->descripcion,
                'cantidad' => $l->cantidad !== null ? (float) $l->cantidad : null,
                'unidad' => $l->unidad?->codigo,
                'precio_unitario' => $l->precio_unitario !== null ? (float) $l->precio_unitario : null,
                'importe' => $l->precio_unitario !== null ? (float) $l->cantidad * (float) $l->precio_unitario : null,
            ])->values()),
        ];
    }
}
