<?php

namespace App\Http\Controllers;

use App\Http\Resources\OrdenCompraResource;
use App\Models\Consulta;
use App\Models\OfertaProveedor;
use App\Models\OrdenCompra;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Compras · Órdenes de compra (OC).
 *
 * Última rebanada del módulo 4: cierra el circuito. Elegida una oferta (con el
 * comparador), se emite la OC al proveedor con los renglones y precios de esa
 * oferta —todos o un subconjunto—. El proveedor y la cotización salen de la
 * oferta. Después se mueve el estado a mano (Borrador → Emitida → Recibida →
 * Cerrada).
 */
class OrdenCompraController extends Controller
{
    private const RELACIONES = ['proveedor', 'consulta', 'moneda', 'usuario', 'lineas.material', 'lineas.forma', 'lineas.unidad'];

    public function index(Request $request)
    {
        $ordenes = OrdenCompra::query()
            ->when($request->query('estado'), fn ($q, $v) => $q->where('estado', $v))
            ->when($request->query('empresa_id'), fn ($q, $v) => $q->where('empresa_id', $v))
            ->when($request->query('consulta_id'), fn ($q, $v) => $q->where('consulta_id', $v))
            ->with(['proveedor', 'consulta', 'moneda', 'usuario'])
            ->withCount('lineas')
            ->orderByDesc('fecha')->orderByDesc('id')
            ->paginate((int) $request->query('por_pagina', 25));

        return OrdenCompraResource::collection($ordenes);
    }

    public function show(OrdenCompra $ordenCompra)
    {
        return new OrdenCompraResource($ordenCompra->load(self::RELACIONES));
    }

    /**
     * Emite una OC a partir de una oferta. Copia su proveedor, cotización,
     * moneda y renglones (todos, o sólo los de `lineas` si se mandan ids de
     * renglón de la oferta).
     */
    public function store(Request $request)
    {
        $datos = $request->validate([
            'oferta_proveedor_id' => ['required', 'integer', 'exists:ofertas_proveedor,id'],
            'observaciones' => ['nullable', 'string'],
            'origen' => ['nullable', Rule::in(OrdenCompra::ORIGENES)],
            'lineas' => ['nullable', 'array'], // ids de renglón de la oferta a incluir; si falta, todos
            'lineas.*' => ['integer'],
        ]);

        $oferta = OfertaProveedor::with(['pedido.consulta', 'pedido.proveedor.pais', 'lineas.pedidoLinea'])->findOrFail($datos['oferta_proveedor_id']);
        $this->soloSiElClienteCompro($oferta->pedido->consulta);

        $soloEstas = collect($datos['lineas'] ?? []);
        $lineas = $oferta->lineas->when($soloEstas->isNotEmpty(), fn ($c) => $c->whereIn('id', $soloEstas));
        abort_if($lineas->isEmpty(), 422, 'La orden de compra necesita al menos un renglón.');

        $orden = DB::transaction(fn () => $this->emitir($oferta, $lineas, $datos['observaciones'] ?? null, $datos['origen'] ?? null, $request->user()->id));

        return new OrdenCompraResource($orden->load(self::RELACIONES));
    }

