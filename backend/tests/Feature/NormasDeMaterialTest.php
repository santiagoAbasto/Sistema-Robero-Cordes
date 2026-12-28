<?php

namespace Tests\Feature;

use App\Models\Material;
use App\Models\User;
use App\Services\NormasDeMaterial;
use Database\Seeders\CalculadoraSeeder;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Una norma sola no dice el material (Roberto, 28-12-2026): "ASME SA-790" es
 * caño dúplex de cualquier grado, así que se avisa qué pedirle al cliente. Con
 * el grado sí: A182 F60 es UNS S32205, el dúplex 2205.
 */
class NormasDeMaterialTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_norma_sin_grado_falta_y_con_grado_alcanza(): void
    {
        $caño = NormasDeMaterial::revisar('1 Cañería sin costura ASME SA-790, solubilizada, 5" Sch 10S. 1 tramo de 3 m');
        $this->assertTrue($caño['falta']);
        $this->assertSame('ASME SA-790', $caño['texto']);
        $this->assertStringContainsString('S32205 (2205)', $caño['pedir']);

        $this->assertTrue(NormasDeMaterial::revisar('Chapa ASME SA-240, espesor 4 mm')['falta']);
        $this->assertTrue(NormasDeMaterial::revisar('Reducción concéntrica ASME SA-815, 6" × 5", Sch 10S. WP-S sin costura')['falta']);

        $brida = NormasDeMaterial::revisar('Brida WN RF, ASME SA-182 Gr. F60, 6", Class 300, ASME B16.5');
        $this->assertFalse($brida['falta']);
        $this->assertSame('S32205', $brida['grado']);
        $this->assertSame('2205', $brida['comun']);

        $this->assertSame('S32750', NormasDeMaterial::revisar('Caño ASTM A790 UNS S32750 2"')['grado']);
        $this->assertSame('316L', NormasDeMaterial::revisar('Chapa ASTM A240 TP 316L 3 mm')['grado']);

        // Sin norma de material (B16.5 es de medidas) no hay nada que avisar.
        $this->assertNull(NormasDeMaterial::revisar('4 unid AISI 304 13mm x 1m x 2m'));
        $this->assertNull(NormasDeMaterial::revisar('Brida ASME B16.5 6"'));
    }

    public function test_la_lectura_arranca_igual_avisa_la_norma_y_el_f60_es_2205(): void
    {
        $this->seed(CatalogosSeeder::class);
        $this->seed(CalculadoraSeeder::class);
        Sanctum::actingAs(User::factory()->create(['role' => 'Administrador']));
        config(['services.openai.key' => null, 'services.anthropic.key' => null]);
        Material::create(['nombre' => 'Duplex 2205 NO USAR', 'activo' => true]);

        $lineas = $this->postJson('/api/consultas/interpretar', ['texto' => "Cotizar:\n"
            ."1 Cañería sin costura ASME SA-790, solubilizada, 5\" Sch 10S. 1 tramo de 3 m\n"
            ."4 Brida WN RF, ASME SA-182 Gr. F60, 6\", Class 300, ASME B16.5. 2 unidades\n"
            ."9 4 unid AISI 304 13mm x 1m x 2m"])->assertOk()->json('lineas');

        $this->assertCount(3, $lineas);
        // Ninguna sale «Distinto a lo que pidió»: eso lo decide el equipo.
        $this->assertSame([true, true, true], array_column($lineas, 'igual_a_lo_pedido'));
        $this->assertTrue($lineas[0]['norma']['falta']);
        $this->assertFalse($lineas[1]['norma']['falta']);
        $this->assertSame('DUPLEX 2205', $lineas[1]['material']);
        $this->assertArrayNotHasKey('norma', $lineas[2]);
    }
}
