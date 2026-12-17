<?php

namespace Tests\Feature;

use App\Models\AliasAprendido;
use App\Models\Empresa;
use App\Models\Forma;
use App\Models\LecturaDePedido;
use App\Models\Material;
use App\Models\Unidad;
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
 * La lectura de pedidos también aprende cómo escriben los clientes la forma
 * ("SOLERA" es PLANCHUELA) y la unidad ("3 LIBRAS" es LB), de lo corregido a
 * mano. Sin pisar lo que las reglas ya leen, y lo mal aprendido se deja de usar.
 */
class AprendeFormaYUnidadTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogosSeeder::class);
        $this->seed(CalculadoraSeeder::class);
        Material::firstOrCreate(['nombre' => 'INCONEL 625'], ['activo' => true]);
        Forma::firstOrCreate(['nombre' => 'PLANCHUELA'], ['activo' => true, 'clave' => Forma::claveDesde('PLANCHUELA')]);
        Unidad::firstOrCreate(['codigo' => 'LB'], ['nombre' => 'Libra']);
        $this->user = User::factory()->create(['role' => 'Administrador']);
    }

    /** Lo que leyó el sistema y, una hora después, la línea guardada con lo corregido a mano. */
    private function leidaYCorregida(string $renglon, array $leido, array $guardado): void
    {
        LecturaDePedido::create(['usuario_id' => $this->user->id, 'texto' => $renglon, 'lineas' => [['descripcion' => $renglon, ...$leido]]])
            ->forceFill(['created_at' => now()->subHours(2)])->save();

        Empresa::create(['nombre' => 'Cliente Ejemplo SA'])->consultas()->create([
            'tipo' => 'Cotizacion', 'fecha' => now()->toDateString(), 'usuario_id' => $this->user->id,
        ])->lineas()->create(['orden' => 0, 'descripcion' => $renglon, ...$leido, ...$guardado]);
    }

    private function leer(string $texto): array
    {
        return (new LectorDeSolicitud)->interpretar($texto)['lineas'][0];
    }

    private function id(string $modelo, string $campo, string $valor): int
    {
        return $modelo::where($campo, $valor)->value('id');
    }

    public function test_aprende_la_unidad_si_la_cantidad_quedo_igual_y_se_puede_dejar_de_usar(): void
    {
        $un = $this->id(Unidad::class, 'codigo', 'UN');
        $lb = $this->id(Unidad::class, 'codigo', 'LB');
        $this->assertSame($un, $this->leer('3 LIBRAS INCONEL 625 BARRA Ø 50')['unidad_venta_id']);

        $this->leidaYCorregida('3 LIBRAS INCONEL 625 BARRA Ø 50', ['cantidad' => 3, 'unidad_venta_id' => $un], ['unidad_venta_id' => $lb]);

        $this->assertSame(['LIBRAS → LB'], app(AprendizajeDePedidos::class)->revisar()['alias']);
        $linea = $this->leer('12 libras de Inconel 625 barra Ø 20');
        $this->assertSame([12.0, $lb], [(float) $linea['cantidad'], $linea['unidad_venta_id']]);
        // Lo de las reglas no cambia.
        $this->assertSame('MT', $this->leer('5 METROS INCONEL 625 BARRA Ø 50')['unidad']);

        // Mal aprendido: se deja de usar desde el informe, y no se vuelve a aprender.
        Sanctum::actingAs($this->user);
        $aprendido = $this->getJson('/api/ia/aprendizaje')->assertSuccessful()->json('aprendidos.0');
        $this->assertSame(['que' => 'Unidad', 'alias' => 'LIBRAS', 'es' => 'Libra', 'activo' => true], array_intersect_key($aprendido, array_flip(['que', 'alias', 'es', 'activo'])));
        $this->putJson("/api/ia/aprendidos/{$aprendido['id']}", ['activo' => false])->assertSuccessful();
        $this->assertSame($un, $this->leer('12 LIBRAS INCONEL 625 BARRA Ø 20')['unidad_venta_id']);

        $this->leidaYCorregida('7 LIBRAS INCONEL 625 BARRA Ø 50', ['cantidad' => 7, 'unidad_venta_id' => $un], ['unidad_venta_id' => $lb]);
        $this->assertSame([], app(AprendizajeDePedidos::class)->revisar()['alias']);
        $this->assertSame(1, AliasAprendido::count());
    }

    public function test_no_aprende_la_unidad_si_cambio_la_cantidad_ni_una_forma_ni_un_material(): void
    {
        $un = $this->id(Unidad::class, 'codigo', 'UN');
        $kg = $this->id(Unidad::class, 'codigo', 'KG');

        // De tiras a kilos: es una cuenta, no el nombre de la unidad.
        $this->leidaYCorregida('4 TIRAS INCONEL 625 Ø 50', ['cantidad' => 4, 'unidad_venta_id' => $un], ['cantidad' => 120, 'unidad_venta_id' => $kg]);
        // La palabra pegada a la cantidad es la forma o el material, no la unidad.
        $this->leidaYCorregida('10 BARRAS INCONEL 625 Ø 50', ['cantidad' => 10, 'unidad_venta_id' => $un], ['unidad_venta_id' => $kg]);
        $this->leidaYCorregida('2 INCONEL 625 BARRA Ø 50', ['cantidad' => 2, 'unidad_venta_id' => $un], ['unidad_venta_id' => $kg]);

        $this->assertSame([], app(AprendizajeDePedidos::class)->revisar()['alias']);
        $this->assertSame(0, AliasAprendido::count());
    }

    public function test_aprende_la_forma_pero_no_pisa_lo_que_leen_las_reglas(): void
    {
        config(['services.openai.key' => 'clave-de-prueba', 'services.openai.url' => 'https://ia.test/v1']);
        Http::fake(['ia.test/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => '{"texto": "solera"}']]]])
            ->push(['choices' => [['message' => ['content' => '{"texto": "BARRA"}']]]])]);
        $planchuela = $this->id(Forma::class, 'nombre', 'PLANCHUELA');
        $this->assertNull($this->leer('2 SOLERA INCONEL 625 3 X 50 X 1000')['forma_id']);

        $this->leidaYCorregida('2 SOLERA INCONEL 625 3 X 50 X 1000', ['cantidad' => 2, 'forma_id' => null], ['forma_id' => $planchuela]);
        // "BARRA" ya es BARRA REDONDA para las reglas: aprenderla como hexagonal pisaría todas las barras.
        $this->leidaYCorregida('1 BARRA INCONEL 625 Ø 30', ['cantidad' => 1, 'forma_id' => $this->id(Forma::class, 'nombre', 'BARRA REDONDA')],
            ['forma_id' => $this->id(Forma::class, 'nombre', 'BARRA HEXAGONAL')]);

        $this->assertSame(['SOLERA → PLANCHUELA'], app(AprendizajeDePedidos::class)->revisar()['alias']);
        $this->assertSame($planchuela, $this->leer('4 soleras inconel 625 5 x 40 x 2000')['forma_id']);
        $this->assertSame('BARRA REDONDA', Forma::find($this->leer('1 BARRA INCONEL 625 Ø 30')['forma_id'])->nombre);
    }
}
