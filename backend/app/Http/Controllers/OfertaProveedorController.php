<?php

namespace App\Http\Controllers;

use App\Http\Resources\OfertaProveedorResource;
use App\Models\Consulta;
use App\Models\OfertaProveedor;
use App\Models\OrdenCompra;
use App\Models\PedidoProveedor;
use App\Services\PlanillaDeCosteo;
use App\Services\PlanillaXlsx;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Compras · Ofertas de proveedores.
 *
 * Segunda rebanada del módulo 4: cargar lo que un proveedor responde a un
 * pedido de cotización (RFQ) — el precio por cada renglón, la moneda, la validez
 * y el plazo de entrega. El comparador entre ofertas y la orden de compra son
 * las rebanadas que siguen.
 */
class OfertaProveedorController extends Controller
{
    private const RELACIONES = [
        'pedido.proveedor', 'pedido.consulta.empresa', 'moneda', 'usuario',
        'lineas.pedidoLinea.material', 'lineas.pedidoLinea.forma', 'lineas.pedidoLinea.unidad',
    ];

    public function index(Request $request)
    {
        $ofertas = OfertaProveedor::query()
            ->when($request->query('pedido_proveedor_id'), fn ($q, $v) => $q->where('pedido_proveedor_id', $v))
            ->with(['pedido.proveedor', 'pedido.consulta.empresa', 'moneda', 'usuario'])
            ->withCount('lineas')
            ->orderByDesc('fecha')->orderByDesc('id')
            ->paginate((int) $request->query('por_pagina', 25));

        return OfertaProveedorResource::collection($ofertas);
    }

    public function show(OfertaProveedor $ofertaProveedor)
    {
        return new OfertaProveedorResource($ofertaProveedor->load(self::RELACIONES));
    }

