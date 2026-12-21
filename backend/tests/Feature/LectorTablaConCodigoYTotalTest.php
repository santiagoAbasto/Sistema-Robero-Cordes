<?php

namespace Tests\Feature;

use App\Models\Material;
use App\Services\LectorDeSolicitud;
use Database\Seeders\CalculadoraSeeder;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pedido del 21-12-2026: una tabla "CODIGO | DESCRIPCION | TOTAL (metros)".
 * Sin reconocer los títulos se leía renglón por renglón y el código del
 * artículo (100748) quedaba como cantidad, en unidades.
 */
class LectorTablaConCodigoYTotalTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_codigo_es_el_item_y_el_total_en_metros_es_la_cantidad(): void
    {
        $this->seed(CatalogosSeeder::class);
        $this->seed(CalculadoraSeeder::class);
        Material::firstOrCreate(['nombre' => 'Acero Duplex S32205'], ['activo' => true]);

        $l = (new LectorDeSolicitud())->interpretar(
            "Solicito presupuesto por estas barras\n \n".
            "CODIGO\tDESCRIPCION\tTOTAL (metros)\n".
            "100748\tBARRA Ø25.4mm DUPLEX S32205\t23\n".
            "100749\tBARRA Ø50,8mm DUPLEX S32205\t21\n".
            "102126\tBARRA Ø85MM DUPLEX S32205\t1,5\n"
        )['lineas'];

        $this->assertCount(3, $l);
        $this->assertSame(['100748', '100749', '102126'], array_column($l, 'item_cliente'));
        $this->assertEquals([23, 21, 1.5], array_column($l, 'cantidad'));
        $this->assertSame(['MT', 'MT', 'MT'], array_column($l, 'unidad'));
        $this->assertEquals([25.4, 50.8, 85], array_column($l, 'diametro_mm'));
        $this->assertSame('Acero Duplex S32205', $l[0]['material']);
    }

    public function test_el_titulo_partido_en_dos_renglones_y_las_celdas_de_a_una(): void
    {
        $this->seed(CatalogosSeeder::class);
        $this->seed(CalculadoraSeeder::class);

        // Copiado del mail: una celda por renglón y "TOTAL" con "(metros)" abajo.
        $l = (new LectorDeSolicitud())->interpretar(
            "Buen día\nCODIGO\nDESCRIPCION\nTOTAL\n(metros)\n".
            "100748\nBARRA Ø25.4mm DUPLEX S32205\n23\n102286\nBARRA Ø30mm DUPLEX S32205\n1,2\n\nSaludos,\nTel: +54 11 0000 0000\n"
        )['lineas'];

        $this->assertSame(['100748', '102286'], array_column($l, 'item_cliente'));
        $this->assertEquals([23, 1.2], array_column($l, 'cantidad'));
        $this->assertSame(['MT', 'MT'], array_column($l, 'unidad'));
    }

    public function test_total_sin_unidad_no_es_un_titulo(): void
    {
        $this->seed(CatalogosSeeder::class);
        $this->seed(CalculadoraSeeder::class);

        // "Total" a secas puede ser un importe: no se toma como la cantidad.
        $l = (new LectorDeSolicitud())->interpretar("ITEM\tDESCRIPCION\tCANTIDAD\tTOTAL\n1\tBARRA Ø 20 mm x 1000 mm\t3\t150\n")['lineas'];

        $this->assertEquals(3, $l[0]['cantidad']);
    }
}
