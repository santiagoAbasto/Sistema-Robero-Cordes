<?php

namespace App\Services;

use App\Models\ConsultaLinea;
use App\Models\Forma;
use App\Models\LecturaDePedido;
use App\Models\Material;
use App\Models\MaterialAlias;
use App\Models\Unidad;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * La lectura de pedidos aprende de lo que la gente corrige a mano.
 *
 * Cuando se pega el pedido de un cliente, el sistema propone las líneas y la
 * persona las corrige antes de guardar: lo guardado es lo correcto. Cada tanto
 * (cada hora, y también después de cada lectura) se compara lo propuesto con
 * lo guardado:
 *
 * - Se anota qué campos hubo que corregir: de ahí sale el informe de en qué se
 *   equivoca la lectura (material, forma, medidas, cantidad...).
 * - Si el material estaba escrito de una forma que el catálogo no conocía
 *   ("INCO 625" para INCONEL 625), se aprende como alias. La próxima vez la
 *   lectura lo encuentra sola. Queda marcado como aprendido, para revisarlo.
 *
 * Las líneas se emparejan por la descripción: es el renglón tal cual lo
 * escribió el cliente, y casi nunca se toca (se corrigen los campos).
 */
class AprendizajeDePedidos
{
    /** Lo que se compara de cada línea, con el nombre que ve la gente. */
    public const CAMPOS = [
        'material_id' => 'Material',
        'forma_id' => 'Forma',
        'cantidad' => 'Cantidad',
        'unidad_venta_id' => 'Unidad',
        'diametro_mm' => 'Diámetro',
        'espesor_mm' => 'Espesor',
        'ancho_mm' => 'Ancho',
        'largo_mm' => 'Largo',
    ];

    /** Cuánto se espera a que la persona guarde la cotización antes de darla por no guardada. */
    private const DIAS_PARA_GUARDAR = 3;

