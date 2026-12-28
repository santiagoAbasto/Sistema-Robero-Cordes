<?php

use App\Http\Controllers\AlternativaController;
use App\Http\Controllers\AntecedenteController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BuscadorController;
use App\Http\Controllers\CordesController;
use App\Http\Controllers\CatalogoController;
use App\Http\Controllers\CondicionesController;
use App\Http\Controllers\ConsultaController;
use App\Http\Controllers\ConsultaEscrituraController;
use App\Http\Controllers\DireccionController;
use App\Http\Controllers\EmpresaController;
use App\Http\Controllers\EmpresaEscrituraController;
use App\Http\Controllers\EmpresaFusionController;
use App\Http\Controllers\EnviosController;
use App\Http\Controllers\FormaController;
use App\Http\Controllers\ListasController;
use App\Http\Controllers\HistorialController;
use App\Http\Controllers\OfertaProveedorController;
use App\Http\Controllers\OrdenCompraController;
use App\Http\Controllers\PdfController;
use App\Http\Controllers\PedidoProveedorController;
use App\Http\Controllers\PermisoController;
use App\Http\Controllers\ReportesController;
use App\Http\Controllers\ResumenController;
use App\Http\Controllers\TiposDeCondicionController;
use App\Http\Controllers\UsuarioController;
use Illuminate\Support\Facades\Route;

/*
  Que version esta corriendo. Publica y sin token a proposito.

  Sirve para una sola cosa, que ya costo caro: saber si el servidor tiene el
  ultimo cambio o si todavia esta sirviendo el build anterior. Sin esto, un
  arreglo que anda en local y "sigue fallando" en el servidor no se distingue
  de un arreglo que no anda.
*/
// La hoja armada para abrirla con su nombre: sin token, la dirección es la clave.
Route::get('/hojas/{clave}/{nombre}', [PdfController::class, 'hoja'])->where('clave', '[A-Za-z0-9]{40}');

