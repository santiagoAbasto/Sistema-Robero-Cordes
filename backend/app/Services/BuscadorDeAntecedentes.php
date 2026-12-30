<?php

namespace App\Services;

use App\Models\ConsultaLinea;
use App\Models\Forma;
use App\Models\Material;
use Illuminate\Support\Collection;

/**
 * Antecedentes: dado un pedido ya leido (lineas con material, forma y medidas),
 * busca en TODO el historial las cotizaciones mas parecidas, de cualquier
 * cliente, y las ordena para recomendar una como base.
 *
 * El pedido lo lee el InterpreteIA/LectorDeSolicitud, que ya existe. Esto es
 * solo el motor de parecido: una consulta barata sobre consulta_lineas.
 *
 * QUE ES "PARECIDO" (decidido con Santiago el 28-11-2026):
 *  - material y forma IGUALES (un material distinto no es la misma pieza). Si
 *    el renglón nombra una forma más precisa que la leída, aunque esté inactiva
 *    ("alambre trenzado" no es alambre), se busca esa (pedido del 23-12-2026).
 *    Un renglón sin ningún material escrito se busca en cualquier material, con aviso.
 *  - las medidas de seccion dentro de una tolerancia (±5% por defecto).
 *  - el LARGO no entra en el parecido: la barra y el cano se cortan a medida,
 *    y filtrar por largo dejaria afuera la misma pieza con otro corte.
 *
 * COMO SE ORDENA: primero la que cubre mas renglones del pedido; a igualdad,
 * la de estado mas firme (una Vendida pesa mas que un borrador), despues la de
 * medidas mas cercanas, y al final la mas reciente.
 */
class BuscadorDeAntecedentes
{
    /** Las medidas que definen la pieza. El largo no: se corta a medida. */
    public const MEDIDAS = ['diametro_mm', 'espesor_mm', 'ancho_mm'];

    /** Cuanto pesa cada estado al ordenar. Lo que no esta aca pesa 2. */
    private const PESO_ESTADO = [
        'Vendida' => 4,
        'Confirmada' => 3,
        'Sin cotizar' => 1,
        'Borrador' => 1,
    ];

    /** No trae mas de esto por renglon del pedido: no hace falta para ordenar. */
    private const TOPE_POR_LINEA = 400;

    private ResuelveMaterial $resolver;

    public function __construct(
        private float $tolerancia = 0.05,
        private int $limite = 5,
        ?ResuelveMaterial $resolver = null,
    ) {
        $this->resolver = $resolver ?? new ResolverDeMaterial();
    }

