<?php

namespace App\Services;

use App\Models\Material;

/**
 * Las normas ASTM/ASME de material que vienen en un pedido (Roberto, 28-12-2026).
 *
 * "ASME SA-790" dice que es un caño dúplex, no de qué acero: sin el grado
 * (UNS S32205, S31803, S32750…) no se puede cotizar y hay que pedírselo al
 * cliente antes de cargarlo. Con el grado sí se sabe: A182 Gr. F60 es UNS
 * S32205, el dúplex 2205. Las tablas salen de las normas (A182-16a tabla 2,
 * A790 tablas 1 y 2): solo los grados que CORDES trabaja.
 */
class NormasDeMaterial
{
    /** Lo que cubre cada norma: sirve para decirle al cliente qué falta. */
    private const NORMAS = [
        '182' => 'forjados: bridas y accesorios',
        '240' => 'chapa',
        '276' => 'barra',
        '312' => 'caño inoxidable',
        '403' => 'accesorios inoxidables',
        '479' => 'barra',
        '789' => 'tubo dúplex',
        '790' => 'caño dúplex',
        '815' => 'accesorios dúplex',
    ];

    /** Grado F de la A182 => UNS (A182-16a, tabla 2). */
    private const GRADOS_F = [
        'F44' => 'S31254', 'F50' => 'S31200', 'F51' => 'S31803', 'F52' => 'S32950', 'F53' => 'S32750',
        'F55' => 'S32760', 'F60' => 'S32205', 'F61' => 'S32550', 'F68' => 'S32304',
    ];

    /** UNS => como se lo conoce (A790, tabla 1). */
    private const COMUNES = [
        'S31803' => '2205', 'S32205' => '2205', 'S32304' => '2304', 'S32550' => '255',
        'S32750' => '2507', 'S32760' => 'S32760', 'S32900' => '329',
    ];

    /** Lo que se le ofrece al cliente cuando la norma viene sin el grado. */
    private const OPCIONES_DUPLEX = 'UNS S32205 (2205), S31803 o S32750 (2507)';

    private const OPCIONES_INOX = 'el tipo: 304, 304L, 316, 316L… o un dúplex (2205, 2507)';

    /**
     * La norma de material del renglón y si alcanza para cotizar.
     *
     * @return array{texto: string, grado: ?string, comun: ?string, falta: bool, pedir: ?string}|null
     */
    public static function revisar(?string $renglon): ?array
    {
        $t = mb_strtoupper((string) $renglon);

        if (! preg_match('/\b(?:(?:ASTM|ASME)\s*)?S?A\s?-?\s?(\d{3})M?\b/u', $t, $n) || ! isset(self::NORMAS[$n[1]])) {
            return null;
        }

        $numero = $n[1];
        $grado = null;

        if (preg_match('/\bF\s?(\d{2})\b/u', $t, $f) && isset(self::GRADOS_F['F'.$f[1]])) {
            $grado = self::GRADOS_F['F'.$f[1]];
        } elseif (preg_match('/\b(?:UNS\s*)?(?:WP\s*-?\s*)?S\s?(3\d{4})\b/u', $t, $u)) {
            $grado = 'S'.$u[1];
        } elseif (preg_match('/\b(?:TP|TYPE|TIPO|AISI|GR\.?|GRADO|F)?\s*(304L?|316L?|316TI|310S?|321|347|317L|904L)\b/u', $t, $tipo)) {
            $grado = $tipo[1];
        }

        $comun = self::COMUNES[$grado] ?? (preg_match('/\b(2205|2507|2304)\b/u', $t, $c) ? $c[1] : null);
        $falta = $grado === null && $comun === null;
        $duplex = in_array($numero, ['182', '789', '790', '815'], true);

        return [
            'texto' => trim(preg_replace('/\s+/', ' ', $n[0])),
            'grado' => $grado,
            'comun' => $comun,
            'falta' => $falta,
            // Qué preguntarle al cliente: "ASME SA-790 (caño dúplex): ¿UNS S32205 (2205)…?".
            'pedir' => $falta
                ? trim($n[0]).' ('.self::NORMAS[$numero].'): falta el grado, '.($duplex ? self::OPCIONES_DUPLEX : self::OPCIONES_INOX)
                : null,
        ];
    }

    /**
     * El material del catálogo que corresponde a un grado conocido: F60 => el
     * que se llama "…2205…". Nunca uno marcado NO USAR. Sin uno claro, null.
     */
    public static function material(array $norma): ?Material
    {
        $buscado = $norma['comun'] ?? $norma['grado'];

        if ($buscado === null) {
            return null;
        }

        return Material::queSeUsan()
            ->where('nombre', 'like', '%'.$buscado.'%')
            ->orderByRaw('LENGTH(nombre)')
            ->first(['id', 'nombre']);
    }
}
