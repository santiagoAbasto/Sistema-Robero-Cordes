<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\PedidoProveedor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Compras · RFQ: crear un pedido a proveedor copiando los renglones de una
 * cotización, que la empresa tenga que ser proveedor, y el cambio de estado.
 */
class PedidoProveedorTest extends TestCase
{
    use RefreshDatabase;

    private function proveedor(string $nombre = 'Aceros Ejemplo SRL'): Empresa
    {
        $empresa = Empresa::create(['nombre' => $nombre]);
        $empresa->relaciones()->create(['relacion' => 'Proveedor']);

        return $empresa;
    }

    /** Una cotización al cliente con dos renglones vigentes y uno quitado. */
    private function cotizacionCon(int $usuarioId): \App\Models\Consulta
    {
        $cliente = Empresa::create(['nombre' => 'Cliente Ejemplo SA']);
        $consulta = $cliente->consultas()->create([
            'tipo' => 'Cotizacion',
            'fecha' => now()->toDateString(),
            'usuario_id' => $usuarioId,
        ]);
        $consulta->lineas()->create(['orden' => 0, 'descripcion' => 'Barra de titanio Ø20', 'cantidad' => 10, 'diametro_mm' => 20]);
        $consulta->lineas()->create(['orden' => 1, 'descripcion' => 'Alambre de platino Ø0,5', 'cantidad' => 50, 'diametro_mm' => 0.5]);
        $consulta->lineas()->create(['orden' => 2, 'descripcion' => 'Renglón quitado', 'quitada' => true]);

        return $consulta;
    }

    public function test_crea_un_pedido_desde_una_cotizacion_copiando_los_renglones(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $proveedor = $this->proveedor();
        $consulta = $this->cotizacionCon($user->id);

        $r = $this->postJson('/api/pedidos-proveedor', [
            'empresa_id' => $proveedor->id,
            'consulta_id' => $consulta->id,
            'observaciones' => 'Urge para la semana que viene.',
        ])->assertSuccessful();

        // Número correlativo por año, y sólo los dos renglones vigentes.
        $this->assertSame('RFQ-'.now()->format('Y').'-0001', $r->json('data.numero'));
        $this->assertSame('Borrador', $r->json('data.estado'));
        $this->assertSame($proveedor->id, $r->json('data.proveedor_id'));
        $this->assertSame(2, $r->json('data.lineas_cuenta'));

        $pedido = PedidoProveedor::firstOrFail();
        $this->assertSame(2, $pedido->lineas()->count());
        $this->assertSame('Barra de titanio Ø20', $pedido->lineas()->first()->descripcion);
    }

    public function test_rechaza_una_empresa_que_no_es_proveedor(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $cliente = Empresa::create(['nombre' => 'Solo Cliente SA']);
        $cliente->relaciones()->create(['relacion' => 'Cliente']);

        $this->postJson('/api/pedidos-proveedor', ['empresa_id' => $cliente->id])
            ->assertStatus(422);

        $this->assertSame(0, PedidoProveedor::count());
    }

    public function test_cambia_el_estado(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $proveedor = $this->proveedor();
        $pedido = $this->postJson('/api/pedidos-proveedor', ['empresa_id' => $proveedor->id])
            ->assertSuccessful()->json('data.id');

        $this->putJson("/api/pedidos-proveedor/{$pedido}/estado", ['estado' => 'Enviado'])
            ->assertSuccessful()
            ->assertJsonPath('data.estado', 'Enviado');

        $this->putJson("/api/pedidos-proveedor/{$pedido}/estado", ['estado' => 'Cualquiera'])
            ->assertStatus(422);
    }

    /** Un proveedor con un contacto que tiene mail cargado. */
    private function conMail(Empresa $empresa, string $mail): Empresa
    {
        $tipo = \App\Models\TipoMedio::firstOrCreate(['nombre' => 'Mail']);
        $contacto = $empresa->contactos()->create(['nombre' => 'Ventas', 'principal' => true]);
        \App\Models\ContactoMedio::create(['contacto_id' => $contacto->id, 'tipo_medio_id' => $tipo->id, 'valor' => $mail]);

        return $empresa;
    }

