<?php

namespace Tests\Unit;

use App\Services\ResolverDeMaterial;
use PHPUnit\Framework\TestCase;

/**
 * La eleccion del material, sin base. El cargado del catalogo se valida contra
 * los datos reales; aca va la regla de desempate, que es la que importa.
 */
class ResolverDeMaterialTest extends TestCase
{
    /** @var list<array{id:int,norm:string}> un catalogo de juguete con el lio del 420 */
    private array $catalogo = [
        ['id' => 16, 'norm' => 'acero aisi 420'],
        ['id' => 469, 'norm' => 'acero aisi 420b'],
        ['id' => 1154, 'norm' => 'acero aisi 420c'],
        ['id' => 584, 'norm' => 'acero 420 fse'],
        ['id' => 17, 'norm' => 'acero'],
        ['id' => 3, 'norm' => 'monel'],
    ];

    public function test_elige_el_grado_exacto_entre_variantes(): void
    {
        // "aisi 420" entra en "acero aisi 420" pero no en "...420b"/"...420c".
        $this->assertSame(16, ResolverDeMaterial::elegir($this->catalogo, 'aisi 420'));
    }

    public function test_un_nombre_que_se_llama_igual_gana(): void
    {
        $this->assertSame(3, ResolverDeMaterial::elegir($this->catalogo, 'monel'));
        $this->assertSame(17, ResolverDeMaterial::elegir($this->catalogo, 'acero'));
    }

    public function test_el_grado_especifico_cae_en_su_propia_variante(): void
    {
        $this->assertSame(1154, ResolverDeMaterial::elegir($this->catalogo, 'aisi 420c'));
    }

    public function test_no_cae_a_un_generico_ni_inventa(): void
    {
        // "astm a276 420" no se llama ni contiene a ninguno como palabra entera:
        // NO debe caer a "acero" a secas.
        $this->assertNull(ResolverDeMaterial::elegir($this->catalogo, 'astm a276 420'));
        $this->assertNull(ResolverDeMaterial::elegir($this->catalogo, 'nada que ver'));
    }

    public function test_prefiere_el_mas_corto_cuando_varios_contienen(): void
    {
        $opciones = [
            ['id' => 1, 'norm' => 'titanio grado 2 recocido'],
            ['id' => 2, 'norm' => 'titanio grado 2'],
        ];
        $this->assertSame(2, ResolverDeMaterial::elegir($opciones, 'titanio grado 2'));
    }
}