    /**
     * Desde el comparador: lo elegido ítem por ítem. Cada ítem va con el
     * proveedor que se eligió (no siempre el más barato: también cuenta el
     * plazo, o que lo traiga todo junto). Sale una OC por cada proveedor con
     * algo elegido: la chapa a uno, el caño a otro, los tornillos a un tercero.
     */
    public function desdeComparador(Request $request)
    {
        $datos = $request->validate([
            'consulta_id' => ['required', 'integer', 'exists:consultas,id'],
            'elegidas' => ['required', 'array', 'min:1', 'max:500'],
            'elegidas.*.consulta_linea_id' => ['required', 'integer'],
            'elegidas.*.oferta_proveedor_id' => ['required', 'integer'],
            'origenes' => ['nullable', 'array'], // oferta_id => Nacional | Importada
            'origenes.*' => [Rule::in(OrdenCompra::ORIGENES)],
        ], [
            'elegidas.required' => 'Elegí al menos un ítem.',
        ]);

        $consulta = Consulta::findOrFail($datos['consulta_id']);
        $this->soloSiElClienteCompro($consulta);

        $ofertas = OfertaProveedor::whereIn('id', collect($datos['elegidas'])->pluck('oferta_proveedor_id')->unique())
            ->whereHas('pedido', fn ($q) => $q->where('consulta_id', $consulta->id))
            ->with(['pedido.proveedor.pais', 'lineas.pedidoLinea'])
            ->get()->keyBy('id');

        // Por proveedor (oferta), los renglones de su oferta que se eligieron.
        $porOferta = [];
        foreach ($datos['elegidas'] as $e) {
            $oferta = $ofertas->get($e['oferta_proveedor_id']);
            abort_unless($oferta, 422, 'Una de las ofertas elegidas no es de esta cotización.');
            $linea = $oferta->lineas->first(fn ($l) => (int) $l->pedidoLinea?->consulta_linea_id === (int) $e['consulta_linea_id']);
            abort_if(! $linea || $linea->precio_unitario === null, 422, "{$oferta->pedido->proveedor?->nombre} no cotizó uno de los ítems elegidos.");
            $porOferta[$oferta->id][$linea->id] = $linea;
        }

        $ordenes = DB::transaction(fn () => collect($porOferta)->map(fn ($lineas, $ofertaId) => $this->emitir(
            $ofertas->get($ofertaId),
            collect($lineas)->sortBy('orden'),
            null,
            $datos['origenes'][$ofertaId] ?? null,
            $request->user()->id,
        ))->values());

        return OrdenCompraResource::collection($ordenes->map(fn ($o) => $o->load(self::RELACIONES)));
    }

    /** La OC se hace cuando el cliente aceptó y confirmó: la cotización tiene que estar vendida. */
    private function soloSiElClienteCompro(?Consulta $consulta): void
    {
        abort_if(
            $consulta && $consulta->estado !== 'Vendida',
            422,
            'La orden de compra se emite cuando el cliente confirma la compra: marcá «La compró» en la cotización.',
        );
    }

    private function emitir(OfertaProveedor $oferta, Collection $lineas, ?string $observaciones, ?string $origen, int $usuarioId): OrdenCompra
    {
        $orden = OrdenCompra::create([
            'empresa_id' => $oferta->pedido->empresa_id,
            'oferta_proveedor_id' => $oferta->id,
            'consulta_id' => $oferta->pedido->consulta_id,
            'moneda_id' => $oferta->moneda_id,
            'observaciones' => $observaciones,
            'fecha' => now()->toDateString(),
            'estado' => 'Borrador',
            'origen' => $origen ?? OrdenCompra::origenPara($oferta->pedido->proveedor),
            'usuario_id' => $usuarioId,
        ]);
        $orden->numerar();

        foreach ($lineas->values() as $i => $l) {
            $p = $l->pedidoLinea;
            $orden->lineas()->create([
                'oferta_proveedor_linea_id' => $l->id,
                'orden' => $i,
                'material_id' => $p?->material_id,
                'forma_id' => $p?->forma_id,
                'unidad_id' => $p?->unidad_id,
                'descripcion' => $l->descripcion,
                'cantidad' => $l->cantidad,
                'precio_unitario' => $l->precio_unitario,
            ]);
        }

        return $orden;
    }

    public function origen(Request $request, OrdenCompra $ordenCompra)
    {
        $datos = $request->validate(['origen' => ['required', Rule::in(OrdenCompra::ORIGENES)]]);
        $ordenCompra->update(['origen' => $datos['origen']]);

        return new OrdenCompraResource($ordenCompra->load(self::RELACIONES));
    }

    public function estado(Request $request, OrdenCompra $ordenCompra)
    {
        $datos = $request->validate([
            'estado' => ['required', Rule::in(OrdenCompra::ESTADOS)],
        ]);

        $ordenCompra->update(['estado' => $datos['estado']]);

        return new OrdenCompraResource($ordenCompra->load(self::RELACIONES));
    }
}