    /**
     * Comparador: para una cotización, el precio que cada proveedor puso a cada
     * ítem, ítem por ítem. Se toma la última oferta de cada pedido de esa
     * cotización (una por proveedor). Los ítems se alinean por el renglón de la
     * cotización (consulta_linea_id), que cada pedido copió.
     *
     * Los totales no sirven para elegir: casi nunca todos cotizan todo. Por eso
     * cada proveedor dice cuántos ítems cotizó y la elección es por ítem (de ahí
     * pueden salir varias órdenes de compra, una por proveedor).
     *
     * El "más barato" compara sólo ofertas en la moneda de la cotización: un
     * precio en otra moneda no se convierte, se muestra aparte.
     */
    public function comparador(Request $request)
    {
        $datos = $request->validate([
            'consulta_id' => ['required', 'integer', 'exists:consultas,id'],
        ]);
        $consulta = Consulta::with(['moneda', 'lineas'])->findOrFail($datos['consulta_id']);

        $ofertas = OfertaProveedor::whereHas('pedido', fn ($q) => $q->where('consulta_id', $consulta->id))
            ->with(['pedido.proveedor.pais', 'moneda', 'lineas.pedidoLinea.material', 'lineas.pedidoLinea.forma', 'lineas.pedidoLinea.unidad'])
            ->orderByDesc('fecha')->orderByDesc('id')
            ->get()
            ->groupBy('pedido_proveedor_id')
            ->map->first(); // la última de cada pedido

        // La moneda con que se compara: la de la cotización; si no tiene, la más usada en las ofertas.
        $base = $consulta->moneda?->moneda_base
            ?? $ofertas->map(fn ($of) => $of->moneda?->moneda_base)->filter()->countBy()->sortDesc()->keys()->first();

        $proveedores = $ofertas->map(fn ($of) => [
            'oferta_id' => $of->id,
            'pedido_id' => $of->pedido_proveedor_id,
            'pedido_numero' => $of->pedido?->numero,
            'proveedor_id' => $of->pedido?->empresa_id,
            'proveedor' => $of->pedido?->proveedor?->nombre,
            'moneda' => $of->moneda?->simbolo(),
            'se_compara' => $of->moneda === null || $of->moneda->moneda_base === $base,
            'validez_dias' => $of->validez_dias,
            'plazo_entrega' => $of->plazo_entrega,
            'origen' => OrdenCompra::origenPara($of->pedido?->proveedor),
            'items_cotizados' => $of->lineas->filter(fn ($l) => $l->precio_unitario !== null && $l->pedidoLinea?->consulta_linea_id)->count(),
        ])->values();
        $comparables = $proveedores->where('se_compara', true)->pluck('oferta_id')->all();

        // Qué compró el cliente, si la marcó vendida con líneas marcadas.
        $compra = $consulta->compra();
        $marcadas = $compra && $consulta->lineas->where('comprada', true)->isNotEmpty();

        // Un renglón por ítem de la cotización, con el precio de cada oferta.
        $items = [];
        foreach ($ofertas as $of) {
            foreach ($of->lineas as $l) {
                $p = $l->pedidoLinea;
                $clid = $p?->consulta_linea_id;
                if (! $clid) {
                    continue; // renglón cargado a mano, sin ítem de cotización para emparejar
                }
                if (! isset($items[$clid])) {
                    $linea = $consulta->lineas->firstWhere('id', $clid);
                    $items[$clid] = [
                        'consulta_linea_id' => $clid,
                        'orden' => $p->orden,
                        'material' => $p->material?->nombre,
                        'forma' => $p->forma?->nombre,
                        'descripcion' => $p->descripcion,
                        'medidas' => $p->medidas(),
                        'cantidad' => $p->cantidad !== null ? (float) $p->cantidad : null,
                        'unidad' => $p->unidad?->codigo,
                        'peso_kg' => $linea?->peso_kg !== null ? (float) $linea->peso_kg : null,
                        // null: no se sabe (sin vender, o vendida sin marcar líneas: se lee como compra total).
                        'comprada' => $marcadas
                            ? (bool) ($linea?->comprada || $consulta->lineas->contains(fn ($a) => $a->alternativa_de_id === $clid && $a->comprada))
                            : null,
                        'precios' => [],
                        'mejor_oferta_id' => null,
                    ];
                }
                $items[$clid]['precios'][$of->id] = [
                    'plazo' => $l->plazo,
                    'precio_unitario' => $l->precio_unitario !== null ? (float) $l->precio_unitario : null,
                    'importe' => $l->precio_unitario !== null ? (float) $l->cantidad * (float) $l->precio_unitario : null,
                ];
            }
        }

        foreach ($items as &$item) {
            $min = null;
            foreach ($item['precios'] as $ofId => $pr) {
                if (in_array($ofId, $comparables, true) && $pr['precio_unitario'] !== null && ($min === null || $pr['precio_unitario'] < $min)) {
                    $min = $pr['precio_unitario'];
                    $item['mejor_oferta_id'] = $ofId;
                }
            }
        }
        unset($item);

        return [
            'consulta' => [
                'id' => $consulta->id,
                'numero' => $consulta->numero,
                'estado' => $consulta->estado,
                // La orden de compra se emite cuando el cliente confirma la compra.
                'vendida' => $consulta->estado === 'Vendida',
                'moneda' => $consulta->moneda?->simbolo(),
            ],
            'proveedores' => $proveedores,
            // La planilla de costeo de ellos, si ya la subieron.
            'planilla_costeo' => app(PlanillaDeCosteo::class)->actual(),
            'items' => collect($items)->sortBy('orden')->values()->map(function ($it) {
                unset($it['orden']);

                return $it;
            }),
        ];
    }

