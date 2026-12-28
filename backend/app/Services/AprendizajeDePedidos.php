<?php

namespace App\Services;

use App\Models\AliasAprendido;
use App\Models\Consulta;
use App\Models\ConsultaLinea;
use App\Models\Forma;
use App\Models\LecturaDePedido;
use App\Models\Material;
use App\Models\MaterialAlias;
use App\Models\Unidad;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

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
 * - Lo mismo con la forma ("SOLERA" que es PLANCHUELA) y con la unidad ("3
 *   LIBRAS" que es LB). Nunca algo que las reglas ya leen: lo aprendido completa
 *   las reglas, no las pisa. Lo que sale mal se deja de usar desde el informe.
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

            $enSuLugar = $this->lineasEnSuLugar($lectura);
            foreach ($lectura->lineas as $posicion => $propuesta) {
                $final = $this->lineaGuardada($lectura, (string) ($propuesta['descripcion'] ?? ''))
                    ?? ($enSuLugar[$posicion] ?? null);
                if (! $final) {
                    continue;
                }
                $consultaId ??= $final->consulta_id;
                $pedido = $this->loQuePidio($final);
                $mal = $this->camposCorregidos($propuesta, $pedido);
                $comparadas[] = [
                    'descripcion' => $propuesta['descripcion'],
                    'linea_id' => $final->id,
                    'mal' => $mal,
                    'ia' => Arr::only($propuesta, $mal),
                    'final' => Arr::only($pedido, $mal),
                ];

                $corrigio = fn (string $campo) => in_array($campo, $mal, true) && ($pedido[$campo] ?? null);
                array_push($resumen['alias'], ...array_filter([
                    $corrigio('material_id') ? $this->aprenderMaterial($propuesta['descripcion'], $pedido['material_id'], $lectura) : null,
                    $corrigio('forma_id') ? $this->aprenderForma($propuesta['descripcion'], $pedido['forma_id'], $lectura) : null,
                    // Con la cantidad cambiada pasaron de barras a kilos: es una cuenta, no cómo se llama la unidad.
                    $corrigio('unidad_venta_id') && ! in_array('cantidad', $mal, true)
                        ? $this->aprenderUnidad($propuesta['descripcion'], $pedido['unidad_venta_id'], $lectura) : null,
                ]));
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
     * Vuelve a comparar las lecturas de los últimos días con las reglas de ahora: las revisadas antes
     * de emparejar por lugar (24-12) o de mirar «igual a lo pedido» (28-12) quedaron mal. No borra
     * nada, y lo ya aprendido no se duplica.
     */
    public function repasar(int $dias = 90): int
    {
        $lecturas = LecturaDePedido::where('created_at', '>=', now()->subDays($dias))->whereNotNull('revisada_el')->get();
        $lecturas->each->update(['revisada_el' => null, 'resultado' => null, 'consulta_id' => null]);

        return $lecturas->count();
    }

    /**
     * Por qué no se emparejó cada lectura: qué cotizaciones guardaron ese mismo pedido, con
     * cuántas líneas y quién. Ninguna: se leyó y no se guardó, o se cambió el texto del pedido.
     *
     * @return list<array{fecha: string, quien: ?string, pedido: string, lineas: int, cotizaciones: list<string>}>
     */
    public function sinEmparejar(int $dias = 90): array
    {
        $plano = fn ($t) => preg_replace('/\s+/u', ' ', trim((string) $t));
        $nombres = User::pluck('name', 'id');
        $cotizaciones = Consulta::whereNotNull('solicitud_texto')->where('created_at', '>=', now()->subDays($dias))
            ->withCount(['lineas' => fn ($q) => $q->whereNull('alternativa_de_id')])
            ->get(['id', 'numero', 'usuario_id', 'solicitud_texto', 'created_at']);

        return $this->sinGuardar($dias)->map(fn (LecturaDePedido $l) => [
            'fecha' => $l->created_at->format('d-m H:i'),
            'quien' => $nombres[$l->usuario_id] ?? null,
            'pedido' => Str::limit($plano($l->texto), 60),
            'lineas' => count($l->lineas),
            'cotizaciones' => $cotizaciones->filter(fn ($c) => $plano($c->solicitud_texto) === $plano($l->texto))
                ->map(fn ($c) => ($c->numero ?: "#{$c->id}")." ({$c->lineas_count} líneas, ".($nombres[$c->usuario_id] ?? '?').', '.$c->created_at->format('d-m').')')
                ->values()->all(),
        ])->values()->all();
    }

    /** Las lecturas de los últimos días que no se emparejaron (o todavía no), la más vieja primero. */
    private function sinGuardar(int $dias): Collection
    {
        return LecturaDePedido::where('created_at', '>=', now()->subDays($dias))->orderBy('id')->get()
            ->reject(fn (LecturaDePedido $l) => $l->resultado['guardada'] ?? false);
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
            'aprendidos' => $this->aprendidos(),
        ];
    }

    /** Lo que aprendió, lo más nuevo primero. Los de forma y unidad traen su id para dejarlos de usar. */
    private function aprendidos(): Collection
    {
        $formas = Forma::pluck('nombre', 'id');
        $unidades = Unidad::pluck('nombre', 'id');

        return MaterialAlias::where('aprendido', true)->with('material:id,nombre')->get()
            ->map(fn ($a) => ['id' => null, 'que' => 'Material', 'alias' => $a->alias, 'es' => $a->material?->nombre, 'activo' => true, 'creado' => $a->created_at])
            ->concat(AliasAprendido::get()->map(fn ($a) => [
                'id' => $a->id,
                'que' => $a->campo === 'forma_id' ? 'Forma' : 'Unidad',
                'alias' => $a->alias,
                'es' => ($a->campo === 'forma_id' ? $formas : $unidades)[$a->valor_id] ?? null,
                'activo' => $a->activo,
                'creado' => $a->created_at,
            ]))
            ->sortByDesc('creado')->take(100)
            ->map(fn ($a) => [...Arr::except($a, 'creado'), 'fecha' => $a['creado']?->format('Y-m-d')])
            ->values();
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

    /**
     * La pantalla guarda la descripción rearmada ("Acero AISI 304 PLANCHUELA"), no el renglón que se pegó:
     * se busca la cotización que guardó ese mismo pedido, con la misma cantidad de líneas. Cada renglón va
     * con la línea que más se le parece, no con la del mismo lugar: el equipo reordena (en la VM una tabla
     * de 9 barras quedó agrupada por material y cada renglón se comparaba con otra barra). Se parece por las
     * medidas, la cantidad y el grado del material que el renglón escribe, y la forma y el material leídos;
     * ante un empate, la del mismo lugar. Si agregaron o sacaron líneas: ante la duda, no se aprende.
     *
     * @return array<int, ConsultaLinea> posición del renglón => línea guardada
     */
    private function lineasEnSuLugar(LecturaDePedido $lectura): array
    {
        $texto = preg_replace('/\s+/u', ' ', trim((string) $lectura->texto));
        if ($texto === '') {
            return [];
        }

        $guardadas = ConsultaLinea::with('consulta:id,solicitud_texto', 'material:id,nombre')
            ->whereNull('alternativa_de_id')
            ->whereBetween('created_at', [$lectura->created_at, $lectura->created_at->copy()->addDays(self::DIAS_PARA_GUARDAR)])
            ->whereHas('consulta', fn ($c) => $c->whereNotNull('solicitud_texto')
                ->when($lectura->usuario_id, fn ($q, $u) => $q->where('usuario_id', $u)))
            ->orderBy('consulta_id')->orderBy('orden')->orderBy('id')
            ->get()
            ->filter(fn ($l) => preg_replace('/\s+/u', ' ', trim((string) $l->consulta?->solicitud_texto)) === $texto)
            ->groupBy('consulta_id')
            ->first(fn ($deUna) => $deUna->count() === count($lectura->lineas))
            ?->values();
        if (! $guardadas) {
            return [];
        }

        $pares = [];
        foreach (array_values($lectura->lineas) as $p => $propuesta) {
            foreach ($guardadas as $g => $linea) {
                $pares[] = [$p, $g, $this->parecido($propuesta, $linea), abs($p - $g)];
            }
        }
        usort($pares, fn ($a, $b) => [$b[2], $a[3]] <=> [$a[2], $b[3]]);

        $elegidas = [];
        $usadas = [];
        foreach ($pares as [$p, $g, $puntos, $distancia]) {
            // Sin nada en común, solo vale el mismo lugar.
            if (isset($elegidas[$p]) || isset($usadas[$g]) || ($puntos === 0 && $distancia > 0)) {
                continue;
            }
            $elegidas[$p] = $guardadas[$g];
            $usadas[$g] = true;
        }

        return $elegidas;
    }

    /** Cuánto se parece un renglón leído a una línea guardada: lo que el renglón escribe y lo que se leyó de él. */
    private function parecido(array $propuesta, ConsultaLinea $linea): int
    {
        $renglon = Str::upper(Str::ascii((string) ($propuesta['descripcion'] ?? '')));
        $numeros = $this->numerosDe($renglon);
        $escrito = fn (float $v) => collect($numeros)->contains(fn ($n) => abs($n - $v) <= max(0.06, $v * 0.01));

        $puntos = collect([$linea->diametro_mm, $linea->espesor_mm, $linea->ancho_mm, $linea->largo_mm, $linea->cantidad, $linea->cantidad_pedida])
            ->map(fn ($v) => (float) $v)->filter(fn ($v) => $v > 0)->unique()->filter($escrito)->count();
        // El grado del material, si el renglón lo escribe: S32750, F60, 304.
        $puntos += collect(preg_split('/[^A-Z0-9]+/', Str::upper(Str::ascii((string) $linea->material?->nombre)), -1, PREG_SPLIT_NO_EMPTY))
            ->filter(fn ($t) => strlen($t) >= 2 && preg_match('/\d/', $t) && preg_match('/(?<![A-Z0-9])'.preg_quote($t, '/').'(?![A-Z0-9])/', $renglon))
            ->count();
        foreach (['forma_id', 'material_id'] as $campo) {
            $puntos += (int) (! empty($propuesta[$campo]) && (int) $propuesta[$campo] === (int) $linea->{$campo});
        }

        return $puntos;
    }

    /** @return list<float> los números del renglón como los escribe el cliente: «141,3», «1.000» (mil o uno), «3 m» = 3000 mm */
    private function numerosDe(string $renglon): array
    {
        preg_match_all('/(\d+(?:[.,]\d+)?)\s*(METROS?\b|MTRS?\b|MTS?\b|M\b)?/u', $renglon, $hallados, PREG_SET_ORDER);
        $numeros = [];
        foreach ($hallados as $h) {
            $numeros[] = $valor = (float) str_replace(',', '.', $h[1]);
            if (preg_match('/^\d+\.\d{3}$/', $h[1])) {
                $numeros[] = (float) str_replace('.', '', $h[1]);
            }
            if (($h[2] ?? '') !== '') {
                $numeros[] = $valor * 1000;
            }
        }

        return $numeros;
    }

    /** @return list<string> los campos que la persona tuvo que cambiar */
    private function camposCorregidos(array $propuesta, array $pedido): array
    {
        // El cliente no dijo cuántas: el 1 UN que queda es el de la pantalla, no una corrección.
        $sinDecir = ['cantidad' => 1.0, 'unidad_venta_id' => (float) Unidad::where('codigo', 'UN')->value('id')];

        $mal = [];
        foreach ($pedido as $campo => $b) {
            if (($propuesta[$campo] ?? null) === null && isset($sinDecir[$campo]) && (float) $b === $sinDecir[$campo]) {
                continue;
            }
            // Con un rango de largo, el largo guardado es el promedio: no se compara.
            if ($campo === 'largo_mm' && ($propuesta['largo_min_mm'] ?? null) !== null) {
                continue;
            }
            $a = $propuesta[$campo] ?? null;
            $igual = str_ends_with($campo, '_id')
                ? (int) $a === (int) $b
                // Una medida que no se leyó se guarda en 0: vacío y 0 son lo mismo, no una corrección.
                : abs((float) ($a ?? 0) - (float) ($b ?? 0)) < 0.01;
            if (! $igual) {
                $mal[] = $campo;
            }
        }

        return $mal;
    }

    /**
     * Lo que pidió el cliente, como lo dejó la persona: con eso se compara la lectura y de eso se aprende.
     * En una línea «distinta a lo que pidió» (el lector la deja así cuando no conoce el material) manda lo
     * pedido donde está escrito: «3 UN» cotizadas en kilos siguen siendo 3 UN, y si anotó que pidió INCONEL 600
     * y ofrece 625, se aprende 600. Donde lo pedido es el texto del cliente sin reconocer («SUPER DUPLEX 32750»),
     * vale lo que eligieron para cotizarlo: ese es su nombre en el catálogo.
     *
     * @return array<string, mixed> campo => valor, solo los campos que se pueden comparar
     */
    private function loQuePidio(ConsultaLinea $final): array
    {
        $cotizado = collect(array_keys(self::CAMPOS))->mapWithKeys(fn ($c) => [$c => $final->{$c}])->all();
        if ($final->igual_a_lo_pedido !== false) {
            return $cotizado;
        }

        $pidio = $this->plano((string) $final->pedido_material);
        $material = $pidio === '' ? null
            : (Material::get(['id', 'nombre'])->first(fn ($m) => $this->plano($m->nombre) === $pidio)?->id
                ?? MaterialAlias::get(['material_id', 'alias'])->first(fn ($a) => $this->plano($a->alias) === $pidio)?->material_id);

        // shortcut: las medidas pedidas se guardan por casillero de la forma, no en mm; no se comparan (tampoco se aprenden).
        return array_filter([
            'material_id' => $material ?? $cotizado['material_id'],
            'forma_id' => (filled($final->pedido_forma) ? Forma::where('nombre', $final->pedido_forma)->value('id') : null) ?? $cotizado['forma_id'],
            'cantidad' => $final->cantidad_pedida,
            'unidad_venta_id' => $final->unidad_pedida_id,
        ], fn ($v) => $v !== null);
    }

    /**
     * Aprende cómo escribió el cliente el material: la IA marca el pedazo del
     * renglón que lo nombra, y sólo se acepta si está escrito tal cual, no es
     * una forma ni una unidad, y no es ya alias de otro material.
     */
    private function aprenderMaterial(string $renglon, int $materialId, LecturaDePedido $lectura): ?string
    {
        $material = Material::find($materialId);
        $alias = $material ? $this->pedazoQueNombra($renglon, 'Te paso un renglon de un pedido de metales y el material correcto. '
            .'Devolve SOLO un JSON {"texto": ...} con el pedazo del renglon que nombra ese material, copiado '
            .'letra por letra, sin la forma (barra, chapa, caño...), sin medidas ni cantidades. '
            .'Si el renglon no nombra el material, {"texto": null}.', "Material correcto: {$material->nombre}") : null;
        if ($alias === null) {
            return null;
        }

        $plano = fn (string $t) => $this->plano($t);

        $valido = mb_strlen($alias) >= 3 && mb_strlen($alias) <= 60
            && preg_match('/\p{L}/u', $alias)
            && str_contains($plano($renglon), $plano($alias))
            && ! Forma::whereRaw('LOWER(nombre) = ?', [$plano($alias)])->exists()
            && ! Unidad::whereRaw('LOWER(codigo) = ?', [$plano($alias)])->exists()
            && $plano($alias) !== $plano($material->nombre)
            // "ASME SA-790" a secas no es un material: puede ser 2205 o 2507.
            && ! (NormasDeMaterial::revisar($alias)['falta'] ?? false);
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

    /**
     * Cómo escribió el cliente la forma ("SOLERA" que es PLANCHUELA). Como con
     * el material, la IA marca el pedazo del renglón. Se acepta si está escrito
     * tal cual, si las reglas solas no lo leen como ninguna forma ("BARRA" ya es
     * BARRA REDONDA: aprenderlo como otra la pisaría), si no es un material ni
     * una unidad y si no se aprendió antes, aunque se haya dejado de usar.
     */
    private function aprenderForma(string $renglon, int $formaId, LecturaDePedido $lectura): ?string
    {
        // Una forma que no se usa al cotizar (la de una línea vieja copiada desde Antecedentes) no se aprende:
        // la lectura propondría una forma que la pantalla no ofrece.
        $forma = Forma::where('activo', true)->find($formaId);
        $alias = $forma ? $this->pedazoQueNombra($renglon, 'Te paso un renglon de un pedido de metales y la forma correcta del producto. '
            .'Devolve SOLO un JSON {"texto": ...} con el pedazo del renglon que nombra esa forma (barra, chapa, caño, brida...), '
            .'copiado letra por letra, sin el material, sin medidas ni cantidades. '
            .'Si el renglon no nombra la forma, {"texto": null}.', "Forma correcta: {$forma->nombre}") : null;
        if ($alias === null) {
            return null;
        }

        $p = $this->plano($alias);
        $valido = mb_strlen($alias) >= 3 && mb_strlen($alias) <= 60
            && preg_match('/\p{L}/u', $alias)
            && str_contains(' '.$this->plano($renglon).' ', " {$p} ")
            && $p !== $this->plano($forma->nombre)
            && ! Unidad::whereRaw('LOWER(codigo) = ?', [$p])->exists()
            && ! Material::get(['nombre'])->contains(fn ($m) => $this->plano($m->nombre) === $p)
            && ! MaterialAlias::get(['alias'])->contains(fn ($a) => $this->plano($a->alias) === $p)
            && app(LectorDeSolicitud::class)->formaDe($alias) === null
            && ! AliasAprendido::where('campo', 'forma_id')->get(['alias'])->contains(fn ($a) => $this->plano($a->alias) === $p);
        if (! $valido) {
            return null;
        }

        AliasAprendido::create(['campo' => 'forma_id', 'valor_id' => $forma->id, 'alias' => $alias, 'lectura_de_pedido_id' => $lectura->id]);

        return "{$alias} → {$forma->nombre}";
    }

    /**
     * Cómo escribió el cliente la unidad ("3 LIBRAS" que es LB). Sin IA: es la
     * palabra pegada a la cantidad, la misma que mira la lectura. No se aprende
     * una que las reglas ya leen, ni una forma ("10 BARRAS"), ni una palabra de
     * material ("4 INCO 625"), ni una ya aprendida aunque se haya dejado de usar.
     */
    private function aprenderUnidad(string $renglon, int $unidadId, LecturaDePedido $lectura): ?string
    {
        $unidad = Unidad::find($unidadId);
        $lector = app(LectorDeSolicitud::class);
        $palabra = $lector->palabraDeLaUnidad($renglon);

        $deMaterial = fn () => Material::pluck('nombre')->concat(MaterialAlias::pluck('alias'))
            ->flatMap(fn ($n) => preg_split('/[^A-Z0-9]+/', Str::upper(Str::ascii((string) $n)), -1, PREG_SPLIT_NO_EMPTY))
            ->contains($palabra);

        if (! $unidad || $palabra === null || mb_strlen($palabra) < 2
            || isset(LectorDeSolicitud::UNIDADES_ESCRITAS[$palabra])
            || $lector->formaDe($palabra) !== null
            || $deMaterial()
            || AliasAprendido::where('campo', 'unidad_venta_id')->where('alias', $palabra)->exists()) {
            return null;
        }

        AliasAprendido::create(['campo' => 'unidad_venta_id', 'valor_id' => $unidad->id, 'alias' => $palabra, 'lectura_de_pedido_id' => $lectura->id]);

        return "{$palabra} → {$unidad->codigo}";
    }

    /** El pedazo del renglón que nombra lo correcto, según la IA. Null sin IA o si no contestó. */
    private function pedazoQueNombra(string $renglon, string $pedido, string $correcto): ?string
    {
        if (blank(config('services.openai.key'))) {
            return null;
        }

        try {
            $respuesta = Http::withToken(config('services.openai.key'))
                ->timeout(config('services.openai.timeout', 30))
                ->post(rtrim(config('services.openai.url'), '/').'/chat/completions', [
                    'model' => config('services.openai.model'),
                    'messages' => [
                        ['role' => 'system', 'content' => $pedido],
                        ['role' => 'user', 'content' => "Renglon: {$renglon}\n{$correcto}"],
                    ],
                ]);
            $texto = $respuesta->successful() ? data_get(JsonDeLaIA::decodificar(data_get($respuesta->json(), 'choices.0.message.content')), 'texto') : null;
        } catch (\Throwable $e) {
            Log::warning('No se pudo aprender de la corrección: '.$e->getMessage());

            return null;
        }

        return mb_strtoupper(trim(preg_replace('/\s+/', ' ', (string) $texto)), 'UTF-8');
    }

    /** Minúsculas y solo letras y números, para comparar cómo se escribió. */
    private function plano(string $texto): string
    {
        return mb_strtolower(trim(preg_replace('/[^\p{L}\d]+/u', ' ', $texto)));
    }
}
