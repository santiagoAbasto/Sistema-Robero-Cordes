<?php

namespace Tests\Unit;

use App\Services\BuscadorDeAntecedentes;
use PHPUnit\Framework\TestCase;

/**
 * La logica de parecido y de orden, sin base. La parte SQL se valida contra el
 * historial real; aca van las reglas que es facil romper sin darse cuenta.
 */
class BuscadorDeAntecedentesTest extends TestCase
{
    private BuscadorDeAntecedentes $motor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->motor = new BuscadorDeAntecedentes(tolerancia: 0.05);
    }

    public function test_coincide_dentro_de_la_tolerancia(): void
    {
        $pedido = ['diametro_mm' => 10.0];

        $this->assertTrue($this->motor->coincide($pedido, ['diametro_mm' => 10.0]));
        $this->assertTrue($this->motor->coincide($pedido, ['diametro_mm' => 10.5]));  // +5% justo
        $this->assertTrue($this->motor->coincide($pedido, ['diametro_mm' => 9.5]));    // -5% justo
        $this->assertFalse($this->motor->coincide($pedido, ['diametro_mm' => 10.6]));  // pasado
        $this->assertFalse($this->motor->coincide($pedido, ['diametro_mm' => 9.4]));
    }

    public function test_coincide_exige_todas_las_medidas_del_pedido(): void
    {
        $pedido = ['diametro_mm' => 10.0, 'espesor_mm' => 2.0];

        // El diametro entra pero el espesor no: no es la misma pieza.
        $this->assertFalse($this->motor->coincide($pedido, ['diametro_mm' => 10.0, 'espesor_mm' => 3.0]));
        $this->assertTrue($this->motor->coincide($pedido, ['diametro_mm' => 10.0, 'espesor_mm' => 2.05]));
    }

    public function test_el_largo_no_entra_en_el_parecido(): void
    {
        // Misma seccion, largo muy distinto: igual coincide (se corta a medida).
        $pedido = ['diametro_mm' => 10.0, 'largo_mm' => 1000.0];

        $this->assertTrue($this->motor->coincide($pedido, ['diametro_mm' => 10.0, 'largo_mm' => 3000.0]));
    }

    public function test_sin_medidas_coincide_por_material_y_forma(): void
    {
        // Un pedido sin medidas ya quedo filtrado por material+forma en la SQL.
        $this->assertTrue($this->motor->coincide([], ['diametro_mm' => 50.0]));
    }

    public function test_cercania_baja_con_la_diferencia(): void
    {
        $pedido = ['diametro_mm' => 10.0];

        $this->assertSame(1.0, $this->motor->cercania($pedido, ['diametro_mm' => 10.0]));
        $this->assertEqualsWithDelta(0.95, $this->motor->cercania($pedido, ['diametro_mm' => 10.5]), 0.0001);
        $this->assertEqualsWithDelta(0.95, $this->motor->cercania($pedido, ['diametro_mm' => 9.5]), 0.0001);
    }

    public function test_ordena_primero_por_cobertura_despues_por_estado(): void
    {
        $cubreDos = BuscadorDeAntecedentes::claveDeOrden(2, 'Borrador', 0.80, 1000);
        $cubreUnoVendida = BuscadorDeAntecedentes::claveDeOrden(1, 'Vendida', 1.00, 9999);

        // Cubrir mas renglones gana aunque la otra sea una venta perfecta.
        $this->assertGreaterThan($cubreUnoVendida, $cubreDos);
    }

    public function test_a_igual_cobertura_gana_la_vendida_y_luego_la_reciente(): void
    {
        $vendida = BuscadorDeAntecedentes::claveDeOrden(1, 'Vendida', 0.90, 1000);
        $borrador = BuscadorDeAntecedentes::claveDeOrden(1, 'Borrador', 0.90, 9999);
        $this->assertGreaterThan($borrador, $vendida);

        $nueva = BuscadorDeAntecedentes::claveDeOrden(1, 'Confirmada', 0.90, 2000);
        $vieja = BuscadorDeAntecedentes::claveDeOrden(1, 'Confirmada', 0.90, 1000);
        $this->assertGreaterThan($vieja, $nueva);
    }

    public function test_el_texto_nombra_la_medida_entera_no_un_pedazo(): void
    {
        $t = 'TUNGSTENO ALAMBRE TRENZADO 0.76 MM X 3, P/KG';
        $this->assertTrue(BuscadorDeAntecedentes::textoNombraMedida($t, 0.76));
        $this->assertTrue(BuscadorDeAntecedentes::textoNombraMedida($t, 3));
        $this->assertTrue(BuscadorDeAntecedentes::textoNombraMedida('alambre 0,76 x 3', 0.76));
        $this->assertFalse(BuscadorDeAntecedentes::textoNombraMedida($t, 7.6));
        $this->assertFalse(BuscadorDeAntecedentes::textoNombraMedida($t, 0.7));
        $this->assertFalse(BuscadorDeAntecedentes::textoNombraMedida('alambre 30 x 2', 3));
    }
}
