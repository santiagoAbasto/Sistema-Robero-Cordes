<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\PedidoProveedor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Compras · Ofertas: cargar la respuesta de un proveedor a un pedido (RFQ) con
 * el precio por renglón, que calcule el total y que el pedido pase a Respondido.
 */
class OfertaProveedorTest extends TestCase
{
    use RefreshDatabase;

    /** Un proveedor con un pedido ya enviado, de dos renglones. */
    private function pedidoEnviado(int $usuarioId): PedidoProveedor
    {
        $proveedor = Empresa::create(['nombre' => 'Aceros Ejemplo SRL']);
        $proveedor->relaciones()->create(['relacion' => 'Proveedor']);

        $id = $this->postJson('/api/pedidos-proveedor', [
            'empresa_id' => $proveedor->id,
            'lineas' => [
                ['descripcion' => 'Barra de titanio Ø20', 'cantidad' => 10],
                ['descripcion' => 'Alambre de platino Ø0,5', 'cantidad' => 50],
            ],
        ])->assertSuccessful()->json('data.id');

        $this->putJson("/api/pedidos-proveedor/{$id}/estado", ['estado' => 'Enviado'])->assertSuccessful();

        return PedidoProveedor::with('lineas')->findOrFail($id);
    }

    public function test_carga_una_oferta_con_precios_calcula_el_total_y_responde_el_pedido(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $pedido = $this->pedidoEnviado($user->id);
        [$l1, $l2] = $pedido->lineas->pluck('id')->all();

        $r = $this->postJson('/api/ofertas-proveedor', [
            'pedido_proveedor_id' => $pedido->id,
            'validez_dias' => 30,
            'plazo_entrega' => '7 días',
            'lineas' => [
                ['pedido_proveedor_linea_id' => $l1, 'precio_unitario' => 100],
                ['pedido_proveedor_linea_id' => $l2, 'precio_unitario' => 5],
            ],
        ])->assertSuccessful();

        // Un renglón por renglón del pedido, con su precio e importe, y el total.
        $this->assertSame(2, $r->json('data.lineas_cuenta'));
        $this->assertEquals(1250, $r->json('data.total')); // 10×100 + 50×5
        $this->assertSame('Barra de titanio Ø20', $r->json('data.lineas.0.descripcion'));
        $this->assertEquals(1000, $r->json('data.lineas.0.importe'));

        // El pedido que esperaba respuesta queda Respondido.
        $this->assertSame('Respondido', PedidoProveedor::find($pedido->id)->estado);
    }

    public function test_rechaza_una_oferta_sin_pedido(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $this->postJson('/api/ofertas-proveedor', ['validez_dias' => 10])->assertStatus(422);
    }

    /** Una cotización al cliente con dos renglones vigentes. */
    private function cotizacionCon(int $usuarioId): \App\Models\Consulta
    {
        $cliente = Empresa::create(['nombre' => 'Cliente Ejemplo SA']);
        $consulta = $cliente->consultas()->create([
            'tipo' => 'Cotizacion', 'fecha' => now()->toDateString(), 'usuario_id' => $usuarioId,
        ]);
        $consulta->lineas()->create(['orden' => 0, 'descripcion' => 'Barra de titanio Ø20', 'cantidad' => 10, 'diametro_mm' => 20]);
        $consulta->lineas()->create(['orden' => 1, 'descripcion' => 'Alambre de platino Ø0,5', 'cantidad' => 50, 'diametro_mm' => 0.5]);

        return $consulta;
    }

    /** Proveedor con un pedido copiado de la cotización y una oferta con los precios dados (por orden de renglón). */
    private function proveedorConOferta(\App\Models\Consulta $consulta, string $nombre, array $preciosPorOrden): int
    {
        $prov = Empresa::create(['nombre' => $nombre]);
        $prov->relaciones()->create(['relacion' => 'Proveedor']);

        $pedido = $this->postJson('/api/pedidos-proveedor', [
            'empresa_id' => $prov->id, 'consulta_id' => $consulta->id,
        ])->assertSuccessful()->json('data');

        $lineas = [];
        foreach ($pedido['lineas'] as $i => $pl) {
            $lineas[] = ['pedido_proveedor_linea_id' => $pl['id'], 'precio_unitario' => $preciosPorOrden[$i]];
        }

        return $this->postJson('/api/ofertas-proveedor', [
            'pedido_proveedor_id' => $pedido['id'], 'lineas' => $lineas,
        ])->assertSuccessful()->json('data.id');
    }

    public function test_comparador_alinea_los_items_y_marca_el_mas_barato(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $consulta = $this->cotizacionCon($user->id);
        $ofertaA = $this->proveedorConOferta($consulta, 'Aceros A SRL', [0 => 100, 1 => 8]);
        $ofertaB = $this->proveedorConOferta($consulta, 'Metales B SA', [0 => 120, 1 => 5]);

        $r = $this->getJson('/api/ofertas-proveedor/comparador?consulta_id='.$consulta->id)->assertSuccessful();

        $r->assertJsonCount(2, 'proveedores');
        $r->assertJsonCount(2, 'items');
        // Ítem 1 (orden 0): A es más barato (100 < 120). Ítem 2 (orden 1): B (5 < 8).
        $this->assertSame($ofertaA, $r->json('items.0.mejor_oferta_id'));
        $this->assertSame($ofertaB, $r->json('items.1.mejor_oferta_id'));
        $this->assertEquals(100, $r->json("items.0.precios.$ofertaA.precio_unitario"));
        $this->assertEquals(120, $r->json("items.0.precios.$ofertaB.precio_unitario"));
    }

