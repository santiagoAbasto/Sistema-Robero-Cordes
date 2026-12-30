<?php

namespace App\Http\Controllers;

use App\Http\Resources\ConsultaResource;
use App\Models\CanoEstandar;
use App\Models\CondicionHabitual;
use App\Models\CondicionPago;
use App\Models\Consulta;
use App\Models\ConsultaArchivo;
use App\Models\ConsultaComprobante;
use App\Models\ConsultaCondicion;
use App\Models\Caracteristica;
use App\Models\ConsultaLinea;
use App\Models\Empresa;
use App\Models\Forma;
use App\Models\Impresion;
use App\Models\Material;
use App\Models\MotivoCambio;
use App\Models\Observacion;
use App\Models\Unidad;
use App\Services\ComprobantesEnRed;
use App\Services\CalculadoraDePeso;
use App\Services\CalculadoraFactor;
use App\Services\CondicionesDeLaFicha;
use App\Services\AprendizajeDePedidos;
use App\Services\InterpreteIA;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Carga y modificación de cotizaciones, pedidos y observaciones. */
class ConsultaEscrituraController extends Controller
{
    /**
     * Una empresa dada de baja se ve —con su historia— pero no se le cotiza
     * (pedido del cliente, 03-11-2026). Las observaciones sí: anotar por qué
     * cerró o una llamada es parte de la historia, no una cotización nueva.
     */
    private function soloSiLaEmpresaEstaActiva(Empresa $empresa): void
    {
        abort_unless(
            $empresa->activa,
            422,
            'Esta empresa está dada de baja: se puede ver su historia pero no cargarle cotizaciones. Reactivala desde su ficha para cotizar.',
        );
    }

    public function store(Request $request, Empresa $empresa)
    {
        $this->soloSiPuedeModificar($request);
        $datos = $this->validar($request);

        if ($datos['tipo'] !== 'Observacion') {
            $this->soloSiLaEmpresaEstaActiva($empresa);
        }

        $consulta = DB::transaction(function () use ($empresa, $datos, $request) {
            $consulta = $empresa->consultas()->make($this->soloCabecera($datos));
            $consulta->usuario_id = $request->user()->id;
            $consulta->validez_dias = $datos['validez_dias'] ?? Consulta::VALIDEZ_POR_DEFECTO;
            $consulta->recalcularVencimiento();
            $consulta->save();

            $this->guardarLineas($consulta, $datos['lineas'] ?? []);

            // Si no mandaron condiciones, entran las del juego elegido. Un
            // array vacio explicito es otra cosa: alguien las saco a proposito.
            $this->guardarCondiciones($consulta, array_key_exists('condiciones', $datos)
                ? $datos['condiciones']
                : $this->condicionesPorDefecto($consulta));

            return $consulta;
        });

        return (new ConsultaResource($this->recargar($consulta)))->response()->setStatusCode(201);
    }

    public function update(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);
        $this->soloSiNoEstaEmitida($consulta);
        $datos = $this->validar($request, $consulta);

        DB::transaction(function () use ($consulta, $datos) {
            $consulta->fill($this->soloCabecera($datos));

            if (array_key_exists('validez_dias', $datos)) {
                $consulta->validez_dias = $datos['validez_dias'];
            }

            $consulta->recalcularVencimiento();
            $consulta->save();

            if (array_key_exists('lineas', $datos)) {
                $this->guardarLineas($consulta, $datos['lineas']);
            }

            if (array_key_exists('condiciones', $datos)) {
                $consulta->condiciones()->delete();
                $this->guardarCondiciones($consulta, $datos['condiciones']);
            }
        });

