<?php

namespace Tests\Feature;

use App\Models\Material;
use App\Services\LectorDeSolicitud;
use Database\Seeders\CalculadoraSeeder;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lo que Roberto mando el 16-12-2026: "la IA no carga material".
 *
 * 1) "SUPER DUPLEX 2507 S32750" empataba con "Acero Duplex Super" y las barras
 *    quedaban sin material, como "distinto a lo que pidio".
 * 2) "Aluminio 5052 H32": el catalogo tiene la aleacion sin el temple.
 * 3) "Longitud: 1.000 mm" se leia como un milimetro.
 */
class LectorMaterialTempleYMilesTest extends TestCase
{
    use RefreshDatabase;

    private LectorDeSolicitud $lector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogosSeeder::class);
        $this->seed(CalculadoraSeeder::class);

        foreach (['Acero Duplex S32750 2507', 'Acero Duplex Super', 'Aluminio 5052', 'Aluminio 6061 T6', 'Hastelloy B-3'] as $nombre) {
            Material::firstOrCreate(['nombre' => $nombre], ['activo' => true]);
        }

        $this->lector = new LectorDeSolicitud();
    }

    private function lineas(string $texto): array
    {
        return $this->lector->interpretar($texto)['lineas'];
    }

    public function test_super_duplex_con_el_grado_carga_el_material_en_cada_barra(): void
    {
        $l = $this->lineas("SUPER DUPLEX 2507 S32750\n\nBARRA  RED MZA Ø 25,4  = Un tramo de 0,5 Metro.\nBARRA  RED MZA Ø 63,5 = Un tramo de 1 Metro.");

        $this->assertCount(2, $l);
        foreach ($l as $linea) {
            $this->assertSame('Acero Duplex S32750 2507', $linea['material']);
            $this->assertTrue($linea['igual_a_lo_pedido']);
            $this->assertEquals(1, $linea['cantidad']);
        }
        $this->assertEquals(500, $l[0]['largo_mm']);
        $this->assertEquals(1000, $l[1]['largo_mm']);
    }

    public function test_super_duplex_sin_grado_sigue_siendo_el_duplex_super(): void
    {
        $l = $this->lineas("SUPER DUPLEX\nBARRA Ø 25,4 x 500 mm 1 unidad");

        $this->assertSame('Acero Duplex Super', $l[0]['material']);
    }

    public function test_aleacion_con_temple_que_el_catalogo_no_tiene_carga_la_aleacion(): void
    {
        $l = $this->lineas(
            "0001 Chapa de aluminio 6061 T6 - Espesor 1mm, dimensiones 1220x3660mm. 2 Cada Uno\n".
            "0004 Chapa de aluminio 5052 H32 - Espesor 2mm, dimensiones 1220x3660mm. 2 Cada Uno"
        );

        // El temple que esta en el catalogo se respeta.
        $this->assertSame('Aluminio 6061 T6', $l[0]['material']);
        $this->assertNull($l[0]['caracteristicas']);
        // El que no esta: la aleacion, y el temple a caracteristicas.
        $this->assertSame('Aluminio 5052', $l[1]['material']);
        $this->assertSame('H32', $l[1]['caracteristicas']);
        $this->assertTrue($l[1]['igual_a_lo_pedido']);
        $this->assertEquals(2, $l[1]['espesor_mm']);
    }

    public function test_formato_con_vinetas_y_mil_con_punto_de_miles(): void
    {
        $l = $this->lineas('• Material: Hastelloy B3 • Formato: Barra maciza • Diámetro: Ø 50 mm • Longitud: 1.000 mm • Cantidad: 1 unidad');

        $this->assertCount(1, $l);
        $this->assertSame('Hastelloy B-3', $l[0]['material']);
        $this->assertEquals(50, $l[0]['diametro_mm']);
        $this->assertEquals(1000, $l[0]['largo_mm']);
        $this->assertEquals(1, $l[0]['cantidad']);
    }

    public function test_en_metros_el_punto_sigue_siendo_decimal(): void
    {
        $l = $this->lineas('BARRA Ø 20 largo 2.500 m 1 unidad');

        $this->assertEquals(2500, $l[0]['largo_mm']);
    }
}
