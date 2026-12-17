<?php

namespace Tests\Feature;

use App\Services\PlanillaXls;
use RuntimeException;
use Tests\TestCase;

/**
 * Llenar la planilla de Excel 97 sin tocar el resto. La de la prueba es
 * ficticia (hecha con LibreOffice): misma hoja «Principal», artículos de la D a
 * la AL, celdas con formato y fórmulas que dependen de ellas.
 */
class PlanillaXlsTest extends TestCase
{
    private function plantilla(): string
    {
        return file_get_contents(base_path('tests/Fixtures/costeo/costeo-ejemplo.xls'));
    }

    public function test_llena_las_celdas_y_lee_lo_escrito(): void
    {
        $xls = new PlanillaXls;
        $valores = ['B2' => 46372, 'B3' => 'Aceros Ejemplo SRL', 'D8' => 'INCONEL 625', 'D10' => 'Ø2" × 19,7 ft (Ø50 × 6.000 mm)',
            'D16' => 4, 'D17' => 'Kilogramo', 'D18' => 1185.5, 'AL8' => 'ÚLTIMO ARTÍCULO €', 'AL25' => 2.5];

        $lleno = $xls->llenar($this->plantilla(), 'Principal', $valores);

        $this->assertTrue(PlanillaXls::esXls($lleno));
        $this->assertEquals($valores, $xls->leer($lleno, 'Principal', array_keys($valores)));
        // Lo que no se pidió queda como estaba: la unidad de ejemplo de la columna E y la celda vacía.
        $this->assertSame(['E17' => 'c/u', 'E8' => null], $xls->leer($lleno, 'Principal', ['E17', 'E8']));
        // Se puede volver a llenar lo ya llenado.
        $otra = $xls->llenar($lleno, 'Principal', ['D8' => 'TITANIO GR 2', 'E8' => 'MONEL 400']);
        $this->assertSame(['D8' => 'TITANIO GR 2', 'E8' => 'MONEL 400', 'D18' => 1185.5], $xls->leer($otra, 'Principal', ['D8', 'E8', 'D18']));
    }

    public function test_nunca_pisa_una_formula(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('D20 tiene una fórmula');

        (new PlanillaXls)->llenar($this->plantilla(), 'Principal', ['D8' => 'x', 'D20' => 5]);
    }

    public function test_avisa_lo_que_no_esta(): void
    {
        $xls = new PlanillaXls;

        try {
            $xls->llenar($this->plantilla(), 'Otra hoja', ['D8' => 'x']);
            $this->fail('Tenía que avisar que no está la hoja');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no tiene la hoja', $e->getMessage());
        }

        try {
            $xls->llenar($this->plantilla(), 'Principal', ['Z90' => 'x']);
            $this->fail('Tenía que avisar que no está la celda');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Z90', $e->getMessage());
        }

        $this->expectExceptionMessage('Excel 97');
        $xls->llenar('no es una planilla', 'Principal', ['D8' => 'x']);
    }
}
