<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\OrdenCompra;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Compras · Orden de compra: emitirla desde una oferta (todas las líneas o un
 * subconjunto), numerarla, calcular el total y mover su estado.
 */
class OrdenCompraTest extends TestCase
{
    use RefreshDatabase;

    /** Deja lista una oferta (desde cotización) y devuelve [oferta_id, [linea_ids]]. */
    private function ofertaLista(int $usuarioId): array
    {
        $cliente = Empresa::create(['nombre' => 'Cliente Ejemplo SA']);
        $consulta = $cliente->consultas()->create([
            'tipo' => 'Cotizacion', 'fecha' => now()->toDateString(), 'usuario_id' => $usuarioId, 'estado' => 'Vendida',
        ]);
        $consulta->lineas()->create(['orden' => 0, 'descripcion' => 'Barra de titanio Ø20', 'cantidad' => 10]);
        $consulta->lineas()->create(['orden' => 1, 'descripcion' => 'Alambre de platino Ø0,5', 'cantidad' => 50]);

        $prov = Empresa::create(['nombre' => 'Aceros Ejemplo SRL']);
        $prov->relaciones()->create(['relacion' => 'Proveedor']);

        $pedido = $this->postJson('/api/pedidos-proveedor', [
            'empresa_id' => $prov->id, 'consulta_id' => $consulta->id,
        ])->assertSuccessful()->json('data');

        $payload = [];
        foreach ($pedido['lineas'] as $i => $pl) {
            $payload[] = ['pedido_proveedor_linea_id' => $pl['id'], 'precio_unitario' => [100, 5][$i]];
        }
        $oferta = $this->postJson('/api/ofertas-proveedor', [
            'pedido_proveedor_id' => $pedido['id'], 'lineas' => $payload,
        ])->assertSuccessful()->json('data');

        return [$oferta['id'], collect($oferta['lineas'])->pluck('id')->all()];
    }

    public function test_emite_una_orden_desde_una_oferta_con_todos_los_renglones(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        [$ofertaId] = $this->ofertaLista($user->id);

        $r = $this->postJson('/api/ordenes-compra', ['oferta_proveedor_id' => $ofertaId])->assertSuccessful();

        $this->assertSame('OC-'.now()->format('Y').'-0001', $r->json('data.numero'));
        $this->assertSame('Borrador', $r->json('data.estado'));
        $this->assertSame($ofertaId, $r->json('data.oferta_id'));
        $this->assertSame(2, $r->json('data.lineas_cuenta'));
        $this->assertEquals(1250, $r->json('data.total')); // 10×100 + 50×5
    }

    public function test_emite_una_orden_con_solo_algunos_renglones(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        [$ofertaId, $lineaIds] = $this->ofertaLista($user->id);

        $r = $this->postJson('/api/ordenes-compra', [
            'oferta_proveedor_id' => $ofertaId, 'lineas' => [$lineaIds[0]],
        ])->assertSuccessful();

        $this->assertSame(1, $r->json('data.lineas_cuenta'));
        $this->assertEquals(1000, $r->json('data.total')); // sólo el primer renglón
    }

    public function test_cambia_el_estado(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        [$ofertaId] = $this->ofertaLista($user->id);
        $oc = $this->postJson('/api/ordenes-compra', ['oferta_proveedor_id' => $ofertaId])->json('data.id');

        $this->putJson("/api/ordenes-compra/{$oc}/estado", ['estado' => 'Emitida'])
            ->assertSuccessful()->assertJsonPath('data.estado', 'Emitida');
        $this->putJson("/api/ordenes-compra/{$oc}/estado", ['estado' => 'Cualquiera'])
            ->assertStatus(422);
    }

    public function test_no_se_emite_si_el_cliente_no_confirmo_la_compra(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        [$ofertaId] = $this->ofertaLista($user->id);
        OrdenCompra::query()->delete();
        \App\Models\Consulta::query()->update(['estado' => 'Confirmada']);

        $this->postJson('/api/ordenes-compra', ['oferta_proveedor_id' => $ofertaId])
            ->assertStatus(422)->assertJsonPath('message', 'La orden de compra se emite cuando el cliente confirma la compra: marcá «La compró» en la cotización.');
    }

