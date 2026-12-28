import { useCallback, useEffect, useRef, useState } from 'react'
import api from './api'
import type { Catalogos, Consulta, Empresa, EmpresaLista, EstadoConsulta, Paginado } from '../types/indice'

/* ---------------------------------------------------------------------------
   Acceso a los datos del Índice Telefónico.
--------------------------------------------------------------------------- */

export interface FiltrosEmpresas {
  /** Laravel lee la pagina de "page": no cambiarle el nombre. */
  page?: number
  buscar?: string
  relacion?: string
  rubro_id?: number | ''
  localidad_id?: number | ''
  provincia_id?: number | ''
  observacion?: string
  material_id?: number | ''
  sin_cotizar_meses?: number | ''
  con_whatsapp?: boolean
  con_mail?: boolean
  /** Solo las que se dieron de baja (la empresa cerró). */
  inactivas?: boolean
  /** Activas e inactivas juntas, cada inactiva con su marca. */
  con_inactivas?: boolean
  /** Un grupo de empresas por número, "3,7,12": las últimas que se abrieron, para ver cómo están hoy. */
  ids?: string
}

function limpiar<T extends object>(params: T): Record<string, string> {
  const salida: Record<string, string> = {}

  for (const [clave, valor] of Object.entries(params)) {
    if (valor === undefined || valor === null || valor === '' || valor === false) continue
    salida[clave] = String(valor)
  }

  return salida
}

/**
 * Qué empresas se muestran en los buscadores. Por defecto TODAS: las que
 * cerraron salen igual, al final y en rojo, para que se vea su historia.
 */
export type MostrarEmpresas = '' | 'activas' | 'inactivas'

export function filtroDeActivas(mostrar: MostrarEmpresas) {
  return { con_inactivas: mostrar === '', inactivas: mostrar === 'inactivas' }
}

/** Las filas de una empresa que cerró se pintan de rojo. */
export const FILA_INACTIVA = 'bg-[#fef6f6] hover:bg-[#fdeaea]'

export async function buscarEmpresas(filtros: FiltrosEmpresas) {
  const { data } = await api.get<Paginado<EmpresaLista>>('/empresas', {
    params: limpiar(filtros),
  })

  return data
}

export async function traerEmpresa(id: number | string) {
  const { data } = await api.get<{ data: Empresa }>(`/empresas/${id}`)

  return data.data
}

export async function traerConsulta(id: number | string) {
  const { data } = await api.get<{ data: Consulta }>(`/consultas/${id}`)

  return data.data
}

export async function traerBorradores(id: number | string) {
  const { data } = await api.get<{ data: Consulta[] }>(`/consultas/${id}/borradores`)

  return data.data
}

export interface FiltrosConsultas {
  tipo?: string
  estado?: string
  empresa_id?: number | ''
  usuario_id?: number | ''
  material_id?: number | ''
  forma_id?: number | ''
  desde?: string
  hasta?: string
  diametro_desde?: number | ''
  diametro_hasta?: number | ''
  sin_respuesta?: boolean
  /** Laravel lee la pagina de "page": no cambiarle el nombre. */
  page?: number
  /** Vencen dentro de tantos dias y siguen abiertas. */
  por_vencer?: number | ''
  /** Solo las que terminaron: declinadas o vencidas. */
  cerradas?: boolean
  /** Los borradores se esconden salvo que se pidan. */
  incluir_borradores?: boolean
}

export async function buscarConsultas(filtros: FiltrosConsultas) {
  const { data } = await api.get<Paginado<Consulta>>('/consultas', {
    params: limpiar(filtros),
  })

  return data
}

/* ---------------------------------------------------------------- seguimiento */

export interface Pendiente {
  id: number
  empresa: string | null
  vence_el: string | null
  dias_para_vencer: number | null
}

export interface Pendientes {
  por_vencer: { dias: number; cuantas: number; primeras: Pendiente[] }
  vencidas_sin_cerrar: { cuantas: number; primeras: Pendiente[] }
}

/** Lo que necesita atención ahora. Se calcula al preguntar: no hay tabla. */
export async function traerPendientes(): Promise<Pendientes> {
  const { data } = await api.get<Pendientes>('/seguimiento/pendientes')

  return data
}

export interface ReporteSeguimiento {
  generado_el: string
  periodo: { desde: string; hasta: string }
  abiertas: { total: number; por_vencer: number; vencidas_sin_cerrar: number }
  cerradas: {
    total: number
    por_motivo: { motivo: string; cuantas: number; importe: number }[]
  }
  vendidas: { total: number }
  declinados: {
    total_lineas: number
    cotizaciones_con_declinadas: number
    cotizaciones_declinadas: number
    por_motivo: { motivo: string; cuantas: number }[]
    por_material: { material: string; cuantas: number }[]
  }
  seguimiento: { sin_ningun_seguimiento: number; promedio_por_cerrada: number }
}

export async function traerReporteSeguimiento(periodo: { desde?: string; hasta?: string }) {
  const { data } = await api.get<ReporteSeguimiento>('/reportes/seguimiento', {
    params: limpiar(periodo),
  })

  return data
}

/* ------------------------------------------------------------------ catálogos */

let cacheCatalogos: Catalogos | null = null

export async function traerCatalogos(): Promise<Catalogos> {
  if (cacheCatalogos) return cacheCatalogos

  const { data } = await api.get<Catalogos>('/catalogos')
  cacheCatalogos = data

  return data
}

/**
 * Que el próximo pedido traiga el catálogo de nuevo: el buscador de
 * direcciones agregó una localidad y la ficha, al modificarla, no la tenía.
 */
export function olvidarCatalogos() {
  cacheCatalogos = null
}

/* ---------------------------------------------------- materiales al vuelo */

type MaterialDelCatalogo = Catalogos['materiales'][number]

export interface DatosDeMaterial {
  nombre?: string
  familia?: string | null
  forma_habitual_id?: number | null
  densidad?: number | null
}

/**
 * Deja el material actualizado en la cache para que aparezca ya en las listas,
 * sin volver a pedir todo el catálogo. Comparte la referencia con lo que ven
 * las pantallas abiertas: al re-renderizar, lo encuentran.
 */
function guardarMaterialEnCache(m: MaterialDelCatalogo) {
  if (!cacheCatalogos) return
  const i = cacheCatalogos.materiales.findIndex((x) => x.id === m.id)
  if (i >= 0) cacheCatalogos.materiales[i] = m
  else cacheCatalogos.materiales.push(m)
}

