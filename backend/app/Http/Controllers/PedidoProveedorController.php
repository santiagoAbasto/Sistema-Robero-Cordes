<?php

namespace App\Http\Controllers;

use App\Http\Resources\PedidoProveedorResource;
use App\Mail\PedidoAProveedor;
use App\Models\Consulta;
use App\Models\Empresa;
use App\Models\PedidoProveedor;
use App\Services\Correo;
use App\Services\LectorDeOferta;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * Compras · Pedidos de cotización a proveedores (RFQ).
 *
 * Primera rebanada del módulo 4: crear, listar y ver un pedido, y mover su
 * estado a mano. Se le pide precio a un proveedor (una Empresa con relacion
 * 'Proveedor') por una lista de materiales, copiada de una cotización o
 * cargada a mano. Las ofertas, el comparador y la OC son las rebanadas que
 * siguen.
 */
class PedidoProveedorController extends Controller
{
    private const RELACIONES = ['proveedor.pais', 'consulta', 'moneda', 'usuario', 'lineas.material', 'lineas.forma', 'lineas.unidad'];

    public function index(Request $request)
    {
        $pedidos = PedidoProveedor::query()
            ->when($request->query('estado'), fn ($q, $v) => $q->where('estado', $v))
            ->when($request->query('empresa_id'), fn ($q, $v) => $q->where('empresa_id', $v))
            ->when($request->query('consulta_id'), fn ($q, $v) => $q->where('consulta_id', $v))
            ->with(['proveedor', 'consulta', 'moneda', 'usuario'])
            ->withCount('lineas')
            ->orderByDesc('fecha')->orderByDesc('id')
            ->paginate((int) $request->query('por_pagina', 25));

        return PedidoProveedorResource::collection($pedidos);
    }

    public function show(PedidoProveedor $pedidoProveedor)
    {
        return new PedidoProveedorResource($pedidoProveedor->load(self::RELACIONES));
    }

    public function store(Request $request)
    {
        $datos = $request->validate([
            'empresa_id' => ['required', 'integer', 'exists:empresas,id'],
            'consulta_id' => ['nullable', 'integer', 'exists:consultas,id'],
            'contacto_id' => ['nullable', 'integer', 'exists:contactos,id'],
            'moneda_id' => ['nullable', 'integer', 'exists:monedas,id'],
            'observaciones' => ['nullable', 'string'],
            'lineas' => ['nullable', 'array'],
            'lineas.*.material_id' => ['nullable', 'integer'],
            'lineas.*.forma_id' => ['nullable', 'integer'],
            'lineas.*.unidad_id' => ['nullable', 'integer'],
            'lineas.*.descripcion' => ['nullable', 'string', 'max:500'],
            'lineas.*.cantidad' => ['nullable', 'numeric'],
            'lineas.*.diametro_mm' => ['nullable', 'numeric'],
            'lineas.*.espesor_mm' => ['nullable', 'numeric'],
            'lineas.*.ancho_mm' => ['nullable', 'numeric'],
            'lineas.*.largo_mm' => ['nullable', 'numeric'],
        ]);

        $pedido = DB::transaction(fn () => $this->crear($datos, $request->user()->id));

        return new PedidoProveedorResource($pedido->load(self::RELACIONES));
    }

    /**
     * El mismo pedido a varios proveedores de una vez: uno por proveedor, con
     * los mismos renglones. Con "enviar", sale el correo a cada uno.
     */
    public function varios(Request $request)
    {
        $datos = $request->validate([
            'empresa_ids' => ['required', 'array', 'min:1', 'max:100'],
            'empresa_ids.*' => ['integer', 'distinct', 'exists:empresas,id'],
            'consulta_id' => ['nullable', 'integer', 'exists:consultas,id'],
            'observaciones' => ['nullable', 'string'],
            'enviar' => ['boolean'],
            // Qué renglones de la cotización van a cada proveedor: a uno todo el
            // proyecto, a otro solo los caños (Roberto, 28-12-2026). Sin esto, todos.
            'lineas_por_empresa' => ['nullable', 'array'],
            'lineas_por_empresa.*' => ['array'],
            'lineas_por_empresa.*.*' => ['integer'],
            'idioma' => ['nullable', Rule::in(['es', 'en'])],
        ], [
            'empresa_ids.required' => 'Elegí al menos un proveedor.',
        ]);

        // Todos o ninguno: si un proveedor no sirve, no quedan pedidos sueltos.
        $pedidos = DB::transaction(fn () => collect($datos['empresa_ids'])
            ->map(fn ($id) => $this->crear([...$datos, 'empresa_id' => $id, 'solo_lineas' => $datos['lineas_por_empresa'][$id] ?? null], $request->user()->id)));

        if ($request->boolean('enviar')) {
            $pedidos->each(fn (PedidoProveedor $p) => $this->mandar($p, null, $request->user()));
        }

        return PedidoProveedorResource::collection($pedidos->map(fn ($p) => $p->fresh(self::RELACIONES)));
    }

