<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Una cotización, pedido u observación con todo lo que cuelga. */
class ConsultaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tipo' => $this->tipo,
            'fecha' => $this->fecha?->format('Y-m-d'),
            'validez_dias' => $this->validez_dias,
            'vence_el' => $this->vence_el?->format('Y-m-d'),
            'esta_vencida' => $this->esta_vencida,
            'estado' => $this->estado,
            'dias_para_vencer' => $this->dias_para_vencer,

            // Cuantas veces se le siguio el rastro: notas del hilo y envios de
            // la hoja. Solo viaja en las listas, que es donde se pide contado.
            'seguimientos' => $this->when(
                $this->observaciones_count !== null,
                fn () => (int) $this->observaciones_count + (int) $this->impresiones_count,
            ),

            'empresa' => $this->whenLoaded('empresa', fn () => [
                'id' => $this->empresa->id,
                'nombre' => $this->empresa->nombre,
            ]),
            'contacto' => $this->whenLoaded('contacto', fn () => $this->contacto ? [
                'id' => $this->contacto->id,
                'nombre' => $this->contacto->nombre,
                'sector' => $this->contacto->sector,
            ] : null),
            'razon_social' => $this->whenLoaded('razonSocial', fn () => $this->razonSocial?->razon_social),
            'quien_lo_hizo' => $this->whenLoaded('usuario', fn () => $this->usuario?->initials),
            'moneda' => $this->whenLoaded('moneda', fn () => $this->moneda?->nombre),
            'tipo_cambio' => $this->tipo_cambio,

            'ajuste_dif_cambio' => $this->ajuste_dif_cambio,
            'ajuste_dif_cambio_detalle' => $this->ajuste_dif_cambio_detalle,

            'nro_factura' => $this->nro_factura
                ?? ($this->relationLoaded('comprobantes')
                    ? ($this->comprobantes->filter(fn ($c) => str_starts_with($c->tipo, 'Factura') && filled($c->numero))->pluck('numero')->implode(', ') ?: null)
                    : null),
            // Lo que se va sabiendo de una vendida: pedido, remito, factura,
            // cada uno con la fecha en que paso.
            'nro_pedido_interno' => $this->nro_pedido_interno,
            'fecha_pedido' => $this->fecha_pedido?->format('Y-m-d'),
            'nro_remito' => $this->nro_remito,
            'fecha_remito' => $this->fecha_remito?->format('Y-m-d'),
            'fecha_factura' => $this->fecha_factura?->format('Y-m-d'),
            'tipo_cambio_factura' => $this->tipo_cambio_factura === null ? null : (float) $this->tipo_cambio_factura,
            // Comentario del pedido: editable y siempre a la vista en la venta.
            'comentario_venta' => $this->comentario_venta,
            'id_sistema' => $this->id_sistema,
            // Se lo pone el sistema al emitirla.
            'numero' => $this->numero,
            // Versiones: 2026-0001 R0, R1. Emitida no se edita, se revisa.
            'revision' => (int) $this->revision,
            'numero_con_revision' => $this->numeroConRevision(),
            'revision_de_id' => $this->revision_de_id,
            'emitida' => $this->estaEmitida(),
            'emitida_el' => $this->emitida_el?->toIso8601String(),
            'emitida_por' => $this->whenLoaded('emisor', fn () => $this->emisor?->name),
            // Anulada: no sale en listados ni búsquedas; en la ficha, marcada.
            'anulada' => $this->anulada_el ? [
                'el' => $this->anulada_el->toIso8601String(),
                'por' => $this->relationLoaded('anuladaPor') ? $this->anuladaPor?->name : null,
                'motivo' => $this->motivo_anulacion,
            ] : null,
            'condicion_pago' => $this->condicion_pago,
            'lista_precios' => $this->lista_precios,

            // La NOTA y las observaciones son de uso interno: nunca se imprimen.
            'nota' => $this->nota,
            'texto' => $this->texto,

            'solicitud' => $this->solicitud_via || $this->solicitud_texto || $this->solicitud_nro ? [
                'via' => $this->solicitud_via,
                'nro' => $this->solicitud_nro,
                'fecha' => $this->solicitud_fecha?->format('Y-m-d'),
                'texto' => $this->solicitud_texto,
            ] : null,

            'copiada_de' => $this->whenLoaded('copiadaDe', fn () => $this->copiadaDe ? [
                'id' => $this->copiadaDe->id,
                'empresa' => $this->copiadaDe->empresa?->nombre,
                'fecha' => $this->copiadaDe->fecha?->format('Y-m-d'),
            ] : null),

            'total' => $this->total,
            'total_kilos' => $this->total_kilos,
            'lineas_iguales_a_lo_pedido' => $this->lineas_iguales_a_lo_pedido,

            'lineas' => ConsultaLineaResource::collection($this->whenLoaded('lineas')),
            // Qué se compró (compra parcial) y los comprobantes, uno por renglón.
            'compra' => $this->when($this->relationLoaded('lineas'), fn () => $this->compra()),
            'comprobantes' => $this->whenLoaded('comprobantes', fn () => $this->comprobantes->map(fn ($c) => [
                'id' => $c->id, 'tipo' => $c->tipo, 'letra' => $c->letra, 'numero' => $c->numero,
                'fecha' => $c->fecha?->format('Y-m-d'), 'nota' => $c->nota,
                'importe' => $c->importe !== null ? (float) $c->importe : null,
                // Los PDF que hay en la carpeta de red: 'emitido' y, de un remito, 'escaneado'.
                'pdfs' => array_keys(\App\Services\ComprobantesEnRed::pdfs($c->tipo, $c->numero, $c->letra)),
            ])),
            // Lo que mandó el cliente: su pedido, su orden de compra.
            'archivos' => $this->whenLoaded('archivos', fn () => $this->archivos->map(fn ($a) => [
                'id' => $a->id, 'nombre' => $a->nombre, 'fecha' => $a->created_at?->format('Y-m-d'),
            ])),
            'juego_condiciones' => $this->juego_condiciones,
            'condiciones' => $this->whenLoaded('condiciones', fn () => $this->condiciones->map(fn ($c) => [
                'id' => $c->id, 'titulo' => $c->titulo, 'texto' => $c->texto,
                'imprime' => $c->imprime, 'origen' => $c->origen,
            ])),
            'observaciones' => $this->whenLoaded('observaciones', fn () => $this->observaciones->map(fn ($o) => [
                'id' => $o->id,
                'numero' => $o->numero,
                'fecha' => $o->fecha?->format('Y-m-d H:i'),
                'quien' => $o->usuario?->initials,
                'texto' => $o->texto,
            ])),
            'impresiones' => $this->whenLoaded('impresiones', fn () => $this->impresiones->map(fn ($i) => [
                'id' => $i->id,
                'fecha' => $i->fecha?->format('Y-m-d H:i'),
                'nombre_en_pdf' => $i->nombre_en_pdf,
                'contacto' => $i->contacto?->nombre,
                'telefono' => $i->telefono,
                'mail' => $i->mail,
                'via' => $i->via,
                'quien' => $i->usuario?->initials,
                'vencida_al_mandar' => $i->vencida_al_mandar,
            ])),
        ];
    }
}
