<?php

namespace App\Services;

use App\Models\Material;
use App\Models\MaterialAlias;
use App\Services\Buscador\Texto;

/**
 * El material del catalogo que nombra un texto libre ("aisi 420" -> Acero AISI
 * 420; "barras de monel" -> Monel).
 *
 * Es resolucion de BUSQUEDA, a proposito mas decidida que la del cotizador
 * (LectorDeSolicitud), que ante la duda no elige ninguno para no cargar un
 * material equivocado en una cotizacion que sale al cliente. Aca solo se busca
 * en el historial: un parecido de mas no cuesta nada, uno de menos deja al
 * vendedor sin el antecedente.
 *
 * Elige, en este orden: el que se llama igual; si no, el nombre o alias mas
 * corto que contenga lo escrito como palabras enteras ("aisi 420" entra en
 * "Acero AISI 420" pero no en "Acero AISI 420B"). Y nada mas: a proposito no
 * cae a un generico ("Acero ASTM A276 420" NO se resuelve a "Acero" a secas,
 * que mezclaria cualquier acero; eso lo mapea la IA, que sabe que ASTM A276
 * 420 es AISI 420). La comparacion es sin tildes ni mayusculas.
 */
class ResolverDeMaterial implements ResuelveMaterial
{
    /** @var list<array{id: int, norm: string}>|null nombres y alias, ya normalizados */
    private ?array $opciones = null;

    public function id(?string $texto): ?int
    {
        $buscado = Texto::normalizar((string) $texto);

        if ($buscado === '') {
            return null;
        }

        return self::elegir($this->opciones(), $buscado);
    }

    /**
     * La eleccion, pura, sobre un texto ya normalizado: el que se llama igual;
     * si no, el nombre/alias mas corto que lo contiene como palabras enteras.
     * Expuesta para probarla sin base.
     *
     * @param  list<array{id: int, norm: string}>  $opciones
     */
    public static function elegir(array $opciones, string $buscado): ?int
    {
        foreach ($opciones as $o) {
            if ($o['norm'] === $buscado) {
                return $o['id'];
            }
        }

        $contienen = array_filter($opciones, fn ($o) => str_contains(" {$o['norm']} ", " {$buscado} "));
        if ($contienen !== []) {
            usort($contienen, fn ($a, $b) => mb_strlen($a['norm']) <=> mb_strlen($b['norm']) ?: strcmp($a['norm'], $b['norm']));

            return $contienen[0]['id'];
        }

        return null;
    }

    /** @return list<array{id: int, norm: string}> */
    private function opciones(): array
    {
        if ($this->opciones !== null) {
            return $this->opciones;
        }

        $pares = [];

        foreach (Material::queSeUsan()->pluck('nombre', 'id') as $id => $nombre) {
            $norm = Texto::normalizar((string) $nombre);
            if ($norm !== '') {
                $pares[] = ['id' => (int) $id, 'norm' => $norm];
            }
        }

        foreach (
            MaterialAlias::query()
                ->join('materiales', 'materiales.id', '=', 'material_alias.material_id')
                ->where('materiales.activo', true)
                ->whereNotIn('materiales.id', Material::idsQueNoSeUsan())
                ->get(['material_alias.alias', 'material_alias.material_id']) as $a
        ) {
            $norm = Texto::normalizar((string) $a->alias);
            if (mb_strlen($norm) >= 2) {
                $pares[] = ['id' => (int) $a->material_id, 'norm' => $norm];
            }
        }

        return $this->opciones = $pares;
    }
}