    /** Le manda el pedido al proveedor por correo. Simulado mientras Outlook no esté conectado. */
    public function enviar(Request $request, PedidoProveedor $pedidoProveedor)
    {
        $datos = $request->validate([
            'para' => ['nullable', 'email', 'max:120'],
            // El correo como quedó en pantalla, si se editó. Si no, el que arma el sistema.
            'asunto' => ['nullable', 'string', 'max:200'],
            'cuerpo' => ['nullable', 'string', 'max:20000'],
            'medidas' => ['nullable', Rule::in(['mm', 'pulgadas'])],
        ], [
            'para.email' => 'El mail al que va no es una dirección de correo.',
        ]);

        if (filled($datos['medidas'] ?? null)) {
            $pedidoProveedor->update(['medidas' => $datos['medidas']]);
        }

        $this->mandar($pedidoProveedor, $datos['para'] ?? null, $request->user(), $datos['asunto'] ?? null, $datos['cuerpo'] ?? null);

        return new PedidoProveedorResource($pedidoProveedor->fresh(self::RELACIONES));
    }

    /**
     * Propone los precios de la oferta leyendo lo que contestó el proveedor: el
     * texto de su mail, o el archivo que mandó (foto, PDF o Excel). El archivo se
     * guarda tal cual y queda con la oferta cuando se guarde: nada se borra.
     */
    public function leerRespuesta(Request $request, PedidoProveedor $pedidoProveedor, LectorDeOferta $lector)
    {
        $datos = $request->validate([
            'texto' => ['nullable', 'required_without:archivo', 'string', 'max:20000'],
            'archivo' => ['nullable', 'file', 'max:10240', 'extensions:'.implode(',', LectorDeOferta::ARCHIVOS)],
        ], [
            'texto.required_without' => 'Pegá el texto con que contestó el proveedor o subí el archivo que mandó.',
            'archivo.extensions' => 'Ese archivo no se puede leer: tiene que ser una foto, un PDF, un Excel (.xlsx) o un CSV.',
            'archivo.max' => 'El archivo pesa más de 10 MB.',
        ]);

        $archivo = $request->file('archivo');
        $lectura = $lector->leer($pedidoProveedor, $datos['texto'] ?? null, $archivo);

        if ($archivo) {
            $lectura['archivo'] = $archivo->store("ofertas/{$pedidoProveedor->id}");
            $lectura['archivo_nombre'] = mb_substr($archivo->getClientOriginalName(), 0, 200);
        }

        return response()->json(['data' => $lectura]);
    }

    /** Los proveedores para elegir a quién pedirle precio, con su mail si lo tienen. */
    public function proveedores()
    {
        $proveedores = Empresa::activas()->conRelacion('Proveedor')->orderBy('nombre')->get(['id', 'nombre']);
        $correos = Empresa::correosDe($proveedores->pluck('id')->all());

        return response()->json(['data' => $proveedores->map(fn ($e) => [
            'id' => $e->id,
            'nombre' => $e->nombre,
            'correo' => $correos[$e->id] ?? null,
        ])->values()]);
    }

    private function crear(array $datos, int $usuarioId): PedidoProveedor
    {
        $proveedor = Empresa::findOrFail($datos['empresa_id']);
        abort_unless(
            $proveedor->relaciones()->where('relacion', 'Proveedor')->exists(),
            422,
            "{$proveedor->nombre} no está marcada como proveedor.",
        );

        $pedido = PedidoProveedor::create([
            'empresa_id' => $datos['empresa_id'],
            'consulta_id' => $datos['consulta_id'] ?? null,
            'contacto_id' => $datos['contacto_id'] ?? null,
            'moneda_id' => $datos['moneda_id'] ?? null,
            'observaciones' => $datos['observaciones'] ?? null,
            'fecha' => now()->toDateString(),
            'estado' => 'Borrador',
            'usuario_id' => $usuarioId,
        ]);
        $pedido->numerar();

        // Los renglones explícitos, o los de la cotización de origen.
        $lineas = $datos['lineas'] ?? [];
        if (! $lineas && ! empty($datos['consulta_id'])) {
            $lineas = $this->lineasDeConsulta((int) $datos['consulta_id']);

            if (isset($datos['solo_lineas'])) {
                $lineas = array_values(array_filter($lineas, fn ($l) => in_array($l['consulta_linea_id'], $datos['solo_lineas'], true)));
                abort_if($lineas === [], 422, "Para {$proveedor->nombre} no quedó ningún renglón elegido.");
            }
        }

        foreach (array_values($lineas) as $i => $l) {
            $pedido->lineas()->create([
                'orden' => $i,
                'consulta_linea_id' => $l['consulta_linea_id'] ?? null,
                'material_id' => $l['material_id'] ?? null,
                'forma_id' => $l['forma_id'] ?? null,
                'unidad_id' => $l['unidad_id'] ?? null,
                'descripcion' => $l['descripcion'] ?? null,
                'cantidad' => $l['cantidad'] ?? null,
                'diametro_mm' => $l['diametro_mm'] ?? null,
                'espesor_mm' => $l['espesor_mm'] ?? null,
                'ancho_mm' => $l['ancho_mm'] ?? null,
                'largo_mm' => $l['largo_mm'] ?? null,
            ]);
        }

        return $pedido;
    }

