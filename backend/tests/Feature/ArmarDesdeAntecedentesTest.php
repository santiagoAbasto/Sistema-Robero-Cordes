<?php

namespace Tests\Feature;

use App\Models\Consulta;
use App\Models\Empresa;
use App\Models\Moneda;
use App\Models\User;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Antecedentes: elegir lineas de una o varias cotizaciones viejas y armar con
 * ellas un borrador para otra empresa. Las viejas no se tocan, y un precio en
 * otra moneda no entra (sumaria dolares con pesos).
 */
class ArmarDesdeAntecedentesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosSeeder::class);
        Sanctum::actingAs(User::factory()->create());
    }

    /** Una cotizacion vieja con sus lineas; devuelve los ids de las lineas. */
    private function cotizacionVieja(string $empresa, int $monedaId, array $lineas): array
    {
        $r = $this->postJson('/api/empresas/'.Empresa::create(['nombre' => $empresa])->id.'/consultas', [
            'tipo' => 'Cotizacion',
            'fecha' => now()->toDateString(),
            'moneda_id' => $monedaId,
            'lineas' => $lineas,
        ])->assertCreated();

        return Consulta::find($r->json('data.id'))->lineas()->orderBy('orden')->pluck('id')->all();
    }

    public function test_arma_un_borrador_con_lineas_de_varias_cotizaciones(): void
    {
        [$dolar, $peso] = Moneda::orderBy('id')->take(2)->pluck('id')->all();
        $a = $this->cotizacionVieja('Aceros Ejemplo SRL', $dolar, [
            ['descripcion' => 'Barra Inconel 625 Ø50', 'cantidad' => 4, 'precio_unitario' => 1240],
            ['descripcion' => 'Chapa titanio 3 x 1000 x 2000', 'cantidad' => 2, 'precio_unitario' => 2850],
        ]);
        $b = $this->cotizacionVieja('Metales Uno SRL', $peso, [
            ['descripcion' => 'Alambre Kanthal Ø5', 'cantidad' => 15, 'precio_unitario' => 165],
        ]);
        $cliente = Empresa::create(['nombre' => 'Cliente Ejemplo SRL']);

        $r = $this->postJson('/api/antecedentes/armar', [
            'empresa_id' => $cliente->id,
            'lineas' => [$a[1], $b[0]],
            'solicitud_texto' => 'Necesito chapa de titanio y alambre Kanthal',
        ])->assertCreated()->assertJsonPath('sin_precio', 1);

        $nueva = Consulta::with('lineas')->find($r->json('consulta_id'));
        $this->assertSame($cliente->id, $nueva->empresa_id);
        $this->assertSame('Borrador', $nueva->estado);
        $this->assertSame($dolar, $nueva->moneda_id);
        $this->assertSame('Necesito chapa de titanio y alambre Kanthal', $nueva->solicitud_texto);
        $this->assertSame(
            ['Chapa titanio 3 x 1000 x 2000', 'Alambre Kanthal Ø5'],
            $nueva->lineas->sortBy('orden')->pluck('descripcion')->all(),
        );
        // El de pesos queda sin precio; el de la misma moneda, con el de antes.
        $this->assertEquals(2850, $nueva->lineas->firstWhere('orden', 1)->precio_unitario);
        $this->assertNull($nueva->lineas->firstWhere('orden', 2)->precio_unitario);
        $this->assertStringContainsString('Antecedentes', $nueva->nota);

        // Las viejas siguen igual: nada se mueve ni se borra.
        $this->assertSame(2, Consulta::find(Consulta::whereKeyNot($nueva->id)->min('id'))->lineas()->count());
        $this->assertEquals(165, \App\Models\ConsultaLinea::find($b[0])->precio_unitario);
    }

    public function test_sin_precios_y_empresa_dada_de_baja(): void
    {
        $moneda = Moneda::orderBy('id')->value('id');
        $a = $this->cotizacionVieja('Aceros Ejemplo SRL', $moneda, [
            ['descripcion' => 'Barra Inconel 625 Ø50', 'cantidad' => 4, 'precio_unitario' => 1240],
        ]);
        $cliente = Empresa::create(['nombre' => 'Cliente Ejemplo SRL']);

        $r = $this->postJson('/api/antecedentes/armar', [
            'empresa_id' => $cliente->id,
            'lineas' => [$a[0]],
            'con_precios' => false,
        ])->assertCreated()->assertJsonPath('sin_precio', 0);
        $this->assertNull(Consulta::find($r->json('consulta_id'))->lineas()->first()->precio_unitario);

        $cliente->update(['activa' => false]);
        $this->postJson('/api/antecedentes/armar', ['empresa_id' => $cliente->id, 'lineas' => [$a[0]]])
            ->assertStatus(422);
    }
}