Route::get('/version', fn () => [
    'commit' => substr((string) env('RAILWAY_GIT_COMMIT_SHA', 'local'), 0, 7),
    'mensaje' => env('RAILWAY_GIT_COMMIT_MESSAGE'),
    'desplegado' => env('RAILWAY_DEPLOYMENT_ID') ? true : false,
    'ahora' => now()->toDateTimeString(),
]);

Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Los numeros de la pantalla de inicio.
    Route::get('/resumen', [ResumenController::class, 'index']);

    // Lo que el sistema propone al armar alternativas: sale del historial.
    Route::get('/alternativas/sugerencias', [AlternativaController::class, 'sugerencias']);

    // Formas y sus cuentas de peso. Ojo con el orden de las rutas fijas.
    Route::get('/formas', [FormaController::class, 'index']);
    Route::post('/formas', [FormaController::class, 'store']);
    Route::post('/formas/probar', [FormaController::class, 'probar']);
    Route::post('/formas/orden', [FormaController::class, 'ordenar']);
    // Todas las formas en una planilla de Excel, para bajar y volver a subir.
    Route::get('/formas/planilla', [FormaController::class, 'exportar']);
    Route::post('/formas/planilla', [FormaController::class, 'importar']);
    Route::put('/formas/{forma}', [FormaController::class, 'update']);
    // Si ya tiene cotizaciones no se borra: se desactiva. Lo decide el servidor.
    Route::delete('/formas/{forma}', [FormaController::class, 'destroy']);

    // Configuracion: las listas y los juegos de condiciones que edita la empresa.
    Route::get('/config/listas', [ListasController::class, 'index']);
    Route::post('/config/listas/{lista}', [ListasController::class, 'store']);
    Route::post('/config/listas/{lista}/orden', [ListasController::class, 'ordenar']);
    Route::put('/config/listas/{lista}/{id}', [ListasController::class, 'update']);
    Route::delete('/config/listas/{lista}/{id}', [ListasController::class, 'destroy']);
    Route::get('/config/condiciones', [CondicionesController::class, 'index']);
    Route::post('/config/condiciones', [CondicionesController::class, 'store']);
    Route::post('/config/condiciones/orden', [CondicionesController::class, 'ordenar']);
    Route::put('/config/condiciones/{condicion}', [CondicionesController::class, 'update']);
    Route::delete('/config/condiciones/{condicion}', [CondicionesController::class, 'destroy']);
    // La lista de condiciones de trabajo de la ficha ("Tipo de pago", "Flete") y los datos de cada una.
    Route::get('/config/condiciones-de-la-ficha', [TiposDeCondicionController::class, 'index']);
    Route::post('/config/condiciones-de-la-ficha', [TiposDeCondicionController::class, 'store']);
    Route::post('/config/condiciones-de-la-ficha/orden', [TiposDeCondicionController::class, 'ordenar']);
    Route::post('/config/condiciones-de-la-ficha/adoptar', [TiposDeCondicionController::class, 'adoptar']);
    Route::put('/config/condiciones-de-la-ficha/{tipo}', [TiposDeCondicionController::class, 'update']);
    Route::post('/config/condiciones-de-la-ficha/{tipo}/unir', [TiposDeCondicionController::class, 'unir']);
    Route::delete('/config/condiciones-de-la-ficha/{tipo}', [TiposDeCondicionController::class, 'destroy']);
    Route::post('/config/condiciones-de-la-ficha/{tipo}/opciones', [TiposDeCondicionController::class, 'storeOpcion']);
    Route::put('/config/opciones-de-condicion/{opcion}', [TiposDeCondicionController::class, 'updateOpcion']);
    Route::post('/config/opciones-de-condicion/{opcion}/unir', [TiposDeCondicionController::class, 'unirOpcion']);
    Route::delete('/config/opciones-de-condicion/{opcion}', [TiposDeCondicionController::class, 'destroyOpcion']);
    // El texto que acompaña la hoja y la casilla desde la que sale el correo.
    Route::get('/config/envios', [EnviosController::class, 'index']);
    Route::put('/config/envios', [EnviosController::class, 'guardar']);
    Route::post('/config/envios/prueba', [EnviosController::class, 'prueba']);

    // Listas que el sistema propone (formas, materiales, monedas, unidades…).
    Route::get('/catalogos', [CatalogoController::class, 'index']);
    Route::get('/catalogos/materiales', [CatalogoController::class, 'materiales']);
    Route::post('/catalogos/materiales', [CatalogoController::class, 'crearMaterial']);
    Route::put('/catalogos/materiales/{material}', [CatalogoController::class, 'actualizarMaterial']);

    /* ------------------------------------------------------------- empresas */

    Route::get('/empresas', [EmpresaController::class, 'index']);
    Route::post('/empresas', [EmpresaEscrituraController::class, 'store']);

    // Ojo con el orden: {empresa} tiene que ir después de las rutas fijas,
    // si no "nueva" entraría acá y daría 404.
    Route::get('/empresas/{empresa}', [EmpresaController::class, 'show']);
    Route::put('/empresas/{empresa}', [EmpresaEscrituraController::class, 'update']);
    Route::post('/empresas/{empresa}/archivar', [EmpresaEscrituraController::class, 'archivar']);
    Route::post('/empresas/{empresa}/restaurar', [EmpresaEscrituraController::class, 'restaurar']);

    // Combinar dos fichas de la misma empresa: las parecidas, compararlas y juntarlas.
    Route::get('/empresas/{empresa}/parecidas', [EmpresaFusionController::class, 'parecidas']);
    Route::get('/empresas/{empresa}/combinar/{otra}', [EmpresaFusionController::class, 'comparar']);
    Route::post('/empresas/{empresa}/combinar', [EmpresaFusionController::class, 'combinar']);

    Route::get('/empresas/{empresa}/historial', [HistorialController::class, 'deEmpresa']);
    // Las revisiones de UNA cotizacion: un renglon por guardado, no por campo.
    Route::get('/consultas/{consulta}/revisiones', [HistorialController::class, 'revisionesDeConsulta']);

    // Predictivos de direccion. La credencial queda en el servidor.
    Route::get('/direcciones/sugerencias', [DireccionController::class, 'sugerencias']);
    Route::get('/direcciones/detalle', [DireccionController::class, 'detalle']);

    // Enlaces: web, redes y mapa
    Route::post('/empresas/{empresa}/enlaces', [EmpresaEscrituraController::class, 'guardarEnlace']);
    Route::put('/empresas/{empresa}/enlaces/{enlace}', [EmpresaEscrituraController::class, 'guardarEnlace']);
    Route::delete('/enlaces/{enlace}', [EmpresaEscrituraController::class, 'borrarEnlace']);

    // Contactos
    // Pegar el pie de un mail y que complete la ficha.
    Route::post('/empresas/leer-firma', [EmpresaEscrituraController::class, 'leerFirma']);

    Route::post('/empresas/{empresa}/contactos', [EmpresaEscrituraController::class, 'guardarContacto']);
    Route::put('/empresas/{empresa}/contactos/{contacto}', [EmpresaEscrituraController::class, 'guardarContacto']);
    Route::post('/contactos/{contacto}/archivar', [EmpresaEscrituraController::class, 'archivarContacto']);

    // Razones sociales
    Route::post('/empresas/{empresa}/razones-sociales', [EmpresaEscrituraController::class, 'guardarRazonSocial']);
    Route::put('/empresas/{empresa}/razones-sociales/{razon}', [EmpresaEscrituraController::class, 'guardarRazonSocial']);
    Route::post('/razones-sociales/{razon}/archivar', [EmpresaEscrituraController::class, 'archivarRazonSocial']);

    // Condiciones de trabajo (los campos propios de cada empresa)
    Route::post('/empresas/{empresa}/campos', [EmpresaEscrituraController::class, 'guardarCampo']);
    Route::put('/empresas/{empresa}/campos/{campo}', [EmpresaEscrituraController::class, 'guardarCampo']);
    Route::delete('/campos/{campo}', [EmpresaEscrituraController::class, 'borrarCampo']);

    // Consultas de una empresa
    Route::post('/empresas/{empresa}/consultas', [ConsultaEscrituraController::class, 'store']);

    /* ------------------------------------------------------------ consultas */

    // Precarga desde el texto que mandó el cliente.
    /* --------------------------------------- datos del sistema anterior */
    Route::get('/migracion', [\App\Http\Controllers\MigracionController::class, 'estado']);
    Route::post('/migracion/importar', [\App\Http\Controllers\MigracionController::class, 'importar']);
    Route::get('/migracion/sin-densidad', [\App\Http\Controllers\MigracionController::class, 'materialesSinDensidad']);
    // TEMPORAL: la pantalla de antes/ahora para que CORDES revise la carga.
    Route::get('/migracion/comparacion', [\App\Http\Controllers\MigracionController::class, 'comparacion']);

    Route::post('/consultas/interpretar', [ConsultaEscrituraController::class, 'interpretar']);

    // Antecedentes: el pedido ya leido vuelve con las cotizaciones mas parecidas.
    Route::post('/antecedentes/buscar', [AntecedenteController::class, 'buscar']);
    // Elegir lineas de una o varias cotizaciones viejas y armar con ellas un borrador.
    Route::post('/antecedentes/armar', [ConsultaEscrituraController::class, 'desdeAntecedentes']);

    // Cómo viene leyendo los pedidos de los clientes y qué aprendió de lo que se corrigió a mano.
    Route::get('/ia/aprendizaje', fn (\Illuminate\Http\Request $r, \App\Services\AprendizajeDePedidos $a) => $a->informe((int) $r->query('dias', 90)));
    // Una forma o unidad mal aprendida se deja de usar: no se borra, y no se vuelve a aprender.
    Route::put('/ia/aprendidos/{alias}', fn (\Illuminate\Http\Request $r, \App\Models\AliasAprendido $alias) => tap($alias)->update($r->validate(['activo' => ['required', 'boolean']])));

    /* --------------------------------------------------- seguimiento */
    // La campanita: lo que necesita atencion ahora.
    Route::get('/seguimiento/pendientes', [\App\Http\Controllers\SeguimientoController::class, 'pendientes']);
    // El balance del periodo, con su fecha de generacion.
    Route::get('/reportes/seguimiento', [\App\Http\Controllers\SeguimientoController::class, 'reporte']);

    // Los reportes: por material, por empresa (o por año), compras y comprobantes, ranking y vencimientos.
    // (El de seguimiento, de más arriba, se registró antes y es el que atiende /reportes/seguimiento.)
    Route::get('/reportes/{reporte}/exportar', [ReportesController::class, 'exportar']);
    Route::get('/reportes/{reporte}', [ReportesController::class, 'show']);

    // El buscador único (reemplaza a los cuatro del menú). El Excel va antes: es otra ruta, no un id.
    Route::get('/buscar/exportar', [BuscadorController::class, 'exportar']);
    // Cordes IA: cuesta una consulta a la IA por pregunta, así que tiene tope por minuto.
    Route::post('/buscar/interpretar', [BuscadorController::class, 'interpretar'])->middleware('throttle:30,1');
    // Cordes IA: contesta con los datos del sistema. Cada pregunta puede costar varias consultas a la IA: tope por minuto.
    Route::post('/cordes/preguntar', [CordesController::class, 'preguntar'])->middleware('throttle:20,1');
    Route::post('/cordes/analizar', [CordesController::class, 'analizar'])->middleware('throttle:60,1');
    Route::get('/buscar', [BuscadorController::class, 'buscar']);

    Route::get('/consultas', [ConsultaController::class, 'index']);
    // La papelera: borradores descartados que se pueden restaurar (solo admin).
    // Va antes de /consultas/{consulta} para que no la capture como un id.
    Route::get('/consultas-eliminados', [ConsultaController::class, 'eliminados']);
    Route::get('/consultas/{consulta}', [ConsultaController::class, 'show']);
    Route::put('/consultas/{consulta}', [ConsultaEscrituraController::class, 'update']);
    Route::delete('/consultas/{consulta}', [ConsultaEscrituraController::class, 'destroy']);
    // Sacar un borrador de la papelera. El binding tiene que ver los borrados.
    Route::post('/consultas/{consulta}/restaurar', [ConsultaEscrituraController::class, 'restaurar'])->withTrashed();

    Route::get('/consultas/{consulta}/borradores', [ConsultaController::class, 'borradores']);
    Route::get('/consultas/{consulta}/relacionadas', [ConsultaController::class, 'relacionadas']);
    Route::post('/consultas/{consulta}/copiar', [ConsultaEscrituraController::class, 'copiar']);
    Route::post('/consultas/{consulta}/confirmar', [ConsultaEscrituraController::class, 'confirmar']);
    // Versiones: 2026-0001 R0, R1, R2. Lo emitido no se edita, se revisa.
    Route::post('/consultas/{consulta}/emitir', [ConsultaEscrituraController::class, 'emitir']);
    Route::post('/consultas/{consulta}/revision', [ConsultaEscrituraController::class, 'nuevaRevision']);
    Route::get('/consultas/{consulta}/versiones', [ConsultaController::class, 'versiones']);
    Route::post('/consultas/{consulta}/estado', [ConsultaEscrituraController::class, 'cambiarEstado']);
    // Corregir el tipo (Cotizacion <-> Pedido) de una ya emitida, sin rehacerla.
    Route::post('/consultas/{consulta}/tipo', [ConsultaEscrituraController::class, 'cambiarTipo']);
    // El N° de pedido del cliente se corrige sin revision nueva.
    Route::put('/consultas/{consulta}/nro-pedido', [ConsultaEscrituraController::class, 'cambiarNroDePedido']);
    // Anular una emitida que salio mal: no se lista ni se busca, sigue en la ficha.
    Route::post('/consultas/{consulta}/anular', [ConsultaEscrituraController::class, 'anular']);
    Route::post('/consultas/{consulta}/reactivar', [ConsultaEscrituraController::class, 'reactivar']);
    // Pedido interno, remito, factura y tipo de cambio de una vendida.
    Route::put('/consultas/{consulta}/venta', [ConsultaEscrituraController::class, 'datosDeLaVenta']);
    Route::put('/consultas/{consulta}/nota', [ConsultaEscrituraController::class, 'cambiarNota']);
    Route::put('/consultas/{consulta}/compra', [ConsultaEscrituraController::class, 'marcarCompra']);
    Route::post('/consultas/{consulta}/archivos', [ConsultaEscrituraController::class, 'agregarArchivo']);
    Route::get('/consultas/{consulta}/archivos/{archivo}', [ConsultaEscrituraController::class, 'bajarArchivo']);
    Route::post('/consultas/{consulta}/comprobantes', [ConsultaEscrituraController::class, 'agregarComprobante']);
    Route::put('/consultas/{consulta}/comprobantes/{comprobante}', [ConsultaEscrituraController::class, 'editarComprobante']);
    Route::delete('/consultas/{consulta}/comprobantes/{comprobante}', [ConsultaEscrituraController::class, 'borrarComprobante']);
    // El PDF de la factura, el remito o la nota, de la carpeta de red.
    Route::get('/consultas/{consulta}/comprobantes/{comprobante}/pdf/{cual}', [ConsultaEscrituraController::class, 'pdfDeComprobante'])
        ->whereIn('cual', ['emitido', 'escaneado']);
    Route::post('/consultas/{consulta}/observaciones', [ConsultaEscrituraController::class, 'agregarObservacion']);
    Route::delete('/observaciones/{observacion}', [ConsultaEscrituraController::class, 'borrarObservacion']);
    Route::put('/observaciones/{observacion}', [ConsultaEscrituraController::class, 'editarObservacion']);
    Route::post('/consultas/{consulta}/impresiones', [ConsultaEscrituraController::class, 'registrarImpresion']);

    /* ---------------------------------------- compras: pedidos a proveedores */
    // RFQ: se le pide precio a un proveedor por una lista de materiales.
    Route::get('/pedidos-proveedor', [PedidoProveedorController::class, 'index']);
    Route::post('/pedidos-proveedor', [PedidoProveedorController::class, 'store']);
    // Antes que /{pedidoProveedor}: si no, "varios" y "proveedores" entran como un id.
    Route::post('/pedidos-proveedor/varios', [PedidoProveedorController::class, 'varios']);
    Route::get('/pedidos-proveedor/proveedores', [PedidoProveedorController::class, 'proveedores']);
    Route::get('/pedidos-proveedor/{pedidoProveedor}', [PedidoProveedorController::class, 'show']);
    Route::post('/pedidos-proveedor/{pedidoProveedor}/enviar', [PedidoProveedorController::class, 'enviar']);
    Route::post('/pedidos-proveedor/{pedidoProveedor}/leer-respuesta', [PedidoProveedorController::class, 'leerRespuesta']);
    Route::put('/pedidos-proveedor/{pedidoProveedor}/estado', [PedidoProveedorController::class, 'estado']);
    // Ofertas: lo que el proveedor responde al pedido, con precio por renglón.
    Route::get('/ofertas-proveedor', [OfertaProveedorController::class, 'index']);
    // Comparador por cotización: va antes de /{ofertaProveedor} para que no lo capture como id.
    Route::get('/ofertas-proveedor/comparador', [OfertaProveedorController::class, 'comparador']);
    Route::get('/ofertas-proveedor/costeo', [OfertaProveedorController::class, 'costeo']);
    Route::post('/ofertas-proveedor/costeo/planilla', [OfertaProveedorController::class, 'subirPlantillaDeCosteo']);
    Route::post('/ofertas-proveedor', [OfertaProveedorController::class, 'store']);
    Route::get('/ofertas-proveedor/{ofertaProveedor}', [OfertaProveedorController::class, 'show']);
    Route::get('/ofertas-proveedor/{ofertaProveedor}/archivo', [OfertaProveedorController::class, 'archivo']);
    // Órdenes de compra: se emiten a partir de una oferta elegida.
    Route::get('/ordenes-compra', [OrdenCompraController::class, 'index']);
    Route::post('/ordenes-compra', [OrdenCompraController::class, 'store']);
    // Lo elegido ítem por ítem en el comparador: una OC por proveedor.
    Route::post('/ordenes-compra/desde-comparador', [OrdenCompraController::class, 'desdeComparador']);
    Route::get('/ordenes-compra/{ordenCompra}', [OrdenCompraController::class, 'show']);
    Route::put('/ordenes-compra/{ordenCompra}/estado', [OrdenCompraController::class, 'estado']);
    Route::put('/ordenes-compra/{ordenCompra}/origen', [OrdenCompraController::class, 'origen']);

    // Quien ve que
    // Alta, baja y modificacion de usuarios. Solo administradores.
    Route::get('/usuarios', [UsuarioController::class, 'index']);
    Route::post('/usuarios', [UsuarioController::class, 'guardar']);
    Route::put('/usuarios/{usuario}', [UsuarioController::class, 'guardar']);
    Route::post('/usuarios/{usuario}/baja', [UsuarioController::class, 'baja']);
    Route::post('/usuarios/{usuario}/alta', [UsuarioController::class, 'alta']);

    Route::get('/permisos', [PermisoController::class, 'index']);
    Route::put('/permisos/{usuario}', [PermisoController::class, 'actualizar']);
    Route::put('/empresas/{empresa}/visibilidad', [PermisoController::class, 'visibilidad']);

    // La hoja que recibe el cliente. Los datos de contacto se eligen al imprimir.
    Route::get('/consultas/{consulta}/pdf', [PdfController::class, 'cotizacion']);
    // La misma hoja, adjunta en un correo que manda el servidor.
    Route::post('/consultas/{consulta}/correo', [PdfController::class, 'porCorreo']);
});