    /**
     * Arma el correo del pedido y lo manda. Sin COMPRAS_ENVIO_REAL es una
     * simulación: el correo se arma igual y queda guardado (y en el log), pero
     * no sale a nadie. Así se prueba el circuito sin escribirle a un proveedor.
     */
    private function mandar(PedidoProveedor $pedido, ?string $para, $usuario, ?string $asunto = null, ?string $cuerpo = null): void
    {
        $pedido->loadMissing(['proveedor.pais', 'lineas.material', 'lineas.forma', 'lineas.unidad']);
        $para = $para ?: (Empresa::correosDe([$pedido->empresa_id])[$pedido->empresa_id] ?? null);
        $real = (bool) config('mail.compras_envio_real');

        $medidas = $pedido->medidasSugeridas();
        $propuesto = $pedido->correoPropuesto($medidas, $usuario?->name);
        $asunto = filled($asunto) ? trim($asunto) : $propuesto['asunto'];
        $cuerpo = filled($cuerpo) ? trim($cuerpo) : $propuesto['cuerpo'];

        if ($real) {
            abort_unless($para, 422, "{$pedido->proveedor?->nombre} no tiene mail cargado en su ficha.");
            abort_unless(Correo::lista(), 422, 'Falta configurar la casilla de la empresa en Configuración → Envío de cotizaciones.');
        }

        if ($para) {
            [$direccion, $nombre] = Correo::lista()
                ? Correo::remitente()
                : [config('mail.from.address'), 'Roberto Cordes S.A.'];
            $quien = filled($usuario?->email) ? new Address($usuario->email, $usuario->name) : null;

            ($real ? Correo::mailer() : Mail::mailer('log'))
                ->to($para)
                ->send(new PedidoAProveedor(new Address($direccion, $nombre), $quien, $asunto, $cuerpo));
        }

        $pedido->update([
            'medidas' => $medidas,
            'enviado_a' => $para,
            'enviado_el' => now(),
            'envio_simulado' => ! $real,
            'correo_asunto' => $asunto,
            'correo_cuerpo' => $cuerpo,
            // Un pedido ya respondido o cerrado no vuelve atrás por reenviarlo.
            'estado' => $pedido->estado === 'Borrador' ? 'Enviado' : $pedido->estado,
        ]);
    }

    public function estado(Request $request, PedidoProveedor $pedidoProveedor)
    {
        $datos = $request->validate([
            'estado' => ['required', Rule::in(PedidoProveedor::ESTADOS)],
        ]);

        $pedidoProveedor->update(['estado' => $datos['estado']]);

        return new PedidoProveedorResource($pedidoProveedor->load(self::RELACIONES));
    }

    /**
     * Los renglones vigentes de una cotización, mapeados para el pedido: lo que
     * se le va a pedir cotizar al proveedor. No entran las quitadas ni las
     * alternativas (son otra forma de cubrir el mismo ítem).
     *
     * @return list<array<string,mixed>>
     */
    private function lineasDeConsulta(int $consultaId): array
    {
        return Consulta::findOrFail($consultaId)->lineas()
            ->where('quitada', false)
            ->whereNull('alternativa_de_id')
            ->orderBy('orden')
            ->get()
            ->map(fn ($l) => [
                'consulta_linea_id' => $l->id,
                'material_id' => $l->material_id,
                'forma_id' => $l->forma_id,
                'unidad_id' => $l->unidad_venta_id,
                'descripcion' => $l->descripcion,
                'cantidad' => $l->cantidad !== null ? (float) $l->cantidad : null,
                'diametro_mm' => $l->diametro_mm,
                'espesor_mm' => $l->espesor_mm,
                'ancho_mm' => $l->ancho_mm,
                'largo_mm' => $l->largo_mm,
            ])
            ->all();
    }
}