    /**
     * @param  list<array<string,mixed>>  $lineasPedido  lo que devuelve interpretar
     * @param  int|null  $excluirConsulta  una cotizacion a dejar afuera (ej. la que se esta editando)
     * @return array{antecedentes: list<array<string,mixed>>, lineas_sin_material: int, total: int}
     */
    public function buscar(array $lineasPedido, ?int $excluirConsulta = null): array
    {
        $sinMaterial = 0;
        $resueltos = [];
        $precisas = [];
        $cualquierMaterial = [];
        /** @var array<int,array{consulta: \App\Models\Consulta, cercania: array<int,float>, linea: array<int,ConsultaLinea>}> $porConsulta */
        $porConsulta = [];

        foreach ($lineasPedido as $i => $pedido) {
            // El lector no reconocio el material pero quedo el texto ("AISI 420"):
            // lo resolvemos para buscar igual. Es busqueda, no una cotizacion.
            if (empty($pedido['material_id']) && ! empty($pedido['pedido_material'])) {
                $id = $this->resolver->id((string) $pedido['pedido_material']);
                if ($id !== null) {
                    $pedido['material_id'] = $id;
                    $resueltos[$i] = $id;
                }
            }

            // La IA deja la forma vacía si no es una activa ("ALAMBRE TRENZADO"): se lee del renglón.
            $formaDelTexto = empty($pedido['forma_id']) && filled($pedido['descripcion'] ?? null)
                ? app(LectorDeSolicitud::class)->formaDe((string) $pedido['descripcion'])
                : null;
            if ($formaDelTexto) {
                $pedido['forma_id'] = $formaDelTexto->id;
            }

            // Sin ningún material escrito, se busca la forma en cualquier material (y se avisa).
            // Escrito y sin reconocer, no: traería otro material como si fuera el pedido.
            $deCualquiera = empty($pedido['material_id']) && blank($pedido['pedido_material'] ?? null);
            // Solo el material, sin forma («indio»): se busca en cualquier forma, y también en las líneas
            // viejas que lo nombran sin tenerlo enlazado (Roberto, 29-12-2026).
            $deCualquierForma = ! empty($pedido['material_id']) && empty($pedido['forma_id']);

            if ((empty($pedido['material_id']) && ! $deCualquiera) || (empty($pedido['forma_id']) && ! $deCualquierForma)) {
                $sinMaterial++;

                continue;
            }
            if ($deCualquiera) {
                $cualquierMaterial[] = $i;
            }
            if ($deCualquierForma) {
                $precisas[$i] = 'Cualquier forma';
                $pedido['material_texto'] = trim((string) ($pedido['pedido_material'] ?? '')) ?: Material::whereKey($pedido['material_id'])->value('nombre');
            }

            $leida = Forma::find($pedido['forma_id']);
            $precisa = $leida && filled($pedido['descripcion'] ?? null)
                ? app(LectorDeSolicitud::class)->formaMasPrecisa((string) $pedido['descripcion'], $leida)
                : null;
            if ($leida && ($precisa || $formaDelTexto)) {
                $precisas[$i] = ($precisa ?? $leida)->nombre;
            }

            foreach ($this->historicasParecidas($pedido, $excluirConsulta, $leida, $precisa) as $h) {
                $cid = $h->consulta_id;
                $porConsulta[$cid]['consulta'] ??= $h->consulta;
                $cerc = $this->cercania($pedido, $h);

                // Por cada renglon del pedido, la linea mas parecida de esta cotizacion.
                if (($porConsulta[$cid]['cercania'][$i] ?? -1) < $cerc) {
                    $porConsulta[$cid]['cercania'][$i] = $cerc;
                    $porConsulta[$cid]['linea'][$i] = $h;
                }
            }
        }

        $antecedentes = collect($porConsulta)
            ->map(fn (array $r) => $this->armar($r, count($lineasPedido)))
            ->sortByDesc('orden')
            ->take($this->limite)
            ->values()
            ->map(function (array $a) {
                unset($a['orden']);

                return $a;
            })
            ->all();

        return [
            'antecedentes' => $antecedentes,
            'lineas_sin_material' => $sinMaterial,
            'total' => count($porConsulta),
            // Que material entendio el motor donde el lector no lo reconocio:
            // {indice del renglon => nombre}, para que la pantalla lo muestre.
            'resueltos' => $this->nombresDe($resueltos),
            // La forma que se buscó cuando no es la que vino: {indice del renglon => nombre}.
            'formas' => $precisas,
            // Renglones sin material escrito, buscados en cualquier material.
            'cualquier_material' => $cualquierMaterial,
        ];
    }

    /**
     * Los nombres de los materiales que resolvio el motor.
     *
     * @param  array<int,int>  $resueltos  indice del renglon => material_id
     * @return array<int,?string>
     */
    private function nombresDe(array $resueltos): array
    {
        if ($resueltos === []) {
            return [];
        }

        $nombres = Material::whereIn('id', array_values($resueltos))->pluck('nombre', 'id');

        return collect($resueltos)->map(fn (int $id) => $nombres[$id] ?? null)->all();
    }