    /** Anota lo que se propuso al leer un pedido. Nunca frena la lectura. */
    public static function anotar(string $texto, array $resultado, ?int $usuarioId): void
    {
        if (($resultado['lineas'] ?? []) === []) {
            return;
        }

        try {
            LecturaDePedido::create([
                'usuario_id' => $usuarioId,
                'texto' => mb_substr($texto, 0, 20000),
                'con_ia' => (bool) ($resultado['con_ia'] ?? false),
                'lineas' => collect($resultado['lineas'])
                    ->map(fn ($l) => Arr::only($l, ['descripcion', 'largo_min_mm', ...array_keys(self::CAMPOS)]))
                    ->values()->all(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo anotar la lectura del pedido: '.$e->getMessage());
        }
    }

    /**
     * Compara las lecturas pendientes con lo que se guardó, y aprende.
     *
     * @return array{revisadas: int, lineas: int, corregidas: int, alias: list<string>}
     */
    public function revisar(int $minutos = 30): array
    {
        $resumen = ['revisadas' => 0, 'lineas' => 0, 'corregidas' => 0, 'alias' => []];

        $pendientes = LecturaDePedido::whereNull('revisada_el')
            ->where('created_at', '<=', now()->subMinutes($minutos))
            ->orderBy('id')->limit(100)->get();

        foreach ($pendientes as $lectura) {
            $comparadas = [];
            $consultaId = null;

            foreach ($lectura->lineas as $propuesta) {
                $final = $this->lineaGuardada($lectura, (string) ($propuesta['descripcion'] ?? ''));
                if (! $final) {
                    continue;
                }
                $consultaId ??= $final->consulta_id;
                $mal = $this->camposCorregidos($propuesta, $final);
                $comparadas[] = [
                    'descripcion' => $propuesta['descripcion'],
                    'linea_id' => $final->id,
                    'mal' => $mal,
                    'ia' => Arr::only($propuesta, $mal),
                    'final' => collect($mal)->mapWithKeys(fn ($c) => [$c => $final->{$c}])->all(),
                ];

                if (in_array('material_id', $mal, true) && $final->material_id) {
                    $alias = $this->aprenderMaterial($propuesta['descripcion'], $final->material_id, $lectura);
                    if ($alias) {
                        $resumen['alias'][] = $alias;
                    }
                }
            }

            // Sin ninguna línea guardada todavía: se espera unos días; después, se da por no guardada.
            if ($comparadas === [] && $lectura->created_at->gt(now()->subDays(self::DIAS_PARA_GUARDAR))) {
                continue;
            }

            $lectura->update([
                'revisada_el' => now(),
                'consulta_id' => $consultaId,
                'resultado' => ['guardada' => $comparadas !== [], 'lineas' => $comparadas],
            ]);
            $resumen['revisadas']++;
            $resumen['lineas'] += count($comparadas);
            $resumen['corregidas'] += collect($comparadas)->filter(fn ($c) => $c['mal'] !== [])->count();
        }

        return $resumen;
    }

    /**
     * El informe: de las lecturas revisadas en los últimos días, cuántas líneas
     * salieron bien y qué campos hubo que corregir más seguido.
     */
    public function informe(int $dias = 90): array
    {
        $lecturas = LecturaDePedido::whereNotNull('revisada_el')
            ->where('created_at', '>=', now()->subDays($dias))
            ->orderByDesc('id')->get();

        $lineas = $lecturas->flatMap(fn ($l) => collect($l->resultado['lineas'] ?? [])
            ->map(fn ($c) => [...$c, 'fecha' => $l->created_at->format('Y-m-d'), 'consulta_id' => $l->consulta_id]));

        $nombres = [
            'material_id' => Material::pluck('nombre', 'id'),
            'forma_id' => Forma::pluck('nombre', 'id'),
            'unidad_venta_id' => Unidad::pluck('codigo', 'id'),
        ];
        $legible = fn (string $campo, $valor) => $valor === null || $valor === ''
            ? '—'
            : (isset($nombres[$campo]) ? ($nombres[$campo][$valor] ?? "#{$valor}") : rtrim(rtrim(number_format((float) $valor, 2, ',', '.'), '0'), ','));

        return [
            'dias' => $dias,
            'lecturas' => $lecturas->count(),
            'guardadas' => $lecturas->filter(fn ($l) => $l->resultado['guardada'] ?? false)->count(),
            'pendientes' => LecturaDePedido::whereNull('revisada_el')->count(),
            'lineas' => $lineas->count(),
            'lineas_bien' => $lineas->filter(fn ($c) => $c['mal'] === [])->count(),
            'por_campo' => collect(self::CAMPOS)->map(fn ($nombre, $campo) => [
                'campo' => $nombre,
                'corregidas' => $lineas->filter(fn ($c) => in_array($campo, $c['mal'], true))->count(),
            ])->values(),
            'ultimas' => $lineas->filter(fn ($c) => $c['mal'] !== [])->take(30)->map(fn ($c) => [
                'fecha' => $c['fecha'],
                'consulta_id' => $c['consulta_id'],
                'descripcion' => $c['descripcion'],
                'cambios' => collect($c['mal'])->map(fn ($campo) => [
                    'campo' => self::CAMPOS[$campo] ?? $campo,
                    'leido' => $legible($campo, $c['ia'][$campo] ?? null),
                    'guardado' => $legible($campo, $c['final'][$campo] ?? null),
                ])->values(),
            ])->values(),
            'aprendidos' => MaterialAlias::where('aprendido', true)->with('material:id,nombre')->orderByDesc('id')->limit(100)->get()
                ->map(fn ($a) => ['alias' => $a->alias, 'material' => $a->material?->nombre, 'fecha' => $a->created_at?->format('Y-m-d')]),
        ];
    }

    /** La línea que se guardó para ese renglón: misma descripción, guardada después de leerlo, por la misma persona. */
    private function lineaGuardada(LecturaDePedido $lectura, string $descripcion): ?ConsultaLinea
    {
        if (trim($descripcion) === '') {
            return null;
        }

        return ConsultaLinea::where('descripcion', trim($descripcion))
            ->whereBetween('created_at', [$lectura->created_at, $lectura->created_at->copy()->addDays(self::DIAS_PARA_GUARDAR)])
            ->when($lectura->usuario_id, fn ($q, $u) => $q->whereHas('consulta', fn ($c) => $c->where('usuario_id', $u)))
            ->orderBy('id')
            ->first();
    }

    /** @return list<string> los campos que la persona tuvo que cambiar */
    private function camposCorregidos(array $propuesta, ConsultaLinea $final): array
    {
        $mal = [];
        foreach (array_keys(self::CAMPOS) as $campo) {
            // Con un rango de largo, el largo guardado es el promedio: no se compara.
            if ($campo === 'largo_mm' && ($propuesta['largo_min_mm'] ?? null) !== null) {
                continue;
            }
            $a = $propuesta[$campo] ?? null;
            $b = $final->{$campo};
            $igual = str_ends_with($campo, '_id')
                ? (int) $a === (int) $b
                : ($a === null && $b === null) || ($a !== null && $b !== null && abs((float) $a - (float) $b) < 0.01);
            if (! $igual) {
                $mal[] = $campo;
            }
        }

        return $mal;
    }

    /**
     * Aprende cómo escribió el cliente el material: la IA marca el pedazo del
     * renglón que lo nombra, y sólo se acepta si está escrito tal cual, no es
     * una forma ni una unidad, y no es ya alias de otro material.
     */
    private function aprenderMaterial(string $renglon, int $materialId, LecturaDePedido $lectura): ?string
    {
        $material = Material::find($materialId);
        if (! $material || blank(config('services.openai.key'))) {
            return null;
        }

        try {
            $respuesta = Http::withToken(config('services.openai.key'))
                ->timeout(config('services.openai.timeout', 30))
                ->post(rtrim(config('services.openai.url'), '/').'/chat/completions', [
                    'model' => config('services.openai.model'),
                    'messages' => [
                        ['role' => 'system', 'content' => 'Te paso un renglon de un pedido de metales y el material correcto. '
                            .'Devolve SOLO un JSON {"texto": ...} con el pedazo del renglon que nombra ese material, copiado '
                            .'letra por letra, sin la forma (barra, chapa, caño...), sin medidas ni cantidades. '
                            .'Si el renglon no nombra el material, {"texto": null}.'],
                        ['role' => 'user', 'content' => "Renglon: {$renglon}\nMaterial correcto: {$material->nombre}"],
                    ],
                ]);
            $texto = $respuesta->successful() ? data_get(JsonDeLaIA::decodificar(data_get($respuesta->json(), 'choices.0.message.content')), 'texto') : null;
        } catch (\Throwable $e) {
            Log::warning('No se pudo aprender el material: '.$e->getMessage());

            return null;
        }

        $alias = mb_strtoupper(trim(preg_replace('/\s+/', ' ', (string) $texto)), 'UTF-8');
        $plano = fn (string $t) => mb_strtolower(trim(preg_replace('/[^\p{L}\d]+/u', ' ', $t)));

        $valido = mb_strlen($alias) >= 3 && mb_strlen($alias) <= 60
            && preg_match('/\p{L}/u', $alias)
            && str_contains($plano($renglon), $plano($alias))
            && ! Forma::whereRaw('LOWER(nombre) = ?', [$plano($alias)])->exists()
            && ! Unidad::whereRaw('LOWER(codigo) = ?', [$plano($alias)])->exists()
            && $plano($alias) !== $plano($material->nombre);
        if (! $valido) {
            return null;
        }

        // Ya conocido (de este material o de otro): no se agrega ni se pisa.
        $yaEsta = MaterialAlias::get(['alias'])->contains(fn ($a) => $plano($a->alias) === $plano($alias))
            || Material::get(['nombre'])->contains(fn ($m) => $plano($m->nombre) === $plano($alias));
        if ($yaEsta) {
            return null;
        }

        MaterialAlias::create([
            'material_id' => $material->id,
            'alias' => $alias,
            'aprendido' => true,
            'lectura_de_pedido_id' => $lectura->id,
        ]);

        return "{$alias} → {$material->nombre}";
    }
}
