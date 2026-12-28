import api from './api'
import type { Paginado } from '../types/indice'

/* ---------------------------------------------------------------------------
   Compras · Pedidos de cotización a proveedores (RFQ).

   Primera rebanada del módulo 4: se le pide precio a un proveedor (una Empresa
   con relacion 'Proveedor') por una lista de materiales, en general copiada de
   una cotización al cliente. Las ofertas, el comparador y la OC vienen después.
--------------------------------------------------------------------------- */

export const ESTADOS_PEDIDO = ['Borrador', 'Enviado', 'Respondido', 'Cerrado'] as const
export type EstadoPedido = (typeof ESTADOS_PEDIDO)[number]

export type PedidoProveedorLista = {
  id: number
  numero: string | null
  estado: EstadoPedido
  fecha: string | null
  proveedor: string | null
  proveedor_id: number
  consulta_id: number | null
  consulta_numero: string | null
  moneda: string | null
  usuario: string | null
  lineas_cuenta: number | null
}

export type LineaDePedido = {
  id: number
  material: string | null
  forma: string | null
  descripcion: string | null
  cantidad: number | null
  unidad: string | null
  medidas: string
}

export type PedidoProveedor = PedidoProveedorLista & {
  observaciones: string | null
  /** El correo con que se le pidió precio. envio_simulado: se armó pero no salió a nadie. */
  enviado_a: string | null
  enviado_el: string | null
  envio_simulado: boolean | null
  correo_asunto: string | null
  correo_cuerpo: string | null
  /** En qué medidas se le escribe: a Europa en mm, a Estados Unidos en pulgadas y pies. */
  medidas: Medidas
  /** El correo que arma el sistema en cada sistema de medidas; se edita antes de mandar. */
  correo_propuesto: Record<Medidas, { asunto: string; cuerpo: string }>
  /** El mismo correo en inglés, para el exterior, y el idioma que se sugiere por el país del proveedor. */
  correo_en: Record<Medidas, { asunto: string; cuerpo: string }>
  idioma: Idioma
  lineas: LineaDePedido[]
}

export type Medidas = 'mm' | 'pulgadas'

/** Un proveedor para elegir a quién pedirle precio, con el mail de su ficha si lo tiene. */
export type ProveedorParaPedir = { id: number; nombre: string; correo: string | null }

export async function listarProveedoresParaPedir() {
  const { data } = await api.get<{ data: ProveedorParaPedir[] }>('/pedidos-proveedor/proveedores')

  return data.data
}

export type Idioma = 'es' | 'en'

/** El mismo pedido a varios proveedores: uno por proveedor. Con enviar, sale el correo a cada uno. */
export async function crearPedidosVarios(payload: {
  empresa_ids: number[]
  consulta_id?: number | null
  /** Qué renglones de la cotización van a cada proveedor (por id de línea). Sin esto, todos a todos. */
  lineas_por_empresa?: Record<number, number[]>
  observaciones?: string
  enviar: boolean
}) {
  const { data } = await api.post<{ data: PedidoProveedor[] }>('/pedidos-proveedor/varios', payload)

  return data.data
}

/** Le manda el pedido al proveedor. asunto y cuerpo: el correo como quedó en pantalla, si se editó. */
export async function enviarPedido(
  id: number,
  para?: string,
  correo?: { asunto?: string; cuerpo?: string; medidas?: Medidas },
) {
  const { data } = await api.post<{ data: PedidoProveedor }>(`/pedidos-proveedor/${id}/enviar`, {
    para: para || undefined,
    ...correo,
  })

  return data.data
}

/** Lo que la IA leyó de la respuesta del proveedor: una propuesta para revisar, no se guarda. */
export type LecturaDeRespuesta = {
  moneda_id: number | null
  validez_dias: number | null
  plazo_entrega: string | null
  lineas: { pedido_proveedor_linea_id: number; precio_unitario: number; plazo?: string | null }[]
  descartados: number
  aviso: string | null
  /** El archivo subido, ya guardado: va con la oferta al guardarla. */
  archivo?: string
  archivo_nombre?: string
}

/** Lee el mail pegado y/o el archivo que mandó el proveedor (foto, PDF o Excel). */
export async function leerRespuestaProveedor(id: number, texto: string, archivo?: File | null) {
  const datos = new FormData()
  if (texto.trim()) datos.append('texto', texto)
  if (archivo) datos.append('archivo', archivo)
  const { data } = await api.post<{ data: LecturaDeRespuesta }>(`/pedidos-proveedor/${id}/leer-respuesta`, datos)

  return data.data
}

export async function listarPedidosProveedor(filtros?: { estado?: string; page?: number }) {
  const { data } = await api.get<Paginado<PedidoProveedorLista>>('/pedidos-proveedor', {
    params: { estado: filtros?.estado, page: filtros?.page },
  })

  return data
}

export async function verPedidoProveedor(id: number | string) {
  const { data } = await api.get<{ data: PedidoProveedor }>(`/pedidos-proveedor/${id}`)

  return data.data
}

