<?php

namespace Tests\Feature;

use App\Models\AliasAprendido;
use App\Models\Empresa;
use App\Models\Forma;
use App\Models\LecturaDePedido;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\Unidad;
use App\Models\User;
use App\Services\AprendizajeDePedidos;
use App\Services\LectorDeSolicitud;
use Database\Seeders\CalculadoraSeeder;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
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

    /**
     * Como en la pantalla: se pega el pedido entero, la línea se guarda con la descripción
     * rearmada ("Acero ... PLANCHUELA") y el pedido queda en "Lo que mandó el cliente".
     * Se empareja por lugar; si sobran o faltan líneas, no se aprende (pedido del 23-12-2026).
     */
    public function test_aprende_de_la_cotizacion_guardada_desde_la_pantalla(): void
    {
        // La forma la ubica la IA en el renglón; la unidad no la necesita.
        config(['services.openai.key' => 'clave-de-prueba', 'services.openai.url' => 'https://ia.test/v1']);
        Http::fake(['ia.test/*' => Http::response(['choices' => [['message' => ['content' => '{"texto": "SOLERA"}']]]])]);
        $un = $this->id(Unidad::class, 'codigo', 'UN');
        $lb = $this->id(Unidad::class, 'codigo', 'LB');
        $planchuela = $this->id(Forma::class, 'nombre', 'PLANCHUELA');
        $inconel = $this->id(Material::class, 'nombre', 'INCONEL 625');
        $texto = "Hola, cotizame:\n3 UN SOLERA INCONEL 625 5 X 40 X 2000 MM\n20 LIBRAS INCONEL 625 BARRA Ø 50";
        $guardar = function (array $lineas) use ($texto, $inconel) {
            LecturaDePedido::create(['usuario_id' => $this->user->id, 'texto' => $texto, 'lineas' => [
                ['descripcion' => '3 UN SOLERA INCONEL 625 5 X 40 X 2000 MM', 'material_id' => $inconel, 'forma_id' => null, 'cantidad' => 3],
                ['descripcion' => '20 LIBRAS INCONEL 625 BARRA Ø 50', 'material_id' => $inconel, 'cantidad' => 20, 'unidad_venta_id' => $this->id(Unidad::class, 'codigo', 'UN')],
            ]])->forceFill(['created_at' => now()->subHours(2)])->save();
            $consulta = Empresa::create(['nombre' => 'Cliente Ejemplo SA'])->consultas()->create([
                'tipo' => 'Cotizacion', 'fecha' => now()->toDateString(), 'usuario_id' => $this->user->id, 'solicitud_texto' => $texto,
            ]);
            foreach ($lineas as $i => $linea) {
                $consulta->lineas()->create(['orden' => $i + 1, ...$linea]);
            }
        };

        // Agregaron una tercera línea: el lugar ya no dice cuál es cuál.
        $guardar([
            ['descripcion' => 'INCONEL 625 PLANCHUELA', 'material_id' => $inconel, 'forma_id' => $planchuela, 'cantidad' => 3, 'unidad_venta_id' => $un],
            ['descripcion' => 'INCONEL 625 BARRA', 'material_id' => $inconel, 'cantidad' => 20, 'unidad_venta_id' => $lb],
            ['descripcion' => 'Agregada a mano', 'cantidad' => 1, 'unidad_venta_id' => $un],
        ]);
        $this->assertSame([], app(AprendizajeDePedidos::class)->revisar()['alias']);

        $guardar([
            ['descripcion' => 'INCONEL 625 PLANCHUELA', 'material_id' => $inconel, 'forma_id' => $planchuela, 'cantidad' => 3, 'unidad_venta_id' => $un],
            ['descripcion' => 'INCONEL 625 BARRA', 'material_id' => $inconel, 'cantidad' => 20, 'unidad_venta_id' => $lb],
        ]);
        $this->assertSame(['SOLERA → PLANCHUELA', 'LIBRAS → LB'], app(AprendizajeDePedidos::class)->revisar()['alias']);
    }

    public function test_ia_aprender_muestra_lo_acumulado_aunque_no_haya_nada_pendiente(): void
    {
        $this->artisan('ia:aprender')
            ->expectsOutputToContain('Lecturas revisadas: 0')
            ->expectsOutputToContain('Últimos 90 días: 0 lecturas revisadas')
            ->expectsOutputToContain('Aprendido: nada todavía')
            ->assertSuccessful();
    }

    /** Las lecturas revisadas antes de emparejar por lugar quedaron como no guardadas: se repasan. */
    public function test_repasar_aprende_de_lecturas_que_quedaron_sin_emparejar(): void
    {
        config(['services.openai.key' => 'clave-de-prueba', 'services.openai.url' => 'https://ia.test/v1']);
        Http::fake(['ia.test/*' => Http::response(['choices' => [['message' => ['content' => '{"texto": "SOLERA"}']]]])]);
        $inconel = $this->id(Material::class, 'nombre', 'INCONEL 625');
        $texto = "Hola, cotizame:\n3 UN SOLERA INCONEL 625 5 X 40 X 2000 MM";
        $vieja = ['revisada_el' => now()->subDay(), 'resultado' => ['guardada' => false, 'lineas' => []]];
        LecturaDePedido::create(['usuario_id' => $this->user->id, 'texto' => $texto, 'lineas' => [
            ['descripcion' => '3 UN SOLERA INCONEL 625 5 X 40 X 2000 MM', 'material_id' => $inconel, 'forma_id' => null, 'cantidad' => 3],
        ], ...$vieja])->forceFill(['created_at' => now()->subDays(2)])->save();
        LecturaDePedido::create(['usuario_id' => $this->user->id, 'texto' => 'Una búsqueda que nadie guardó', 'lineas' => [
            ['descripcion' => 'alambre trenzado'],
        ], ...$vieja])->forceFill(['created_at' => now()->subDays(2)])->save();
        $consulta = Empresa::create(['nombre' => 'Cliente Ejemplo SA'])->consultas()->create([
            'tipo' => 'Cotizacion', 'fecha' => now()->toDateString(), 'usuario_id' => $this->user->id, 'solicitud_texto' => $texto,
        ]);
        $consulta->lineas()->create(['orden' => 1, 'descripcion' => 'INCONEL 625 PLANCHUELA', 'material_id' => $inconel,
            'forma_id' => $this->id(Forma::class, 'nombre', 'PLANCHUELA'), 'cantidad' => 3]);

        $this->artisan('ia:aprender', ['--repasar' => true])
            ->expectsOutputToContain('Lecturas que se vuelven a comparar: 2.')
            ->expectsOutputToContain('Aprendí: SOLERA → PLANCHUELA')
            ->expectsOutputToContain('1 línea · «Una búsqueda que nadie guardó» · ninguna cotización guardó este pedido')
            ->assertSuccessful();
        $this->assertSame(1, LecturaDePedido::get()->filter(fn ($l) => $l->resultado['guardada'] ?? false)->count());
    }

    /**
     * De principio a fin con una línea «distinta a lo que pidió»: el lector no conoce el material, la persona
     * anota lo que pidió el cliente y cotiza otra cosa en kilos; se aprende lo pedido y la próxima lectura lo trae.
     */
    public function test_distinto_a_lo_pedido_aprende_de_lo_que_pidio_el_cliente(): void
    {
        $un = $this->id(Unidad::class, 'codigo', 'UN');
        $inconel600 = $this->id(Material::class, 'nombre', 'INCONEL 600');
        $texto = '3 UN BARRA INCO 600 Ø 20';
        Sanctum::actingAs($this->user);

        // Hace una hora: pegan el pedido y el lector no conoce «INCO 600».
        $this->travel(-1)->hours();
        $this->assertNull($this->postJson('/api/consultas/interpretar', ['texto' => $texto])->assertOk()->json('lineas.0.material_id'));
        // La marcan distinta a lo pedido: anotan que pidió INCONEL 600, 3 UN, y ofrecen Inconel 625 en kilos.
        $this->postJson('/api/empresas/'.Empresa::create(['nombre' => 'Cliente Ejemplo SA'])->id.'/consultas', [
            'tipo' => 'Cotizacion', 'fecha' => now()->toDateString(), 'moneda_id' => Moneda::value('id'), 'solicitud_texto' => $texto,
            'lineas' => [['descripcion' => 'INCONEL 625 BARRA', 'igual_a_lo_pedido' => false,
                'pedido_material' => 'INCONEL 600', 'cantidad_pedida' => 3, 'unidad_pedida_id' => $un,
                'material_id' => $this->id(Material::class, 'nombre', 'INCONEL 625'), 'cantidad' => 45, 'unidad_venta_id' => $this->id(Unidad::class, 'codigo', 'KG')]],
        ])->assertCreated();
        $this->travelBack();

        config(['services.openai.key' => 'clave-de-prueba', 'services.openai.url' => 'https://ia.test/v1']);
        Http::fake(['ia.test/*' => Http::response(['choices' => [['message' => ['content' => '{"texto": "INCO 600"}']]]])]);
        $r = app(AprendizajeDePedidos::class)->revisar();

        // Solo el material estuvo mal: 3 UN cotizadas en kilos siguen siendo lo pedido.
        $this->assertSame([1, 1], [$r['lineas'], $r['corregidas']]);
        $this->assertSame(['INCO 600 → INCONEL 600'], $r['alias']);
        $this->assertSame($inconel600, $this->leer($texto)['material_id']);
    }

    /** El equipo reordena las líneas antes de guardar: cada renglón se compara con la suya, no con la del mismo lugar. */
    public function test_empareja_cada_renglon_con_su_linea_aunque_las_reordenen(): void
    {
        $un = $this->id(Unidad::class, 'codigo', 'UN');
        $texto = "Cotizar:\n3 UN BARRA INCONEL 625 Ø 20\n2 UN CHAPA INCONEL 600 5 X 1000 X 2000\nBARRA INCONEL 600 Ø 30";
        $leidas = (new LectorDeSolicitud)->interpretar($texto)['lineas'];
        $this->assertCount(3, $leidas);
        LecturaDePedido::create(['usuario_id' => $this->user->id, 'texto' => $texto, 'lineas' => $leidas])
            ->forceFill(['created_at' => now()->subHours(2)])->save();
        $consulta = Empresa::create(['nombre' => 'Cliente Ejemplo SA'])->consultas()->create([
            'tipo' => 'Cotizacion', 'fecha' => now()->toDateString(), 'usuario_id' => $this->user->id, 'solicitud_texto' => $texto,
        ]);
        // Guardadas en otro orden y tal cual se leyeron; la que no dice cantidad, con el 1 UN de la pantalla.
        foreach ([2, 0, 1] as $orden => $i) {
            $consulta->lineas()->create([...Arr::only($leidas[$i], ['material_id', 'forma_id', 'diametro_mm', 'espesor_mm', 'ancho_mm', 'largo_mm']),
                'orden' => $orden, 'descripcion' => "Línea rearmada {$i}",
                'cantidad' => $leidas[$i]['cantidad'] ?? 1, 'unidad_venta_id' => $leidas[$i]['unidad_venta_id'] ?? $un]);
        }

        $r = app(AprendizajeDePedidos::class)->revisar();

        $this->assertSame([3, 0], [$r['lineas'], $r['corregidas']]);
    }
}