    /**
     * Dos proveedores, cada uno más barato en un ítem distinto. Se elige ítem
     * por ítem y salen dos OC, una por proveedor, cada una con lo suyo.
     */
    public function test_desde_el_comparador_sale_una_orden_por_proveedor(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $cliente = Empresa::create(['nombre' => 'Cliente Ejemplo SA']);
        $consulta = $cliente->consultas()->create([
            'tipo' => 'Cotizacion', 'fecha' => now()->toDateString(), 'usuario_id' => $user->id, 'estado' => 'Vendida',
        ]);
        $chapa = $consulta->lineas()->create(['orden' => 0, 'descripcion' => 'Chapa de acero 3 mm', 'cantidad' => 2]);
        $arandela = $consulta->lineas()->create(['orden' => 1, 'descripcion' => 'Arandela M10', 'cantidad' => 100]);

        $pais = \App\Models\Pais::create(['nombre' => 'Alemania']);
        $ofertas = [];
        foreach ([['Aceros Ejemplo SRL', null, [500, 2]], ['Metales Uno SRL', $pais->id, [450, 3]]] as [$nombre, $paisId, $precios]) {
            $prov = Empresa::create(['nombre' => $nombre, 'pais_id' => $paisId]);
            $prov->relaciones()->create(['relacion' => 'Proveedor']);
            $pedido = $this->postJson('/api/pedidos-proveedor', ['empresa_id' => $prov->id, 'consulta_id' => $consulta->id])->json('data');
            $ofertas[$nombre] = $this->postJson('/api/ofertas-proveedor', [
                'pedido_proveedor_id' => $pedido['id'],
                'lineas' => collect($pedido['lineas'])->map(fn ($pl, $i) => ['pedido_proveedor_linea_id' => $pl['id'], 'precio_unitario' => $precios[$i]])->all(),
            ])->json('data.id');
        }

        // El comparador: cada uno cotizó los 2 ítems; la chapa más barata es la del alemán, la arandela la del local.
        $comp = $this->getJson("/api/ofertas-proveedor/comparador?consulta_id={$consulta->id}")->assertSuccessful();
        $this->assertTrue($comp->json('consulta.vendida'));
        $this->assertSame([2, 2], collect($comp->json('proveedores'))->pluck('items_cotizados')->all());
        $this->assertSame($ofertas['Metales Uno SRL'], $comp->json('items.0.mejor_oferta_id'));
        $this->assertSame($ofertas['Aceros Ejemplo SRL'], $comp->json('items.1.mejor_oferta_id'));

        $r = $this->postJson('/api/ordenes-compra/desde-comparador', [
            'consulta_id' => $consulta->id,
            'elegidas' => [
                ['consulta_linea_id' => $chapa->id, 'oferta_proveedor_id' => $ofertas['Metales Uno SRL']],
                ['consulta_linea_id' => $arandela->id, 'oferta_proveedor_id' => $ofertas['Aceros Ejemplo SRL']],
            ],
        ])->assertSuccessful();

        $ocs = collect($r->json('data'))->keyBy('proveedor');
        $this->assertCount(2, $ocs);
        $this->assertEquals(900, $ocs['Metales Uno SRL']['total']);   // 2 × 450
        $this->assertSame('Importada', $ocs['Metales Uno SRL']['origen']);
        $this->assertEquals(200, $ocs['Aceros Ejemplo SRL']['total']); // 100 × 2
        $this->assertSame('Nacional', $ocs['Aceros Ejemplo SRL']['origen']);

        // Un ítem que ese proveedor no cotizó no se puede elegir de él.
        $this->postJson('/api/ordenes-compra/desde-comparador', [
            'consulta_id' => $consulta->id,
            'elegidas' => [['consulta_linea_id' => 999999, 'oferta_proveedor_id' => $ofertas['Metales Uno SRL']]],
        ])->assertStatus(422);
    }
}