export async function crearPedidoProveedor(payload: {
  empresa_id: number
  consulta_id?: number | null
  observaciones?: string
}) {
  const { data } = await api.post<{ data: PedidoProveedor }>('/pedidos-proveedor', payload)

  return data.data
}

export async function cambiarEstadoPedido(id: number, estado: EstadoPedido) {
  const { data } = await api.put<{ data: PedidoProveedor }>(`/pedidos-proveedor/${id}/estado`, {
    estado,
  })

  return data.data
}

/* ---------------------------------------------------------------------------
   Ofertas: lo que un proveedor responde a un pedido, con precio por renglón.
   Material, forma y medidas salen del renglón del pedido; acá va el precio.
--------------------------------------------------------------------------- */

export type OfertaProveedorLista = {
  id: number
  pedido_proveedor_id: number
  pedido_numero: string | null
  proveedor: string | null
  consulta_id: number | null
  consulta_numero: string | null
  /** El cliente de la cotización: de qué proyecto es la oferta. */
  cliente?: string | null
  fecha: string | null
  moneda: string | null
  validez_dias: number | null
  plazo_entrega: string | null
  usuario: string | null
  lineas_cuenta: number | null
}

export type LineaDeOferta = {
  id: number
  pedido_proveedor_linea_id: number | null
  material: string | null
  forma: string | null
  descripcion: string | null
  cantidad: number | null
  unidad: string | null
  medidas: string
  precio_unitario: number | null
  importe: number | null
  plazo: string | null
}

export type OfertaProveedor = OfertaProveedorLista & {
  observaciones: string | null
  respuesta_original: string | null
  /** El nombre del archivo con que contestó el proveedor, si mandó uno. */
  respuesta_archivo_nombre: string | null
  total: number | null
  lineas: LineaDeOferta[]
}

/** Baja el archivo con que contestó el proveedor, tal cual llegó. */
export async function bajarArchivoDeOferta(id: number, nombre: string) {
  const { data } = await api.get<Blob>(`/ofertas-proveedor/${id}/archivo`, { responseType: 'blob' })
  const url = URL.createObjectURL(data)
  const enlace = document.createElement('a')
  enlace.href = url
  enlace.download = nombre
  enlace.click()
  URL.revokeObjectURL(url)
}

export async function listarOfertasDelPedido(pedidoProveedorId: number) {
  const { data } = await api.get<Paginado<OfertaProveedorLista>>('/ofertas-proveedor', {
    params: { pedido_proveedor_id: pedidoProveedorId },
  })

  return data
}

export async function verOferta(id: number | string) {
  const { data } = await api.get<{ data: OfertaProveedor }>(`/ofertas-proveedor/${id}`)

  return data.data
}

export async function crearOferta(payload: {
  pedido_proveedor_id: number
  moneda_id?: number | null
  validez_dias?: number | null
  plazo_entrega?: string
  observaciones?: string
  /** El mail con que contestó el proveedor, si se leyó con la IA: queda guardado con la oferta. */
  respuesta_original?: string
  respuesta_archivo?: string
  respuesta_archivo_nombre?: string
  lineas: { pedido_proveedor_linea_id: number; precio_unitario: number | null; plazo?: string | null }[]
}) {
  const { data } = await api.post<{ data: OfertaProveedor }>('/ofertas-proveedor', payload)

  return data.data
}

/* ---------------------------------------------------------------------------
   Comparador: para una cotización, el precio de cada proveedor por cada ítem,
   ítem por ítem, con el más barato marcado.
--------------------------------------------------------------------------- */

export type Origen = 'Nacional' | 'Importada'

export type ComparadorProveedor = {
  oferta_id: number
  pedido_id: number
  pedido_numero: string | null
  proveedor_id: number | null
  proveedor: string | null
  moneda: string | null
  /** false: cotizó en otra moneda; su precio no entra en "el más barato". */
  se_compara: boolean
  validez_dias: number | null
  plazo_entrega: string | null
  /** Nacional o importada, según el país de su ficha. */
  origen: Origen
  /** Cuántos ítems cotizó: casi nunca todos cotizan todo. */
  items_cotizados: number
}

export type ComparadorItem = {
  consulta_linea_id: number
  material: string | null
  forma: string | null
  descripcion: string | null
  medidas: string
  cantidad: number | null
  unidad: string | null
  peso_kg: number | null
  /** Si el cliente lo compró (cotización vendida con líneas marcadas); null: no se sabe. */
  comprada: boolean | null
  precios: Record<string, { precio_unitario: number | null; importe: number | null; plazo: string | null }>
  mejor_oferta_id: number | null
}

export type Comparador = {
  consulta: { id: number; numero: string | null; estado: string; vendida: boolean; moneda: string | null }
  proveedores: ComparadorProveedor[]
  /** La planilla de costeo de CORDES (su .xlt), si ya se subió. */
  planilla_costeo: { nombre: string; subida_el: string } | null
  items: ComparadorItem[]
}