        return new ConsultaResource($this->recargar($consulta));
    }

    /**
     * Las descripciones que aparecen mas de una vez.
     *
     * La lectura con IA a veces devuelve un renglon repetido: el mismo pedido
     * sale dos veces y la cotizacion terminaria con un item que el cliente no
     * pidio. No se borra ninguna —el cliente PUEDE haber pedido dos iguales—,
     * pero se avisa para que alguien mire antes de guardar.
     *
     * @return array<int, string>
     */
    private function descripcionesRepetidas(array $lineas): array
    {
        return collect($lineas)
            ->pluck('descripcion')
            ->map(fn ($d) => mb_strtolower(trim((string) $d)))
            ->filter()
            ->countBy()
            ->filter(fn ($veces) => $veces > 1)
            ->keys()
            ->values()
            ->all();
    }

    /**
     * Quien no puede modificar, no modifica.
     *
     * El permiso se marca en "Quien ve que". Estaba guardado pero no lo miraba
     * nadie: la pantalla prometia un control que no existia.
     */
    private function soloSiPuedeModificar(Request $request): void
    {
        abort_unless(
            $request->user()?->puedeModificarCotizaciones() ?? false,
            403,
            'No tenés permiso para modificar cotizaciones. Pedíselo a un administrador.',
        );
    }

    /**
     * Lo emitido no se toca: se hace una revision.
     *
     * Se controla en el servidor y no solo escondiendo el boton: la hoja que
     * tiene el cliente y la que esta en el sistema tienen que coincidir, y un
     * boton escondido no lo garantiza.
     */
    private function soloSiNoEstaEmitida(Consulta $consulta): void
    {
        abort_if(
            $consulta->estaEmitida(),
            422,
            'Esta cotizacion ya se emitio como '.$consulta->numeroConRevision()
                .' y no se puede modificar. Para cambiarla, hace una revision.',
        );
    }

    /**
     * La emite: le da numero y revision, y la congela.
     *
     * Emitir es mandarla, por eso la pantalla lo hace junto con imprimir. Lo
     * que se emite es lo que ya esta guardado: se guarda antes y despues se
     * emite, para que la hoja salga con lo ultimo que se escribio.
     */
    public function emitir(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);

        // Una observacion de la empresa (una llamada, una visita) no se le
        // manda al cliente: emitirla le daba un numero de la serie de las
        // cotizaciones y una hoja titulada OBSERVACION.
        abort_if(
            $consulta->tipo === 'Observacion',
            422,
            'Una observacion no se emite: queda guardada en la ficha de la empresa.',
        );

        $consulta->emitir($request->user()?->id);

        return new ConsultaResource($this->recargar($consulta));
    }

    /**
     * Hace una revision: un borrador nuevo a partir de una emitida.
     *
     * "Si esta emitida no deja editar, pero si te deja como base, y hace un
     * borrador". La revision nace con todo lo de la base —lineas, precios y
     * condiciones— porque es la misma cotizacion corregida, no una nueva para
     * otro cliente. Recien se numera como R1, R2 al emitirla: un borrador que
     * se descarta no deja un hueco en las revisiones.
     */
    public function nuevaRevision(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);

        abort_unless(
            $consulta->estaEmitida(),
            422,
            'Una cotizacion que todavia no se emitio se modifica directamente: no hace falta una revision.',
        );

        // Un solo borrador por familia: dos revisiones a medio hacer de la
        // misma cotizacion terminan emitidas con cambios que se pisan.
        $abierta = $consulta->versiones()->whereNull('emitida_el')->first();

        if ($abierta) {
            // La que quedó a medio hacer de otro día sale hoy: la validez corre
            // desde hoy, no desde que se empezó (Roberto, 28-12-2026).
            if ($abierta->fecha?->lt(today())) {
                $antes = $abierta->vence_el;
                $abierta->fecha = now()->toDateString();
                $abierta->recalcularVencimiento();
                $abierta->save();
                $this->moverVencimiento($abierta, $antes);
            }

            return response()->json([
                'message' => 'Ya hay una revision en borrador de esta cotizacion. Seguí esa.',
                'id' => $abierta->id,
            ], 409);
        }

        $consulta->loadMissing('empresa');
        $this->soloSiLaEmpresaEstaActiva($consulta->empresa);

        $consulta->load('lineas', 'condiciones');

        $revision = DB::transaction(function () use ($consulta, $request) {
            // La huella de la importacion es de la cotizacion que vino del
            // Access, no de sus revisiones: "Antes y ahora" la busca por ahi.
            $nueva = $consulta->replicate([
                'id', 'numero', 'revision', 'emitida_el', 'emitida_por',
                'created_at', 'updated_at', 'copiada_de_id', 'origen_clave',
            ]);
            $nueva->revision_de_id = $consulta->raizId();
            $nueva->usuario_id = $request->user()->id;
            $nueva->estado = 'Borrador';
            // Se le vuelve a mandar al cliente: fecha de hoy y la validez corre
            // de nuevo. Con la fecha de la original, una revision de hace un
            // mes naceria ya vencida.
            $nueva->fecha = now()->toDateString();
            $nueva->recalcularVencimiento();
            $nueva->save();

            $this->clonarContenido($consulta, $nueva);
            // El bloque de validez venía con la fecha de la original: vale los días de validez desde hoy.
            $this->moverVencimiento($nueva, $consulta->vence_el);

            return $nueva;
        });

        return (new ConsultaResource($this->recargar($revision)))->response()->setStatusCode(201);
    }

    /** La fecha de validez escrita en las condiciones pasa de la vieja a la nueva (Roberto, 29-12-2026). */
    private function moverVencimiento(Consulta $consulta, ?\Carbon\CarbonInterface $antes): void
    {
        [$viejo, $nuevo] = [$antes?->format('d-m-Y'), $consulta->vence_el?->format('d-m-Y')];

        if ($nuevo === null) {
            return;
        }

        foreach ($consulta->condiciones()->get() as $condicion) {
            // Los borradores de antes del 29-12 traen la fecha de la original, que no coincide con
            // la suya: por eso también se cambia la del comienzo («{vence}, salvo venta previa…»).
            $texto = $viejo !== null && str_contains($condicion->texto, $viejo)
                ? str_replace($viejo, $nuevo, $condicion->texto)
                : preg_replace('/^\d{2}-\d{2}-\d{4}(?=,)/', $nuevo, $condicion->texto);

            if ($texto !== $condicion->texto) {
                $condicion->update(['texto' => $texto]);
            }
        }
    }

    /**
     * Corrige el tipo (Cotizacion <-> Pedido) de una ya emitida.
     *
     * El tipo se elige al cargarla y, una vez emitida, el selector queda
     * bloqueado como el resto de la hoja. Pero el tipo es una clasificacion
     * —en que seccion aparece—, no algo que vea el cliente en la hoja, y es
     * facil elegir mal ("Pedido" el tipo se confunde con el "N° de pedido" del
     * cliente). Si paso, hay que poder corregirlo sin rehacer la cotizacion.
     * Se cambia en toda la familia de revisiones, que comparten el tipo, para
     * que no queden R0 y R1 en secciones distintas. Una observacion no se
     * emite, asi que no entra aca.
     */
    public function cambiarTipo(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);

        $datos = $request->validate([
            'tipo' => ['required', Rule::in(['Cotizacion', 'Pedido'])],
        ]);

        abort_if($consulta->tipo === 'Observacion', 422, 'Una observacion no cambia de tipo.');

        $raiz = $consulta->raizId();
        Consulta::where(fn ($q) => $q->whereKey($raiz)->orWhere('revision_de_id', $raiz))
            ->update(['tipo' => $datos['tipo'], 'updated_at' => now()]);

        return new ConsultaResource($this->recargar($consulta));
    }

    /**
     * Anula una emitida que salio con un error (cliente, 16-12-2026): deja de
     * aparecer en listados, busquedas, tablero y reportes, y sigue en la ficha
     * de su empresa, marcada. No se borra nada y se puede reactivar.
     */
    public function anular(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);

        abort_if($consulta->tipo === 'Observacion', 422, 'Una observación no se anula.');
        abort_unless($consulta->estaEmitida(), 422, 'Un borrador no se anula: se elimina y va a la papelera.');
        abort_if($consulta->estado === 'Vendida', 422, 'Está marcada como vendida: primero corregí «¿Cómo siguió?».');
        abort_if($consulta->anulada_el !== null, 422, 'Ya está anulada.');

        $datos = $request->validate(
            ['motivo' => ['required', 'string', 'max:500']],
            ['motivo.required' => 'Escribí por qué se anula. Por ejemplo: salió con un error y se hizo la R1.'],
        );

        $consulta->update([
            'anulada_el' => now(),
            'anulada_por_id' => $request->user()->id,
            'motivo_anulacion' => trim($datos['motivo']),
        ]);

        return new ConsultaResource($this->recargar($consulta));
    }

    /** Vuelve a mostrar una anulada en listados y busquedas. */
    public function reactivar(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);

        $consulta->update(['anulada_el' => null, 'anulada_por_id' => null, 'motivo_anulacion' => null]);

        return new ConsultaResource($this->recargar($consulta));
    }

    /**
     * Corrige el N° de pedido del cliente (el del portal o la licitacion) sin
     * generar una revision (cliente, 16-12-2026). Es un dato nuestro para
     * encontrarla, no cambia lo que se le ofrecio. Queda en el control de
     * cambios como cualquier edicion.
     */
    public function cambiarNroDePedido(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);

        abort_if($consulta->tipo === 'Observacion', 422, 'Una observacion no tiene N° de pedido.');

        $datos = $request->validate(['solicitud_nro' => ['nullable', 'string', 'max:60']]);
        $nro = trim((string) ($datos['solicitud_nro'] ?? ''));

        $consulta->update(['solicitud_nro' => $nro !== '' ? $nro : null]);

        return new ConsultaResource($this->recargar($consulta));
    }

    /**
     * Copia el contenido de una cotizacion en otra.
     *
     * Las lineas con todo lo suyo —lo pedido, las medidas, el calculo, el
     * factor— y sus alternativas, que pasan a colgar de las copias y no de las
     * originales. Y las condiciones. Lo usan la revision, copiar a otra
     * empresa y "usar como borrador": un solo lugar donde se copia.
     */
    private function clonarContenido(Consulta $base, Consulta $nueva, bool $conPrecios = true): void
    {
        $copias = [];

        // Primero las madres: una alternativa necesita el id nuevo de su linea.
        foreach ($base->lineas->sortBy(fn ($l) => $l->alternativa_de_id ? 1 : 0) as $linea) {
            $copia = $linea->replicate(['id', 'consulta_id', 'created_at', 'updated_at']);
            $copia->consulta_id = $nueva->id;
            // Qué se compró es de ESTA cotización: la revisión empieza sin nada comprado.
            $copia->comprada = false;
            $copia->alternativa_de_id = $linea->alternativa_de_id ? ($copias[$linea->alternativa_de_id] ?? null) : null;

            if (! $conPrecios) {
                $copia->precio_unitario = null;
                $copia->precio_por_kilo = null;
                $copia->importe = null;
            }

            $copia->save();
            $copias[$linea->id] = $copia->id;
        }

        foreach ($base->condiciones as $condicion) {
            $otra = $condicion->replicate(['id', 'consulta_id', 'created_at', 'updated_at']);
            $otra->consulta_id = $nueva->id;
            $otra->save();
        }
    }

    /**
     * Copiar una cotizacion a otras empresas, o a la misma ("usar como borrador").
     *
     * Por defecto con los precios: "al darle copiar no esta llevando los
     * precios, sale todo 0". Sin precios queda como opcion, para cotizar lo
     * mismo con la lista de otro cliente.
     *
     * A otra empresa, el contacto, la condicion de pago y la lista salen de su
     * ficha: una puede tener credito y las otras no. A la misma, todo sale de
     * la base: es la misma cotizacion como punto de partida, y al emitirse toma
     * un numero nuevo (no es una revision).
     *
     * Cada copia nace en borrador y ya se ve en la ficha de su empresa.
     */
    public function copiar(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);

        // Una observacion (una llamada, una visita) es de esa empresa: copiada
        // salia vacia en las otras, porque el texto no se copia.
        abort_if($consulta->tipo === 'Observacion', 422, 'Una observacion no se copia a otras empresas.');

        $datos = $request->validate([
            'empresas' => ['required', 'array', 'min:1'],
            'empresas.*' => ['exists:empresas,id'],
            'con_precios' => ['boolean'],
        ]);
        $conPrecios = $request->boolean('con_precios', true);

        foreach (Empresa::whereIn('id', $datos['empresas'])->get() as $destino) {
            $this->soloSiLaEmpresaEstaActiva($destino);
        }

        $consulta->load('lineas', 'condiciones');

        $borradores = DB::transaction(function () use ($consulta, $datos, $request, $conPrecios) {
            $creados = [];

            foreach ($datos['empresas'] as $empresaId) {
                $destino = Empresa::with('campos', 'contactos')->find($empresaId);

                if (! $destino) {
                    continue;
                }

                $misma = $destino->id === $consulta->empresa_id;

                $borrador = $destino->consultas()->create([
                    'tipo' => $consulta->tipo,
                    'fecha' => now()->toDateString(),
                    'validez_dias' => $misma ? $consulta->validez_dias : Consulta::VALIDEZ_POR_DEFECTO,
                    'contacto_id' => $misma ? $consulta->contacto_id : $destino->contactoPrincipal()?->id,
                    'razon_social_id' => $misma ? $consulta->razon_social_id : $destino->razonSocialHabitual()?->id,
                    'usuario_id' => $request->user()->id,
                    'moneda_id' => $consulta->moneda_id,
                    'tipo_cambio' => $consulta->tipo_cambio,
                    'condicion_pago' => $misma ? $consulta->condicion_pago
                        : ($destino->condicion_pago ?: $destino->campos->firstWhere('titulo', 'Tipo de pago')?->valor),
                    'lista_precios' => $misma ? $consulta->lista_precios
                        : $destino->campos->firstWhere('titulo', 'Lista de precios')?->valor,
                    'estado' => 'Borrador',
                    'juego_condiciones' => $consulta->juego_condiciones,
                    'copiada_de_id' => $consulta->id,
                    // Lo que pidio el cliente es de esa empresa. La NOTA se copia:
                    // es de donde sale el material, el stock, el proveedor, y sirve
                    // igual para otro cliente (pedido del cliente, 29-10-2026).
                    'nota' => $consulta->nota,
                    'solicitud_texto' => $misma ? $consulta->solicitud_texto : null,
                    'solicitud_via' => $misma ? $consulta->solicitud_via : null,
                    'solicitud_nro' => $misma ? $consulta->solicitud_nro : null,
                    'solicitud_fecha' => $misma ? $consulta->solicitud_fecha : null,
                ]);

                $borrador->recalcularVencimiento();
                $borrador->save();

                $this->clonarContenido($consulta, $borrador, $conPrecios);

                $creados[] = $borrador;
            }

            return $creados;
        });

        $cuantos = count($borradores);

        return response()->json([
            'mensaje' => $cuantos === 1
                ? 'Borrador creado. Ya esta en la ficha de la empresa.'
                : "{$cuantos} borradores creados. Ya estan en la ficha de cada empresa.",
            'borradores' => ConsultaResource::collection(
                Consulta::with(['empresa', 'contacto', 'lineas.material', 'lineas.forma',
                    'lineas.unidadVenta', 'lineas.unidadFactura', 'usuario', 'moneda', 'condiciones'])
                    ->whereIn('id', collect($borradores)->pluck('id'))->get()
            ),
        ], 201);
    }

    /**
     * Antecedentes: un borrador nuevo con las lineas elegidas de una o varias
     * cotizaciones viejas (las que coinciden con lo que pidio el cliente).
     * La cabecera sale de la ficha de la empresa, como al copiar a otra; la
     * moneda y el juego de condiciones, de la cotizacion de la primera linea.
     * Una linea cotizada en otra moneda entra sin precio: sumar dolares con
     * pesos daria un total falso.
     */
    public function desdeAntecedentes(Request $request)
    {
        $this->soloSiPuedeModificar($request);

        $datos = $request->validate([
            'empresa_id' => ['required', 'exists:empresas,id'],
            'lineas' => ['required', 'array', 'min:1', 'max:200'],
            'lineas.*' => ['integer', 'exists:consulta_lineas,id'],
            'con_precios' => ['boolean'],
            'solicitud_texto' => ['nullable', 'string', 'max:20000'],
        ]);
        $conPrecios = $request->boolean('con_precios', true);

        $destino = Empresa::with('campos', 'contactos')->findOrFail($datos['empresa_id']);
        $this->soloSiLaEmpresaEstaActiva($destino);

        // En el orden en que se eligieron, que es el del pedido del cliente.
        $ids = array_values(array_unique($datos['lineas']));
        $lineas = ConsultaLinea::with('consulta')->findMany($ids)
            ->filter(fn (ConsultaLinea $l) => $l->consulta !== null)
            ->sortBy(fn (ConsultaLinea $l) => array_search($l->id, $ids))
            ->values();
        abort_if($lineas->isEmpty(), 422, 'Esas líneas ya no están disponibles.');

        $base = $lineas->first()->consulta;
        $sinPrecio = 0;

        $borrador = DB::transaction(function () use ($request, $datos, $destino, $lineas, $base, $conPrecios, &$sinPrecio) {
            $borrador = $destino->consultas()->create([
                'tipo' => 'Cotizacion',
                'fecha' => now()->toDateString(),
                'validez_dias' => Consulta::VALIDEZ_POR_DEFECTO,
                'contacto_id' => $destino->contactoPrincipal()?->id,
                'razon_social_id' => $destino->razonSocialHabitual()?->id,
                'usuario_id' => $request->user()->id,
                'moneda_id' => $base->moneda_id,
                'tipo_cambio' => $base->tipo_cambio,
                'condicion_pago' => $destino->condicion_pago ?: $destino->campos->firstWhere('titulo', 'Tipo de pago')?->valor,
                'lista_precios' => $destino->campos->firstWhere('titulo', 'Lista de precios')?->valor,
                'estado' => 'Borrador',
                'juego_condiciones' => $base->juego_condiciones,
                // De donde salio cada linea queda para adentro, en la NOTA.
                'nota' => 'Armada desde Antecedentes con líneas de: '
                    .$lineas->pluck('consulta')->unique('id')->map(fn (Consulta $c) => $c->numero ?? '#'.$c->id)->implode(', ').'.',
                'solicitud_texto' => $datos['solicitud_texto'] ?? null,
            ]);
            $borrador->recalcularVencimiento();
            $borrador->save();

            foreach ($lineas as $i => $linea) {
                $copia = $linea->replicate(['id', 'consulta_id', 'created_at', 'updated_at']);
                $copia->consulta_id = $borrador->id;
                $copia->orden = $i + 1;
                $copia->comprada = false;
                $copia->alternativa_de_id = null;

                $otraMoneda = $linea->consulta->moneda_id !== $base->moneda_id;
                if (! $conPrecios || $otraMoneda) {
                    $copia->precio_unitario = null;
                    $copia->precio_por_kilo = null;
                    $copia->importe = null;
                    $sinPrecio += $conPrecios ? 1 : 0;
                }

                $copia->save();
            }

            $this->guardarCondiciones($borrador, CondicionesDeLaFicha::para($borrador));

            return $borrador;
        });

        $cuantas = $lineas->count();

        return response()->json([
            'mensaje' => "Borrador creado con {$cuantas} ".($cuantas === 1 ? 'línea' : 'líneas').'.'
                .($sinPrecio ? " {$sinPrecio} sin precio: estaban cotizadas en otra moneda." : ''),
            'consulta_id' => $borrador->id,
            'sin_precio' => $sinPrecio,
        ], 201);
    }

    /** Pasa un borrador a cotización firme. */
    public function confirmar(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);

        $consulta->update(['estado' => 'Confirmada']);

        return new ConsultaResource($this->recargar($consulta));
    }

    /**
     * Manda un borrador a la papelera.
     *
     * "Que puedan sacar los borradores y no hacer basura". Descartar no es
     * gratis: borra algo, asi que lo hace solo un administrador y escribiendo
     * su clave. Si la erra tres veces, espera una hora —no para castigar, para
     * que un descuido no barra borradores de a uno a los golpes—. No se pierde:
     * queda en la papelera 30 dias y se puede restaurar. Todo queda anotado.
     */
    public function destroy(Request $request, Consulta $consulta)
    {
        $this->soloAdministradorConClave($request);

        // Sólo se descarta lo que todavía no salió: un borrador o una guardada sin emitir. Lo emitido no se borra.
        if (! $consulta->esDescartable()) {
            return response()->json([
                'message' => 'Sólo se pueden descartar los borradores y las cotizaciones guardadas que todavía no se emitieron. Una cotización emitida no se borra.',
            ], 422);
        }

        $consulta->anotarCambio('Eliminado', 'estado', $consulta->estado, 'a la papelera');
        $consulta->forceFill(['eliminada_por' => $request->user()->id])->save();
        $consulta->delete();

        return response()->json(['mensaje' => 'Borrador enviado a la papelera. Se puede restaurar por 30 días.']);
    }

    /** Saca un borrador de la papelera. No borra nada: lo vuelve a poner. */
    public function restaurar(Request $request, Consulta $consulta)
    {
        abort_unless(
            $request->user()?->role === 'Administrador',
            403,
            'Solo un administrador puede restaurar borradores de la papelera.',
        );

        if (! $consulta->trashed()) {
            return response()->json(['message' => 'Ese borrador no está en la papelera.'], 422);
        }

        $consulta->restore();
        $consulta->forceFill(['eliminada_por' => null])->save();
        $consulta->anotarCambio('Restaurado', 'estado', 'en la papelera', 'restaurado');

        return response()->json(['mensaje' => 'Borrador restaurado.']);
    }

    /**
     * Para descartar: administrador, y que escriba su propia clave.
     *
     * Tres intentos fallidos por persona y despues una hora de espera: lo
     * pidieron asi para que nadie vaya tanteando claves ni barriendo borradores
     * a los apurones.
     */
    private function soloAdministradorConClave(Request $request): void
    {
        $usuario = $request->user();

        abort_unless(
            $usuario?->role === 'Administrador',
            403,
            'Solo un administrador puede descartar borradores.',
        );

        $clave = "descartar-borrador:{$usuario->id}";

        if (RateLimiter::tooManyAttempts($clave, 3)) {
            $minutos = (int) ceil(RateLimiter::availableIn($clave) / 60);

            throw ValidationException::withMessages([
                'password' => "Erraste la clave 3 veces. Probá de nuevo en {$minutos} ".($minutos === 1 ? 'minuto' : 'minutos').'.',
            ])->status(429);
        }

        $datos = $request->validate([
            'password' => ['required', 'string'],
        ], [
            'password.required' => 'Escribí tu clave para confirmar.',
        ]);

        if (! Hash::check($datos['password'], $usuario->password)) {
            // Cuenta el intento fallido; se mantiene una hora.
            RateLimiter::hit($clave, 3600);
            $quedan = 3 - RateLimiter::attempts($clave);

            throw ValidationException::withMessages([
                'password' => $quedan > 0
                    ? "Clave incorrecta. Te ".($quedan === 1 ? 'queda 1 intento' : "quedan {$quedan} intentos").'.'
                    : 'Clave incorrecta. Esperá una hora para volver a intentar.',
            ]);
        }

        // Clave correcta: se limpian los intentos.
        RateLimiter::clear($clave);
    }

    /**
     * Precarga: se pega el texto que mandó el cliente y el sistema propone
     * las líneas ya separadas. Nada se guarda: es para revisar y corregir.
     */
    public function interpretar(Request $request, InterpreteIA $interprete)
    {
        $datos = $request->validate([
            // La imagen primero: si PHP la corto por grande, ese es el error.
            'imagen' => ['nullable', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'texto' => ['required_without:imagen', 'nullable', 'string', 'min:5', 'max:8000'],
        ], [
            'texto.required_without' => 'Pega el texto del mail o del WhatsApp, o subí una captura.',
            'imagen.mimes' => 'Solo se leen imagenes PNG, JPG o WEBP.',
            'imagen.max' => 'La imagen pesa mas de 2 MB: recortala o pega el texto.',
            'imagen.uploaded' => 'La imagen pesa mas de 2 MB: recortala o pega el texto.',
        ]);

        $texto = $datos['texto'] ?? null;

        // Una captura de pantalla: la IA la transcribe letra por letra —no
        // decide que es cada cosa, eso lo hacen las reglas— y despues se lee
        // igual que el texto pegado.
        if ($request->hasFile('imagen')) {
            abort_unless($interprete->estaConfigurada(), 422, 'Para leer una imagen hace falta la IA, y no esta configurada. Pega el texto o cargalas a mano.');

            try {
                [$texto] = $interprete->transcribir($request->file('imagen'));
            } catch (\Throwable $e) {
                $motivo = $e instanceof \RuntimeException ? $e->getMessage() : 'El servicio de IA no esta respondiendo';
                abort(422, $motivo.'. Pega el texto o cargalas a mano.');
            }
        }

        $resultado = $interprete->interpretar($texto);
        $resultado['lineas'] = array_map(fn (array $l) => $this->revisarLaLectura($l), $resultado['lineas']);
        $cuantas = count($resultado['lineas']);

        // Para aprender: lo propuesto se compara después con lo que la persona guarde.
        AprendizajeDePedidos::anotar($texto, $resultado, $request->user()?->id);
        // Sin depender del programador de tareas del servidor: lo pendiente se revisa después de responder.
        // Una vez cada 10 minutos: en el Apache de la VM lo diferido corre ANTES de responder, y repasar las
        // pendientes en cada lectura dejó «Cargar las líneas» y Antecedentes lentísimos (Roberto, 29-12-2026).
        if (\Illuminate\Support\Facades\Cache::add('aprendizaje:revisar', true, now()->addMinutes(10))) {
            \Illuminate\Support\defer(fn () => app(AprendizajeDePedidos::class)->revisar());
        }

        return response()->json([
            'lineas' => $resultado['lineas'],
            'sin_reconocer' => $resultado['sin_reconocer'],
            'con_ia' => $resultado['con_ia'],
            'aviso' => $resultado['aviso'],
            'repetidas' => $this->descripcionesRepetidas($resultado['lineas']),
            // La transcripcion de la captura queda a la vista para revisarla.
            'texto' => $texto,
            'mensaje' => $cuantas === 0
                ? 'No pudimos reconocer ninguna linea. Cargalas a mano.'
                : $cuantas.' lineas reconocidas. Revisalas antes de guardar.',
        ]);
    }

    /**
     * Lo que se agrega a cada línea leída (Roberto, 28-12-2026): arranca igual a
     * lo pedido —si se cotiza distinto lo decide el equipo, no la lectura—, y
     * si nombra una norma se dice si alcanza para cotizar. Con el grado (A182
     * F60) se busca su material; sin él (SA-790 a secas) se avisa qué pedirle
     * al cliente.
     */
    private function revisarLaLectura(array $linea): array
    {
        if (($linea['alternativa_de'] ?? null) !== null) {
            return $linea;
        }

        $linea['igual_a_lo_pedido'] = true;
        $norma = \App\Services\NormasDeMaterial::revisar($linea['descripcion'] ?? null);

        if ($norma !== null) {
            $linea['norma'] = $norma;

            if (empty($linea['material_id']) && ! $norma['falta'] && ($material = \App\Services\NormasDeMaterial::material($norma))) {
                $linea['material_id'] = $material->id;
                $linea['material'] = $material->nombre;
            }
        }

        return $linea;
    }

    // ------------------------------------------------------------- el estado

    /**
     * Cambiar el estado de una cotizacion, diciendo cuando y por que.
     *
     * Un estado suelto no sirve para nada seis meses despues: "cerrada" no
     * dice si el cliente eligio a otro, si se cayo el proyecto o si el precio
     * no daba, y esa es justamente la informacion con la que se vuelve a
     * cotizar. Por eso los dos estados de cierre piden comentario obligatorio.
     *
     * El comentario no se guarda en un campo aparte: entra al hilo de
     * observaciones de la cotizacion, que ya existe, esta numerado y firmado.
     * Asi el cierre queda en la misma conversacion que el resto del
     * seguimiento, en orden, y no en un rincon que nadie lee.
     *
     * Quien cambio el estado y de que a que lo escribe solo RegistraCambios.
     */
    public function cambiarEstado(Request $request, Consulta $consulta)
    {
        $esCierre = in_array($request->input('estado'), Consulta::ESTADOS_DE_CIERRE, true);

        $datos = $request->validate([
            'estado' => ['required', Rule::in(Consulta::ESTADOS)],
            // Al cerrar hay que decir por que. En los demas cambios es opcional.
            'comentario' => [$esCierre ? 'required' : 'nullable', 'string', 'max:2000'],
            // Por defecto hoy, pero se puede fechar cuando paso de verdad: el
            // cliente avisa el lunes algo que decidio el viernes.
            'fecha' => ['nullable', 'date'],
            // "La compro": lo que ya se sepa de la venta, en el mismo paso.
            // Una emitida no se edita: despues se completa con datosDeLaVenta.
            // Cada numero con su fecha: la del remito y la factura suelen
            // coincidir, pero a veces el remito va primero y la factura despues.
            'nro_pedido_interno' => ['nullable', 'string', 'max:20'],
            'fecha_pedido' => ['nullable', 'date'],
            'nro_remito' => ['nullable', 'string', 'max:30'],
            'fecha_remito' => ['nullable', 'date'],
            'nro_factura' => ['nullable', 'string', 'max:20'],
            'fecha_factura' => ['nullable', 'date'],
            'tipo_cambio_factura' => ['nullable', 'numeric', 'min:0'],
            // El comentario del pedido (a quien se encargo, su N° de orden): se
            // edita y siempre queda a la vista, por eso es campo propio y no
            // una observacion del hilo.
            'comentario_venta' => ['nullable', 'string', 'max:2000'],
            // Qué líneas compraron. Sin decir nada, todas: compra total.
            'lineas_compradas' => ['nullable', 'array'],
            'lineas_compradas.*' => ['integer'],
        ], [
            'comentario.required' => 'Para cerrar una cotizacion hay que decir por que.',
        ]);

        $anterior = $consulta->estado;

        abort_if(
            $datos['estado'] === Consulta::OC_RECHAZADA && ! in_array($anterior, ['Vendida', Consulta::OC_RECHAZADA], true),
            422,
            'La O/C rechazada es de una que se compró: primero marcala con «La compró».',
        );

        // La factura queda tambien en el hilo, con la fecha en que se vendio.
        if ($datos['estado'] === 'Vendida' && filled($datos['nro_factura'] ?? null)) {
            $datos['comentario'] = trim('Factura '.$datos['nro_factura'].'. '.($datos['comentario'] ?? ''));
        }

        DB::transaction(function () use ($consulta, $datos, $anterior, $request) {
            $consulta->estado = $datos['estado'];

            if ($datos['estado'] === 'Vendida') {
                foreach ([
                    'nro_pedido_interno', 'fecha_pedido', 'nro_remito', 'fecha_remito',
                    'nro_factura', 'fecha_factura', 'tipo_cambio_factura', 'comentario_venta',
                ] as $campo) {
                    if (filled($datos[$campo] ?? null)) {
                        $consulta->{$campo} = $datos[$campo];
                    }
                }
            }

            $consulta->save();

            if ($datos['estado'] === 'Vendida') {
                $this->marcarLineasCompradas($consulta, $datos['lineas_compradas'] ?? $consulta->lineas()->pluck('id')->all());
            }

            /*
              Deja de ser un borrador: se gana el numero. Copiar una cotizacion
              a veinte empresas deja veinte borradores y la mitad se descarta;
              numerarlos a todos dejaria agujeros en la correlatividad.
            */
            if ($datos['estado'] !== 'Borrador') {
                $consulta->numerar();
            }

            if (blank($datos['comentario'] ?? null)) {
                return;
            }

            // La nota del hilo lleva una fecha. En una venta no hay un "cuando"
            // suelto: el momento es cuando entro el pedido (o, si no, la fecha
            // de la factura). En los demas cambios, la que se eligio o hoy.
            $cuando = $datos['fecha']
                ?? ($datos['estado'] === 'Vendida' ? ($datos['fecha_pedido'] ?? $datos['fecha_factura'] ?? null) : null)
                ?? now();

            Observacion::create([
                'consulta_id' => $consulta->id,
                'numero' => ($consulta->observaciones()->max('numero') ?? 0) + 1,
                'fecha' => $cuando,
                'usuario_id' => $request->user()->id,
                'texto' => "{$anterior} -> {$datos['estado']}. {$datos['comentario']}",
            ]);
        });

        return [
            'estado' => $consulta->estado,
            'anterior' => $anterior,
            'mensaje' => "Quedo {$consulta->estado}.",
        ];
    }

    /**
     * Los datos de una cotizacion vendida, que se van completando.
     *
     * Pedido del cliente (29-10-2026): llega el pedido y se carga en su Access
     * (numero de pedido interno), sale la mercaderia (remito), el cliente da
     * la conformidad y se factura (factura y tipo de cambio de la factura).
     * La hoja emitida no se toca: estos datos son de lo que paso despues.
     * Cada cambio queda en el control de cambios.
     */
    public function datosDeLaVenta(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);

        abort_unless(
            $consulta->estado === 'Vendida',
            422,
            'Estos datos son de una cotizacion vendida: primero marcala con "La compro".',
        );

        $datos = $request->validate([
            'nro_pedido_interno' => ['nullable', 'string', 'max:20'],
            'fecha_pedido' => ['nullable', 'date'],
            'nro_remito' => ['nullable', 'string', 'max:30'],
            'fecha_remito' => ['nullable', 'date'],
            'nro_factura' => ['nullable', 'string', 'max:20'],
            'fecha_factura' => ['nullable', 'date'],
            'tipo_cambio_factura' => ['nullable', 'numeric', 'min:0'],
            // Se edita y se actualiza; vacio lo borra.
            'comentario_venta' => ['nullable', 'string', 'max:2000'],
        ], [
            'tipo_cambio_factura.numeric' => 'El tipo de cambio tiene que ser un numero.',
        ]);

        $consulta->update($datos);

        return response()->json(['mensaje' => 'Listo: quedaron guardados los datos de la venta.']);
    }

    /**
     * La NOTA interna de una cotización, aunque ya esté emitida.
     *
     * No se imprime ni es parte de la oferta, así que corregirla no pide una
     * revisión nueva (pedido del cliente, 03-11-2026). El cambio queda en el
     * control de cambios.
     */
    public function cambiarNota(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);

        $datos = $request->validate(['nota' => ['nullable', 'string', 'max:5000']]);

        $consulta->update(['nota' => filled($datos['nota'] ?? null) ? $datos['nota'] : null]);

        return response()->json(['mensaje' => 'Listo: la nota quedó guardada. No se generó una revisión nueva.']);
    }

    // ----------------------------------------------------- comprobantes de la compra

    private function datosDeComprobante(Request $request): array
    {
        return $request->validate([
            'tipo' => ['required', 'string', 'max:120'],
            // A, Crédito A o B: cada una tiene su numerador.
            'letra' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(ComprobantesEnRed::LETRAS))],
            'numero' => ['nullable', 'string', 'max:60'],
            'fecha' => ['nullable', 'date'],
            'nota' => ['nullable', 'string', 'max:500'],
            // Lo que dice el comprobante, en la moneda de la cotización. Opcional.
            'importe' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
        ], [
            'tipo.required' => 'Elegí qué tipo de comprobante es.',
            'importe.numeric' => 'El importe tiene que ser un número, por ejemplo 125000,50.',
            'importe.min' => 'El importe no puede ser negativo: una nota de crédito se carga con su importe en positivo.',
        ]);
    }

    /**
     * El PDF de un comprobante, de la carpeta de red donde lo deja el sistema
     * de facturacion: 'emitido' o, de un remito, 'escaneado' (el firmado).
     */
    public function pdfDeComprobante(Consulta $consulta, ConsultaComprobante $comprobante, string $cual)
    {
        abort_unless($comprobante->consulta_id === $consulta->id, 404);

        $ruta = ComprobantesEnRed::pdfs($comprobante->tipo, $comprobante->numero, $comprobante->letra)[$cual] ?? null;
        abort_if($ruta === null, 404, 'No está el PDF en la carpeta de comprobantes.');

        return response()->file($ruta, ['Content-Type' => 'application/pdf']);
    }

    /** Un archivo que mandó el cliente: su pedido o su orden de compra. Se agrega, nunca se reemplaza. */
    public function agregarArchivo(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);

        $request->validate([
            'archivo' => ['required', 'file', 'max:20480', 'extensions:pdf,doc,docx,xls,xlsx,xlsm,csv,txt,jpg,jpeg,png,msg,eml'],
        ], [
            'archivo.required' => 'Elegí el archivo que mandó el cliente.',
            'archivo.extensions' => 'Ese tipo de archivo no se puede guardar: tiene que ser PDF, Word, Excel, una foto o un mail.',
            'archivo.max' => 'El archivo pesa más de 20 MB.',
        ]);

        $archivo = $request->file('archivo');
        $nombre = mb_substr($archivo->getClientOriginalName(), 0, 200);

        $consulta->archivos()->create([
            'nombre' => $nombre,
            'ruta' => $archivo->store("consultas/{$consulta->id}"),
            'user_id' => $request->user()?->id,
        ]);
        $consulta->anotarCambio('Archivo del cliente', null, null, $nombre);

        return new ConsultaResource($this->recargar($consulta));
    }

    public function bajarArchivo(Consulta $consulta, ConsultaArchivo $archivo)
    {
        abort_unless($archivo->consulta_id === $consulta->id, 404);
        abort_unless(Storage::exists($archivo->ruta), 404, 'El archivo no está en el servidor.');

        return Storage::download($archivo->ruta, $archivo->nombre);
    }

    /** Un renglón más: anticipo, saldo, remito, nota de crédito, vale del expreso... */
    public function agregarComprobante(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);
        abort_unless($consulta->estado === 'Vendida', 422, 'Los comprobantes son de una cotizacion vendida: primero marcala con "La compro".');

        $datos = $this->datosDeComprobante($request);

        $comprobante = $consulta->comprobantes()->create($datos + [
            'orden' => (int) $consulta->comprobantes()->max('orden') + 1,
        ]);

        $consulta->anotarCambio('Comprobante', null, null, trim($comprobante->tipo.' '.$comprobante->numero));

        return new ConsultaResource($this->recargar($consulta));
    }

    public function editarComprobante(Request $request, Consulta $consulta, ConsultaComprobante $comprobante)
    {
        $this->soloSiPuedeModificar($request);
        abort_unless($comprobante->consulta_id === $consulta->id, 404);

        $datos = $this->datosDeComprobante($request);
        $antes = trim($comprobante->tipo.' '.$comprobante->numero);
        $comprobante->update($datos);

        $consulta->anotarCambio('Comprobante', null, $antes, trim($comprobante->tipo.' '.$comprobante->numero));

        return new ConsultaResource($this->recargar($consulta));
    }

    public function borrarComprobante(Request $request, Consulta $consulta, ConsultaComprobante $comprobante)
    {
        $this->soloSiPuedeModificar($request);
        abort_unless($comprobante->consulta_id === $consulta->id, 404);

        $consulta->anotarCambio('Comprobante', null, trim($comprobante->tipo.' '.$comprobante->numero), null);
        $comprobante->delete();

        return new ConsultaResource($this->recargar($consulta));
    }

    /**
     * Qué líneas se compraron: la compra parcial.
     *
     * "Compraron 1 de los 3 ítems ofrecidos" no es lo mismo que una compra
     * total, y la lista general tiene que poder decirlo. Se marca por línea y
     * se puede corregir cuando haga falta; la hoja emitida no cambia.
     */
    public function marcarCompra(Request $request, Consulta $consulta)
    {
        $this->soloSiPuedeModificar($request);
        abort_unless($consulta->estado === 'Vendida', 422, 'Solo una cotizacion vendida tiene compra: primero marcala con "La compro".');

        $datos = $request->validate([
            'lineas' => ['present', 'array'],
            'lineas.*' => ['integer'],
        ]);

        $this->marcarLineasCompradas($consulta, $datos['lineas']);

        return new ConsultaResource($this->recargar($consulta));
    }

    /** Deja marcadas exactamente esas líneas (de ESTA cotización); las demás, no. */
    private function marcarLineasCompradas(Consulta $consulta, array $ids): void
    {
        $consulta->lineas()->update(['comprada' => false]);
        $consulta->lineas()->whereIn('id', $ids)->where('quitada', false)->update(['comprada' => true]);
    }

    // ---------------------------------------------------------- observaciones

    public function agregarObservacion(Request $request, Consulta $consulta)
    {
        $datos = $request->validate(['texto' => ['required', 'string']]);

        $observacion = Observacion::create([
            'consulta_id' => $consulta->id,
            'numero' => ($consulta->observaciones()->max('numero') ?? 0) + 1,
            'fecha' => now(),
            'usuario_id' => $request->user()->id,
            'texto' => $datos['texto'],
        ]);

        return response()->json([
            'id' => $observacion->id,
            'numero' => $observacion->numero,
            'mensaje' => 'Observacion agregada. Es de uso interno: no se imprime.',
        ], 201);
    }

    public function borrarObservacion(Observacion $observacion)
    {
        $observacion->delete();

        return response()->json(['mensaje' => 'Observacion quitada.']);
    }

    /**
     * Corregir una observacion mientras la cotizacion es borrador.
     *
     * Pedido del cliente (29-10-2026): las notas internas de una cotizacion
     * guardada pero no emitida no se podian modificar, solo agregar. Emitida,
     * el hilo queda como estaba: se agrega otra observacion. Cada cambio queda
     * en el control de cambios.
     */
    public function editarObservacion(Request $request, Observacion $observacion)
    {
        $this->soloSiPuedeModificar($request);
        $this->soloSiNoEstaEmitida($observacion->consulta);

        $datos = $request->validate(['texto' => ['required', 'string']]);
        $observacion->update(['texto' => $datos['texto']]);

        return response()->json(['mensaje' => 'Observacion corregida.']);
    }

    // --------------------------------------------------------------- imprimir

    /**
     * Deja registrado con qué datos salió la hoja.
     * Elegir otro contacto acá no toca la ficha: vale sólo para esta impresión.
     */
    public function registrarImpresion(Request $request, Consulta $consulta)
    {
        $datos = $request->validate([
            'nombre_en_pdf' => ['required', 'string', 'max:150'],
            'contacto_id' => ['nullable', 'exists:contactos,id'],
            'telefono' => ['nullable', 'string', 'max:60'],
            'mail' => ['nullable', 'string', 'max:120'],
            'via' => ['required', Rule::in(['Impresora', 'PDF', 'Correo', 'WhatsApp'])],
            'incluye_importes' => ['boolean'],
            'incluye_nota' => ['boolean'],
        ]);

        $impresion = Impresion::create($datos + [
            'consulta_id' => $consulta->id,
            'fecha' => now(),
            'usuario_id' => $request->user()->id,
            'vencida_al_mandar' => $consulta->esta_vencida,
        ]);

        $consulta->anotarCambio(
            'Impresion',
            'via',
            null,
            $datos['via'].' a '.($impresion->contacto?->nombre ?? $datos['nombre_en_pdf'])
        );

        return response()->json([
            'id' => $impresion->id,
            'mensaje' => $consulta->esta_vencida
                ? 'Quedó registrado. Ojo: esta cotización ya estaba vencida.'
                : 'Quedó registrado a quién se le mandó y por qué vía.',
        ], 201);
    }

    // ------------------------------------------------------------- privadas

    private function validar(Request $request, ?Consulta $consulta = null): array
    {
        // Una medida es un numero; un parametro como el schedule o el rating,
        // un texto corto. La clave es la del medio: "lineas.0.calc_medidas.dn.valor".
        $valorDeMedida = function (string $atributo, mixed $valor, \Closure $falla) {
            $texto = in_array(explode('.', $atributo)[3] ?? '', Forma::TEXTO, true);

            if ($texto ? mb_strlen((string) $valor) > 60 : ! is_numeric($valor)) {
                $falla($texto ? 'Es demasiado largo.' : 'Tiene que ser un numero.');
            }
        };

        $datos = $request->validate([
            'tipo' => ['required', Rule::in(['Cotizacion', 'Pedido', 'Observacion'])],
            'fecha' => ['required', 'date'],
            'validez_dias' => ['nullable', 'integer', 'min:0', 'max:365'],
            'contacto_id' => ['nullable', 'exists:contactos,id'],
            'razon_social_id' => ['nullable', 'exists:razones_sociales,id'],
            'moneda_id' => ['nullable', 'exists:monedas,id'],
            'tipo_cambio' => ['nullable', 'numeric'],
            'ajuste_dif_cambio' => ['boolean'],
            'ajuste_dif_cambio_detalle' => ['nullable', 'string', 'max:120'],
            'nro_factura' => ['nullable', 'string', 'max:20'],
            'id_sistema' => ['nullable', 'string', 'max:20'],
            'condicion_pago' => ['nullable', 'string', 'max:80'],
            'lista_precios' => ['nullable', 'string', 'max:40'],
            'nota' => ['nullable', 'string'],
            'texto' => ['nullable', 'string'],
            'estado' => ['nullable', Rule::in(Consulta::ESTADOS)],
            'solicitud_via' => ['nullable', Rule::in(Consulta::VIAS)],
            'solicitud_nro' => ['nullable', 'string', 'max:60'],
            'solicitud_fecha' => ['nullable', 'date'],
            'solicitud_texto' => ['nullable', 'string'],

            'lineas' => ['array'],
            // La linea que ya existia se actualiza en vez de recrearse: asi no
            // pierde de donde vino su factor. El id tiene que ser de ESTA
            // cotizacion: uno ajeno se rechaza, no se ignora en silencio —
            // ignorarlo crearia una linea duplicada sin que nadie se entere.
            'lineas.*.id' => [
                'nullable', 'integer',
                Rule::exists('consulta_lineas', 'id')
                    ->where('consulta_id', $consulta?->id ?? 0),
            ],
            // "Usar estos kilos": el servidor saca el factor y lo aplica. Es
            // una operacion, no un valor — el navegador pide, no decide.
            'lineas.*.aplicar_calculo_al_factor' => ['boolean'],
            'lineas.*.descripcion' => ['required', 'string'],
            // Como el cliente reconoce el item: su codigo de articulo, el
            // numero de item de su requerimiento, y la nota del producto
            // (plano, posicion, tratamiento).
            'lineas.*.codigo_cliente' => ['nullable', 'string', 'max:60'],
            'lineas.*.item_cliente' => ['nullable', 'string', 'max:20'],
            'lineas.*.nota' => ['nullable', 'string', 'max:2000'],
            'lineas.*.material_id' => ['nullable', 'exists:materiales,id'],
            // El material que el cliente pidio y todavia no esta en el
            // catalogo. Se da de alta al guardar. Ver resolverElMaterial().
            'lineas.*.material_nuevo' => ['nullable', 'string', 'max:80'],
            'lineas.*.forma_id' => ['nullable', 'exists:formas,id'],
            'lineas.*.dimensiones' => ['nullable', 'string', 'max:120'],
            'lineas.*.diametro_mm' => ['nullable', 'numeric'],
            'lineas.*.espesor_mm' => ['nullable', 'numeric'],
            'lineas.*.ancho_mm' => ['nullable', 'numeric'],
            // Faltaba: sin el largo no hay factor por pieza, y la pantalla
            // avisaba "falta el largo" con el largo cargado a la vista.
            'lineas.*.largo_mm' => ['nullable', 'numeric'],
            // Los dos extremos del rango, cuando el largo es variable. El
            // maximo no puede ser menor que el minimo: un rango al reves da un
            // promedio que parece razonable y no lo es.
            'lineas.*.largo_min_mm' => ['nullable', 'numeric', 'min:0'],
            'lineas.*.largo_max_mm' => ['nullable', 'numeric', 'min:0', 'gte:lineas.*.largo_min_mm'],
            'lineas.*.cantidad' => ['nullable', 'numeric'],
            'lineas.*.unidad_venta_id' => ['nullable', 'exists:unidades,id'],
            'lineas.*.unidad_factura_id' => ['nullable', 'exists:unidades,id'],
            'lineas.*.factor_conversion' => ['nullable', 'numeric'],
            'lineas.*.precio_unitario' => ['nullable', 'numeric'],
            'lineas.*.precio_por_kilo' => ['nullable', 'numeric'],
            'lineas.*.igual_a_lo_pedido' => ['boolean'],
            'lineas.*.motivo_cambio' => ['nullable', 'string', 'max:120'],
            'lineas.*.pedido_material' => ['nullable', 'string', 'max:120'],
            // El renglón como lo escribió el cliente: no se imprime.
            'lineas.*.renglon_cliente' => ['nullable', 'string', 'max:2000'],
            'lineas.*.pedido_forma' => ['nullable', 'string', 'max:60'],
            'lineas.*.pedido_dimensiones' => ['nullable', 'string', 'max:120'],
            // Las medidas de lo pedido, campo por campo y con la misma
            // estructura que las de la calculadora. pedido_dimensiones sigue
            // siendo el texto que sale impreso, armado a partir de estas.
            'lineas.*.pedido_medidas' => ['nullable', 'array'],
            'lineas.*.pedido_medidas.*.valor' => ['nullable', $valorDeMedida],
            'lineas.*.pedido_medidas.*.unidad' => ['nullable', 'string', 'in:mm,cm,m,in,ft'],
            'lineas.*.cantidad_pedida' => ['nullable', 'numeric'],
            'lineas.*.unidad_pedida_id' => ['nullable', 'exists:unidades,id'],
            'lineas.*.aprox' => ['boolean'],
            'lineas.*.idem' => ['boolean'],
            'lineas.*.quitada' => ['boolean'],
            // No se cotiza este item, con su motivo: queda en la hoja y no suma.
            'lineas.*.no_cotizada' => ['boolean'],
            'lineas.*.motivo_no_cotiza' => ['nullable', 'string', 'max:120'],
            'lineas.*.desde_stock' => ['boolean'],

            // La calculadora de peso. Llegan las medidas como las cargaron —con
            // su unidad— y el servidor rehace la cuenta: el peso que se guarda
            // no es el que dijo el navegador.
            'lineas.*.calc_piezas' => ['nullable', 'numeric', 'min:0'],
            'lineas.*.calc_cano_id' => ['nullable', 'exists:canos_estandar,id'],
            'lineas.*.calc_medidas' => ['nullable', 'array'],
            'lineas.*.calc_medidas.*.valor' => ['nullable', $valorDeMedida],
            'lineas.*.calc_medidas.*.unidad' => ['nullable', 'string', 'in:mm,cm,m,in,ft'],

            // Una alternativa es una linea entera que cuelga de otra: el numero
            // es la posicion de su linea en esta misma lista (las nuevas todavia
            // no tienen id). Se controla al guardar que apunte a una anterior.
            'lineas.*.alternativa_de' => ['nullable', 'integer', 'min:0'],
            'lineas.*.transporte' => ['nullable', Rule::in(ConsultaLinea::TRANSPORTES)],
            'lineas.*.plazo_dias' => ['nullable', 'integer', 'min:0', 'max:999'],
            // Con o sin costura, laminada, la norma: lo ofrecido y lo pedido.
            'lineas.*.caracteristicas' => ['nullable', 'string', 'max:120'],
            'lineas.*.pedido_caracteristicas' => ['nullable', 'string', 'max:120'],
            'lineas.*.deposito' => ['nullable', 'string', 'max:40'],
            'lineas.*.colada' => ['nullable', 'string', 'max:40'],

            // Importacion o stock: cambian el plazo de entrega y la forma de
            // pago, asi que no hay uno por defecto.
            'juego_condiciones' => ['nullable', Rule::in(\App\Models\CondicionHabitual::JUEGOS)],
            'condiciones' => ['array'],
            'condiciones.*.titulo' => ['nullable', 'string', 'max:60'],
            // Los bloques reales pasan los 700 caracteres: "Forma de Pago"
            // tiene 734 y "Validez de Oferta" 674. El limite viejo de 200 los
            // dejaba afuera.
            'condiciones.*.texto' => ['required', 'string', 'max:5000'],
            'condiciones.*.origen' => ['nullable', Rule::in(['Manual', 'De la ficha', 'Automatica'])],
            // Las internas se ven en la pantalla pero no salen en la hoja.
            'condiciones.*.imprime' => ['boolean'],
        ], [
            'lineas.*.descripcion.required' => 'Cada linea necesita al menos la descripcion, que es lo que sale impreso.',
            'lineas.*.id.exists' => 'Una de las lineas no es de esta cotizacion.',
        ]);

        $this->sinIdsRepetidos($datos['lineas'] ?? []);

        return $datos;
    }

    /**
     * Dos lineas no pueden traer el mismo id.
     *
     * Si pasara, la segunda pisaria a la primera y la cotizacion terminaria
     * con una linea menos sin que nadie lo note.
     *
     * @throws ValidationException
     */
    private function sinIdsRepetidos(array $lineas): void
    {
        $ids = collect($lineas)->pluck('id')->filter()->values();

        if ($ids->count() === $ids->unique()->count()) {
            return;
        }

        throw ValidationException::withMessages([
            'lineas' => 'Llegaron dos lineas con el mismo numero. Volvé a abrir la cotizacion y guardala de nuevo.',
        ]);
    }

    private function soloCabecera(array $datos): array
    {
        $this->recordarLaCondicionDePago($datos['condicion_pago'] ?? null);

        return collect($datos)->except(['lineas', 'condiciones', 'validez_dias'])->all();
    }

    /**
     * Una condicion de pago escrita a mano queda en la lista.
     *
     * "Condicion de pago: no hay cargado, no deja agregar". La lista arranca
     * con las formas de pago de siempre, pero ninguna lista alcanza para todo:
     * un cliente pide "40% con la orden y el resto a los 45 dias" y eso hay
     * que poder escribirlo. La primera vez se escribe; de ahi en mas esta en
     * el desplegable, sin tener que entrar a ninguna pantalla de
     * configuracion.
     */
    private function recordarLaCondicionDePago(?string $nombre): void
    {
        $nombre = trim((string) $nombre);

        if ($nombre === '') {
            return;
        }

        $yaEsta = CondicionPago::query()
            ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)])
            ->exists();

        if ($yaEsta) {
            return;
        }

        CondicionPago::create([
            'nombre' => $nombre,
            'orden' => (int) CondicionPago::max('orden') + 1,
            'activo' => true,
        ]);
    }

    /**
     * Un motivo de cambio o una caracteristica escritos a mano quedan en su lista.
     *
     * "Agregar mas opciones de motivos de cambio, debe ser mas administrable".
     * Los motivos que trae el sistema son los que ya se usaban; los que faltan
     * los pone la empresa escribiendolos la primera vez, no yo adivinando:
     * el motivo sale impreso al lado de la diferencia y lo lee el cliente.
     */
    private function recordarEnLaLista(string $modelo, ?string $nombre): void
    {
        $nombre = trim((string) $nombre);

        if ($nombre === '') {
            return;
        }

        $yaEsta = $modelo::query()
            ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)])
            ->exists();

        if ($yaEsta) {
            return;
        }

        $modelo::create([
            'nombre' => $nombre,
            'orden' => (int) $modelo::max('orden') + 1,
            'activo' => true,
        ]);
    }

    /**
     * Guarda las lineas emparejandolas con las que ya estaban.
     *
     * Antes se borraban todas y se creaban de nuevo. Eso perdia la procedencia
     * del factor en cada guardado: una linea calculada volvia a nacer sin
     * saber de donde venia su numero. Ahora la que trae id se actualiza, la
     * que no trae se crea, y la que dejo de venir se borra.
     */
    private function guardarLineas(Consulta $consulta, array $lineas): void
    {
        $existentes = $consulta->lineas()->get()->keyBy('id');
        $sobreviven = [];
        // El id que quedo en cada posicion: las alternativas apuntan a una.
        $idDe = [];

        foreach ($lineas as $i => $datos) {
            $calculo = [
                'medidas' => $datos['calc_medidas'] ?? [],
                'piezas' => $datos['calc_piezas'] ?? null,
                'cano_id' => $datos['calc_cano_id'] ?? null,
            ];

            // La linea que ya existia se actualiza; la nueva se crea.
            $anterior = isset($datos['id']) ? $existentes->get($datos['id']) : null;
            $linea = $anterior ?? new ConsultaLinea;

            // Un material fuera del catalogo se da de alta antes de llenar la
            // linea: de ahi en adelante es un material como cualquier otro.
            $datos['material_id'] = $this->resolverElMaterial($datos);

            $linea->fill(
                collect($datos)
                    ->except(['id', 'calc_medidas', 'calc_piezas', 'calc_cano_id', 'alternativa_de',
                        'aplicar_calculo_al_factor', 'material_nuevo',
                        // El navegador no decide de donde vino el factor.
                        'factor_calculado', 'origen_factor', 'factor_cargado_por', 'factor_cargado_el'])
                    ->all()
            );
            $linea->consulta_id = $consulta->id;
            $linea->orden = $i + 1;
            $linea->alternativa_de_id = $this->madreDe($lineas, $i, $idDe);

            $this->promediarElLargo($linea, $calculo);
            $this->calcularElPeso($linea, $calculo);

            // Cuando se cotiza tal cual lo pidieron, lo pedido se completa solo.
            // Una alternativa no tiene lo pedido propio: es otra respuesta al
            // mismo pedido, el de su linea.
            if ($linea->igual_a_lo_pedido || $linea->alternativa_de_id) {
                $linea->igual_a_lo_pedido = true;
                $linea->pedido_material = null;
                $linea->pedido_forma = null;
                $linea->pedido_dimensiones = null;
                $linea->pedido_medidas = null;
                $linea->pedido_caracteristicas = null;
                $linea->motivo_cambio = null;
            } else {
                $this->recordarEnLaLista(MotivoCambio::class, $linea->motivo_cambio);
                $this->recordarEnLaLista(Caracteristica::class, $linea->pedido_caracteristicas);
            }

            $this->recordarEnLaLista(Caracteristica::class, $linea->caracteristicas);

            // Si vuelve a cotizarse, el motivo de "no se cotiza" se limpia.
            if (! $linea->no_cotizada) {
                $linea->motivo_no_cotiza = null;
            }

            $this->resolverElFactor($linea, (bool) ($datos['aplicar_calculo_al_factor'] ?? false));

            $linea->recalcular();
            $linea->save();

            $sobreviven[] = $linea->id;
            $idDe[$i] = $linea->id;
        }

        // Las que dejaron de venir se sacaron de la cotizacion.
        $consulta->lineas()->whereNotIn('id', $sobreviven ?: [0])->delete();

        // Si no se cotiza ninguna, la cotización queda declinada; si vuelve a
        // cotizarse alguna, se reabre a Confirmada ("Falta emisión" sin emitir).
        $consulta->load('lineas');
        $consulta->recalcularDeclinacion();
    }

    /**
     * De que linea es alternativa la de la posicion $i, ya con su id.
     *
     * Tiene que ser una linea anterior y que no sea a su vez una alternativa:
     * una alternativa de una alternativa no tiene lugar en la hoja (1.1.1).
     */
    private function madreDe(array $lineas, int $i, array $idDe): ?int
    {
        $madre = $lineas[$i]['alternativa_de'] ?? null;

        if ($madre === null) {
            return null;
        }

        if ($madre >= $i || isset($lineas[$madre]['alternativa_de'])) {
            throw ValidationException::withMessages([
                "lineas.{$i}.alternativa_de" => 'Una alternativa va debajo de su linea, y no de otra alternativa.',
            ]);
        }

        return $idDe[$madre] ?? null;
    }

    /**
     * El material de la linea, incluso cuando todavia no esta en el catalogo.
     *
     * El catalogo del sistema anterior no esta cargado, asi que el cliente
     * pide cosas que este sistema no tiene: "Titanio Grado 7" no figura en la
     * lista y la linea quedaba sin material — y sin material no hay densidad,
     * no hay peso, no hay factor y no hay importe. Quien cotiza veia un
     * desplegable que no ofrecia lo que le habian pedido.
     *
     * Ahora el nombre escrito se da de alta ahi mismo, SIN densidad. Sin
     * densidad no se calcula el peso y la pantalla lo dice; pero la linea
     * queda con su material, sale impresa bien, y la proxima cotizacion ya lo
     * encuentra en la lista. La densidad la carga la empresa cuando tenga el
     * dato: el sistema no la inventa.
     *
     * Antes de dar de alta se busca, por nombre y por alias, comparando en
     * minuscula: "titanio gr2" encuentra "TITANIO GR2" y no queda el mismo
     * material dos veces. La comparacion se escribe con LOWER() a proposito y
     * no se deja librada a la collation, porque no es la misma en los dos
     * lados: MySQL ignora mayusculas y el SQLite de los tests no.
     */
    private function resolverElMaterial(array $datos): ?int
    {
        if (! empty($datos['material_id'])) {
            return (int) $datos['material_id'];
        }

        $nombre = trim((string) ($datos['material_nuevo'] ?? ''));

        if ($nombre === '') {
            return null;
        }

        $comoSeEscribe = mb_strtolower($nombre);

        $existente = Material::whereRaw('LOWER(nombre) = ?', [$comoSeEscribe])->first()
            ?? Material::whereHas(
                'alias',
                fn ($a) => $a->whereRaw('LOWER(alias) = ?', [$comoSeEscribe])
            )->first();

        if ($existente) {
            return $existente->id;
        }

        return Material::create(['nombre' => $nombre, 'densidad' => null, 'activo' => true])->id;
    }

    /**
     * El factor de la linea: calculado o cargado a mano, y quien lo cargo.
     *
     * Si no vino ninguno, se propone el que da la cuenta. Si vino uno, se
     * compara contra lo que daria la cuenta: si coincide es el calculado, y si
     * no, alguien lo corrigio a mano y queda registrado con nombre y fecha.
     *
     * La comparacion la hace el servidor a proposito. El navegador podria decir
     * "este es el calculado" y no serlo, y un peso a mano disfrazado de
     * calculado es justamente lo que nadie revisa.
     */
    private function resolverElFactor(ConsultaLinea $linea, bool $aplicarCalculo): void
    {
        if (! $linea->cambiaDeUnidad()) {
            return;
        }

        $escrito = $linea->factor_conversion;

        // Lo que estaba guardado antes de este pedido. Se lee de getOriginal()
        // y no del modelo: fill() ya piso los atributos con lo que llego, asi
        // que el objeto ya no sabe lo que tenia.
        $antes = $linea->exists ? $linea->getOriginal('factor_conversion') : null;

        // 1 · Pidieron aplicar el calculo. El servidor lo saca y lo aplica: lo
        //     que haya escrito el navegador no se mira.
        if ($aplicarCalculo) {
            $calculado = $this->factorDeLaCuenta($linea);

            $calculado === null
                ? $this->sinFactor($linea)
                : $this->factorDeLaCalculadora($linea, $calculado);

            return;
        }

        // 2 · No escribieron nada y no habia nada: se propone el de la cuenta.
        //     Lo genera y lo aplica el servidor, asi que es de la calculadora.
        if ($escrito === null && $antes === null) {
            $calculado = $this->factorDeLaCuenta($linea);

            $calculado === null
                ? $this->sinFactor($linea)
                : $this->factorDeLaCalculadora($linea, $calculado);

            return;
        }

        // 3 · Borraron el factor que habia.
        if ($escrito === null) {
            $this->sinFactor($linea);

            return;
        }

        // 4 · Vino el mismo valor que ya estaba guardado: no lo tocaron, asi
        //     que conserva su procedencia. Una linea calculada que se reabre y
        //     se vuelve a guardar sigue siendo calculada.
        if ($antes !== null && (float) $antes === (float) $escrito) {
            foreach (['factor_calculado', 'origen_factor', 'factor_cargado_por', 'factor_cargado_el'] as $campo) {
                $linea->setAttribute($campo, $linea->getOriginal($campo));
            }

            return;
        }

        // 5 · Lo escribio o lo modifico una persona. Aunque el numero coincida
        //     con el que da la formula: que coincida no prueba de donde vino, y
        //     un factor escrito a mano es el que hay que poder revisar.
        $this->factorAMano($linea);
    }

    /** @var array<int, string> Codigos de unidad ya buscados en este pedido. */
    private array $codigosDeUnidad = [];

    /**
     * El codigo de una unidad, buscado por id.
     *
     * Por id y no por la relacion: al cambiar la unidad de una linea que ya
     * estaba cargada, $linea->unidadVenta devuelve la vieja —la relacion quedo
     * resuelta antes del fill()— y el factor saldria de la unidad equivocada.
     */
    private function codigoDeUnidad(?int $id): string
    {
        if ($id === null) {
            return '';
        }

        return $this->codigosDeUnidad[$id] ??= (Unidad::find($id)?->codigo ?? '');
    }

    /** Milimetros que mide una unidad de largo. */
    private const LARGO_EN_MM = ['MT' => 1000.0, 'M' => 1000.0, 'FT' => 304.8, 'INCH' => 25.4];

    /** Kilos que pesa una unidad de peso. */
    private const PESO_EN_KG = ['KG' => 1.0, 'TN' => 1000.0, 'G' => 0.001, 'LB' => 0.45359237];

    /**
     * Cuanto entra de la unidad en que se FACTURA dentro de UNA unidad de venta.
     *
     * Eso es lo que dice el rotulo del campo —"MT por UN"— y durante un tiempo
     * no fue lo que devolvia: la cuenta daba kilos siempre, mirara lo que
     * mirara la unidad de factura. Vendiendo por UN y facturando en MT, una
     * barra de 3,21 m devolvia 2,0169, que eran sus kilos rotulados como
     * metros, y de ahi salian mal la cantidad a facturar, el precio unitario y
     * el importe de la linea.
     *
     * Se factura por largo  → el factor es el largo de la pieza (3,21 MT).
     * Se factura por peso   → es lo que pesa, en la unidad que se factura.
     * Cualquier otra cosa   → null, y se escribe a mano. No se inventa.
     */
    private function factorDeLaCuenta(ConsultaLinea $linea): ?float
    {
        $venta = $this->codigoDeUnidad($linea->unidad_venta_id);
        $factura = $this->codigoDeUnidad($linea->unidad_factura_id);

        // Milimetros que mide una unidad de venta, cuando se vende por largo.
        $largoDeUnaVenta = self::LARGO_EN_MM[$venta] ?? null;

        if ($enMm = self::LARGO_EN_MM[$factura] ?? null) {
            // Se vende y se factura por largo: es pasar de una unidad a la otra.
            if ($largoDeUnaVenta !== null) {
                return round($largoDeUnaVenta / $enMm, 4);
            }

            $largo = (float) ($linea->largo_mm ?? 0);

            return $largo > 0 ? round($largo / $enMm, 4) : null;
        }

        $enKg = self::PESO_EN_KG[$factura] ?? null;

        if ($enKg === null) {
            return null;
        }

        $kilos = app(CalculadoraFactor::class)->calcular(
            $linea->material_id ? Material::find($linea->material_id) : null,
            $linea->forma_id ? Forma::find($linea->forma_id) : null,
            $linea->diametro_mm ? (float) $linea->diametro_mm : null,
            $linea->espesor_mm ? (float) $linea->espesor_mm : null,
            $linea->ancho_mm ? (float) $linea->ancho_mm : null,
            largoMm: $largoDeUnaVenta !== null ? null : (float) ($linea->largo_mm ?? 0),
        )['factor'];

        return $kilos === null ? null : round($kilos / $enKg, 4);
    }

    /** Lo saco el servidor: sin responsable, porque no lo puso una persona. */
    private function factorDeLaCalculadora(ConsultaLinea $linea, float $factor): void
    {
        $linea->factor_conversion = $factor;
        $linea->factor_calculado = true;
        $linea->origen_factor = ConsultaLinea::FACTOR_CALCULADORA;
        $linea->factor_cargado_por = null;
        $linea->factor_cargado_el = null;
    }

    /** Lo puso una persona: queda con nombre y fecha. */
    private function factorAMano(ConsultaLinea $linea): void
    {
        $linea->factor_calculado = false;
        $linea->origen_factor = ConsultaLinea::FACTOR_MANUAL;
        $linea->factor_cargado_por = request()->user()?->id;
        $linea->factor_cargado_el = now();
    }

    /** La forma no tiene formula o faltan medidas: no se inventa un numero. */
    private function sinFactor(ConsultaLinea $linea): void
    {
        $linea->factor_conversion = null;
        $linea->factor_calculado = false;
        $linea->origen_factor = null;
        $linea->factor_cargado_por = null;
        $linea->factor_cargado_el = null;
    }

    /**
     * Con largo variable, el largo que se calcula es el promedio del rango.
     *
     * Las barras y los canos se ofrecen "de 2,80 a 3,20 m". El peso, el factor
     * y la cantidad a facturar necesitan UN largo, y el que corresponde es el
     * del medio: por arriba se cobra de mas y por abajo se entrega de mas.
     *
     * Se pisa en los dos lados —la columna suelta y la medida de la
     * calculadora— porque el peso sale de la calculadora y el factor de la
     * columna. Dejando uno solo, las dos cuentas darian largos distintos.
     */
    private function promediarElLargo(ConsultaLinea $linea, array &$calculo): void
    {
        $promedio = $linea->largoPromedioMm();

        if ($promedio === null) {
            return;
        }

        $linea->largo_mm = $promedio;

        // Solo si la forma lleva largo: a un disco no se le inventa uno.
        // En la unidad en que se cargo: guardado en mm, al reabrir un largo
        // escrito en metros cambiaba de unidad y la descripcion dejaba de
        // armarse sola. El peso no cambia: la calculadora vuelve a mm.
        if (isset($calculo['medidas']['length'])) {
            $unidad = $calculo['medidas']['length']['unidad'] ?? 'mm';
            $calculo['medidas']['length'] = [
                'valor' => round($promedio / (CalculadoraDePeso::A_MILIMETROS[$unidad] ?? 1.0), 4),
                'unidad' => $unidad,
            ];
        }
    }

    /**
     * Rehace el peso de la linea y le deja guardada la foto del calculo.
     *
     * El navegador manda las medidas, no el resultado: el peso lo saca el
     * servidor. Y queda escrito con que densidad y con que formula se saco, de
     * manera que corregir una densidad mañana no cambie lo que se cotizo hoy.
     */
    private function calcularElPeso(ConsultaLinea $linea, array $calculo): void
    {
        if (! $linea->forma_id || ! $linea->material_id || empty($calculo['medidas'])) {
            return;
        }

        $piezas = (float) ($calculo['piezas'] ?? $linea->cantidad ?? 1);

        $resultado = app(CalculadoraDePeso::class)->calcular(
            Material::find($linea->material_id),
            Forma::find($linea->forma_id),
            $calculo['medidas'],
            piezas: $piezas > 0 ? $piezas : 1,
            cano: $calculo['cano_id'] ? CanoEstandar::find($calculo['cano_id']) : null,
        );

        $linea->calculo = $resultado;
        // La columna guarda el peso de toda la linea; el unitario queda en la foto.
        $linea->peso_kg = $resultado['ok'] ? $resultado['peso_total_kg'] : null;

        // Las medidas sueltas de la linea se completan con las de la
        // calculadora, para que el resto del sistema las siga encontrando.
        $linea->diametro_mm ??= data_get($resultado, 'medidas.diameter.valor_mm')
            ?? data_get($resultado, 'medidas.outer.valor_mm');
        $linea->espesor_mm ??= data_get($resultado, 'medidas.wall.valor_mm')
            ?? data_get($resultado, 'medidas.height.valor_mm');
        $linea->ancho_mm ??= data_get($resultado, 'medidas.width.valor_mm');
        $linea->largo_mm ??= data_get($resultado, 'medidas.length.valor_mm');
    }

    private function guardarCondiciones(Consulta $consulta, array $condiciones): void
    {
        foreach ($condiciones as $i => $datos) {
            ConsultaCondicion::create([
                'consulta_id' => $consulta->id,
                'orden' => $i + 1,
                'titulo' => $datos['titulo'] ?? null,
                // El {vence} lo resuelve el servidor SIEMPRE, venga de donde
                // venga: es el unico que sabe hasta cuando vale esta oferta.
                // Si lo resolviera el navegador, cambiar la validez despues de
                // haber puesto las condiciones dejaria la fecha vieja escrita.
                'texto' => CondicionHabitual::conFecha($datos['texto'], $consulta),
                'imprime' => $datos['imprime'] ?? true,
                'origen' => $datos['origen'] ?? 'Manual',
            ]);
        }

        // La linea suelta de validez solo tiene sentido si no vino el bloque
        // que ya la incluye: si no, la hoja diria dos veces hasta cuando vale
        // la oferta, y son dos textos que se pueden contradecir.
        if ($this->hayBloqueDeValidez($condiciones)) {
            return;
        }

        ConsultaCondicion::create([
            'consulta_id' => $consulta->id,
            'orden' => count($condiciones) + 1,
            'texto' => "Validez de la oferta: {$consulta->validez_dias} dias",
            'origen' => 'Automatica',
        ]);
    }

    private function hayBloqueDeValidez(array $condiciones): bool
    {
        foreach ($condiciones as $datos) {
            if (str_contains(mb_strtolower($datos['titulo'] ?? ''), 'validez')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Con que condiciones arranca una cotizacion nueva.
     *
     * Las del juego que se eligio —importacion o stock—, que son mas de 2000
     * caracteres de terminos que la empresa repite en cada oferta y que antes
     * habia que tipear o pegar a mano. Si no eligieron juego no entra ninguna:
     * los dos difieren en plazo y forma de pago.
     *
     * Se copia el texto, no una referencia: cambiar la plantilla manana no
     * puede cambiar lo que decia una cotizacion que ya se mando.
     *
     * Lo que la empresa tiene cargado en su ficha manda sobre el juego cuando
     * hablan de lo mismo: ver CondicionesDeLaFicha.
     */
    private function condicionesPorDefecto(Consulta $consulta): array
    {
        return CondicionesDeLaFicha::para($consulta);
    }

    private function recargar(Consulta $consulta): Consulta
    {
        return $consulta->fresh([
            'empresa', 'contacto', 'razonSocial', 'usuario', 'moneda',
            'lineas.material', 'lineas.forma', 'lineas.unidadVenta',
            'lineas.unidadFactura', 'lineas.unidadPedida',
            'condiciones', 'observaciones.usuario', 'impresiones.contacto',
            'impresiones.usuario', 'copiadaDe.empresa', 'emisor', 'comprobantes', 'archivos', 'anuladaPor:id,name',
        ]);
    }
}
