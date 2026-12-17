<?php

namespace App\Services;

use RuntimeException;

/**
 * Llena celdas de una planilla de Excel 97 (.xls / .xlt) sin tocar nada más.
 *
 * La planilla de costeo de CORDES está hecha a medida por ellos: fórmulas,
 * nombres, listas, formatos y hojas de tarifas. No se puede regenerar ni pasar
 * por una librería que reescriba el archivo entero (cambiaría fórmulas y
 * formatos). Acá sólo se reemplazan los registros de las celdas que se llenan,
 * que en la planilla ya existen en blanco o con un valor de ejemplo, y se
 * conserva su formato. El resto del archivo queda igual, byte por byte, salvo
 * los punteros internos que hay que correr porque el archivo crece. Una celda
 * con fórmula nunca se pisa: si el mapa de celdas apunta a una, es un error.
 *
 * Formato: contenedor OLE (CFB) con el libro en el stream "Workbook" (BIFF8).
 */
class PlanillaXls
{
    private const LIBRE = 0xFFFFFFFF;

    private const FIN = 0xFFFFFFFE;

    private const SECTOR_DE_FAT = 0xFFFFFFFD;

    private const MAX_REGISTRO = 8224;

    // Registros BIFF8 que se usan.
    private const BOUNDSHEET = 0x0085;

    private const EOF = 0x000A;

    private const SST = 0x00FC;

    private const CONTINUE = 0x003C;

    private const INDEX = 0x020B;

    private const DBCELL = 0x00D7;

    private const FORMULA = 0x0006;

    private const BLANK = 0x0201;

    private const NUMBER = 0x0203;

    private const LABELSST = 0x00FD;

    private const RK = 0x027E;

    private const MULBLANK = 0x00BE;

    private const MULRK = 0x00BD;

    private const RECALCID = 0x01C1;

    /** Celdas de un solo registro que se pueden reemplazar (blanco, número, texto, booleano). */
    private const CELDA_SIMPLE = [0x0201, 0x0203, 0x00FD, 0x027E, 0x0205, 0x0204, 0x00D6];