    public function test_pide_a_varios_proveedores_y_el_envio_es_simulado(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $conMail = $this->conMail($this->proveedor('Metales Uno SRL'), 'ventas@metales-uno.test');
        $sinMail = $this->proveedor('Metales Dos SA');
        $consulta = $this->cotizacionCon($user->id);

        // La lista para elegir trae el mail de cada uno, si lo tiene.
        $lista = collect($this->getJson('/api/pedidos-proveedor/proveedores')->assertSuccessful()->json('data'))->keyBy('id');
        $this->assertSame('ventas@metales-uno.test', $lista[$conMail->id]['correo']);
        $this->assertNull($lista[$sinMail->id]['correo']);

        $r = $this->postJson('/api/pedidos-proveedor/varios', [
            'empresa_ids' => [$conMail->id, $sinMail->id],
            'consulta_id' => $consulta->id,
            'enviar' => true,
        ])->assertSuccessful();

        // Un pedido por proveedor, los dos con los mismos renglones y ya enviados.
        $this->assertSame(2, PedidoProveedor::count());
        $this->assertSame(['Enviado', 'Enviado'], array_column($r->json('data'), 'estado'));

        $uno = PedidoProveedor::where('empresa_id', $conMail->id)->firstOrFail();
        $this->assertSame('ventas@metales-uno.test', $uno->enviado_a);
        $this->assertTrue((bool) $uno->envio_simulado);
        $this->assertStringContainsString('Barra de titanio Ø20', $uno->correo_cuerpo);
        $this->assertStringContainsString($uno->numero, $uno->correo_cuerpo);

        // Al que no tiene mail no se le arma envío; queda registrado igual.
        $this->assertNull(PedidoProveedor::where('empresa_id', $sinMail->id)->value('enviado_a'));
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\PedidoAProveedor::class, 1);
    }

    /** A uno todo el proyecto y a otro solo un ítem; al del exterior, el correo en inglés (Roberto, 28-12-2026). */
    public function test_cada_proveedor_recibe_sus_renglones_y_al_exterior_se_le_escribe_en_ingles(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $todo = $this->proveedor('Metales Uno SRL');
        $afuera = $this->proveedor('Steel Example Inc');
        $afuera->update(['pais_id' => \App\Models\Pais::create(['nombre' => 'Estados Unidos'])->id]);
        $consulta = $this->cotizacionCon($user->id);
        [$titanio, $platino] = $consulta->lineas()->where('quitada', false)->orderBy('orden')->pluck('id')->all();

        $r = $this->postJson('/api/pedidos-proveedor/varios', [
            'empresa_ids' => [$todo->id, $afuera->id],
            'consulta_id' => $consulta->id,
            'lineas_por_empresa' => [$todo->id => [$titanio, $platino], $afuera->id => [$platino]],
        ])->assertSuccessful();

        $porProveedor = collect($r->json('data'))->keyBy('proveedor_id');
        $this->assertSame(2, $porProveedor[$todo->id]['lineas_cuenta']);
        $this->assertSame(1, $porProveedor[$afuera->id]['lineas_cuenta']);
        $this->assertSame('Alambre de platino Ø0,5', PedidoProveedor::where('empresa_id', $afuera->id)->firstOrFail()->lineas()->value('descripcion'));

        $pedido = $this->getJson('/api/pedidos-proveedor/'.$porProveedor[$afuera->id]['id'])->assertSuccessful()->json('data');
        $this->assertSame('en', $pedido['idioma']);
        $this->assertStringContainsString('Request for quotation', $pedido['correo_en']['mm']['asunto']);
        $this->assertStringContainsString('delivery time for each item', $pedido['correo_en']['mm']['cuerpo']);
        $this->assertSame('es', $this->getJson('/api/pedidos-proveedor/'.$porProveedor[$todo->id]['id'])->json('data.idioma'));

        // Sin ningún renglón para un proveedor no se crea nada.
        $this->postJson('/api/pedidos-proveedor/varios', [
            'empresa_ids' => [$todo->id],
            'consulta_id' => $consulta->id,
            'lineas_por_empresa' => [$todo->id => []],
        ])->assertStatus(422);
        $this->assertSame(2, PedidoProveedor::count());
    }

    public function test_el_envio_real_exige_el_mail_del_proveedor(): void
    {
        config(['mail.compras_envio_real' => true]);
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);

        $pedido = $this->postJson('/api/pedidos-proveedor', ['empresa_id' => $this->proveedor()->id])->json('data.id');

        $this->postJson("/api/pedidos-proveedor/{$pedido}/enviar")->assertStatus(422);
        $this->assertSame('Borrador', PedidoProveedor::findOrFail($pedido)->estado);
    }

    public function test_lee_la_respuesta_del_proveedor_y_descarta_precios_inventados(): void
    {
        config(['services.openai.key' => 'clave-de-prueba', 'services.openai.url' => 'https://ia.test/v1']);
        $dolar = \App\Models\Moneda::create(['nombre' => 'DOLAR DE PRUEBA', 'moneda_base' => 'Dolar']);
        \Illuminate\Support\Facades\Http::fake(['ia.test/*' => \Illuminate\Support\Facades\Http::response([
            'choices' => [['message' => ['content' => json_encode([
                'moneda' => 'dolares',
                'validez_dias' => 15,
                'plazo_entrega' => '10 días hábiles',
                'lineas' => [
                    ['renglon' => 1, 'precio_unitario' => '1.185', 'plazo' => 'en stock'], // miles como se escriben acá; su plazo aparte
                    ['renglon' => 2, 'precio_unitario' => 999], // no está en el texto
                ],
            ])]]],
        ])]);

        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);
        $pedido = PedidoProveedor::findOrFail($this->postJson('/api/pedidos-proveedor', [
            'empresa_id' => $this->proveedor()->id,
            'consulta_id' => $this->cotizacionCon($user->id)->id,
        ])->json('data.id'));

        $r = $this->postJson("/api/pedidos-proveedor/{$pedido->id}/leer-respuesta", [
            'texto' => "Buenas, la barra sale US$ 1.185 c/u. El alambre lo consultamos.\nValidez 15 días, entrega 10 días hábiles.",
        ])->assertSuccessful();

        $this->assertSame($dolar->id, $r->json('data.moneda_id'));
        $this->assertSame(15, $r->json('data.validez_dias'));
        $this->assertSame([['pedido_proveedor_linea_id' => $pedido->lineas[0]->id, 'precio_unitario' => 1185, 'plazo' => 'en stock']], $r->json('data.lineas'));
        $this->assertSame(1, $r->json('data.descartados'));

        // El plazo del ítem se guarda con la oferta y sale en el comparador.
        $oferta = $this->postJson('/api/ofertas-proveedor', [
            'pedido_proveedor_id' => $pedido->id,
            'plazo_entrega' => '10 días hábiles',
            'lineas' => [['pedido_proveedor_linea_id' => $pedido->lineas[0]->id, 'precio_unitario' => 1185, 'plazo' => 'en stock']],
        ])->assertSuccessful();
        $this->assertSame('en stock', $oferta->json('data.lineas.0.plazo'));
        // De qué proyecto es: el cliente de la cotización.
        $this->assertSame('Cliente Ejemplo SA', $oferta->json('data.cliente'));
        $this->assertNull($oferta->json('data.lineas.1.plazo'));
        $items = $this->getJson('/api/ofertas-proveedor/comparador?consulta_id='.$pedido->consulta_id)->assertSuccessful()->json('items');
        $this->assertSame('en stock', collect($items)->firstWhere('consulta_linea_id', $pedido->lineas[0]->consulta_linea_id)['precios'][$oferta->json('data.id')]['plazo']);
    }

    public function test_las_medidas_van_en_pulgadas_y_pies_con_los_milimetros_al_lado(): void
    {
        $linea = new \App\Models\PedidoProveedorLinea(['cantidad' => 4, 'diametro_mm' => 50, 'largo_mm' => 6000]);
        $linea->setRelation('material', new \App\Models\Material(['nombre' => 'INCONEL 625']));
        $linea->setRelation('forma', null);
        $linea->setRelation('unidad', null);

        $this->assertSame('4 - INCONEL 625 Ø50 × 6.000 mm', $linea->textoParaProveedor());
        $this->assertSame('4 - INCONEL 625 Ø2" × 19,7 ft (Ø50 × 6.000 mm)', $linea->textoParaProveedor('pulgadas'));
        $this->assertSame('1 3/8"', \App\Models\PedidoProveedorLinea::pulgadas(35));
        $this->assertSame('1/8"', \App\Models\PedidoProveedorLinea::pulgadas(3));
    }

    public function test_el_correo_se_edita_antes_de_mandar_y_se_recuerda_el_sistema_de_medidas(): void
    {
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);
        $proveedor = $this->proveedor();
        $consulta = $this->cotizacionCon($user->id);

        $pedido = $this->postJson('/api/pedidos-proveedor', ['empresa_id' => $proveedor->id, 'consulta_id' => $consulta->id])
            ->assertSuccessful()->json('data');
        // El sistema propone el correo en los dos sistemas; sin datos, en milímetros.
        $this->assertSame('mm', $pedido['medidas']);
        $this->assertStringContainsString('Barra de titanio Ø20', $pedido['correo_propuesto']['mm']['cuerpo']);
        $this->assertStringContainsString('pulgadas', $pedido['correo_propuesto']['pulgadas']['cuerpo']);

        $this->postJson("/api/pedidos-proveedor/{$pedido['id']}/enviar", [
            'asunto' => 'Cotización urgente',
            'cuerpo' => "Hola, ¿nos cotizan 10 barras de titanio de 3/4\"? Norma ASTM B348.",
            'medidas' => 'pulgadas',
        ])->assertSuccessful()->assertJsonPath('data.correo_asunto', 'Cotización urgente');

        $guardado = PedidoProveedor::findOrFail($pedido['id']);
        $this->assertSame('pulgadas', $guardado->medidas);
        $this->assertStringContainsString('ASTM B348', $guardado->correo_cuerpo);

        // El próximo pedido a ese proveedor ya propone pulgadas.
        $otro = $this->postJson('/api/pedidos-proveedor', ['empresa_id' => $proveedor->id])->json('data');
        $this->assertSame('pulgadas', $otro['medidas']);
    }

    public function test_lee_la_respuesta_desde_un_excel_y_lo_guarda_con_la_oferta(): void
    {
        \Illuminate\Support\Facades\Storage::fake();
        config(['services.openai.key' => 'clave-de-prueba', 'services.openai.url' => 'https://ia.test/v1']);
        \Illuminate\Support\Facades\Http::fake(['ia.test/*' => \Illuminate\Support\Facades\Http::response([
            'choices' => [['message' => ['content' => json_encode(['lineas' => [['renglon' => 1, 'precio_unitario' => 1185]]])]]],
        ])]);
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);
        $pedido = PedidoProveedor::findOrFail($this->postJson('/api/pedidos-proveedor', [
            'empresa_id' => $this->proveedor()->id, 'consulta_id' => $this->cotizacionCon($user->id)->id,
        ])->json('data.id'));

        $excel = (new \App\Services\PlanillaXlsx)->escribir([['Item', 'Precio'], ['Barra titanio', 1185]]);
        $r = $this->post("/api/pedidos-proveedor/{$pedido->id}/leer-respuesta", [
            'archivo' => \Illuminate\Http\UploadedFile::fake()->createWithContent('oferta.xlsx', $excel),
        ], ['Accept' => 'application/json'])->assertSuccessful();

        $this->assertSame([['pedido_proveedor_linea_id' => $pedido->lineas[0]->id, 'precio_unitario' => 1185, 'plazo' => null]], $r->json('data.lineas'));
        // El Excel tiene texto: el precio se comprobó contra lo escrito y queda guardado para la oferta.
        $ruta = $r->json('data.archivo');
        $this->assertStringStartsWith("ofertas/{$pedido->id}/", $ruta);
        \Illuminate\Support\Facades\Storage::assertExists($ruta);

        $oferta = $this->postJson('/api/ofertas-proveedor', [
            'pedido_proveedor_id' => $pedido->id, 'respuesta_archivo' => $ruta, 'respuesta_archivo_nombre' => 'oferta.xlsx',
        ])->assertSuccessful()->assertJsonPath('data.respuesta_archivo_nombre', 'oferta.xlsx');
        $this->get("/api/ofertas-proveedor/{$oferta->json('data.id')}/archivo")->assertSuccessful();

        // Un archivo de otro pedido no se puede colgar de esta oferta.
        $this->postJson('/api/ofertas-proveedor', ['pedido_proveedor_id' => $pedido->id, 'respuesta_archivo' => 'ofertas/999/x.pdf'])
            ->assertStatus(422);
    }

    public function test_lee_la_respuesta_desde_una_foto_y_pide_revisarla(): void
    {
        \Illuminate\Support\Facades\Storage::fake();
        config(['services.openai.key' => 'clave-de-prueba', 'services.openai.url' => 'https://ia.test/v1']);
        \Illuminate\Support\Facades\Http::fake(['ia.test/*' => \Illuminate\Support\Facades\Http::response([
            'choices' => [['message' => ['content' => json_encode(['lineas' => [['renglon' => 2, 'precio_unitario' => 7.5]]])]]],
        ])]);
        $user = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($user);
        $pedido = PedidoProveedor::findOrFail($this->postJson('/api/pedidos-proveedor', [
            'empresa_id' => $this->proveedor()->id, 'consulta_id' => $this->cotizacionCon($user->id)->id,
        ])->json('data.id'));

        $r = $this->post("/api/pedidos-proveedor/{$pedido->id}/leer-respuesta", [
            'archivo' => \Illuminate\Http\UploadedFile::fake()->image('respuesta.png'),
        ], ['Accept' => 'application/json'])->assertSuccessful();

        // En una foto no hay texto contra qué comprobar: el precio se propone y se avisa que hay que revisarlo.
        $this->assertSame(7.5, $r->json('data.lineas.0.precio_unitario'));
        $this->assertStringContainsString('una imagen', $r->json('data.aviso'));
        \Illuminate\Support\Facades\Http::assertSent(fn ($req) => str_contains(json_encode($req->data()), 'image_url'));

        // Algo que no es foto, PDF ni planilla no se acepta.
        $this->post("/api/pedidos-proveedor/{$pedido->id}/leer-respuesta", [
            'archivo' => \Illuminate\Http\UploadedFile::fake()->create('virus.exe', 10),
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }
}