    /** Las lineas historicas que podrian ser la misma pieza que este renglon. */
    private function historicasParecidas(array $pedido, ?int $excluirConsulta, ?Forma $leida = null, ?Forma $precisa = null): Collection
    {
        $q = ConsultaLinea::query()
            // Solo de cotizaciones vigentes: ni borradas ni anuladas.
            ->whereHas('consulta')
            ->when($pedido['material_id'] ?? null, fn ($q, $m) => filled($pedido['material_texto'] ?? null)
                ? $q->where(fn ($w) => $w->where('material_id', $m)->orWhere('descripcion', 'like', '%'.$pedido['material_texto'].'%'))
                : $q->where('material_id', $m))
            ->where('quitada', false)
            ->whereNull('alternativa_de_id');

        if ($precisa && $leida) {
            // En el historial viejo tiene su forma propia; en el nuevo, la general
            // con la palabra que la distingue ("TRENZADO").
            $resto = trim(str_replace(mb_strtoupper($leida->nombre), '', mb_strtoupper($precisa->nombre)));
            $q->where(fn ($w) => $w->where('forma_id', $precisa->id)
                ->orWhere(fn ($g) => $g->where('forma_id', $leida->id)
                    ->where(fn ($t) => $t->where('descripcion', 'like', "%{$resto}%")
                        ->orWhere('caracteristicas', 'like', "%{$resto}%"))));
        } elseif (! empty($pedido['forma_id'])) {
            $q->where('forma_id', $pedido['forma_id']);
        }

        if ($excluirConsulta) {
            $q->where('consulta_id', '!=', $excluirConsulta);
        }

        $medidas = collect(self::MEDIDAS)
            ->mapWithKeys(fn (string $m) => [$m => (float) ($pedido[$m] ?? 0)])
            ->filter(fn (float $v) => $v > 0);

        $conMedidas = clone $q;
        foreach ($medidas as $m => $v) {
            $conMedidas->whereBetween($m, [$v * (1 - $this->tolerancia), $v * (1 + $this->tolerancia)]);
        }
        $lineas = $this->conRelaciones($conMedidas)->get();

        if ($medidas->isEmpty()) {
            return $lineas;
        }

        // Renglones viejos sin las medidas cargadas ("0.76 MM X 3"): cuentan si el
        // texto nombra cada medida pedida.
        $sinMedidas = clone $q;
        foreach (self::MEDIDAS as $m) {
            $sinMedidas->where(fn ($w) => $w->whereNull($m)->orWhere($m, 0));
        }
        foreach ($medidas as $v) {
            $texto = rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
            $sinMedidas->where(fn ($w) => $w->where('descripcion', 'like', "%{$texto}%")
                ->orWhere('descripcion', 'like', '%'.str_replace('.', ',', $texto).'%'));
        }
        $porTexto = $this->conRelaciones($sinMedidas)->get()
            ->filter(fn (ConsultaLinea $l) => $medidas->every(fn (float $v) => self::textoNombraMedida((string) $l->descripcion, $v)));

        return $lineas->concat($porTexto)->sortByDesc('id')->take(self::TOPE_POR_LINEA)->values();
    }

    private function conRelaciones($q)
    {
        return $q->with([
            'consulta.empresa', 'consulta.razonSocial', 'consulta.moneda',
            'material', 'forma', 'unidadVenta',
        ])->latest('id')->limit(self::TOPE_POR_LINEA);
    }

    /** "0.76 MM X 3" nombra 0,76 y 3, pero no 7,6 ni 0,7. */
    public static function textoNombraMedida(string $texto, float $medida): bool
    {
        [$entero, $decimales] = array_pad(explode('.', rtrim(rtrim(number_format($medida, 3, '.', ''), '0'), '.')), 2, null);
        $patron = '/(?<![\d.,])'.$entero.($decimales !== null ? '[.,]'.$decimales.'0*' : '(?:[.,]0+)?').'(?![\d]|[.,]\d)/';

        return (bool) preg_match($patron, $texto);
    }

    /**
     * Que tan parecidas son las medidas de seccion: 1 identicas, baja con la
     * diferencia. Solo mira las medidas que trae el pedido.
     */
    public function cercania(array $pedido, ConsultaLinea|array $historica): float
    {
        $valor = fn (array|ConsultaLinea $x, string $k) => (float) (is_array($x) ? ($x[$k] ?? 0) : ($x->$k ?? 0));

        $difs = [];
        foreach (self::MEDIDAS as $m) {
            $p = (float) ($pedido[$m] ?? 0);
            if ($p <= 0) {
                continue;
            }
            $h = $valor($historica, $m);
            $difs[] = 1 - min(1, abs($p - $h) / $p);
        }

        return $difs === [] ? 0.0 : array_sum($difs) / count($difs);
    }