    public function test_el_excel_de_costeo_lleva_lo_elegido_por_item(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $consulta = $this->cotizacionCon($user->id);
        $ofertaA = $this->proveedorConOferta($consulta, 'Aceros A SRL', [0 => 100, 1 => 8]);
        $ofertaB = $this->proveedorConOferta($consulta, 'Metales B SA', [0 => 120, 1 => 5]);
        $items = $this->getJson('/api/ofertas-proveedor/comparador?consulta_id='.$consulta->id)->json('items');

        // El primer ítem se le compra a B aunque A sea más barato (por plazo); el segundo, a B.
        $elegidas = "{$items[0]['consulta_linea_id']}:{$ofertaB},{$items[1]['consulta_linea_id']}:{$ofertaB}";
        $r = $this->get("/api/ofertas-proveedor/costeo?consulta_id={$consulta->id}&elegidas={$elegidas}")->assertSuccessful();

        $ruta = tempnam(sys_get_temp_dir(), 'costeo');
        file_put_contents($ruta, $r->getContent());
        $filas = (new \App\Services\PlanillaXlsx)->leer($ruta);
        unlink($ruta);

        $this->assertSame('Proveedor', $filas[0][7]);
        $this->assertSame(['Metales B SA', '120'], [$filas[1][7], $filas[1][10]]);
        $this->assertSame(['Metales B SA', '5'], [$filas[2][7], $filas[2][10]]);
    }

    public function test_la_planilla_de_costeo_de_cordes_se_llena_con_lo_elegido_de_cada_proveedor(): void
    {
        \Illuminate\Support\Facades\Storage::fake();
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);
        $consulta = $this->cotizacionCon($user->id);
        $ofertaA = $this->proveedorConOferta($consulta, 'Aceros A SRL', [0 => 100, 1 => 8]);
        $ofertaB = $this->proveedorConOferta($consulta, 'Metales B SA', [0 => 120, 1 => 5]);

        // Sin la planilla de ellos, el comparador lo dice y el costeo sale plano.
        $this->assertNull($this->getJson('/api/ofertas-proveedor/comparador?consulta_id='.$consulta->id)->json('planilla_costeo'));

        $plantilla = file_get_contents(base_path('tests/Fixtures/costeo/costeo-ejemplo.xls'));
        $this->post('/api/ofertas-proveedor/costeo/planilla', [
            'archivo' => \Illuminate\Http\UploadedFile::fake()->createWithContent('MODELO COSTEO.xlt', $plantilla),
        ], ['Accept' => 'application/json'])->assertSuccessful()->assertJsonPath('nombre', 'MODELO COSTEO.xlt');
        $items = $this->getJson('/api/ofertas-proveedor/comparador?consulta_id='.$consulta->id)
            ->assertJsonPath('planilla_costeo.nombre', 'MODELO COSTEO.xlt')->json('items');

        // A B se le compra sólo el alambre: su planilla lleva ese ítem nada más, con su precio.
        $elegidas = "{$items[0]['consulta_linea_id']}:{$ofertaA},{$items[1]['consulta_linea_id']}:{$ofertaB}";
        $r = $this->get("/api/ofertas-proveedor/costeo?consulta_id={$consulta->id}&elegidas={$elegidas}&oferta_id={$ofertaB}")
            ->assertSuccessful()->assertHeader('Content-Type', 'application/vnd.ms-excel');
        $this->assertStringContainsString('metales-b-sa.xls', $r->headers->get('Content-Disposition'));

        $leido = (new \App\Services\PlanillaXls)->leer($r->getContent(), 'Principal', ['B2', 'B3', 'D8', 'D16', 'D18', 'E8']);
        $this->assertEquals([
            'B2' => (float) (now()->startOfDay()->diffInDays(\Illuminate\Support\Carbon::create(1899, 12, 30), true)),
            'B3' => 'Metales B SA', 'D8' => 'Alambre de platino Ø0,5', 'D16' => 50.0, 'D18' => 5.0, 'E8' => null,
        ], $leido);

        // Un proveedor sin ítems elegidos no tiene planilla.
        $this->get("/api/ofertas-proveedor/costeo?consulta_id={$consulta->id}&elegidas={$items[0]['consulta_linea_id']}:{$ofertaA}&oferta_id={$ofertaB}")
            ->assertStatus(422);

        // Algo que no es la planilla de Excel 97 no se acepta.
        $this->post('/api/ofertas-proveedor/costeo/planilla', [
            'archivo' => \Illuminate\Http\UploadedFile::fake()->createWithContent('otra.xls', 'no es excel'),
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }
}

