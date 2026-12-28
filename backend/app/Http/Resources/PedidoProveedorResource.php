<?php

namespace App\Http\Resources;

use App\Models\PedidoProveedorLinea;
use Illuminate\Http\Resources\Json\JsonResource;

class PedidoProveedorResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'numero' => $this->numero,
            'estado' => $this->estado,
            'fecha' => optional($this->fecha)->format('Y-m-d'),
            'observaciones' => $this->observaciones,
            'enviado_a' => $this->enviado_a,
            'enviado_el' => $this->enviado_el ? \Illuminate\Support\Carbon::parse($this->enviado_el)->format('Y-m-d H:i') : null,
            'envio_simulado' => $this->envio_simulado === null ? null : (bool) $this->envio_simulado,
            'correo_asunto' => $this->correo_asunto,
            'correo_cuerpo' => $this->correo_cuerpo,
            // En qué medidas se le escribe, y el correo que se propone en cada sistema (se edita antes de mandar).
            'medidas' => $this->whenLoaded('lineas', fn () => $this->medidasSugeridas()),
            'correo_propuesto' => $this->whenLoaded('lineas', fn () => [
                'mm' => $this->correoPropuesto('mm', $request->user()?->name),
                'pulgadas' => $this->correoPropuesto('pulgadas', $request->user()?->name),
            ]),
            // El mismo correo en inglés, para los proveedores del exterior.
            'idioma' => $this->idiomaSugerido(),
            'correo_en' => $this->whenLoaded('lineas', fn () => [
                'mm' => $this->correoPropuesto('mm', $request->user()?->name, 'en'),
                'pulgadas' => $this->correoPropuesto('pulgadas', $request->user()?->name, 'en'),
            ]),
            'proveedor' => $this->proveedor?->nombre,
            'proveedor_id' => $this->empresa_id,
            'consulta_id' => $this->consulta_id,
            'consulta_numero' => $this->consulta?->numero,
            'moneda' => $this->moneda?->simbolo(),
            'usuario' => $this->usuario?->name,
            'lineas_cuenta' => $this->lineas_count
                ?? ($this->relationLoaded('lineas') ? $this->lineas->count() : null),
            'lineas' => $this->whenLoaded('lineas', fn () => $this->lineas->map(fn (PedidoProveedorLinea $l) => [
                'id' => $l->id,
                'material' => $l->material?->nombre,
                'forma' => $l->forma?->nombre,
                'descripcion' => $l->descripcion,
                'cantidad' => $l->cantidad !== null ? (float) $l->cantidad : null,
                'unidad' => $l->unidad?->codigo,
                'medidas' => $l->medidas(),
            ])->values()),
        ];
    }
}