/** Alta de un material con todos sus datos, desde la cotización. */
export async function crearMaterial(datos: DatosDeMaterial): Promise<MaterialDelCatalogo> {
  const { data } = await api.post<MaterialDelCatalogo>('/catalogos/materiales', datos)
  guardarMaterialEnCache(data)

  return data
}

/** Completar o corregir los datos de un material que ya existe. */
export async function actualizarMaterial(id: number, datos: DatosDeMaterial): Promise<MaterialDelCatalogo> {
  const { data } = await api.put<MaterialDelCatalogo>(`/catalogos/materiales/${id}`, datos)
  guardarMaterialEnCache(data)

  return data
}

export function useCatalogos() {
  const [catalogos, setCatalogos] = useState<Catalogos | null>(cacheCatalogos)

  useEffect(() => {
    if (cacheCatalogos) return
    let vivo = true
    traerCatalogos().then((c) => vivo && setCatalogos(c)).catch(() => {})

    return () => {
      vivo = false
    }
  }, [])

  return catalogos
}

/* ------------------------------------------------------------------- hooks */

interface EstadoCarga<T> {
  datos: T | null
  cargando: boolean
  error: string | null
}

/** Carga algo una vez y vuelve a cargarlo cuando cambian las dependencias. */
export function useCarga<T>(cargar: () => Promise<T>, deps: unknown[]): EstadoCarga<T> & { recargar: () => void } {
  const [estado, setEstado] = useState<EstadoCarga<T>>({ datos: null, cargando: true, error: null })
  const [tick, setTick] = useState(0)
  const fn = useRef(cargar)
  fn.current = cargar

  useEffect(() => {
    let vivo = true
    setEstado((e) => ({ ...e, cargando: true, error: null }))

    fn.current()
      .then((datos) => vivo && setEstado({ datos, cargando: false, error: null }))
      .catch((err) => {
        if (!vivo) return
        const mensaje =
          err?.response?.status === 404
            ? 'No encontramos ese registro.'
            : 'No pudimos traer los datos. Probá de nuevo.'
        setEstado({ datos: null, cargando: false, error: mensaje })
      })

    return () => {
      vivo = false
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [...deps, tick])

  return { ...estado, recargar: () => setTick((t) => t + 1) }
}

/** Espera a que dejen de tipear antes de buscar. */
export function useDebounce<T>(valor: T, ms = 300): T {
  const [diferido, setDiferido] = useState(valor)

  useEffect(() => {
    const id = setTimeout(() => setDiferido(valor), ms)

    return () => clearTimeout(id)
  }, [valor, ms])

  return diferido
}

/* --------------------------------------------------- el pie de un mail */

/** Lo que se pudo leer del pie de un mail. Todo puede venir vacío. */
export interface DatosDeLaFirma {
  empresa: string | null
  contacto: string | null
  cargo: string | null
  mail: string | null
  telefono: string | null
  web: string | null
  direccion: string | null
  codigo_postal: string | null
  /** Solo si el dígito verificador cierra; ya en el formato guardado (30-12345678-1). */
  cuit?: string | null
  pais_id: number | null
  provincia_id: number | null
  localidad_id: number | null
  localidad_nombre?: string | null
  /** Que es el telefono: Celular, WhatsApp o Telefono. Lo dice su rotulo. */
  tipo_telefono?: string | null
  /** Todos los telefonos (fijo y celular), cada uno con su tipo, ya normalizados. */
  telefonos?: { valor: string; tipo: string }[]
  /** La web y las redes que trae: se guardan como enlaces de la ficha. */
  enlaces?: EnlaceLeido[]
}

export interface EnlaceLeido {
  tipo: string
  url: string
}

type FirmaLeida = { datos: DatosDeLaFirma; mensaje: string; texto: string; con_ia: boolean }

/** El texto pegado, o la imagen de la firma: esa la copia la IA y se lee con las mismas reglas. */
export async function leerFirmaDeMail(entrada: string | File) {
  const { data } =
    typeof entrada === 'string'
      ? await api.post<FirmaLeida>('/empresas/leer-firma', { texto: entrada })
      : await api.postForm<FirmaLeida>('/empresas/leer-firma', { imagen: entrada })

  return data
}

/**
 * La imagen pegada con Ctrl+V, si lo pegado es SOLO una imagen. Si tambien
 * trae texto (un mail copiado con su logo) gana el texto, como siempre.
 */
export function imagenPegada(e: React.ClipboardEvent): File | undefined {
  if (e.clipboardData.getData('text/plain').trim()) return undefined

  return Array.from(e.clipboardData.files).find((f) => f.type.startsWith('image/'))
}

/* ------------------------------------------------------------- revisiones */

/** Un guardado de la cotización: todo lo que cambió una persona de una vez. */
export interface Revision {
  numero: number
  fecha: string | null
  quien: string
  iniciales: string
  /** Una línea que dice qué pasó, para no tener que leer el detalle. */
  que_paso: string
  cambios: { que: string; antes: string | null; ahora: string | null }[]
}

export async function traerRevisiones(consultaId: number) {
  const { data } = await api.get<{ revisiones: Revision[]; total: number }>(
    `/consultas/${consultaId}/revisiones`,
  )

  return data
}

/* ------------------------------------------------------- últimas empresas vistas */

const VISTAS_KEY = 'cordes_ultimas_empresas'
const MAX_VISTAS = 6

export interface EmpresaVista {
  id: number
  nombre: string
  relaciones: string[]
  localidad: string | null
  /** Si está dada de baja. Lo que se guardó al abrirla puede estar viejo: se vuelve a preguntar (ver useUltimasVistas). */
  activa?: boolean
}

export function leerUltimasVistas(): EmpresaVista[] {
  try {
    const crudo = localStorage.getItem(VISTAS_KEY)

    return crudo ? (JSON.parse(crudo) as EmpresaVista[]) : []
  } catch {
    return []
  }
}

export function anotarVisita(empresa: EmpresaVista): void {
  try {
    const previas = leerUltimasVistas().filter((e) => e.id !== empresa.id)
    localStorage.setItem(VISTAS_KEY, JSON.stringify([empresa, ...previas].slice(0, MAX_VISTAS)))
  } catch {
    /* si el navegador no deja guardar, no pasa nada: es una comodidad */
  }
}

/** Las activas primero y las dadas de baja al final, cada grupo en el orden en que se abrieron. */
function activasPrimero(vistas: EmpresaVista[]): EmpresaVista[] {
  return [...vistas.filter((e) => e.activa !== false), ...vistas.filter((e) => e.activa === false)]
}

/**
 * Las últimas empresas que se abrieron, con su estado de HOY.
 *
 * Una empresa se puede dar de baja después de haberla abierto —o la puede dar de baja otra persona—, así que lo que se guardó al
 * visitarla no alcanza: cada vez que se activa (la pantalla se abre, o se abre la paleta) se le pregunta al servidor cómo está cada
 * una. Las dadas de baja salen al final y marcadas; las que ya no existen se sacan. Si no hay conexión, queda lo guardado.
 *
 * @param activo  false mientras no se está mirando (la paleta cerrada): no se pregunta nada.
 */
export function useUltimasVistas(activo = true) {
  const [vistas, setVistas] = useState<EmpresaVista[]>([])

  useEffect(() => {
    if (!activo) return

    const guardadas = leerUltimasVistas()
    setVistas(activasPrimero(guardadas))

    if (guardadas.length === 0) return

    let vigente = true

    buscarEmpresas({ ids: guardadas.map((e) => e.id).join(','), con_inactivas: true })
      .then((r) => {
        if (!vigente) return

        const hoyEstan = new Map(r.data.map((e) => [e.id, e]))

        setVistas(
          activasPrimero(
            guardadas
              .filter((e) => hoyEstan.has(e.id))
              .map((e) => ({ ...e, nombre: hoyEstan.get(e.id)!.nombre, activa: hoyEstan.get(e.id)!.activa })),
          ),
        )
      })
      // Sin conexión o con un error: queda lo que se guardó, que es una comodidad y no un dato.
      .catch(() => undefined)

    return () => {
      vigente = false
    }
  }, [activo])

  return vistas
}

/* ------------------------------------------------------------------ formato */

/** 1458.72 -> "1.458,72" */
export function plata(valor: string | number | null | undefined): string {
  if (valor === null || valor === undefined || valor === '') return '—'
  const numero = typeof valor === 'string' ? Number(valor) : valor
  if (Number.isNaN(numero)) return '—'

  return numero.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
}

/** Cantidades: sin decimales cuando es entero; hasta 3 si los tiene (0,125 m). */
export function cantidad(valor: string | number | null | undefined): string {
  if (valor === null || valor === undefined || valor === '') return '—'
  const numero = typeof valor === 'string' ? Number(valor) : valor
  if (Number.isNaN(numero)) return '—'

  return numero.toLocaleString('es-AR', { maximumFractionDigits: 3 })
}

/**
 * La fecha de hoy en Argentina, "2026-10-01". Corrida en días si hace falta.
 *
 * toISOString da la de Greenwich: después de las 21 h ya era mañana, y una
 * cotización cargada a la noche salía con la fecha del día siguiente.
 */
export function hoy(dias = 0): string {
  return new Date(Date.now() + dias * 864e5).toLocaleDateString('sv-SE', {
    timeZone: 'America/Argentina/Buenos_Aires',
  })
}

/**
 * El nombre de una cotización, para el encabezado y la pestaña del navegador.
 *
 * "COTIZACIÓN 2026-0011 R0 · ACERINOX" en vez de un título genérico: al entrar
 * se sabe de una cuál es y de quién. Un borrador sin emitir todavía no tiene
 * número, así que se muestra como BORRADOR.
 */
export function tituloDeConsulta(c: {
  tipo: string
  numero_con_revision: string | null
  empresa?: { nombre: string } | null
  estado?: string
  emitida?: boolean
}): string {
  const clase = c.tipo === 'Pedido' ? 'PEDIDO' : c.tipo === 'Observacion' ? 'OBSERVACIÓN' : 'COTIZACIÓN'
  const empresa = c.empresa?.nombre

  // Una observación es una anotación: no se emite ni lleva número ni estado, así
  // que el título es solo "OBSERVACIÓN · EMPRESA". (Antes decía "FALTA EMISIÓN":
  // este título no le contaba a estadoDeConsulta que era una observación.)
  if (c.tipo === 'Observacion') return [clase, empresa].filter(Boolean).join(' · ')

  // Con número va el número (2026-0011 R0). Sin número, el estado real: una
  // confirmada sin emitir es "FALTA EMISIÓN", no "BORRADOR".
  const nro =
    c.numero_con_revision ??
    (c.estado
      ? estadoDeConsulta({ estado: c.estado, tipo: c.tipo, emitida: c.emitida }).texto.toUpperCase()
      : 'BORRADOR')

  return [`${clase} ${nro}`, empresa].filter(Boolean).join(' · ')
}

/**
 * El nombre del archivo PDF al descargarlo: claro y profesional.
 *
 * "Cotización 2026-0011 R0 - ACERINOX - 07-10-2026": el tipo, el número con su
 * revisión cuando ya se emitió, la empresa y la fecha. Un borrador todavía no
 * tiene número, así que sale sin él. Se sacan los caracteres que no valen en un
 * nombre de archivo, pero se conservan las mayúsculas y los acentos. Sin la
 * extensión: la agrega quien lo descarga.
 */
export function nombreDeLaHoja(
  c: {
    tipo: string
    numero_con_revision: string | null
    fecha: string | null
    empresa?: { nombre: string } | null
  },
  empresaNombre?: string,
): string {
  const clase = c.tipo === 'Pedido' ? 'Pedido' : c.tipo === 'Observacion' ? 'Observación' : 'Cotización'
  const dia = c.fecha ? fecha(c.fecha).replace(/\//g, '-') : null

  return [clase, c.numero_con_revision, empresaNombre ?? c.empresa?.nombre, dia]
    .filter(Boolean)
    .join(' - ')
    .replace(/[\\/:*?"<>|]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim()
}

/**
 * El estado de una cotización, como se muestra.
 *
 * "Confirmada" no dice si ya se hizo: sin emitir todavía no se mandó —falta la
 * emisión— y emitida es la que ya salió. Una vencida sin cerrar se marca
 * aparte. Centralizado acá para que el dashboard y las búsquedas digan lo
 * mismo.
 */
export function estadoDeConsulta(c: {
  estado: string
  tipo?: string
  emitida?: boolean
  esta_vencida?: boolean
  compra?: { parcial: boolean; compradas: number; total: number } | null
}): { texto: string; tono: 'verde' | 'brand' | 'ambar' | 'neutro' } {
  // Una observación es una anotación: no se emite ni se vence, así que nunca "falta emisión".
  if (c.tipo === 'Observacion') return { texto: 'Observación', tono: 'neutro' }
  if (c.esta_vencida && c.estado !== 'Vendida') return { texto: 'Vencida por tiempo', tono: 'ambar' }
  // Compraron algunos ítems, no todos: la lista no puede leerse como compra total.
  if (c.estado === 'Vendida' && c.compra?.parcial) {
    return { texto: `Compra parcial · ${c.compra.compradas} de ${c.compra.total}`, tono: 'verde' }
  }
  if (c.estado === 'Vendida') return { texto: 'Vendida', tono: 'verde' }
  if (c.estado === 'Confirmada') {
    return c.emitida ? { texto: 'Emitida', tono: 'brand' } : { texto: 'Falta emisión', tono: 'ambar' }
  }
  if (c.estado === 'Borrador') return { texto: 'Borrador', tono: 'neutro' }
  // No la cotizamos nosotros: ningún ítem se cotizó.
  if (c.estado === 'Declinada') return { texto: 'Declinada', tono: 'ambar' }

  return { texto: c.estado, tono: 'neutro' }
}

/** "2026-07-20" -> "20/07/2026" */
export function fecha(valor: string | null | undefined): string {
  if (!valor) return '—'
  const soloFecha = valor.slice(0, 10)
  const [a, m, d] = soloFecha.split('-')
  if (!a || !m || !d) return valor

  return `${d}/${m}/${a}`
}

/** "2026-07-20 12:15" -> "20/07/2026 12:15" */
export function fechaHora(valor: string | null | undefined): string {
  if (!valor) return '—'
  const [f, h] = valor.split(' ')

  return h ? `${fecha(f)} ${h}` : fecha(f)
}

/**
 * Una clave única para la pantalla: una línea nueva, una sesión de búsqueda.
 *
 * crypto.randomUUID solo existe con HTTPS o en localhost. En el servidor de
 * CORDES, que va por HTTP dentro de la red, no está, y abrir una cotización
 * dejaba la pantalla en blanco (23-10-2026). getRandomValues está siempre.
 */
export function claveUnica(): string {
  if (typeof crypto.randomUUID === 'function') return crypto.randomUUID()

  return [...crypto.getRandomValues(new Uint8Array(16))].map((b) => b.toString(16).padStart(2, '0')).join('')
}

export const useCallbackEstable = useCallback

/* ---------------------------------------------------------------------------
   Escritura. Todo lo que se guarda queda registrado en el control de cambios.
--------------------------------------------------------------------------- */

export interface DatosEmpresa {
  nombre: string
  codigo_indice?: string | null
  codigo_isis?: string | null
  cuit?: string | null
  direccion?: string | null
  localidad_id?: number | null
  provincia_id?: number | null
  pais_id?: number | null
  codigo_postal?: string | null
  rubro_id?: number | null
  condicion_iva?: string | null
  condicion_pago?: string | null
  observacion_general?: string | null
  relaciones?: string[]
  /** Su primer contacto: se guarda junto con la empresa y nace principal. */
  contacto?: DatosContacto | null
  /** La web y las redes leídas del mail, como enlaces de la ficha. */
  enlaces?: EnlaceLeido[]
}

export async function crearEmpresa(datos: DatosEmpresa) {
  const { data } = await api.post<{ data: Empresa }>('/empresas', datos)

  return data.data
}

export async function actualizarEmpresa(id: number, datos: DatosEmpresa) {
  const { data } = await api.put<{ data: Empresa }>(`/empresas/${id}`, datos)

  return data.data
}

export async function archivarEmpresa(id: number) {
  await api.post(`/empresas/${id}/archivar`)
}

export async function restaurarEmpresa(id: number) {
  await api.post(`/empresas/${id}/restaurar`)
}

/* --------------------------------------------------- combinar dos fichas */

/** Lo que hay en una ficha, para compararla con otra antes de combinarlas. */
export interface ResumenDeFicha {
  id: number
  nombre: string
  cuit: string | null
  direccion: string | null
  localidad: string | null
  activa: boolean
  /** Las que se ven en la ficha (sin borradores). */
  cotizaciones: number
  /** Todo lo que cuelga: cotizaciones, pedidos, observaciones y borradores. */
  consultas: number
  ultima: string | null
  contactos: number
  razones_sociales: number
}

/** Las fichas que parecen ser la misma empresa. Sin permiso, no trae ninguna. */
export async function traerParecidas(id: number | string) {
  const { data } = await api.get<{ puede_combinar: boolean; data: ResumenDeFicha[] }>(
    `/empresas/${id}/parecidas`,
  )

  return data
}

export async function compararFichas(id: number | string, otraId: number | string) {
  const { data } = await api.get<{ esta: ResumenDeFicha; otra: ResumenDeFicha; recomendada: number }>(
    `/empresas/${id}/combinar/${otraId}`,
  )

  return data
}

/** `queda` dice cuál de las dos sigue viva; la otra se archiva, sin borrar nada. */
export async function combinarFichas(id: number | string, datos: { otra_id: number; queda: 'esta' | 'otra' }) {
  const { data } = await api.post<{ empresa_id: number; mensaje: string }>(`/empresas/${id}/combinar`, datos)

  return data
}

export interface DatosContacto {
  nombre: string
  sector?: string | null
  cargo?: string | null
  principal?: boolean
  observacion?: string | null
  medios: { tipo_medio_id: number; valor: string; principal?: boolean; nota?: string | null }[]
}

export async function guardarContacto(empresaId: number, datos: DatosContacto, contactoId?: number) {
  const url = contactoId
    ? `/empresas/${empresaId}/contactos/${contactoId}`
    : `/empresas/${empresaId}/contactos`
  const { data } = contactoId ? await api.put(url, datos) : await api.post(url, datos)

  // Si ya habia alguien con ese nombre, el servidor le suma lo nuevo y lo dice.
  return data as { id: number; mensaje: string; ya_estaba?: boolean }
}

export async function archivarContacto(id: number) {
  await api.post(`/contactos/${id}/archivar`)
}

export interface DatosRazonSocial {
  razon_social: string
  cuit: string
  condicion_iva?: string | null
  iibb_condicion?: string | null
  iibb_provincia_sede_id?: number | null
  iibb_numero?: string | null
  inicio_actividades?: string | null
  direccion_fiscal?: string | null
  localidad?: string | null
  habitual?: boolean
}

export async function guardarRazonSocial(
  empresaId: number,
  datos: DatosRazonSocial,
  razonId?: number,
) {
  const url = razonId
    ? `/empresas/${empresaId}/razones-sociales/${razonId}`
    : `/empresas/${empresaId}/razones-sociales`
  const { data } = razonId ? await api.put(url, datos) : await api.post(url, datos)

  return data
}

export async function archivarRazonSocial(id: number) {
  await api.post(`/razones-sociales/${id}/archivar`)
}

/** Una condición de trabajo de la ficha: se elige de la lista, no se escribe. */
export interface DatosCampo {
  tipo_de_condicion_id: number
  /** Un dato de la lista... */
  opcion_de_condicion_id?: number | null
  /** ...o uno nuevo, que entra a la lista (sin repetir uno que ya esté escrito parecido). */
  opcion_nueva?: string | null
  usar_al_cotizar?: boolean
}

export async function guardarCampo(empresaId: number, datos: DatosCampo, campoId?: number) {
  const url = campoId ? `/empresas/${empresaId}/campos/${campoId}` : `/empresas/${empresaId}/campos`
  const { data } = campoId ? await api.put(url, datos) : await api.post(url, datos)

  // Un dato nuevo entró a la lista: la próxima vez que se abra la ventana tiene que estar.
  if (datos.opcion_nueva) olvidarCatalogos()

  return data
}

export async function borrarCampo(id: number) {
  await api.delete(`/campos/${id}`)
}

/* ------------------------------------------------------------- consultas */

export interface DatosLinea {
  /** El renglón como lo escribió el cliente, para compararlo con lo ofrecido. No se imprime. */
  renglon_cliente?: string | null
  descripcion: string
  /** Como el cliente reconoce el item: su codigo y el numero de su pedido. */
  codigo_cliente?: string | null
  item_cliente?: string | null
  /** Datos extra del articulo: plano, posicion, tratamiento. Sale impresa. */
  nota?: string | null
  material_id?: number | null
  /**
   * El material que pidieron y todavia no esta en el catalogo.
   *
   * Viaja el nombre escrito, no un id: el servidor lo da de alta al guardar,
   * sin densidad. Va junto con material_id en null.
   */
  material_nuevo?: string | null
  forma_id?: number | null
  dimensiones?: string | null
  diametro_mm?: number | null
  espesor_mm?: number | null
  ancho_mm?: number | null
  largo_mm?: number | null
  /**
   * Largo variable: las barras y los caños no vienen todos del mismo largo.
   *
   * Cargados los dos extremos, el peso y el factor se calculan con el promedio
   * y el rango sale impreso. Sin los dos, el largo es uno solo como siempre.
   */
  largo_min_mm?: number | null
  largo_max_mm?: number | null
  /** Medida y peso con tolerancia: sale "Aprox." delante de la cantidad en la hoja. */
  aprox?: boolean
  /** "idem al anterior": se imprime asi en vez de repetir la descripcion. */
  idem?: boolean
  cantidad?: number | null
  unidad_venta_id?: number | null
  unidad_factura_id?: number | null
  factor_conversion?: number | null
  precio_unitario?: number | null
  precio_por_kilo?: number | null
  igual_a_lo_pedido?: boolean
  motivo_cambio?: string | null
  pedido_material?: string | null
  pedido_forma?: string | null
  pedido_dimensiones?: string | null
  /**
   * Las medidas de lo pedido, campo por campo. `pedido_dimensiones` sigue
   * siendo el texto que sale impreso: se arma a partir de éstas.
   */
  pedido_medidas?: Record<string, { valor: string; unidad: string }> | null
  cantidad_pedida?: number | null
  unidad_pedida_id?: number | null
  desde_stock?: boolean
  deposito?: string | null
  colada?: string | null
  quitada?: boolean
  /** No se cotiza este item, con su motivo. Queda en la hoja y no suma. */
  no_cotizada?: boolean
  motivo_no_cotiza?: string | null

  /**
   * La calculadora de peso: van las medidas como se cargaron, no el resultado.
   * El peso lo rehace el servidor y lo guarda junto con la densidad y la
   * formula que uso, para que corregir una densidad mañana no cambie lo que se
   * cotizo hoy.
   */
  calc_medidas?: Record<string, { valor: string; unidad: string }> | null
  calc_piezas?: number | null
  calc_cano_id?: number | null

  /** Con o sin costura, laminada, la norma. Lo ofrecido sale impreso. */
  caracteristicas?: string | null
  /** Lo que el cliente pidió como característica, cuando se cotiza distinto. */
  pedido_caracteristicas?: string | null

  /**
   * Alternativa: esta línea es otra forma de cotizar la de la posición
   * `alternativa_de` en la lista. La vía (Marítimo/Aéreo) y el plazo son lo que
   * la distingue. En la hoja va como 1.1, 1.2 y no suma al total.
   */
  alternativa_de?: number | null
  transporte?: string | null
  plazo_dias?: number | null

  /** El id de la línea que ya existía, para que el servidor la empareje. */
  id?: number | null
  /**
   * "Usar estos kilos": se le pide al servidor que saque el factor y lo
   * aplique. Es una operación, no un valor — el navegador pide, no decide de
   * dónde vino el número.
   */
  aplicar_calculo_al_factor?: boolean
}

export interface DatosConsulta {
  tipo: string
  fecha: string
  validez_dias?: number
  contacto_id?: number | null
  razon_social_id?: number | null
  moneda_id?: number | null
  tipo_cambio?: number | null
  ajuste_dif_cambio?: boolean
  ajuste_dif_cambio_detalle?: string | null
  nro_factura?: string | null
  id_sistema?: string | null
  condicion_pago?: string | null
  lista_precios?: string | null
  nota?: string | null
  texto?: string | null
  estado?: string
  solicitud_via?: string | null
  solicitud_fecha?: string | null
  solicitud_texto?: string | null
  lineas?: DatosLinea[]
  juego_condiciones?: string | null
  condiciones?: { titulo?: string | null; texto: string; imprime?: boolean; origen?: string }[]
}

export async function crearConsulta(empresaId: number, datos: DatosConsulta) {
  const { data } = await api.post<{ data: Consulta }>(`/empresas/${empresaId}/consultas`, datos)

  return data.data
}

export async function actualizarConsulta(id: number, datos: DatosConsulta) {
  const { data } = await api.put<{ data: Consulta }>(`/consultas/${id}`, datos)

  return data.data
}

/**
 * Manda un borrador a la papelera. Pide la clave del admin: el servidor la
 * verifica, cuenta los intentos y bloquea una hora a la tercera errada.
 */
export async function descartarConsulta(id: number, password: string) {
  await api.delete(`/consultas/${id}`, { data: { password } })
}

/** Saca un borrador de la papelera y lo vuelve a poner. */
export async function restaurarBorrador(id: number) {
  await api.post(`/consultas/${id}/restaurar`)
}

export interface BorradorEliminado {
  id: number
  empresa: string | null
  empresa_id: number
  fecha: string | null
  total: number
  eliminada_por: string | null
  eliminada_el: string | null
  dias_restantes: number
}

/** La papelera: lo descartado que todavía se puede restaurar (solo admin). */
export async function traerEliminados() {
  const { data } = await api.get<{ data: BorradorEliminado[] }>('/consultas-eliminados')

  return data.data
}

export async function confirmarConsulta(id: number) {
  const { data } = await api.post<{ data: Consulta }>(`/consultas/${id}/confirmar`)

  return data.data
}

/* ------------------------------------------------------------ revisiones */

/** La emite: le da numero y revision (2026-0001 R0) y la congela. */
export async function emitirConsulta(id: number) {
  const { data } = await api.post<{ data: Consulta }>(`/consultas/${id}/emitir`)

  return data.data
}

/**
 * Hace una revision de una emitida: un borrador nuevo con todo lo de la base.
 *
 * Si ya hay una revision a medio hacer de la misma cotizacion, el servidor
 * contesta 409 con su id: se abre esa en vez de crear otra.
 */
export async function nuevaRevision(id: number): Promise<number> {
  try {
    const { data } = await api.post<{ data: Consulta }>(`/consultas/${id}/revision`)

    return data.data.id
  } catch (err) {
    const abierta = (err as { response?: { status?: number; data?: { id?: number } } }).response

    if (abierta?.status === 409 && abierta.data?.id) return abierta.data.id

    throw err
  }
}

/** Una de las versiones de una cotizacion, para elegir cual abrir. */
export interface VersionDeCotizacion {
  id: number
  numero: string | null
  revision: number
  emitida: boolean
  emitida_el: string | null
  emitida_por: string | null
  cargada_por: string | null
  fecha: string | null
  total: number
  estado: string
  anulada?: boolean
}

export async function versionesDe(id: number) {
  const { data } = await api.get<VersionDeCotizacion[]>(`/consultas/${id}/versiones`)

  return data
}

export async function copiarConsulta(id: number, empresas: number[], conPrecios = true) {
  // El servidor manda los borradores como lista, sin envolver en "data".
  const { data } = await api.post<{ mensaje: string; borradores: Consulta[] }>(
    `/consultas/${id}/copiar`,
    { empresas, con_precios: conPrecios },
  )

  return data
}

/**
 * "Usar como borrador": arranca un borrador nuevo con todo lo de esta
 * cotización, en la misma empresa. Es copiarla a sí misma —conserva contacto,
 * condiciones y lo que pidió el cliente— y sale con precios. Devuelve el id del
 * borrador para abrirlo.
 */
export async function usarComoBorrador(id: number, empresaId: number): Promise<number> {
  const { borradores } = await copiarConsulta(id, [empresaId], true)

  return borradores[0].id
}

export async function agregarObservacion(consultaId: number, texto: string) {
  const { data } = await api.post(`/consultas/${consultaId}/observaciones`, { texto })

  return data
}

export async function borrarObservacion(id: number) {
  await api.delete(`/observaciones/${id}`)
}

/** "¿Cómo siguió?": vendida, cerrada o vencida. Al cerrar, el servidor pide el motivo. */
export async function cambiarEstadoConsulta(
  id: number,
  datos: {
    estado: EstadoConsulta
    comentario?: string
    fecha?: string
    /** Los ids de las líneas compradas. Sin decir nada, todas. */
    lineas_compradas?: number[]
    nro_factura?: string
    nro_pedido_interno?: string
    nro_remito?: string
    fecha_pedido?: string | null
    fecha_remito?: string | null
    fecha_factura?: string | null
    tipo_cambio_factura?: string | null
    comentario_venta?: string
  },
): Promise<string> {
  const { data } = await api.post<{ mensaje: string }>(`/consultas/${id}/estado`, datos)
  return data.mensaje
}

/**
 * Corrige el tipo (Cotización ↔ Pedido) de una cotización ya emitida, cuando
 * se eligió mal al cargarla. Cambia toda la familia de revisiones.
 */
export async function cambiarTipoDeConsulta(id: number, tipo: 'Cotizacion' | 'Pedido') {
  await api.post(`/consultas/${id}/tipo`, { tipo })
}

/** Corrige el N° de pedido del cliente de una emitida, sin revisión nueva. */
export async function cambiarNroDePedido(id: number, nro: string) {
  await api.put(`/consultas/${id}/nro-pedido`, { solicitud_nro: nro })
}

/**
 * Abre el PDF de una factura, remito o nota, de la carpeta de red. La pestaña se
 * abre antes de pedirlo: abierta después de esperar, el navegador la bloquea.
 */
export async function verPdfDeComprobante(consultaId: number, comprobanteId: number, cual: 'emitido' | 'escaneado') {
  const ventana = window.open('', '_blank')

  try {
    const { data } = await api.get<Blob>(`/consultas/${consultaId}/comprobantes/${comprobanteId}/pdf/${cual}`, {
      responseType: 'blob',
    })
    const url = URL.createObjectURL(data)
    if (ventana) ventana.location.href = url
    else window.location.href = url
  } catch (err) {
    ventana?.close()
    throw err
  }
}

/** Anula una emitida que salió mal: deja de listarse y buscarse; sigue en la ficha. */
export async function anularConsulta(id: number, motivo: string) {
  await api.post(`/consultas/${id}/anular`, { motivo })
}

/** Deshace la anulación. */
export async function reactivarConsulta(id: number) {
  await api.post(`/consultas/${id}/reactivar`)
}

export interface DatosDeLaVenta {
  nro_pedido_interno: string
  fecha_pedido: string
  tipo_cambio_factura: string
  comentario_venta: string
}

/** Como se escribe aca: "1.050,50". Con coma, los puntos son de miles. */
export function numeroComoSeEscribe(texto: string): string | null {
  const t = texto.trim()
  if (t === '') return null
  return t.includes(',') ? t.replace(/\./g, '').replace(',', '.') : t
}

/** Vacío va como nulo: una fecha en blanco no es una fecha, y así se puede borrar un dato. */
const oNulo = (texto: string): string | null => (texto.trim() === '' ? null : texto.trim())

/** El pedido con su fecha y el tipo de cambio: se van completando. Los comprobantes van aparte, uno por renglón. */
export async function guardarDatosDeLaVenta(id: number, datos: DatosDeLaVenta): Promise<string> {
  const { data } = await api.put<{ mensaje: string }>(`/consultas/${id}/venta`, {
    nro_pedido_interno: oNulo(datos.nro_pedido_interno),
    fecha_pedido: oNulo(datos.fecha_pedido),
    tipo_cambio_factura: numeroComoSeEscribe(datos.tipo_cambio_factura),
    comentario_venta: oNulo(datos.comentario_venta),
  })
  return data.mensaje
}

/** La NOTA interna de una cotización, aunque esté emitida: no genera una revisión. */
export async function guardarNotaInterna(id: number, nota: string): Promise<string> {
  const { data } = await api.put<{ mensaje: string }>(`/consultas/${id}/nota`, { nota })

  return data.mensaje
}

/** Guarda un archivo que mandó el cliente (su pedido, su orden de compra) con la cotización. */
export async function agregarArchivoDelCliente(consultaId: number, archivo: File) {
  const datos = new FormData()
  datos.append('archivo', archivo)
  await api.post(`/consultas/${consultaId}/archivos`, datos)
}

export async function bajarArchivoDelCliente(consultaId: number, archivo: { id: number; nombre: string }) {
  const { data } = await api.get<Blob>(`/consultas/${consultaId}/archivos/${archivo.id}`, { responseType: 'blob' })
  const url = URL.createObjectURL(data)
  const enlace = document.createElement('a')
  enlace.href = url
  enlace.download = archivo.nombre
  enlace.click()
  URL.revokeObjectURL(url)
}

export interface DatosDeComprobante {
  tipo: string
  letra: string
  numero: string
  fecha: string
  nota: string
  /** Como se escribe acá: "125.000,50". */
  importe: string
}

const comprobante = (d: DatosDeComprobante) => ({
  tipo: d.tipo,
  letra: oNulo(d.letra),
  numero: oNulo(d.numero),
  fecha: oNulo(d.fecha),
  nota: oNulo(d.nota),
  importe: numeroComoSeEscribe(d.importe),
})

export async function agregarComprobante(consultaId: number, datos: DatosDeComprobante) {
  await api.post(`/consultas/${consultaId}/comprobantes`, comprobante(datos))
}

export async function editarComprobante(consultaId: number, id: number, datos: DatosDeComprobante) {
  await api.put(`/consultas/${consultaId}/comprobantes/${id}`, comprobante(datos))
}

export async function borrarComprobante(consultaId: number, id: number) {
  await api.delete(`/consultas/${consultaId}/comprobantes/${id}`)
}

/** Qué líneas se compraron (compra parcial). */
export async function marcarCompra(consultaId: number, lineas: number[]) {
  await api.put(`/consultas/${consultaId}/compra`, { lineas })
}

export async function editarObservacion(id: number, texto: string) {
  await api.put(`/observaciones/${id}`, { texto })
}

export interface DatosImpresion {
  nombre_en_pdf: string
  contacto_id?: number | null
  telefono?: string | null
  mail?: string | null
  via: string
  incluye_importes?: boolean
  incluye_nota?: boolean
}

export async function registrarImpresion(consultaId: number, datos: DatosImpresion) {
  const { data } = await api.post(`/consultas/${consultaId}/impresiones`, datos)

  return data
}

/* ------------------------------------------------------- control de cambios */

export interface Cambio {
  id: number
  fecha: string
  quien: string
  tabla: string
  que_cambio: string
  antes: string | null
  ahora: string | null
  accion: string
}

export async function traerHistorial(
  empresaId: number | string,
  filtros: Record<string, string> = {},
) {
  const { data } = await api.get<Paginado<Cambio>>(`/empresas/${empresaId}/historial`, {
    params: limpiar(filtros),
  })

  return data
}

/** Saca el mensaje de error que devolvió la API, para mostrarlo tal cual. */
export function mensajeDeError(err: unknown, porDefecto = 'No pudimos guardar. Probá de nuevo.'): string {
  const e = err as {
    isAxiosError?: boolean
    response?: { data?: { message?: string; errors?: Record<string, string[]> } }
  }

  // Un error de la pantalla misma no es "no hay servidor": decirlo así mandaba
  // a revisar el servidor cuando la falla era otra (29-10-2026, al usar una
  // cotización como borrador). Queda en la consola para encontrarla.
  if (!e?.isAxiosError) {
    console.error(err)
    return 'Algo falló en la pantalla. Recargá la página y probá de nuevo; si sigue, avisá qué estabas haciendo.'
  }

  // Sin respuesta no hubo rechazo: no llegamos al servidor. Decirlo aparte
  // evita ponerse a revisar la pantalla cuando lo que falta es el backend.
  if (!e.response) {
    return 'No se pudo conectar con el servidor. Fijate que este levantado y probá de nuevo.'
  }

  const errores = e?.response?.data?.errors

  if (errores) {
    const primero = Object.values(errores)[0]
    if (primero?.[0]) return primero[0]
  }

  return e?.response?.data?.message ?? porDefecto
}

/* ------------------------------------------------- enlaces de la empresa */

export interface DatosEnlace {
  tipo: string
  url: string
  etiqueta?: string | null
}

export async function guardarEnlace(empresaId: number, datos: DatosEnlace, enlaceId?: number) {
  const url = enlaceId
    ? `/empresas/${empresaId}/enlaces/${enlaceId}`
    : `/empresas/${empresaId}/enlaces`
  const { data } = enlaceId ? await api.put(url, datos) : await api.post(url, datos)

  return data
}

export async function borrarEnlace(id: number) {
  await api.delete(`/enlaces/${id}`)
}

/* --------------------------------------- cotizaciones relacionadas y precarga */

export async function traerRelacionadas(consultaId: number | string) {
  const { data } = await api.get<import('../types/indice').Relacionadas>(
    `/consultas/${consultaId}/relacionadas`,
  )

  return data
}

/**
 * El texto del cliente, o una captura de pantalla, y devuelve las líneas
 * propuestas. La imagen la transcribe la IA y se lee con las mismas reglas.
 */
export async function interpretarTexto(entrada: string | File) {
  type Respuesta = {
    lineas: import('../types/indice').LineaInterpretada[]
    sin_reconocer: string[]
    con_ia: boolean
    aviso: string | null
    repetidas: string[]
    // Lo que se leyó de la imagen, para revisarlo; el texto pegado vuelve igual.
    texto: string
    mensaje: string
  }

  const { data } =
    typeof entrada === 'string'
      ? await api.post<Respuesta>('/consultas/interpretar', { texto: entrada })
      : await api.postForm<Respuesta>('/consultas/interpretar', { imagen: entrada })

  return data
}

/**
 * Trae la hoja de una cotización y la pone delante de la persona.
 *
 * La pestaña se abre en el mismo momento del clic, ANTES de guardar: si se
 * abriera después —cuando el servidor ya contestó— el navegador la trataría
 * como ventana emergente y la bloquearía.
 *
 * Y si igual la bloqueó, la hoja se descarga. Lo que no puede pasar es que
 * alguien apriete "Guardar e imprimir" y no reciba nada.
 *
 * Se pide con axios y no con un link directo para que el token viaje en el
 * encabezado y no en la dirección. El servidor deja registrado que se mandó.
 */
/**
 * La hoja de una cotización para mirarla en la pantalla, sin mandarla.
 *
 * Es la misma que recibe el cliente, pero con registrar=0: mirarla no es
 * imprimirla, y si cada vistazo quedara anotado el historial de impresiones
 * diría que se le mandó veinte veces. Devuelve una dirección local que hay que
 * liberar con URL.revokeObjectURL cuando ya no se muestra.
 */
export async function urlDeLaHojaPrevia(id: number): Promise<string> {
  const { data } = await api.get(`/consultas/${id}/pdf`, {
    responseType: 'blob',
    params: { registrar: 0 },
  })

  return URL.createObjectURL(new Blob([data], { type: 'application/pdf' }))
}

/**
 * Mandarle la hoja al cliente por WhatsApp o por correo.
 *
 * Ni WhatsApp ni el correo dejan adjuntar un archivo desde un enlace, asi que
 * el PDF se baja primero —con el nombre de la cotizacion— y despues se abre la
 * conversacion o el mail con el texto escrito, listo para adjuntarlo. Es lo
 * mismo que hacen a mano, en un clic y quedando registrado por donde salio.
 *
 * El telefono va sin espacios ni guiones y con el 54 de Argentina si no trae
 * pais: wa.me no abre nada con un numero escrito "11-5593-4261".
 */
export function telefonoParaWhatsApp(crudo: string): string {
  let solo = crudo.replace(/\D/g, '').replace(/^0+/, '')

  // Ya viene con el pais puesto: se respeta como lo escribieron.
  if (solo.startsWith('54')) return solo

  /*
    "15-4496-5568": un celular de Buenos Aires cargado sin el 11. Hay 89 asi
    en el indice. Ocho cifras de abonado solo tiene el area 11, asi que el
    area es esa. Con menos cifras ("15-510-3595") no se sabe de que area es
    y se deja como esta.
  */
  if (/^15\d{8}$/.test(solo)) solo = '11' + solo.slice(2)

  /*
    El "15" de los celulares viejos se saca.

    Asi estan cargados muchos telefonos del indice: "011-15-5593-4261". Ese 15
    se marca solo dentro del pais; en el numero internacional va el 9 despues
    del 54 y el 15 NO va. Dejandolo salia un numero de quince digitos que no
    existe y WhatsApp abria una conversacion con nadie.

    Se saca solo si al sacarlo quedan los diez digitos de un numero argentino
    (area + abonado). Si no cierra, se deja como esta: mejor un numero raro que
    uno mutilado.
  */
  if (solo.length > 10) {
    for (const corte of [2, 3, 4]) {
      if (solo.slice(corte, corte + 2) === '15' && solo.length - 2 === 10) {
        solo = solo.slice(0, corte) + solo.slice(corte + 2)
        break
      }
    }
  }

  // Los celulares argentinos se marcan con el 9 entre el pais y el area.
  return '54' + (solo.startsWith('9') ? '' : '9') + solo
}

/**
 * El texto que acompaña la hoja, con {empresa}, {cotizacion} y {quien_manda}
 * completados. La plantilla la escribe la empresa en Configuración, Envío de
 * cotizaciones.
 */
export function completarTexto(
  plantilla: string,
  valores: { empresa: string; cotizacion: string; quien_manda: string },
): string {
  return plantilla
    .replaceAll('{empresa}', valores.empresa)
    .replaceAll('{cotizacion}', valores.cotizacion)
    .replaceAll('{quien_manda}', valores.quien_manda)
}

/**
 * La hoja por correo, adjunta, desde la casilla de la empresa: la manda el
 * servidor. Solo cuando la casilla está cargada; si no, mandarLaHoja.
 */
export async function mandarPorCorreo(
  id: number,
  para: string,
  nombre: string,
  hoja: Record<string, unknown> = {},
): Promise<string> {
  const { data } = await api.post<{ mensaje: string }>(`/consultas/${id}/correo`, { ...hoja, para, nombre })
  return data.mensaje
}

/**
 * Baja la hoja y abre WhatsApp o el correo con el texto puesto. Ninguno de los
 * dos deja adjuntar desde un enlace: la hoja queda bajada para adjuntarla.
 *
 * Devuelve false si no hay a quien mandarsela: ahi la pantalla manda a elegir
 * el contacto en vez de abrir una ventana vacia.
 */
export async function mandarLaHoja(
  id: number,
  via: 'WhatsApp' | 'Correo',
  destino: string | null,
  nombre: string,
  texto: string,
): Promise<boolean> {
  if (!destino) return false

  // La ventana se abre DENTRO del clic o el navegador la bloquea por emergente;
  // recien despues se pide el PDF, que tarda.
  const ventana = window.open('', '_blank')

  await traerLaHoja(id, null, nombre, via)

  const url =
    via === 'WhatsApp'
      ? `https://wa.me/${telefonoParaWhatsApp(destino)}?text=${encodeURIComponent(texto)}`
      : `mailto:${encodeURIComponent(destino)}` +
        `?subject=${encodeURIComponent(nombre)}&body=${encodeURIComponent(texto)}`

  if (ventana && !ventana.closed) ventana.location.href = url
  else window.location.href = url

  return true
}

/**
 * La dirección de la hoja para abrirla en una pestaña.
 *
 * Termina en el nombre del archivo ("Cotizacion 2026-0013 R0 - ... .pdf"): un
 * blob: se abría con un nombre al azar y el visor lo guardaba así (Roberto,
 * 03-11-2026). Pide la hoja con axios, para que el token viaje en el
 * encabezado, y el servidor devuelve una dirección que dura unos minutos.
 */
export async function direccionDeLaHoja(id: number, params: Record<string, unknown>): Promise<string> {
  const { data } = await api.get<{ ruta: string }>(`/consultas/${id}/pdf`, {
    params: { ...params, enlace: 1 },
  })

  return `${String(api.defaults.baseURL).replace(/\/$/, '')}/${data.ruta}`
}

export async function traerLaHoja(
  id: number,
  pestana: Window | null,
  nombre: string,
  via = 'PDF',
): Promise<'pestana' | 'descarga'> {
  if (pestana && !pestana.closed) {
    pestana.location.href = await direccionDeLaHoja(id, { via })

    return 'pestana'
  }

  const { data } = await api.get(`/consultas/${id}/pdf`, {
    responseType: 'blob',
    params: { via },
  })

  const url = URL.createObjectURL(new Blob([data], { type: 'application/pdf' }))

  // El navegador la libera cuando ya la usó.
  setTimeout(() => URL.revokeObjectURL(url), 60_000)

  const a = document.createElement('a')
  a.href = url
  a.download = `${nombre}.pdf`
  a.click()

  return 'descarga'
}
