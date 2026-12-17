<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\LecturaDePedido;
use App\Models\Material;
use App\Models\MaterialAlias;
use App\Models\User;
use App\Services\AprendizajeDePedidos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * La lectura de pedidos aprende de lo que se corrige a mano: compara lo que
 * propuso con lo que se guardó, anota qué hubo que corregir y aprende cómo
 * escriben los clientes los materiales.
 */
class AprendizajeDePedidosTest extends TestCase
{
    use RefreshDatabase;

    private function leidaYCorregida(User $user, string $renglon, int $materialId): LecturaDePedido
    {
        $lectura = LecturaDePedido::create([
            'usuario_id' => $user->id,
            'texto' => $renglon,
            'lineas' => [['descripcion' => $renglon, 'material_id' => null, 'cantidad' => 4, 'diametro_mm' => 50]],
        ]);
        $lectura->forceFill(['created_at' => now()->subHours(2)])->save();

        // Lo que la persona guardó: el mismo renglón, con el material elegido a mano.
        $consulta = Empresa::create(['nombre' => 'Cliente Ejemplo SA'])->consultas()->create([
            'tipo' => 'Cotizacion', 'fecha' => now()->toDateString(), 'usuario_id' => $user->id,
        ]);
        $consulta->lineas()->create(['orden' => 0, 'descripcion' => $renglon, 'material_id' => $materialId, 'cantidad' => 4, 'diametro_mm' => 50]);

        return $lectura;
    }

    public function test_compara_lo_leido_con_lo_guardado_y_aprende_el_material(): void
    {
        config(['services.openai.key' => 'clave-de-prueba', 'services.openai.url' => 'https://ia.test/v1']);
        Http::fake(['ia.test/*' => Http::response(['choices' => [['message' => ['content' => '{"texto": "inco 625"}']]]])]);
        $user = User::factory()->create(['role' => 'Administrador']);
        $inconel = Material::create(['nombre' => 'INCONEL 625', 'activo' => true]);

        $lectura = $this->leidaYCorregida($user, '4 UN INCO 625 barra DIA 50 X 1000 MM', $inconel->id);

        $r = app(AprendizajeDePedidos::class)->revisar();

        $this->assertSame(1, $r['revisadas']);
        $this->assertSame(1, $r['corregidas']);
        $this->assertSame(['INCO 625 → INCONEL 625'], $r['alias']);
        $this->assertSame(['material_id'], $lectura->fresh()->resultado['lineas'][0]['mal']);
        $this->assertTrue(MaterialAlias::where('alias', 'INCO 625')->where('material_id', $inconel->id)->firstOrFail()->aprendido);

        // El informe, para ver en producción en qué se equivoca.
        Sanctum::actingAs($user);
        $informe = $this->getJson('/api/ia/aprendizaje')->assertSuccessful();
        $this->assertSame(1, $informe->json('lineas'));
        $this->assertSame(0, $informe->json('lineas_bien'));
        $this->assertSame(['campo' => 'Material', 'corregidas' => 1], $informe->json('por_campo.0'));
        $this->assertSame('INCONEL 625', $informe->json('ultimas.0.cambios.0.guardado'));
        $this->assertSame('INCO 625', $informe->json('aprendidos.0.alias'));

        // Ya revisada: no se vuelve a contar.
        $this->assertSame(0, app(AprendizajeDePedidos::class)->revisar()['revisadas']);
    }

    public function test_no_aprende_lo_que_no_esta_escrito_en_el_renglon(): void
    {
        config(['services.openai.key' => 'clave-de-prueba', 'services.openai.url' => 'https://ia.test/v1']);
        Http::fake(['ia.test/*' => Http::response(['choices' => [['message' => ['content' => '{"texto": "SUPERALEACION"}']]]])]);
        $user = User::factory()->create(['role' => 'Administrador']);
        $inconel = Material::create(['nombre' => 'INCONEL 625', 'activo' => true]);

        $this->leidaYCorregida($user, '4 UN INCO 625 barra DIA 50', $inconel->id);

        $this->assertSame([], app(AprendizajeDePedidos::class)->revisar()['alias']);
        $this->assertSame(0, MaterialAlias::count());
    }

    public function test_leer_un_pedido_deja_anotado_lo_propuesto(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $this->postJson('/api/consultas/interpretar', ['texto' => "Necesito:\n10 KG alambre de cobre DIA 2 MM"])->assertSuccessful();

        $lectura = LecturaDePedido::firstOrFail();
        $this->assertSame($user->id, $lectura->usuario_id);
        $this->assertSame('10 KG alambre de cobre DIA 2 MM', $lectura->lineas[0]['descripcion']);
    }
}
