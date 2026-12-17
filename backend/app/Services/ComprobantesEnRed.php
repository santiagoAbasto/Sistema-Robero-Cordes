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
 * y el remito firmado que se escanea queda como Remitos Escaneados\Remito
 * 0001-00036942.pdf. El numero va en 12 cifras: punto de venta (4) y numero (8).
 * Sin COMPROBANTES_DIR configurado no se busca nada.
 */
class ComprobantesEnRed
{
    private const LETRAS = ['A', 'B', 'C', 'E', 'M'];

    /**
     * Los PDF que hay de un comprobante: 'emitido' y, si es remito, 'escaneado'.
     *
     * @return array<string, string> que es => ruta
     */
    public static function pdfs(string $tipo, ?string $numero): array
    {
        $carpeta = rtrim((string) config('comprobantes.carpeta'), '/\\');
        $doce = self::doceCifras($numero);

        if ($carpeta === '' || $doce === null) {
            return [];
        }

        $electronica = fn (string $dir, string $prefijo) => array_map(
            fn ($letra) => "{$dir}/{$prefijo} {$letra} Electronica_COR_{$doce}.pdf",
            self::LETRAS,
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
            foreach ($rutas as $relativa) {
                if (is_file($ruta = $carpeta.'/'.$relativa)) {
                    $hallados[$cual] = $ruta;
                    break;
                }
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