    /**
     * True si la linea historica entra en la tolerancia para TODAS las medidas
     * de seccion que trae el pedido. La consulta SQL ya filtra con esto; queda
     * expuesto para poder probarlo sin base.
     */
    public function coincide(array $pedido, ConsultaLinea|array $historica, ?float $tolerancia = null): bool
    {
        $tol = $tolerancia ?? $this->tolerancia;
        $valor = fn (array|ConsultaLinea $x, string $k) => (float) (is_array($x) ? ($x[$k] ?? 0) : ($x->$k ?? 0));

        foreach (self::MEDIDAS as $m) {
            $p = (float) ($pedido[$m] ?? 0);
            if ($p <= 0) {
                continue;
            }
            $h = $valor($historica, $m);
            if ($h < $p * (1 - $tol) || $h > $p * (1 + $tol)) {
                return false;
            }
        }

        return true;
    }

    /**
     * La clave con la que se ordenan los antecedentes, de mejor a peor:
     * cobertura, luego estado, luego cercania, luego fecha. Texto de ancho fijo
     * para que el orden alfabetico descendente sea el orden real.
     */
    public static function claveDeOrden(int $cubiertas, ?string $estado, float $cercania, ?int $epoch): string
    {
        $peso = self::PESO_ESTADO[$estado] ?? 2;

        return sprintf('%02d|%d|%06.4f|%011d', $cubiertas, $peso, max(0, min(1, $cercania)), $epoch ?? 0);
    }

    /** Arma la fila de un antecedente para la pantalla. */
    private function armar(array $r, int $totalLineas): array
    {
        $consulta = $r['consulta'];
        $cubiertas = count($r['cercania']);
        $cercProm = array_sum($r['cercania']) / max(1, $cubiertas);

        $lineas = collect($r['linea'])->map(fn (ConsultaLinea $l, int $i) => [
            'indice_pedido' => $i,
            'id' => $l->id,
            'material' => $l->material?->nombre,
            'forma' => $l->forma?->nombre,
            'medidas' => $this->medidasTexto($l),
            // Sin medidas cargadas, el renglón tal cual: ahí se ve por qué coincide.
            'texto' => $this->medidasTexto($l) === '' ? $l->descripcion : null,
            'cantidad' => $l->cantidad !== null ? (float) $l->cantidad : null,
            'unidad' => $l->unidadVenta?->codigo,
            'precio_unitario' => $l->precio_unitario !== null ? (float) $l->precio_unitario : null,
            'precio_por_kilo' => $l->precio_por_kilo !== null ? (float) $l->precio_por_kilo : null,
        ])->values()->all();

        return [
            'consulta_id' => $consulta?->id,
            'numero' => $consulta?->numero,
            'empresa' => $consulta?->empresa?->nombre,
            'razon_social' => $consulta?->razonSocial?->nombre,
            'fecha' => optional($consulta?->fecha)->format('Y-m-d'),
            'estado' => $consulta?->estado,
            'moneda' => $consulta?->moneda?->simbolo(),
            'cubre' => ['cubiertas' => $cubiertas, 'de' => $totalLineas],
            'cercania' => round($cercProm, 3),
            'lineas' => $lineas,
            'orden' => self::claveDeOrden($cubiertas, $consulta?->estado, $cercProm, optional($consulta?->fecha)->timestamp),
        ];
    }

    /** "Ø0,5 × 1000" a partir de las medidas cargadas. */
    private function medidasTexto(ConsultaLinea $l): string
    {
        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
        $partes = [];
        if ($l->diametro_mm > 0) {
            $partes[] = 'Ø'.$num($l->diametro_mm);
        }
        if ($l->espesor_mm > 0) {
            $partes[] = 'e'.$num($l->espesor_mm);
        }
        if ($l->ancho_mm > 0) {
            $partes[] = 'a'.$num($l->ancho_mm);
        }
        if ($l->largo_mm > 0) {
            $partes[] = $num($l->largo_mm);
        }

        return implode(' × ', $partes);
    }
}