    /**
     * El Excel de costeo.
     *
     * Con `oferta_id` y la planilla de costeo de CORDES subida: SU planilla, con
     * los ítems elegidos de ese proveedor (ver PlanillaDeCosteo). Si no, una
     * planilla plana con los datos básicos de cada ítem y del proveedor elegido.
     * `elegidas` = "item:oferta,item:oferta"; sin elegir, va el más barato.
     */
    public function costeo(Request $request, PlanillaXlsx $planilla, PlanillaDeCosteo $deCosteo)
    {
        $request->validate(['elegidas' => ['nullable', 'string', 'max:5000'], 'oferta_id' => ['nullable', 'integer']]);
        $comp = $this->comparador($request);

        $elegidas = collect(explode(',', (string) $request->query('elegidas')))
            ->map(fn ($par) => array_map('intval', explode(':', $par)))
            ->filter(fn ($par) => count($par) === 2 && $par[0] > 0)
            ->mapWithKeys(fn ($par) => [$par[0] => $par[1]]);
        $proveedores = $comp['proveedores']->keyBy('oferta_id');
        $numero = $comp['consulta']['numero'] ?? $comp['consulta']['id'];
        $elegidaDe = fn ($it) => $request->filled('elegidas') ? $elegidas->get($it['consulta_linea_id']) : $it['mejor_oferta_id'];

        $ofertaId = (int) $request->query('oferta_id');
        if ($ofertaId && $comp['planilla_costeo']) {
            $p = $proveedores->get($ofertaId) ?? abort(422, 'Ese proveedor no cotizó esta cotización.');
            $articulos = collect($comp['items'])
                ->filter(fn ($it) => $elegidaDe($it) === $ofertaId && ($it['precios'][$ofertaId]['precio_unitario'] ?? null) !== null)
                ->map(fn ($it) => [...$it, 'precio' => $it['precios'][$ofertaId]['precio_unitario']])
                ->values()->all();
            abort_if($articulos === [], 422, 'A este proveedor no se le eligió ningún ítem.');

            try {
                $xls = $deCosteo->llenar($p, $articulos);
            } catch (\RuntimeException $e) {
                abort(422, $e->getMessage());
            }

            return response($xls, 200, [
                'Content-Type' => 'application/vnd.ms-excel',
                'Content-Disposition' => 'attachment; filename="costeo-'.$numero.'-'.Str::slug((string) $p['proveedor']).'.xls"',
            ]);
        }

        $filas = [[
            'Renglón', 'Material', 'Forma', 'Medidas', 'Cantidad', 'Unidad', 'Peso (kg)',
            'Proveedor', 'Origen', 'Moneda', 'Precio unitario', 'Importe', 'Plazo de entrega', 'Validez (días)', 'Arancel %',
        ]];
        foreach ($comp['items'] as $i => $it) {
            $ofertaId = $elegidaDe($it);
            $p = $ofertaId ? $proveedores->get($ofertaId) : null;
            $precio = $p ? ($it['precios'][$ofertaId] ?? null) : null;
            $filas[] = [
                $i + 1,
                $it['material'] ?? $it['descripcion'] ?? '',
                $it['forma'] ?? '',
                $it['medidas'] ?: ($it['material'] ? (string) $it['descripcion'] : ''),
                $it['cantidad'],
                $it['unidad'] ?? '',
                $it['peso_kg'],
                $p['proveedor'] ?? 'sin elegir',
                $p['origen'] ?? '',
                $p['moneda'] ?? '',
                $precio['precio_unitario'] ?? null,
                $precio['importe'] ?? null,
                // El plazo del ítem si el proveedor lo dio aparte; si no, el general.
                ($precio['plazo'] ?? null) ?: ($p['plazo_entrega'] ?? ''),
                $p['validez_dias'] ?? null,
                null,
            ];
        }

        return response($planilla->escribir($filas, 'Costeo'), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="costeo-'.$numero.'.xlsx"',
        ]);
    }

    /** Sube una versión nueva de la planilla de costeo de CORDES (las anteriores quedan guardadas). */
    public function subirPlantillaDeCosteo(Request $request, PlanillaDeCosteo $deCosteo)
    {
        $request->validate(
            ['archivo' => ['required', 'file', 'max:10240', 'extensions:xlt,xls']],
            ['archivo.extensions' => 'Tiene que ser la planilla de costeo en Excel 97 (.xlt o .xls).', 'archivo.max' => 'La planilla pesa más de 10 MB.'],
        );

        try {
            return $deCosteo->guardar($request->file('archivo')->get(), $request->file('archivo')->getClientOriginalName());
        } catch (\RuntimeException $e) {
            abort(422, 'Esta planilla no se puede llenar: '.$e->getMessage());
        }
    }

    public function store(Request $request)
    {
        $datos = $request->validate([
            'pedido_proveedor_id' => ['required', 'integer', 'exists:pedidos_proveedor,id'],
            'moneda_id' => ['nullable', 'integer', 'exists:monedas,id'],
            'validez_dias' => ['nullable', 'integer', 'min:0'],
            'plazo_entrega' => ['nullable', 'string', 'max:120'],
            'observaciones' => ['nullable', 'string'],
            'respuesta_original' => ['nullable', 'string', 'max:20000'],
            // El archivo que mandó el proveedor, ya guardado al leerlo con la IA.
            'respuesta_archivo' => ['nullable', 'string', 'max:255'],
            'respuesta_archivo_nombre' => ['nullable', 'string', 'max:200'],
            'lineas' => ['nullable', 'array'],
            'lineas.*.pedido_proveedor_linea_id' => ['nullable', 'integer'],
            'lineas.*.precio_unitario' => ['nullable', 'numeric', 'min:0'],
            // El plazo de ese ítem, si el proveedor lo da distinto del general.
            'lineas.*.plazo' => ['nullable', 'string', 'max:60'],
        ]);

        $pedido = PedidoProveedor::with('lineas')->findOrFail($datos['pedido_proveedor_id']);

        // Sólo un archivo que se subió para este pedido.
        $archivo = $datos['respuesta_archivo'] ?? null;
        abort_if(
            $archivo && (! str_starts_with($archivo, "ofertas/{$pedido->id}/") || str_contains($archivo, '..') || ! Storage::exists($archivo)),
            422,
            'El archivo del proveedor no está: volvé a subirlo.',
        );

        // precio por renglón del pedido, indexado para buscarlo rápido.
        $precios = collect($datos['lineas'] ?? [])
            ->filter(fn ($l) => filled($l['pedido_proveedor_linea_id'] ?? null))
            ->keyBy('pedido_proveedor_linea_id');

        $oferta = DB::transaction(function () use ($datos, $request, $pedido, $precios, $archivo) {
            $oferta = OfertaProveedor::create([
                'pedido_proveedor_id' => $pedido->id,
                'moneda_id' => $datos['moneda_id'] ?? $pedido->moneda_id,
                'fecha' => now()->toDateString(),
                'validez_dias' => $datos['validez_dias'] ?? null,
                'plazo_entrega' => $datos['plazo_entrega'] ?? null,
                'observaciones' => $datos['observaciones'] ?? null,
                'respuesta_original' => $datos['respuesta_original'] ?? null,
                'respuesta_archivo' => $archivo,
                'respuesta_archivo_nombre' => $archivo ? ($datos['respuesta_archivo_nombre'] ?? basename($archivo)) : null,
                'usuario_id' => $request->user()->id,
            ]);

            // Un renglón de oferta por cada renglón del pedido, en su orden.
            // Descripción y cantidad se copian del pedido; el precio viene de la respuesta.
            foreach ($pedido->lineas as $i => $p) {
                $oferta->lineas()->create([
                    'pedido_proveedor_linea_id' => $p->id,
                    'orden' => $i,
                    'descripcion' => $p->descripcion,
                    'cantidad' => $p->cantidad,
                    'precio_unitario' => $precios->get($p->id)['precio_unitario'] ?? null,
                    'plazo' => filled($precios->get($p->id)['plazo'] ?? null) ? trim($precios->get($p->id)['plazo']) : null,
                ]);
            }

            // Si el pedido estaba esperando respuesta, queda respondido.
            if ($pedido->estado === 'Enviado') {
                $pedido->update(['estado' => 'Respondido']);
            }

            return $oferta;
        });

        return new OfertaProveedorResource($oferta->load(self::RELACIONES));
    }

    /** El archivo con que contestó el proveedor (foto, PDF o Excel), tal cual llegó. */
    public function archivo(OfertaProveedor $ofertaProveedor)
    {
        abort_unless($ofertaProveedor->respuesta_archivo && Storage::exists($ofertaProveedor->respuesta_archivo), 404, 'Esta oferta no tiene archivo.');

        return Storage::download($ofertaProveedor->respuesta_archivo, $ofertaProveedor->respuesta_archivo_nombre ?? basename($ofertaProveedor->respuesta_archivo));
    }
}
