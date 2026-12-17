<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * La planilla de costeo de importación de CORDES, llenada con la oferta elegida.
 *
 * Es SU planilla (un .xlt de Excel 97 hecho a medida): se sube una vez desde el
 * comparador y queda guardada en el servidor, nunca en el repositorio. Cada
 * versión que se sube se conserva; se usa la última. De cada artículo se llena
 * lo que hoy tipean a mano —material, forma, descripción, disponibilidad,
 * cantidad, unidad, precio FOB y peso unitario— y en la cabecera la fecha, el
 * proveedor y la moneda. El resto (aranceles, fletes, márgenes, fórmulas) es de
 * ellos y no se toca.
 */
class PlanillaDeCosteo
{
    public const HOJA = 'Principal';

    /** Los artículos van en columnas: de la D a la AL (35). */
    public const COLUMNAS = 35;

    private const FILAS = [
        'material' => 8, 'forma' => 9, 'descripcion' => 10, 'disponibilidad' => 11,
        'cantidad' => 16, 'unidad' => 17, 'precio' => 18, 'peso' => 25,
    ];

    private const INFO = 'plantillas/costeo.json';

    public function __construct(private PlanillaXls $xls) {}

    /** @return array{nombre: string, ruta: string, subida_el: string}|null */
    public function actual(): ?array
    {
        $info = Storage::exists(self::INFO) ? json_decode(Storage::get(self::INFO), true) : null;

        return $info && Storage::exists($info['ruta']) ? $info : null;
    }

    /** Guarda una versión nueva, después de comprobar que se puede llenar. */
    public function guardar(string $contenido, string $nombre): array
    {
        if (! PlanillaXls::esXls($contenido)) {
            throw new RuntimeException('Tiene que ser la planilla en formato Excel 97 (.xlt o .xls).');
        }
        $prueba = ['B2' => 1, 'B3' => 'x', 'B4' => 'USD'];
        foreach ([0, self::COLUMNAS - 1] as $i) {
            foreach (self::FILAS as $fila) {
                $prueba[$this->columna($i).$fila] = 'x';
            }
        }
        $this->xls->llenar($contenido, self::HOJA, $prueba);

        $info = ['nombre' => $nombre, 'ruta' => 'plantillas/costeo-'.now()->format('Ymd-His').'.xls', 'subida_el' => now()->toDateTimeString()];
        Storage::put($info['ruta'], $contenido);
        Storage::put(self::INFO, json_encode($info, JSON_UNESCAPED_UNICODE));

        return $info;
    }

    /**
     * @param  array{proveedor: ?string, moneda: ?string, plazo_entrega: ?string}  $proveedor
     * @param  list<array{material: ?string, forma: ?string, descripcion: ?string, medidas: ?string, cantidad: ?float, unidad: ?string, peso_kg: ?float, precio: ?float}>  $articulos
     */
    public function llenar(array $proveedor, array $articulos): string
    {
        $info = $this->actual() ?? throw new RuntimeException('Todavía no se subió la planilla de costeo.');
        if (count($articulos) > self::COLUMNAS) {
            throw new RuntimeException('La planilla tiene lugar para '.self::COLUMNAS.' artículos y este proveedor cotizó '.count($articulos).'.');
        }

        $valores = [
            'B2' => (int) round(Carbon::create(1899, 12, 30)->diffInDays(today())), // fecha de Excel
            'B3' => $proveedor['proveedor'],
            'B4' => ['US$' => 'USD', '€' => 'EUR', '$' => 'ARS'][$proveedor['moneda'] ?? ''] ?? null,
        ];
        foreach (array_values($articulos) as $i => $a) {
            $col = $this->columna($i);
            $valores += [
                $col.self::FILAS['material'] => $a['material'] ?: $a['descripcion'],
                $col.self::FILAS['forma'] => $a['forma'],
                $col.self::FILAS['descripcion'] => $a['medidas'] ?: ($a['material'] ? $a['descripcion'] : null),
                $col.self::FILAS['disponibilidad'] => $proveedor['plazo_entrega'],
                $col.self::FILAS['cantidad'] => $a['cantidad'],
                $col.self::FILAS['unidad'] => $this->unidad($a['unidad']),
                $col.self::FILAS['precio'] => $a['precio'],
                $col.self::FILAS['peso'] => $this->pesoUnitario($a),
            ];
        }

        return $this->xls->llenar(Storage::get($info['ruta']), self::HOJA, $valores);
    }

    /** La lista de unidades de la planilla; lo que no está, con nuestro código. */
    private function unidad(?string $codigo): ?string
    {
        return match (strtoupper((string) $codigo)) {
            '' => null,
            'UN', 'C/U' => 'c/u',
            'M', 'MT' => 'Metro',
            'M2' => 'Metro Cuadrado',
            'KG' => 'Kilogramo',
            'G' => 'Gramo',
            'LOTE' => 'Conjunto',
            default => $codigo,
        };
    }

    /** Kilos por unidad de cantidad: la planilla multiplica por la cantidad. */
    private function pesoUnitario(array $a): ?float
    {
        return match (strtoupper((string) $a['unidad'])) {
            'KG' => 1.0,
            'G' => 0.001,
            'TN', 'TON' => 1000.0,
            'LB' => 0.45359237,
            default => $a['peso_kg'] && $a['cantidad'] > 0 ? round($a['peso_kg'] / $a['cantidad'], 4) : null,
        };
    }

    /** 0 -> D, 34 -> AL. */
    private function columna(int $i): string
    {
        $n = $i + 4;
        $letras = '';
        while ($n > 0) {
            $letras = chr(65 + ($n - 1) % 26).$letras;
            $n = intdiv($n - 1, 26);
        }

        return $letras;
    }
}
