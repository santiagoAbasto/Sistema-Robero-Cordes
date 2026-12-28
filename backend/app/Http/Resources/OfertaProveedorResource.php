<?php

namespace App\Http\Resources;

use App\Models\OfertaProveedorLinea;
use Illuminate\Http\Resources\Json\JsonResource;

class OfertaProveedorResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'pedido_proveedor_id' => $this->pedido_proveedor_id,
            'pedido_numero' => $this->pedido?->numero,
            'proveedor' => $this->pedido?->proveedor?->nombre,
            'consulta_id' => $this->pedido?->consulta_id,
            'consulta_numero' => $this->pedido?->consulta?->numero,
            // De qué proyecto es: el cliente de la cotización.
            'cliente' => $this->pedido?->consulta?->empresa?->nombre,
            'fecha' => optional($this->fecha)->format('Y-m-d'),
            'moneda' => $this->moneda?->simbolo(),
            'validez_dias' => $this->validez_dias,
            'plazo_entrega' => $this->plazo_entrega,
            'observaciones' => $this->observaciones,
            'respuesta_original' => $this->respuesta_original,
            'respuesta_archivo_nombre' => $this->respuesta_archivo ? ($this->respuesta_archivo_nombre ?? basename($this->respuesta_archivo)) : null,
            'usuario' => $this->usuario?->name,
            'lineas_cuenta' => $this->lineas_count
                ?? ($this->relationLoaded('lineas') ? $this->lineas->count() : null),
            'total' => $this->whenLoaded('lineas', fn () => (float) $this->lineas->sum(
                fn (OfertaProveedorLinea $l) => (float) ($l->cantidad ?? 0) * (float) ($l->precio_unitario ?? 0),
            )),
            'lineas' => $this->whenLoaded('lineas', fn () => $this->lineas->map(function (OfertaProveedorLinea $l) {
                $p = $l->pedidoLinea;
                $importe = $l->precio_unitario !== null
                    ? (float) $l->cantidad * (float) $l->precio_unitario
                    : null;

                return [
                    'id' => $l->id,
                    'pedido_proveedor_linea_id' => $l->pedido_proveedor_linea_id,
                    'material' => $p?->material?->nombre,
                    'forma' => $p?->forma?->nombre,
                    'descripcion' => $l->descripcion,
                    'cantidad' => $l->cantidad !== null ? (float) $l->cantidad : null,
                    'unidad' => $p?->unidad?->codigo,
                    'medidas' => $p ? $p->medidas() : '',
                    'precio_unitario' => $l->precio_unitario !== null ? (float) $l->precio_unitario : null,
                    'plazo' => $l->plazo,
                    'importe' => $importe,
                ];
            })->values()),
        ];
    }
}