    /** Si el archivo es una planilla de Excel 97 (.xls / .xlt). */
    public static function esXls(string $contenido): bool
    {
        return str_starts_with($contenido, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1");
    }

    /**
     * @param  array<string, string|int|float|null>  $valores  'D8' => 'INCONEL 625', 'D16' => 4. null o '' no tocan la celda.
     */
    public function llenar(string $contenido, string $hoja, array $valores): string
    {
        $cfb = $this->abrir($contenido);
        $libro = $this->llenarLibro($this->leerStream($cfb), $hoja, $valores);

        return $this->guardarStream($cfb, $libro);
    }

    /**
     * Lo que dice cada celda pedida, para comprobar lo que se escribió:
     * texto, número o null (en blanco o con fórmula).
     *
     * @return array<string, string|float|null>
     */
    public function leer(string $contenido, string $hoja, array $referencias): array
    {
        $libro = $this->leerStream($this->abrir($contenido));
        $registros = $this->registros($libro);
        [$desde, $hasta] = $this->rangoDeHoja($registros, $hoja);
        $textos = $this->textosDelSst($registros);

        $buscadas = [];
        foreach ($referencias as $ref) {
            $buscadas[implode(',', $this->celda($ref))] = $ref;
        }
        $res = array_fill_keys($referencias, null);
        for ($i = $desde; $i <= $hasta; $i++) {
            ['t' => $t, 'd' => $d] = $registros[$i];
            if ($t !== self::NUMBER && $t !== self::LABELSST) {
                continue;
            }
            $u = unpack('vf/vc', $d);
            $ref = $buscadas["{$u['f']},{$u['c']}"] ?? null;
            if ($ref !== null) {
                $res[$ref] = $t === self::NUMBER ? unpack('e', substr($d, 6, 8))[1] : ($textos[unpack('V', substr($d, 6, 4))[1]] ?? null);
            }
        }

        return $res;
    }

    // ---------------------------------------------------------------- el libro (BIFF8)

    private function llenarLibro(string $libro, string $hoja, array $valores): string
    {
        $registros = $this->registros($libro);
        [$desde, $hasta] = $this->rangoDeHoja($registros, $hoja);

        $celdas = [];
        foreach ($valores as $ref => $valor) {
            if ($valor === null || $valor === '') {
                continue;
            }
            $celdas[implode(',', $this->celda($ref))] = ['ref' => $ref, 'valor' => is_string($valor) ? mb_substr(trim($valor), 0, 255) : (float) $valor];
        }

        // Los textos nuevos van al final de la tabla de textos compartidos (SST).
        $sst = $this->buscar($registros, self::SST);
        $unicos = unpack('V', substr($registros[$sst]['d'], 4, 4))[1];
        $nuevos = [];
        foreach ($celdas as &$c) {
            if (is_string($c['valor'])) {
                $c['sst'] = $nuevos[$c['valor']] ??= $unicos + count($nuevos);
            }
        }
        unset($c);

        // La hoja: se reemplazan las celdas pedidas y se parten los MULBLANK/MULRK que las incluyen.
        $salida = [];
        $escritas = [];
        foreach ($registros as $i => $r) {
            $propios = ($i >= $desde && $i <= $hasta) ? $this->reemplazar($r, $celdas, $escritas) : [$r];
            $propios[0]['pos'] = $r['pos'];
            $salida = array_merge($salida, $propios);
        }
        $faltan = array_diff_key($celdas, $escritas);
        if ($faltan !== []) {
            throw new RuntimeException('La planilla no tiene estas celdas: '.implode(', ', array_column($faltan, 'ref')));
        }

        // Los resultados guardados de las fórmulas quedaron viejos: con el motor de cálculo en 0,
        // Excel recalcula todo al abrir (lo mismo que hace Apache POI). Las fórmulas no se tocan.
        foreach ($salida as &$r) {
            if ($r['t'] === self::RECALCID && strlen($r['d']) >= 8) {
                $r['d'] = substr($r['d'], 0, 4).pack('V', 0).substr($r['d'], 8);
            }
        }
        unset($r);

        if ($nuevos !== []) {
            $salida = $this->agregarAlSst($salida, array_map('strval', array_keys($nuevos)), count(array_filter($celdas, fn ($c) => isset($c['sst']))));
        }

        return $this->serializar($salida);
    }

    /** @return list<array{t: int, d: string, pos?: int}> */
    private function reemplazar(array $r, array $celdas, array &$escritas): array
    {
        $t = $r['t'];
        $d = $r['d'];

        if (in_array($t, self::CELDA_SIMPLE, true) || $t === self::FORMULA) {
            $u = unpack('vf/vc/vxf', $d);
            $clave = "{$u['f']},{$u['c']}";
            if (! isset($celdas[$clave])) {
                return [$r];
            }
            if ($t === self::FORMULA) {
                throw new RuntimeException("La celda {$celdas[$clave]['ref']} tiene una fórmula: no se pisa.");
            }
            $escritas[$clave] = true;

            return [$this->celdaNueva($u['f'], $u['c'], $u['xf'], $celdas[$clave])];
        }

        if ($t === self::MULBLANK || $t === self::MULRK) {
            $u = unpack('vf/vdesde', $d);
            $hasta = unpack('v', substr($d, -2))[1];
            $ancho = $t === self::MULBLANK ? 2 : 6;
            $toca = false;
            for ($c = $u['desde']; $c <= $hasta; $c++) {
                $toca = $toca || isset($celdas["{$u['f']},{$c}"]);
            }
            if (! $toca) {
                return [$r];
            }
            // Se parte en celdas sueltas (BLANK / RK), cada una con su formato de siempre.
            $partes = [];
            for ($c = $u['desde']; $c <= $hasta; $c++) {
                $item = substr($d, 4 + ($c - $u['desde']) * $ancho, $ancho);
                $xf = unpack('v', $item)[1];
                $clave = "{$u['f']},{$c}";
                if (isset($celdas[$clave])) {
                    $escritas[$clave] = true;
                    $partes[] = $this->celdaNueva($u['f'], $c, $xf, $celdas[$clave]);
                } elseif ($t === self::MULBLANK) {
                    $partes[] = ['t' => self::BLANK, 'd' => pack('vvv', $u['f'], $c, $xf)];
                } else {
                    $partes[] = ['t' => self::RK, 'd' => pack('vv', $u['f'], $c).$item];
                }
            }

            return $partes;
        }

        return [$r];
    }

    private function celdaNueva(int $fila, int $col, int $xf, array $celda): array
    {
        return is_string($celda['valor'])
            ? ['t' => self::LABELSST, 'd' => pack('vvvV', $fila, $col, $xf, $celda['sst'])]
            : ['t' => self::NUMBER, 'd' => pack('vvv', $fila, $col, $xf).pack('e', $celda['valor'])];
    }

    /** Agrega los textos al final del SST (y sus CONTINUE), sin partir ninguno entre dos registros. */
    private function agregarAlSst(array $salida, array $textos, int $referencias): array
    {
        $sst = $this->buscar($salida, self::SST);
        $ultimo = $sst;
        while (($salida[$ultimo + 1]['t'] ?? null) === self::CONTINUE) {
            $ultimo++;
        }

        $cuentas = unpack('Vtotal/Vunicos', $salida[$sst]['d']);
        $salida[$sst]['d'] = pack('VV', $cuentas['total'] + $referencias, $cuentas['unicos'] + count($textos)).substr($salida[$sst]['d'], 8);

        $agregados = [];
        foreach ($textos as $texto) {
            $bytes = $this->textoBiff($texto);
            if (strlen($salida[$ultimo]['d']) + strlen($bytes) <= self::MAX_REGISTRO && $agregados === []) {
                $salida[$ultimo]['d'] .= $bytes;
            } elseif ($agregados !== [] && strlen(end($agregados)['d']) + strlen($bytes) <= self::MAX_REGISTRO) {
                $agregados[array_key_last($agregados)]['d'] .= $bytes;
            } else {
                $agregados[] = ['t' => self::CONTINUE, 'd' => $bytes];
            }
        }
        array_splice($salida, $ultimo + 1, 0, $agregados);

        return $salida;
    }

    /** XLUnicodeRichExtendedString sin formato: 8 bits si alcanza, si no UTF-16. */
    private function textoBiff(string $texto): string
    {
        $utf16 = mb_convert_encoding($texto, 'UTF-16LE', 'UTF-8');
        $largo = intdiv(strlen($utf16), 2);
        $ancho = preg_match('/[^\x{0000}-\x{00FF}]/u', $texto) ? 1 : 0;

        return pack('vC', $largo, $ancho).($ancho ? $utf16 : mb_convert_encoding($texto, 'ISO-8859-1', 'UTF-8'));
    }

    /**
     * Vuelve a armar el stream y corre los punteros internos: dónde empieza cada
     * hoja (BOUNDSHEET) y los índices de filas (INDEX y DBCELL).
     */
    private function serializar(array $salida): string
    {
        $nuevas = [];
        $pos = 0;
        foreach ($salida as $i => $r) {
            $nuevas[$i] = $pos;
            $pos += 4 + strlen($r['d']);
        }
        $mapa = [];
        foreach ($salida as $i => $r) {
            if (isset($r['pos'])) {
                $mapa[$r['pos']] = $nuevas[$i];
            }
        }
        $a = function (int $viejo) use ($mapa): int {
            if (! isset($mapa[$viejo])) {
                throw new RuntimeException('La planilla tiene un índice interno que no se pudo actualizar.');
            }

            return $mapa[$viejo];
        };

        foreach ($salida as $i => &$r) {
            $d = $r['d'];
            if ($r['t'] === self::BOUNDSHEET) {
                $d = pack('V', $a(unpack('V', $d)[1])).substr($d, 4);
            } elseif ($r['t'] === self::INDEX && isset($r['pos'])) {
                $cab = unpack('Vres/Vdesde/Vhasta/Vxf', $d);
                $n = intdiv(strlen($d) - 16, 4);
                $punteros = $n ? array_map($a, array_values(unpack("V{$n}", substr($d, 16)))) : [];
                $d = pack('VVVV', $cab['res'], $cab['desde'], $cab['hasta'], $cab['xf'] ? $a($cab['xf']) : 0).($n ? pack('V*', ...$punteros) : '');
            } elseif ($r['t'] === self::DBCELL && isset($r['pos'])) {
                // dbRtrw: hacia atrás, hasta la primera fila del bloque. rgdb: cada fila, su primera celda,
                // relativa a la anterior; la primera, relativa al segundo registro ROW (primera fila + 20).
                $viejo = $r['pos'];
                $primeraFila = $viejo - unpack('V', $d)[1];
                $n = intdiv(strlen($d) - 4, 2);
                $rel = $n ? array_values(unpack("v{$n}", substr($d, 4))) : [];
                $absViejo = $primeraFila + 20;
                $absNuevo = $a($primeraFila) + 20;
                $nuevosRel = [];
                foreach ($rel as $delta) {
                    $absViejo += $delta;
                    $destino = $a($absViejo);
                    $nuevosRel[] = $destino - $absNuevo;
                    $absNuevo = $destino;
                }
                foreach ($nuevosRel as $x) {
                    if ($x < 0 || $x > 0xFFFF) {
                        throw new RuntimeException('La planilla tiene demasiados datos en un bloque de filas.');
                    }
                }
                $d = pack('V', $nuevas[$i] - $a($primeraFila)).($n ? pack('v*', ...$nuevosRel) : '');
            }
            $r['d'] = $d;
        }
        unset($r);

        $libro = '';
        foreach ($salida as $r) {
            $libro .= pack('vv', $r['t'], strlen($r['d'])).$r['d'];
        }

        return $libro;
    }

    /** @return list<array{t: int, d: string, pos: int}> */
    private function registros(string $libro): array
    {
        $registros = [];
        $pos = 0;
        $largo = strlen($libro);
        while ($pos + 4 <= $largo) {
            ['t' => $t, 'l' => $l] = unpack('vt/vl', $libro, $pos);
            $registros[] = ['t' => $t, 'd' => substr($libro, $pos + 4, $l), 'pos' => $pos];
            $pos += 4 + $l;
        }

        return $registros;
    }

    /** Índices del primer y último registro de la hoja (del BOF al EOF). */
    private function rangoDeHoja(array $registros, string $hoja): array
    {
        $nombres = [];
        foreach ($registros as $r) {
            if ($r['t'] === self::BOUNDSHEET) {
                $largo = ord($r['d'][6]);
                $nombre = ord($r['d'][7]) & 1
                    ? mb_convert_encoding(substr($r['d'], 8, $largo * 2), 'UTF-8', 'UTF-16LE')
                    : mb_convert_encoding(substr($r['d'], 8, $largo), 'UTF-8', 'ISO-8859-1');
                $nombres[$nombre] = unpack('V', $r['d'])[1];
            }
        }
        if (! isset($nombres[$hoja])) {
            throw new RuntimeException("La planilla no tiene la hoja «{$hoja}».");
        }
        $desde = null;
        foreach ($registros as $i => $r) {
            if ($r['pos'] === $nombres[$hoja]) {
                $desde = $i;
            }
            if ($desde !== null && $r['t'] === self::EOF) {
                return [$desde, $i];
            }
        }

        throw new RuntimeException("La hoja «{$hoja}» está incompleta.");
    }

    private function buscar(array $registros, int $tipo): int
    {
        foreach ($registros as $i => $r) {
            if ($r['t'] === $tipo) {
                return $i;
            }
        }

        throw new RuntimeException('La planilla no tiene tabla de textos.');
    }

    /** Los textos del SST, para leer (incluye textos partidos entre registros, con formato y extendidos). */
    private function textosDelSst(array $registros): array
    {
        $i = $this->buscar($registros, self::SST);
        $partes = [substr($registros[$i]['d'], 8)];
        while (($registros[++$i]['t'] ?? null) === self::CONTINUE) {
            $partes[] = $registros[$i]['d'];
        }
        $parte = 0;
        $p = 0;
        $crudo = function (int $n) use ($partes, &$parte, &$p): string {
            $s = '';
            while (strlen($s) < $n) {
                if ($p >= strlen($partes[$parte])) {
                    if (! isset($partes[$parte + 1])) {
                        break;
                    }
                    $parte++;
                    $p = 0;
                }
                $toma = substr($partes[$parte], $p, $n - strlen($s));
                $p += strlen($toma);
                $s .= $toma;
            }

            return $s;
        };

        $textos = [];
        while ($p < strlen($partes[$parte]) || isset($partes[$parte + 1])) {
            $cab = unpack('vlargo/Cflags', $crudo(3));
            $runs = $cab['flags'] & 8 ? unpack('v', $crudo(2))[1] : 0;
            $ext = $cab['flags'] & 4 ? unpack('V', $crudo(4))[1] : 0;
            $ancho = $cab['flags'] & 1;
            $texto = '';
            for ($faltan = $cab['largo']; $faltan > 0;) {
                if ($p >= strlen($partes[$parte])) { // sigue en el CONTINUE, con su propio byte de ancho
                    $parte++;
                    $ancho = ord($partes[$parte][0]) & 1;
                    $p = 1;
                }
                $caben = min($faltan, intdiv(strlen($partes[$parte]) - $p, $ancho + 1));
                $trozo = substr($partes[$parte], $p, $caben * ($ancho + 1));
                $p += strlen($trozo);
                $texto .= mb_convert_encoding($trozo, 'UTF-8', $ancho ? 'UTF-16LE' : 'ISO-8859-1');
                $faltan -= $caben;
            }
            $crudo($runs * 4 + $ext);
            $textos[] = $texto;
        }

        return $textos;
    }

    /** 'D8' -> [7, 3] (fila y columna desde cero). */
    private function celda(string $ref): array
    {
        if (! preg_match('/^([A-Z]{1,2})(\d+)$/', strtoupper($ref), $m)) {
            throw new RuntimeException("Celda inválida: {$ref}");
        }
        $col = 0;
        foreach (str_split($m[1]) as $letra) {
            $col = $col * 26 + (ord($letra) - 64);
        }

        return [(int) $m[2] - 1, $col - 1];
    }

    // ---------------------------------------------------------------- el contenedor (CFB)

    private function abrir(string $c): array
    {
        if (strlen($c) < 1024 || ! self::esXls($c)) {
            throw new RuntimeException('No es una planilla de Excel 97 (.xls o .xlt).');
        }
        $ss = 1 << unpack('v', substr($c, 0x1E, 2))[1];
        $h = unpack('VnFat/Vdir/Vtrans/Vcorte/VminiFat/VnMini/Vdifat/VnDifat', substr($c, 0x2C, 32));

        $difat = array_values(unpack('V109', substr($c, 0x4C, 436)));
        $sig = $h['difat'];
        for ($i = 0; $i < $h['nDifat'] && $sig < self::FIN; $i++) {
            $e = array_values(unpack('V'.($ss / 4), $this->sector($c, $sig, $ss)));
            $sig = array_pop($e);
            $difat = array_merge($difat, $e);
        }
        if ($h['nFat'] > 109) {
            // shortcut: más de 109 sectores de FAT (planillas de más de 7 MB); la de costeo pesa 200 KB.
            throw new RuntimeException('La planilla es demasiado grande para llenarla.');
        }
        $sectoresFat = array_slice($difat, 0, $h['nFat']);
        $fat = [];
        foreach ($sectoresFat as $s) {
            array_push($fat, ...array_values(unpack('V'.($ss / 4), $this->sector($c, $s, $ss))));
        }

        // El directorio: se busca el stream del libro.
        $entrada = null;
        foreach ($this->cadena($fat, $h['dir']) as $s) {
            for ($k = 0; $k < $ss / 128; $k++) {
                $off = ($s + 1) * $ss + $k * 128;
                $largoNombre = unpack('v', substr($c, $off + 0x40, 2))[1];
                $nombre = mb_convert_encoding(substr($c, $off, max(0, $largoNombre - 2)), 'UTF-8', 'UTF-16LE');
                if ($nombre === 'Workbook' && ord($c[$off + 0x42]) === 2) {
                    $entrada = ['off' => $off, 'inicio' => unpack('V', substr($c, $off + 0x74, 4))[1], 'largo' => unpack('V', substr($c, $off + 0x78, 4))[1]];
                }
            }
        }
        if ($entrada === null) {
            throw new RuntimeException('La planilla no tiene libro de Excel 97 (puede ser de Excel 5 o anterior).');
        }
        if ($entrada['largo'] < $h['corte']) {
            // shortcut: un libro de menos de 4 KB vive en el mini stream; una planilla real nunca es tan chica.
            throw new RuntimeException('La planilla es demasiado chica para ser la de costeo.');
        }

        return ['c' => $c, 'ss' => $ss, 'fat' => $fat, 'sectoresFat' => $sectoresFat, 'entrada' => $entrada];
    }

    private function leerStream(array $cfb): string
    {
        $datos = '';
        foreach ($this->cadena($cfb['fat'], $cfb['entrada']['inicio']) as $s) {
            $datos .= $this->sector($cfb['c'], $s, $cfb['ss']);
        }

        return substr($datos, 0, $cfb['entrada']['largo']);
    }

    /** Escribe el libro en sus mismos sectores; si creció, toma sectores libres o agrega al final. */
    private function guardarStream(array $cfb, string $libro): string
    {
        ['c' => $c, 'ss' => $ss, 'fat' => $fat, 'sectoresFat' => $sectoresFat] = $cfb;
        $porSector = $ss / 4;
        $cadena = $this->cadena($fat, $cfb['entrada']['inicio']);
        $necesarios = (int) ceil(strlen($libro) / $ss);
        $c = str_pad($c, (int) ceil(strlen($c) / $ss) * $ss, "\0"); // el último sector, completo
        $enArchivo = intdiv(strlen($c), $ss) - 1;

        while (count($cadena) < $necesarios) {
            $libre = array_search(self::LIBRE, $fat, true);
            if ($libre === false) {
                // Hace falta otro sector de FAT: va al final y se anota en la cabecera.
                if (count($sectoresFat) >= 109) {
                    // shortcut: más de 109 sectores de FAT (planillas de más de 7 MB); no pasa con la de costeo.
                    throw new RuntimeException('La planilla es demasiado grande para llenarla.');
                }
                $nuevo = count($fat);
                array_push($fat, ...array_fill(0, $porSector, self::LIBRE));
                $fat[$nuevo] = self::SECTOR_DE_FAT;
                $sectoresFat[] = $nuevo;

                continue;
            }
            $fat[$libre] = self::FIN;
            $cadena[] = $libre;
        }
        foreach (array_slice($cadena, $necesarios) as $sobra) {
            $fat[$sobra] = self::LIBRE;
        }
        $cadena = array_slice($cadena, 0, $necesarios);
        foreach ($cadena as $k => $s) {
            $fat[$s] = $cadena[$k + 1] ?? self::FIN;
        }

        $ultimo = max(max($cadena), max($sectoresFat));
        if ($ultimo >= $enArchivo) {
            $c .= str_repeat("\0", ($ultimo + 1 - $enArchivo) * $ss);
        }
        $escribir = function (int $s, string $datos) use (&$c, $ss) {
            $c = substr_replace($c, str_pad($datos, $ss, "\0"), ($s + 1) * $ss, $ss);
        };
        foreach ($cadena as $k => $s) {
            $escribir($s, substr($libro, $k * $ss, $ss));
        }
        foreach ($sectoresFat as $k => $s) {
            $escribir($s, pack('V*', ...array_slice($fat, $k * $porSector, $porSector)));
        }

        // Cabecera (cantidad de sectores de FAT y la lista) y el largo del libro en el directorio.
        $c = substr_replace($c, pack('V', count($sectoresFat)), 0x2C, 4);
        $c = substr_replace($c, pack('V*', ...array_pad($sectoresFat, 109, self::LIBRE)), 0x4C, 436);
        $c = substr_replace($c, pack('VV', strlen($libro), 0), $cfb['entrada']['off'] + 0x78, 8);

        return $c;
    }

    private function cadena(array $fat, int $inicio): array
    {
        $cadena = [];
        for ($s = $inicio; $s < self::SECTOR_DE_FAT; $s = $fat[$s] ?? self::FIN) {
            if (count($cadena) > count($fat)) {
                throw new RuntimeException('La planilla está dañada.');
            }
            $cadena[] = $s;
        }

        return $cadena;
    }

    private function sector(string $c, int $s, int $ss): string
    {
        return substr($c, ($s + 1) * $ss, $ss);
    }
}
