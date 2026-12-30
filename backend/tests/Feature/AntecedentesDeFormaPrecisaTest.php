<?php

namespace Tests\Feature;

use App\Models\AliasAprendido;
use App\Models\ConsultaLinea;
use App\Models\Empresa;
use App\Models\Forma;
use App\Models\Material;
use App\Models\User;
use App\Services\AprendizajeDePedidos;
use App\Services\LectorDeSolicitud;
use Database\Seeders\CalculadoraSeeder;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "Alambre trenzado 3 × 0.76" no es alambre de Ø3 (pedido del 23-12-2026). El
 * lector lee ALAMBRE porque la forma trenzada no se usa al cotizar, pero los
 * antecedentes buscan la trenzada, también en los renglones viejos que tienen
 * la medida solo escrita.
 */
class AntecedentesDeFormaPrecisaTest extends TestCase
{
    use RefreshDatabase;

    private User $usuario;

    private int $tungsteno;

    private int $alambre;

    private int $trenzado;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CatalogosSeeder::class, CalculadoraSeeder::class]);
        Sanctum::actingAs($this->usuario = User::factory()->create());

        $this->tungsteno = Material::firstOrCreate(['nombre' => 'Tungsteno'], ['activo' => true])->id;
        $this->alambre = Forma::where('nombre', 'ALAMBRE')->value('id');
        $this->trenzado = Forma::create(['nombre' => 'ALAMBRE TRENZADO', 'clave' => 'alambre_trenzado', 'activo' => false])->id;
    }

    private function cotizacion(string $empresa, array $linea): int
    {
        $consulta = Empresa::create(['nombre' => $empresa])->consultas()->create([
            'tipo' => 'Cotizacion', 'fecha' => now()->toDateString(), 'usuario_id' => $this->usuario->id,
        ]);
        $consulta->lineas()->create(['orden' => 0, 'material_id' => $this->tungsteno] + $linea);

        return $consulta->id;
    }

    private function buscar(string $pedido): array
    {
        $lineas = app(LectorDeSolicitud::class)->interpretar($pedido)['lineas'];

        return $this->postJson('/api/antecedentes/buscar', ['lineas' => $lineas])->assertOk()->json();
    }

    public function test_el_alambre_trenzado_no_trae_alambre_comun(): void
    {
        $comun = $this->cotizacion('Aceros Ejemplo SRL', ['forma_id' => $this->alambre, 'descripcion' => 'Tungsteno alambre Ø3 x 76', 'diametro_mm' => 3, 'largo_mm' => 76]);
        $viejo = $this->cotizacion('Metales Uno SRL', ['forma_id' => $this->trenzado, 'descripcion' => '5 KG TUNGSTENO ALAMBRE TRENZADO 0.76 MM X 3, P/KG']);
        $otraMedida = $this->cotizacion('Metales Dos SRL', ['forma_id' => $this->trenzado, 'descripcion' => 'TUNGSTENO ALAMBRE TRENZADO: 2 X 0.51MM']);
        $nuevo = $this->cotizacion('Cliente Ejemplo SA', ['forma_id' => $this->alambre, 'descripcion' => 'Tungsteno alambre 0,76', 'caracteristicas' => 'Trenzado de 3 hilos', 'diametro_mm' => 0.76]);

        $r = $this->buscar('pasar el precio del TUNGSTENO Alambre Trenzado 3 × 0.76mm');

        $ids = array_column($r['antecedentes'], 'consulta_id');
        sort($ids);
        $this->assertSame([$viejo, $nuevo], $ids);
        $this->assertNotContains($comun, $ids);
        $this->assertNotContains($otraMedida, $ids);
        $this->assertSame('ALAMBRE TRENZADO', $r['formas'][0]);

        // Sin medidas cargadas, se ve el renglón: ahí se lee por qué coincide.
        $deViejo = collect($r['antecedentes'])->firstWhere('consulta_id', $viejo)['lineas'][0];
        $this->assertStringContainsString('0.76 MM X 3', $deViejo['texto']);
    }

    public function test_el_alambre_comun_sigue_como_antes(): void
    {
        $comun = $this->cotizacion('Aceros Ejemplo SRL', ['forma_id' => $this->alambre, 'descripcion' => 'Tungsteno alambre Ø3', 'diametro_mm' => 3]);
        $this->cotizacion('Metales Uno SRL', ['forma_id' => $this->trenzado, 'descripcion' => 'TUNGSTENO ALAMBRE TRENZADO 0.76 MM X 3']);

        $r = $this->buscar('Tungsteno alambre Ø3');

        $this->assertSame([$comun], array_column($r['antecedentes'], 'consulta_id'));
        $this->assertSame([], $r['formas']);
    }

    public function test_usar_como_base_una_linea_trenzada_no_aprende_una_forma_que_no_se_usa(): void
    {
        config(['services.openai.key' => 'clave-de-prueba', 'services.openai.url' => 'https://ia.test/v1']);
        Http::fake(['ia.test/*' => Http::response(['choices' => [['message' => ['content' => '{"texto": "TRENZADO"}']]]])]);
        $pedido = 'TUNGSTENO Alambre Trenzado 3 x 0.76mm';
        $viejo = $this->cotizacion('Metales Uno SRL', ['forma_id' => $this->trenzado, 'descripcion' => 'TUNGSTENO ALAMBRE TRENZADO 0.76 MM X 3']);

        // Como en la pantalla: se lee el pedido, se elige la línea vieja y se arma el borrador.
        $this->travel(-1)->hours();
        $lineas = $this->postJson('/api/consultas/interpretar', ['texto' => $pedido])->assertOk()->json('lineas');
        $this->travelBack();
        $this->postJson('/api/antecedentes/armar', [
            'empresa_id' => Empresa::create(['nombre' => 'Cliente Ejemplo SA'])->id,
            'lineas' => [\App\Models\Consulta::find($viejo)->lineas()->value('id')],
            'solicitud_texto' => $pedido,
        ])->assertCreated();

        $r = app(AprendizajeDePedidos::class)->revisar();

        $this->assertSame(1, $r['revisadas']);
        $this->assertSame(1, $r['lineas']);
        $this->assertSame($this->alambre, $lineas[0]['forma_id']);
        $this->assertSame(0, AliasAprendido::count());
    }

    public function test_sin_material_escrito_busca_la_forma_en_cualquier_material(): void
    {
        $viejo = $this->cotizacion('Metales Uno SRL', ['forma_id' => $this->trenzado, 'descripcion' => 'TUNGSTENO ALAMBRE TRENZADO 0.76 MM X 3']);
        $this->cotizacion('Aceros Ejemplo SRL', ['forma_id' => $this->alambre, 'descripcion' => 'Tungsteno alambre Ø3', 'diametro_mm' => 3]);

        // Como lo devuelve la IA: sin material, y sin forma porque la trenzada no es activa.
        $r = $this->postJson('/api/antecedentes/buscar', ['lineas' => [
            ['descripcion' => 'ALAMBRE TRENZADO', 'material_id' => null, 'forma_id' => null],
        ]])->assertOk()->json();

        $this->assertSame([$viejo], array_column($r['antecedentes'], 'consulta_id'));
        $this->assertSame([0], $r['cualquier_material']);
        $this->assertSame('ALAMBRE TRENZADO', $r['formas'][0]);
        $this->assertSame(0, $r['lineas_sin_material']);
    }

    /** «tungsteno» a secas: ese material en cualquier forma, también las líneas viejas que lo nombran sin enlazarlo (29-12). */
    public function test_solo_el_material_busca_en_cualquier_forma(): void
    {
        $alambre = $this->cotizacion('Metales Uno SRL', ['forma_id' => $this->alambre, 'descripcion' => 'Tungsteno alambre Ø3', 'diametro_mm' => 3]);
        // La ayuda pone siempre tungsteno: estas dos se cambian después.
        $suelto = $this->cotizacion('Aceros Ejemplo SRL', ['forma_id' => null, 'descripcion' => 'TUNGSTENO P/KG (+IVA)']);
        $molibdeno = $this->cotizacion('Cliente Ejemplo SA', ['forma_id' => $this->alambre, 'descripcion' => 'Molibdeno alambre Ø3']);
        ConsultaLinea::where('consulta_id', $suelto)->update(['material_id' => null]);
        ConsultaLinea::where('consulta_id', $molibdeno)->update(['material_id' => Material::firstOrCreate(['nombre' => 'Molibdeno'], ['activo' => true])->id]);

        $r = $this->postJson('/api/antecedentes/buscar', ['lineas' => [
            ['descripcion' => 'tungsteno', 'pedido_material' => 'tungsteno', 'material_id' => $this->tungsteno, 'forma_id' => null],
        ]])->assertOk()->json();

        $this->assertEqualsCanonicalizing([$alambre, $suelto], array_column($r['antecedentes'], 'consulta_id'));
        $this->assertSame('Cualquier forma', $r['formas'][0]);
        $this->assertSame(0, $r['lineas_sin_material']);
    }

    public function test_un_material_escrito_que_no_se_reconoce_no_trae_otro_material(): void
    {
        $this->cotizacion('Metales Uno SRL', ['forma_id' => $this->trenzado, 'descripcion' => 'TUNGSTENO ALAMBRE TRENZADO 0.76 MM X 3']);

        $r = $this->postJson('/api/antecedentes/buscar', ['lineas' => [
            ['descripcion' => 'Material Inventado alambre trenzado', 'pedido_material' => 'Material Inventado', 'material_id' => null, 'forma_id' => null],
        ]])->assertOk()->json();

        $this->assertSame([], $r['antecedentes']);
        $this->assertSame(1, $r['lineas_sin_material']);
        $this->assertSame([], $r['cualquier_material']);
    }
}
