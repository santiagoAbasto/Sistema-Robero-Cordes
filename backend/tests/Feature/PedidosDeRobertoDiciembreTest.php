<?php

namespace Tests\Feature;

use App\Models\Consulta;
use App\Models\ConsultaLinea;
use App\Models\Empresa;
use App\Models\User;
use App\Services\ComprobantesEnRed;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Lo que pidio el cliente el 16-12-2026 (nombres ficticios: el repo es publico):
 * corregir el N° de pedido sin revision nueva, anular una emitida, registrar
 * una O/C rechazada y abrir el PDF de los comprobantes desde la carpeta de red.
 */
class PedidosDeRobertoDiciembreTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Consulta $emitida;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosSeeder::class);
        $usuario = User::factory()->create(['role' => 'Administrador']);
        Sanctum::actingAs($usuario);

        $this->empresa = Empresa::create(['nombre' => 'Metales Uno SRL']);
        $this->emitida = Consulta::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'Cotizacion', 'fecha' => '2026-12-16',
            'estado' => 'Borrador', 'usuario_id' => $usuario->id, 'solicitud_nro' => 'OC-1',
        ]);
        ConsultaLinea::create([
            'consulta_id' => $this->emitida->id, 'orden' => 1, 'descripcion' => 'Item 1',
            'cantidad' => 1, 'precio_unitario' => 100, 'importe' => 100,
        ]);
        $this->postJson("/api/consultas/{$this->emitida->id}/emitir")->assertOk();
    }

    // --- N° de pedido -------------------------------------------------------

    public function test_el_numero_de_pedido_se_corrige_sin_revision_nueva(): void
    {
        $antes = $this->emitida->fresh()->revision;

        $this->putJson("/api/consultas/{$this->emitida->id}/nro-pedido", ['solicitud_nro' => ' OC-2 '])
            ->assertOk()->assertJsonPath('data.solicitud.nro', 'OC-2');

        $this->assertSame($antes, $this->emitida->fresh()->revision);
        $this->assertSame(1, Consulta::count());
    }

    // --- Anular -------------------------------------------------------------

    public function test_una_anulada_sale_de_los_listados_y_queda_en_la_ficha(): void
    {
        $this->postJson("/api/consultas/{$this->emitida->id}/anular", [])->assertStatus(422);

        $this->postJson("/api/consultas/{$this->emitida->id}/anular", ['motivo' => 'Salió con un error'])
            ->assertOk()->assertJsonPath('data.anulada.motivo', 'Salió con un error');

        $this->assertCount(0, $this->getJson('/api/consultas')->assertOk()->json('data'));

        // Se abre igual y en la ficha de la empresa sigue, marcada.
        $this->getJson("/api/consultas/{$this->emitida->id}")->assertOk()->assertJsonPath('data.anulada.motivo', 'Salió con un error');
        $ficha = $this->getJson("/api/empresas/{$this->empresa->id}")->assertOk()->json('data.cotizaciones');
        $this->assertCount(1, $ficha);
        $this->assertNotNull($ficha[0]['anulada']);

        // No se borro nada, y se puede reactivar.
        $this->assertNotNull(Consulta::withoutGlobalScope(Consulta::SIN_ANULADAS)->find($this->emitida->id));
        $this->postJson("/api/consultas/{$this->emitida->id}/reactivar")->assertOk()->assertJsonPath('data.anulada', null);
        $this->assertSame(1, Consulta::count());
    }

    public function test_un_borrador_no_se_anula(): void
    {
        $borrador = Consulta::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'Cotizacion', 'fecha' => '2026-12-16', 'estado' => 'Borrador',
            'usuario_id' => $this->emitida->usuario_id,
        ]);

        $this->postJson("/api/consultas/{$borrador->id}/anular", ['motivo' => 'x'])->assertStatus(422);
    }

    // --- O/C rechazada ------------------------------------------------------

    public function test_la_oc_rechazada_sale_de_una_vendida_y_deja_de_ser_venta(): void
    {
        $id = $this->emitida->id;

        // Sin haberla comprado no hay O/C que rechazar.
        $this->postJson("/api/consultas/{$id}/estado", ['estado' => 'O/C rechazada', 'comentario' => 'Falta de stock'])
            ->assertStatus(422);

        $this->postJson("/api/consultas/{$id}/estado", ['estado' => 'Vendida', 'nro_pedido_interno' => '555'])->assertOk();
        $this->postJson("/api/consultas/{$id}/estado", ['estado' => 'O/C rechazada'])->assertStatus(422);
        $this->postJson("/api/consultas/{$id}/estado", ['estado' => 'O/C rechazada', 'comentario' => 'Falta de stock'])
            ->assertOk()->assertJsonPath('estado', 'O/C rechazada');

        $c = Consulta::find($id);
        $this->assertSame('555', $c->nro_pedido_interno);
        $this->assertStringContainsString('Vendida -> O/C rechazada. Falta de stock', $c->observaciones()->latest('id')->first()->texto);
    }

    // --- PDF de los comprobantes --------------------------------------------

    public function test_el_numero_del_comprobante_va_en_doce_cifras(): void
    {
        $this->assertSame('000100036917', ComprobantesEnRed::doceCifras('0001-00036917'));
        $this->assertSame('000100036917', ComprobantesEnRed::doceCifras('100036917'));
        $this->assertSame('001000018409', ComprobantesEnRed::doceCifras('0010-00018409'));
        $this->assertSame('001000018409', ComprobantesEnRed::doceCifras('00010-00018409'));
        $this->assertSame('001000018409', ComprobantesEnRed::doceCifras('0001000018409'));
        $this->assertNull(ComprobantesEnRed::doceCifras('../../etc'));
        $this->assertNull(ComprobantesEnRed::doceCifras(null));
    }

    public function test_el_pdf_del_comprobante_sale_de_la_carpeta_de_red(): void
    {
        $carpeta = storage_path('framework/testing/comprobantes');
        File::deleteDirectory($carpeta);
        File::ensureDirectoryExists("$carpeta/Facturas/Electronicas");
        File::ensureDirectoryExists("$carpeta/Remitos");
        File::ensureDirectoryExists("$carpeta/Remitos Escaneados");
        File::put("$carpeta/Facturas/Electronicas/Fact A Electronica_COR_001000018409.pdf", '%PDF-1.4 factura');
        File::put("$carpeta/Remitos/Remitos Ventas_COR_000100036917.pdf", '%PDF-1.4 remito');
        File::put("$carpeta/Remitos Escaneados/Remito 0001-00036917.pdf", '%PDF-1.4 firmado');
        config(['comprobantes.carpeta' => $carpeta]);

        $id = $this->emitida->id;
        $this->postJson("/api/consultas/{$id}/estado", ['estado' => 'Vendida'])->assertOk();
        $this->postJson("/api/consultas/{$id}/comprobantes", ['tipo' => 'Factura', 'numero' => '0010-00018409'])->assertOk();
        $r = $this->postJson("/api/consultas/{$id}/comprobantes", ['tipo' => 'Remito', 'numero' => '0001-00036917'])->assertOk();
        $this->postJson("/api/consultas/{$id}/comprobantes", ['tipo' => 'Nota de crédito', 'numero' => '0010-00000001'])->assertOk();

        $comprobantes = collect(Consulta::find($id)->comprobantes()->orderBy('orden')->get());
        $lista = collect($this->getJson("/api/consultas/{$id}")->json('data.comprobantes'))->keyBy('id');
        $this->assertSame(['emitido'], $lista[$comprobantes[0]->id]['pdfs']);
        $this->assertSame(['emitido', 'escaneado'], $lista[$comprobantes[1]->id]['pdfs']);
        $this->assertSame([], $lista[$comprobantes[2]->id]['pdfs']);

        $pdf = $this->get("/api/consultas/{$id}/comprobantes/{$comprobantes[1]->id}/pdf/escaneado")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->get("/api/consultas/{$id}/comprobantes/{$comprobantes[2]->id}/pdf/emitido")->assertNotFound();

        File::deleteDirectory($carpeta);
    }

    public function test_la_letra_del_comprobante_elige_su_pdf_y_sin_letra_no_adivina(): void
    {
        $carpeta = storage_path('framework/testing/comprobantes-letra');
        File::deleteDirectory($carpeta);
        File::ensureDirectoryExists("$carpeta/Facturas/Electronicas");
        // El mismo número en dos numeradores: la A común es de otro cliente.
        File::put("$carpeta/Facturas/Electronicas/Fact A Electronica_COR_001000000358.pdf", '%PDF-1.4 otra');
        File::put("$carpeta/Facturas/Electronicas/Fact A Credito Elect_COR_001000000358.pdf", '%PDF-1.4 credito');
        config(['comprobantes.carpeta' => $carpeta]);

        $id = $this->emitida->id;
        $this->postJson("/api/consultas/{$id}/estado", ['estado' => 'Vendida'])->assertOk();
        $this->postJson("/api/consultas/{$id}/comprobantes", ['tipo' => 'Factura', 'letra' => 'CrA', 'numero' => '0010-00000358'])->assertOk();
        $this->postJson("/api/consultas/{$id}/comprobantes", ['tipo' => 'Factura', 'numero' => '0010-00000358'])->assertOk();
        $this->postJson("/api/consultas/{$id}/comprobantes", ['tipo' => 'Factura', 'letra' => 'B', 'numero' => '0010-00000358'])->assertOk();
        $this->postJson("/api/consultas/{$id}/comprobantes", ['tipo' => 'Factura', 'letra' => 'Z', 'numero' => '1'])->assertStatus(422);

        $comprobantes = Consulta::find($id)->comprobantes()->orderBy('orden')->get();
        $lista = collect($this->getJson("/api/consultas/{$id}")->json('data.comprobantes'))->keyBy('id');
        $this->assertSame('CrA', $lista[$comprobantes[0]->id]['letra']);
        $this->assertSame(['emitido'], $lista[$comprobantes[0]->id]['pdfs']);
        $this->assertSame([], $lista[$comprobantes[1]->id]['pdfs']);
        $this->assertSame([], $lista[$comprobantes[2]->id]['pdfs']);

        $pdf = $this->get("/api/consultas/{$id}/comprobantes/{$comprobantes[0]->id}/pdf/emitido")->assertOk();
        $this->assertSame('%PDF-1.4 credito', $pdf->getFile()->getContent());

        File::deleteDirectory($carpeta);
    }

    public function test_el_pedido_del_cliente_queda_adjunto_y_se_baja(): void
    {
        Storage::fake();
        $id = $this->emitida->id;

        $this->post("/api/consultas/{$id}/archivos", ['archivo' => UploadedFile::fake()->create('OC cliente.pdf', 20, 'application/pdf')])->assertOk();
        $this->post("/api/consultas/{$id}/archivos", ['archivo' => UploadedFile::fake()->create('pedido.xlsx', 20)])->assertOk();
        $this->post("/api/consultas/{$id}/archivos", ['archivo' => UploadedFile::fake()->create('virus.exe', 1)], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $archivos = $this->getJson("/api/consultas/{$id}")->json('data.archivos');
        $this->assertSame(['OC cliente.pdf', 'pedido.xlsx'], array_column($archivos, 'nombre'));

        $this->get("/api/consultas/{$id}/archivos/{$archivos[0]['id']}")->assertOk()->assertDownload('OC cliente.pdf');

        // El de otra cotización no se baja por esta.
        $otra = Consulta::create(['empresa_id' => $this->empresa->id, 'tipo' => 'Cotizacion', 'fecha' => '2026-12-16', 'estado' => 'Borrador', 'usuario_id' => $this->emitida->usuario_id]);
        $this->get("/api/consultas/{$otra->id}/archivos/{$archivos[0]['id']}")->assertNotFound();
    }
}