export async function verComparador(consultaId: number | string) {
  const { data } = await api.get<Comparador>('/ofertas-proveedor/comparador', {
    params: { consulta_id: consultaId },
  })

  return data
}

/* ---------------------------------------------------------------------------
   Órdenes de compra: el pedido en firme a un proveedor, emitido desde una
   oferta elegida (todas sus líneas o un subconjunto).
--------------------------------------------------------------------------- */

export const ESTADOS_ORDEN = ['Borrador', 'Emitida', 'Recibida', 'Cerrada'] as const
export type EstadoOrden = (typeof ESTADOS_ORDEN)[number]

export type OrdenCompraLista = {
  id: number
  numero: string | null
  estado: EstadoOrden
  fecha: string | null
  proveedor: string | null
  proveedor_id: number
  oferta_id: number | null
  consulta_id: number | null
  consulta_numero: string | null
  moneda: string | null
  usuario: string | null
  lineas_cuenta: number | null
  origen: Origen | null
}

export type LineaDeOrden = {
  id: number
  material: string | null
  forma: string | null
  descripcion: string | null
  cantidad: number | null
  unidad: string | null
  precio_unitario: number | null
  importe: number | null
}

export type OrdenCompra = OrdenCompraLista & {
  observaciones: string | null
  total: number | null
  lineas: LineaDeOrden[]
}

export async function listarOrdenesCompra(filtros?: { estado?: string; page?: number }) {
  const { data } = await api.get<Paginado<OrdenCompraLista>>('/ordenes-compra', {
    params: { estado: filtros?.estado, page: filtros?.page },
  })

  return data
}

export async function verOrdenCompra(id: number | string) {
  const { data } = await api.get<{ data: OrdenCompra }>(`/ordenes-compra/${id}`)

  return data.data
}

export async function crearOrdenDesdeOferta(payload: {
  oferta_proveedor_id: number
  lineas?: number[]
  observaciones?: string
}) {
  const { data } = await api.post<{ data: OrdenCompra }>('/ordenes-compra', payload)

  return data.data
}

export async function cambiarEstadoOrden(id: number, estado: EstadoOrden) {
  const { data } = await api.put<{ data: OrdenCompra }>(`/ordenes-compra/${id}/estado`, { estado })

  return data.data
}

/** Lo elegido ítem por ítem en el comparador: sale una orden de compra por proveedor. */
export async function crearOrdenesDesdeComparador(payload: {
  consulta_id: number
  elegidas: { consulta_linea_id: number; oferta_proveedor_id: number }[]
  origenes?: Record<number, Origen>
}) {
  const { data } = await api.post<{ data: OrdenCompra[] }>('/ordenes-compra/desde-comparador', payload)

  return data.data
}

export async function cambiarOrigenOrden(id: number, origen: Origen) {
  const { data } = await api.put<{ data: OrdenCompra }>(`/ordenes-compra/${id}/origen`, { origen })

  return data.data
}

/**
 * El Excel de costeo de una cotización, con lo elegido en el comparador: material,
 * forma, medidas, cantidad, peso, proveedor, precio y plazo, para seguir el costeo ahí.
 */
/**
 * El costeo. Con `proveedor` (y la planilla de CORDES subida): su planilla con los ítems elegidos de ese
 * proveedor. Sin proveedor: la planilla plana con todos los ítems.
 */
export async function bajarExcelDeCosteo(
  consultaId: number,
  elegida: Record<number, number | null>,
  proveedor?: { oferta_id: number; nombre: string | null },
) {
  const elegidas = Object.entries(elegida)
    .filter(([, of]) => of != null)
    .map(([clid, of]) => `${clid}:${of}`)
    .join(',')
  const { data } = await api
    .get<Blob>('/ofertas-proveedor/costeo', {
      params: { consulta_id: consultaId, elegidas, oferta_id: proveedor?.oferta_id },
      responseType: 'blob',
    })
    .catch(async (e) => {
      // Con responseType blob el motivo del rechazo también llega como Blob: se lee para mostrarlo.
      const r = (e as { response?: { data?: unknown } }).response
      if (r?.data instanceof Blob) r.data = await r.data.text().then((t) => JSON.parse(t)).catch(() => ({}))
      throw e
    })
  const url = URL.createObjectURL(data)
  const enlace = document.createElement('a')
  enlace.href = url
  enlace.download = proveedor ? `costeo-${consultaId}-${proveedor.nombre ?? proveedor.oferta_id}.xls` : `costeo-${consultaId}.xlsx`
  enlace.click()
  URL.revokeObjectURL(url)
}

/** Sube la planilla de costeo de CORDES (.xlt / .xls). La anterior queda guardada. */
export async function subirPlanillaDeCosteo(archivo: File) {
  const datos = new FormData()
  datos.append('archivo', archivo)
  const { data } = await api.post<{ nombre: string; subida_el: string }>('/ofertas-proveedor/costeo/planilla', datos)
  return data
}
