<?php

namespace App\Services;

/**
 * Los PDF de los comprobantes que el sistema de facturacion de CORDES deja en
 * la red (Q:\Comprobantes en la oficina), buscados por tipo y numero
 * (Roberto, 16-12-2026). Los nombres los pone ese sistema:
 *
 *   Remitos\Remitos Ventas_COR_000100036985.pdf
 *   Facturas\Electronicas\Fact A Electronica_COR_001000018480.pdf
 *   Notas Debito Credito\Electronicas\NC A Electronica_COR_001000000806.pdf
 *
 *   Facturas\Electronicas\Fact A Credito Elect_COR_001000000358.pdf
 *
 * y el remito firmado que se escanea queda como Remitos Escaneados\Remito
 * 0001-00036942.pdf. El numero va en 12 cifras: punto de venta (4) y numero (8).
 * Cada letra (A, Crédito A, B) tiene su numerador: con la letra se busca solo
 * esa; sin ella, solo si hay un único PDF con ese número (Roberto, 28-12-2026:
 * traía la factura A de otro cliente). Sin COMPROBANTES_DIR no se busca nada.
 */
class ComprobantesEnRed
{
    /** La letra que se elige => cómo la escribe el sistema de facturación en el nombre. */
    public const LETRAS = ['A' => 'A Electronica', 'CrA' => 'A Credito Elect', 'B' => 'B Electronica'];

    /**
     * Los PDF que hay de un comprobante: 'emitido' y, si es remito, 'escaneado'.
     *
     * @return array<string, string> que es => ruta
     */
    public static function pdfs(string $tipo, ?string $numero, ?string $letra = null): array
    {
        $carpeta = rtrim((string) config('comprobantes.carpeta'), '/\\');
        $doce = self::doceCifras($numero);

        if ($carpeta === '' || $doce === null) {
            return [];
        }

        // shortcut: las notas de crédito y débito de Crédito A se suponen "NC A Credito Elect_COR_…"; confirmarlo con un archivo real.
        $electronica = fn (string $dir, string $prefijo) => array_map(
            fn ($nombre) => "{$dir}/{$prefijo} {$nombre}_COR_{$doce}.pdf",
            isset(self::LETRAS[$letra]) ? [self::LETRAS[$letra]] : array_values(self::LETRAS),
        );

        $candidatos = match (true) {
            $tipo === 'Remito' => [
                'emitido' => ["Remitos/Remitos Ventas_COR_{$doce}.pdf"],
                'escaneado' => ['Remitos Escaneados/Remito '.substr($doce, 0, 4).'-'.substr($doce, 4).'.pdf'],
            ],
            str_starts_with($tipo, 'Factura') => ['emitido' => $electronica('Facturas/Electronicas', 'Fact')],
            $tipo === 'Nota de crédito' => ['emitido' => $electronica('Notas Debito Credito/Electronicas', 'NC')],
            $tipo === 'Nota de débito' => ['emitido' => $electronica('Notas Debito Credito/Electronicas', 'ND')],
            default => [],
        };

        $hallados = [];

        foreach ($candidatos as $cual => $rutas) {
            $existen = array_values(array_filter(array_map(fn ($r) => $carpeta.'/'.$r, $rutas), 'is_file'));

            // Sin letra y con dos PDF de letras distintas, no se adivina cuál es.
            if (count($existen) === 1) {
                $hallados[$cual] = $existen[0];
            }
        }

        return $hallados;
    }

    /**
     * "0001-00036917", "000100036917" o el interno "100036917" -> "000100036917".
     * Solo cifras: lo que escribe el usuario nunca llega al nombre del archivo.
     */
    public static function doceCifras(?string $numero): ?string
    {
        $numero = trim((string) $numero);

        if (preg_match('/^(\d{1,5})\s*-\s*(\d{1,8})$/', $numero, $m)) {
            return substr(str_pad($m[1], 4, '0', STR_PAD_LEFT), -4).str_pad($m[2], 8, '0', STR_PAD_LEFT);
        }

        $cifras = preg_replace('/\D/', '', $numero) ?? '';

        // El de AFIP, con punto de venta de 5 cifras: "00010" + 8.
        if (strlen($cifras) === 13 && $cifras[0] === '0') {
            $cifras = substr($cifras, 1);
        }

        return $cifras === '' || strlen($cifras) > 12 ? null : str_pad($cifras, 12, '0', STR_PAD_LEFT);
    }
}
