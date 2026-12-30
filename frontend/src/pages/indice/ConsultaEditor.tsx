import { useEffect, useId, useMemo, useRef, useState, type CSSProperties, type ReactNode } from 'react'
import { Link, useLocation, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { Calculator, Check, Copy, Download, Eye, EyeOff, FilePlus2, Layers, Lock, Mail, MessageCircle, Plus, Send, ShoppingCart, Trash2, Wand2, Scale } from 'lucide-react'
import {
  Accion,
  Aviso,
  Boton,
  Card,
  CardHeader,
  Cargando,
  Chip,
  NotaPie,
  PageHeader,
  SinResultados,
} from '../../components/ui'
import { AreaTexto, Casilla, Combo, Etiqueta, Guardado, Lista, Modal, Texto } from '../../components/ui/form'
import {
  actualizarConsulta,
  agregarObservacion,
  borrarObservacion,
  editarObservacion,
  cantidad as fmtCantidad,
  crearConsulta,
  emitirConsulta,
  fecha as fmtFecha,
  mensajeDeError,
  completarTexto,
  mandarLaHoja,
  mandarPorCorreo,
  nombreDeLaHoja,
  plata,
  imagenPegada,
  interpretarTexto,
  crearMaterial,
  actualizarMaterial,
  anularConsulta,
  cambiarNroDePedido,
  reactivarConsulta,
  cambiarTipoDeConsulta,
  guardarNotaInterna,
  nuevaRevision,
  traerConsulta,
  traerEmpresa,
  tituloDeConsulta,
  estadoDeConsulta,
  usarComoBorrador,
  useCarga,
  useCatalogos,
  hoy,
  claveUnica,
} from '../../lib/indice'
import { JUEGOS_DE_CONDICIONES } from '../../types/indice'
import type { CampoDeForma, CanoEstandar, JuegoDeCondiciones } from '../../types/indice'
import { traerLaHoja } from '../../lib/indice'
import { traerEnvios } from '../../lib/configuracion'
import ComoSiguio from './ComoSiguio'
import { useAuth } from '../../lib/auth'
import type { DatosLinea, DatosDeMaterial } from '../../lib/indice'

/** Una condición mientras se edita: título separado del texto. */
type CondicionForm = {
  titulo: string
  texto: string
  /** Si sale en la hoja del cliente. Las internas no. */
  imprime: boolean
  /**
   * El texto tal como viene de la lista, antes de completarle la fecha.
   *
   * Se guarda para poder rehacer la condición cuando cambian los días de
   * validez. En cuanto alguien la edita a mano deja de rehacerse: lo escrito
   * por una persona manda.
   */
  plantilla?: string
  aMano?: boolean
  /**
   * Vino de la ficha de la empresa y no del juego de Configuración. Se guarda
   * como origen "De la ficha" (y se conserva al editar la cotización).
   */
  deLaFicha?: boolean
}

/** Completa la fecha hasta la que vale la oferta. */
/** Hasta cuándo vale: la fecha más los días de validez, como «2027-01-05». */
function venceDe(fecha: string, dias: number | string): string | null {
  if (!fecha || !dias) return null
  const d = new Date(fecha)
  d.setDate(d.getDate() + Number(dias))

  return d.toISOString().slice(0, 10)
}

function conLaFecha(texto: string, vence: string): string {
  if (!texto.includes('{vence}')) return texto

  if (vence) return texto.replaceAll('{vence}', vence)

  // Sin fecha todavía: se saca el hueco y la frase arranca en mayúscula.
  const limpio = texto.replaceAll('{vence}', '').replace(/^[,\s]+/, '')

  return limpio.charAt(0).toUpperCase() + limpio.slice(1)
}
import Relacionadas from './Relacionadas'
import CalculadoraDePeso, {
  calculadoraVacia,
  schedulesAgrupados,
  type EstadoCalculadora,
} from '../../components/CalculadoraDePeso'
import { ModalContacto } from './modales'
import Revisiones from './Revisiones'
import Versiones from './Versiones'
import HojaPrevia from './HojaPrevia'
import { avisarTrabajoSinGuardar } from '../../lib/version'
import { A_MILIMETROS, UNIDADES_MEDIDA, aMilimetros, calcularPeso } from '../../lib/calculadora'
import { armarDescripcion, armarDimensiones, camposEnOrden } from '../../lib/descripcion'
import { condicionesConLaFicha } from '../../lib/condiciones'
import { sinFormato } from '../../lib/formato'
import { AreaConFormato } from '../../components/TextoConFormato'
import type { Catalogos, Consulta, ConsultaLinea, Empresa, Forma, NormaDelRenglon } from '../../types/indice'

/* ---------------------------------------------------------------------------
   Carga y modificación de una cotización, un pedido o una observación.
--------------------------------------------------------------------------- */

/**
 * Los pasos de un borrador, en el orden de la hoja: "lo que pidio el cliente
 * debajo del encabezado y arriba de las lineas". La vista previa es el ultimo:
 * es como va a salir.
 */
type Paso = 'encabezado' | 'pedido' | 'lineas' | 'condiciones' | 'hoja'

const PASOS: { clave: Paso; titulo: string }[] = [
  { clave: 'encabezado', titulo: 'Encabezado' },
  { clave: 'pedido', titulo: 'Lo que pidió' },
  { clave: 'lineas', titulo: 'Líneas' },
  { clave: 'condiciones', titulo: 'Condiciones' },
  { clave: 'hoja', titulo: 'Vista previa' },
]

interface LineaForm extends DatosLinea {
  clave: string
  /** Si el renglón nombra una norma, si alcanza para cotizar. Lo calcula el servidor. */
  norma?: NormaDelRenglon | null
  /**
   * Si esta línea es una alternativa, la `clave` de su línea madre. Se trabaja
   * por clave y no por índice —el índice cambia al agregar o quitar líneas— y
   * al guardar se traduce a la posición que espera el servidor.
   */
  madreClave?: string | null
  /** Lo cargado en la calculadora de peso de esta linea. */
  calc: EstadoCalculadora
  /**
   * Si el factor de esta linea lo puso una persona en vez de la cuenta, quién
   * y cuándo. Lo decide el servidor comparando contra lo que da la fórmula.
   */
  factorAMano?: { quien: string | null; cuando: string | null } | null
  /** Si una persona escribió el factor en esta pantalla, todavía sin guardar. */
  factorEscrito?: boolean
  /**
   * Si la medida y la descripción las escribió una persona.
   *
   * Mientras las arma el sistema se van actualizando con lo que se carga. En
   * cuanto alguien las corrige dejan de pisarse: la descripción es lo que sale
   * impreso y manda quien cotiza.
   */
  dimensionesAMano?: boolean
  descripcionAMano?: boolean
  /**
   * Las medidas que leyó el lector, tal cual las dijo el cliente. No viajan
   * al servidor: sirven para ponerlas en los casilleros de la forma que se
   * elija, mientras nadie las haya escrito a mano.
   */
  leidas?: Pick<DatosLinea, 'diametro_mm' | 'espesor_mm' | 'ancho_mm' | 'largo_mm'> | null
}

/** Dos juegos de medidas con los mismos valores, casillero por casillero. */
function mismasMedidas(
  a: Record<string, { valor: string; unidad: string }> | null | undefined,
  b: Record<string, { valor: string; unidad: string }>,
): boolean {
  const claves = new Set([...Object.keys(a ?? {}), ...Object.keys(b)])

  return [...claves].every(
    (k) => (a?.[k]?.valor ?? '') === (b[k]?.valor ?? '') && (!a?.[k]?.valor || a[k].unidad === b[k]?.unidad),
  )
}

/** Si un juego de medidas no tiene ningún valor escrito. */
const sinMedidas = (m: Record<string, { valor: string }> | null | undefined) =>
  !Object.values(m ?? {}).some((x) => x?.valor)

/**
 * El número de ítem de cada línea: 1, 2, 3, y las alternativas 1.1, 1.2.
 *
 * Es lo que sale en la hoja. Las líneas llegan agrupadas (la madre y abajo sus
 * alternativas), así que alcanza con contar madres y, dentro de cada una, sus
 * alternativas.
 */
/** El mensaje para pedirle al cliente el grado que falta, listo para pegar. */
function pedidoDeAclaracion(incompletas: { item: string; pedir: string }[]): string {
  return [
    'Buen día. Para poder cotizarles necesitamos que nos confirmen el grado del material de estos ítems:',
    ...incompletas.map((l) => `- Ítem ${l.item}: ${l.pedir}.`),
    'Muchas gracias.',
  ].join('\n')
}

function etiquetasDeItem(lineas: LineaForm[]): string[] {
  let madre = 0
  const nroDe: Record<string, number> = {}
  const subDe: Record<string, number> = {}

  return lineas.map((l) => {
    if (!l.madreClave) {
      madre += 1
      nroDe[l.clave] = madre

      return String(madre)
    }

    const n = nroDe[l.madreClave] ?? madre
    subDe[l.madreClave] = (subDe[l.madreClave] ?? 0) + 1

    return `${n}.${subDe[l.madreClave]}`
  })
}

function lineaVacia(): LineaForm {
  return {
    clave: claveUnica(),
    descripcion: '',
    codigo_cliente: null,
    item_cliente: null,
    nota: null,
    igual_a_lo_pedido: true,
    cantidad: null,
    precio_unitario: null,
    calc: calculadoraVacia(),
  }
}

/**
 * Vuelve a poner en la calculadora lo que se habia cargado la vez anterior.
 *
 * Si la linea nunca pasó por la calculadora —las traidas del sistema anterior
 * no tienen foto del calculo— se arma con las medidas sueltas de la linea. Sin
 * esto, una cotizacion vieja se abria con el material y la forma puestos y las
 * medidas en blanco, y habia que volver a tipearlas mirando la descripcion.
 *
 * Una foto sin medidas cuenta igual: hasta el 14-10 el servidor no las
 * guardaba cuando no salia el peso —material sin densidad, forma sin formula—,
 * y `[]` es verdadero en JavaScript.
 */
function calcGuardada(l: ConsultaLinea, forma: Forma | null): EstadoCalculadora {
  const guardado = l.calculo

  if (!guardado?.medidas || Object.keys(guardado.medidas).length === 0) {
    const sueltas = medidasDeLaLinea(
      {
        diametro_mm: l.diametro_mm ? Number(l.diametro_mm) : null,
        espesor_mm: l.espesor_mm ? Number(l.espesor_mm) : null,
        ancho_mm: l.ancho_mm ? Number(l.ancho_mm) : null,
        largo_mm: l.largo_mm ? Number(l.largo_mm) : null,
      },
      forma,
    )

    const hayAlguna = Object.values(sueltas).some((m) => m.valor !== '')
    const vacia = { ...calculadoraVacia(), canoId: guardado?.cano_id ?? null }

    return hayAlguna ? { ...vacia, medidas: sueltas, piezas: String(l.cantidad ?? 1) } : vacia
  }

  const medidas: EstadoCalculadora['medidas'] = {}

  for (const [clave, m] of Object.entries(guardado.medidas)) {
    medidas[clave] = { valor: String(m.valor ?? ''), unidad: m.unidad ?? 'mm' }
  }

  return {
    medidas,
    piezas: String(guardado.piezas ?? 1),
    unidadResultado: guardado.unidad_resultado ?? 'kg',
    canoId: guardado.cano_id ?? null,
  }
}

function desdeConsulta(c: Consulta, catalogos: Catalogos | null): LineaForm[] {
  const lineas = (c.lineas ?? []).map((l) => {
    const forma = catalogos?.formas.find((f) => f.id === l.forma_id) ?? null
    const calc = calcGuardada(l, forma)
    const cano = catalogos?.canos?.find((x) => x.id === calc.canoId) ?? null

    // Se deduce si el texto guardado lo escribió una persona: si coincide con
    // lo que armaría el sistema, nadie lo tocó.
    const dimArmada = armarDimensiones(
      forma,
      calc.medidas,
      cano,
      { min: l.largo_min_mm, max: l.largo_max_mm },
      canoDeLasMedidas(calc.medidas, catalogos, true),
    )
    const descArmada = armarDescripcion(
      l.material,
      forma,
      forma?.campos?.length ? dimArmada : (l.dimensiones ?? ''),
      l.caracteristicas,
    )

    return {
    clave: String(l.id),
    // La madre se referencia por clave: como las líneas existentes usan su id
    // de string como clave, la clave de la madre es su id.
    madreClave: l.alternativa_de_id ? String(l.alternativa_de_id) : null,
    transporte: l.transporte,
    plazo_dias: l.plazo_dias,
    caracteristicas: l.caracteristicas,
    pedido_caracteristicas: l.pedido?.caracteristicas ?? null,
    descripcion: l.descripcion,
    codigo_cliente: l.codigo_cliente,
    item_cliente: l.item_cliente,
    renglon_cliente: l.renglon_cliente ?? null,
    norma: l.norma ?? null,
    nota: l.nota,
    material_id: l.material_id,
    forma_id: l.forma_id,
    dimensiones: l.dimensiones,
    cantidad: l.cantidad ? Number(l.cantidad) : null,
    // Las que quedaron guardadas. Estaban fijas en null: el desplegable abría
    // en "Sin elegir" aunque la línea tuviera su unidad, y como al guardar se
    // manda lo que muestra la pantalla, volver a guardar se la borraba.
    unidad_venta_id: l.unidad_venta_id ?? null,
    unidad_factura_id: l.unidad_factura_id ?? null,
    factor_conversion: l.factor_conversion ? Number(l.factor_conversion) : null,
    precio_unitario: l.precio_unitario ? Number(l.precio_unitario) : null,
    precio_por_kilo: l.precio_por_kilo ? Number(l.precio_por_kilo) : null,
    igual_a_lo_pedido: l.igual_a_lo_pedido,
    motivo_cambio: l.motivo_cambio,
    pedido_material: l.pedido?.material ?? null,
    pedido_forma: l.pedido?.forma ?? null,
    pedido_dimensiones: l.pedido?.dimensiones ?? null,
    pedido_medidas: l.pedido?.medidas ?? null,
    cantidad_pedida: l.pedido?.cantidad ? Number(l.pedido.cantidad) : null,
    unidad_pedida_id: l.pedido?.unidad_id ?? null,
    /*
      Marcas y datos de stock. Llegaban de la API y el formulario no las
      levantaba: no se borraban al guardar —el servidor conserva lo que no
      viene— pero quien editaba no las veia ni las podia corregir.
    */
    aprox: l.aprox ?? false,
    idem: l.idem ?? false,
    desde_stock: l.desde_stock ?? false,
    deposito: l.deposito ?? null,
    colada: l.colada ?? null,
    quitada: l.quitada,
    no_cotizada: l.no_cotizada ?? false,
    motivo_no_cotiza: l.motivo_no_cotiza ?? null,
    diametro_mm: l.diametro_mm ? Number(l.diametro_mm) : null,
    espesor_mm: l.espesor_mm ? Number(l.espesor_mm) : null,
    ancho_mm: l.ancho_mm ? Number(l.ancho_mm) : null,
    largo_mm: l.largo_mm ? Number(l.largo_mm) : null,
    largo_min_mm: l.largo_min_mm ? Number(l.largo_min_mm) : null,
    largo_max_mm: l.largo_max_mm ? Number(l.largo_max_mm) : null,
    calc,
    dimensionesAMano: Boolean(l.dimensiones) && l.dimensiones !== dimArmada,
    descripcionAMano: Boolean(l.descripcion) && l.descripcion !== descArmada,
    // Al reabrir, la línea llega tal cual quedó guardada: si se guarda sin
    // tocar el factor, conserva su procedencia.
    aplicar_calculo_al_factor: false,
    factorAMano:
      l.origen_factor === 'manual'
        ? { quien: l.factor_cargado_por, cuando: l.factor_cargado_el }
        : null,
    }
  })

  return agruparAlternativas(lineas)
}

/**
 * Cada alternativa, justo debajo de su madre.
 *
 * El servidor puede devolverlas en cualquier orden; en la pantalla van
 * agrupadas (la línea y abajo sus 1.1, 1.2) para que se lean y numeren bien.
 * Una alternativa cuya madre no está se trata como línea suelta.
 */
function agruparAlternativas(lineas: LineaForm[]): LineaForm[] {
  const madres = lineas.filter((l) => !l.madreClave)
  const salida: LineaForm[] = []

  for (const madre of madres) {
    salida.push(madre)
    salida.push(...lineas.filter((l) => l.madreClave === madre.clave))
  }

  // Las que quedaron sin madre (dato viejo raro) no se pierden: van al final.
  salida.push(...lineas.filter((l) => !salida.includes(l)))

  return salida
}

export default function ConsultaEditor() {
  const { id, consultaId } = useParams<{ id?: string; consultaId?: string }>()
  const [params] = useSearchParams()
  const navigate = useNavigate()
  const catalogos = useCatalogos()

  /*
    El primer guardado de una cotización nueva cambia la dirección
    (/empresas/12/agregar → /consultas/40), y la pantalla se arma de nuevo.
    El paso en el que estaba la persona viaja con la navegación: sin esto,
    guardar en Condiciones la mandaba de vuelta a Líneas. El aviso de
    guardado también, que se perdía con la pantalla vieja.
  */
  const ubicacion = useLocation()
  const alGuardar = ubicacion.state as { paso?: Paso; aviso?: string } | null
  const pasoAlGuardar = alGuardar?.paso

  const esNueva = !consultaId

  const { datos: existente, cargando: cargandoConsulta, recargar } = useCarga(
    () => (consultaId ? traerConsulta(consultaId) : Promise.resolve(null)),
    [consultaId],
  )

  // Emitida es que ya salió: se lee, no se edita. Para cambiarla, una revisión.
  const emitida = existente?.emitida ?? false

  /*
    Que se muestra: la hoja, o los datos cargados.

    Una emitida abre en la hoja —es lo que tiene el cliente, y ya no hay nada
    que cargar—. Un borrador abre para editar, con la hoja a un clic para ver
    como va quedando. Se vuelve a elegir cada vez que cambia la cotizacion:
    al pasar de la R0 a una revision en borrador, lo que corresponde cambia.
  */
  const [vista, setVista] = useState<'hoja' | 'datos'>('datos')

  useEffect(() => {
    setVista(emitida ? 'hoja' : 'datos')
  }, [existente?.id, emitida])

  /*
    Un borrador se carga paso a paso.

    "Hay mucho scroll, o hacerlo paso a paso, y asi no saturar los datos". El
    editor era una pantalla larga con todo a la vez. Ahora cada parte va en su
    paso, y se puede saltar a cualquiera: no es un camino obligado, es no
    tener todo encima al mismo tiempo.

    Un borrador que se reabre ya tiene sus lineas: se sigue desde ahi, que es
    lo que se estaba haciendo. Uno nuevo arranca por el encabezado.
  */
  const [paso, setPaso] = useState<Paso>(pasoAlGuardar ?? 'encabezado')
  /*
    Una copia a otra empresa abre en el encabezado, no en las líneas (cliente,
    16-12-2026): abriendo en las líneas se olvidaban de cambiar el
    destinatario, el N° de pedido y el medio. Sigue así hasta que se carga lo
    que pidió esta empresa.
  */
  const copiaSinRevisar = Boolean(existente?.copiada_de) && !existente?.solicitud && !emitida
  const barraDePasos = useRef<HTMLElement>(null)

  useEffect(() => {
    if (!existente) return

    // Viajan una sola vez: recargar o volver con Atrás abre como cualquier
    // otra, en Líneas y sin el aviso de guardado.
    if (pasoAlGuardar) {
      navigate(ubicacion.pathname, { replace: true, state: null })

      return
    }

    setPaso((existente.lineas?.length ?? 0) > 0 && !copiaSinRevisar ? 'lineas' : 'encabezado')
  }, [existente?.id])

  // Al abrir una cotización existente hay que traer la ficha completa de su
  // empresa: la consulta sólo trae el id y el nombre, y acá hacen falta los
  // contactos y las condiciones para poder editarla.
  const empresaId = id ?? (existente?.empresa?.id ? String(existente.empresa.id) : null)

  const {
    datos: empresa,
    cargando: cargandoEmpresa,
    recargar: recargarEmpresa,
  } = useCarga(() => (empresaId ? traerEmpresa(empresaId) : Promise.resolve(null)), [empresaId])

  const empresaActual = empresa

  const [tipo, setTipo] = useState(params.get('tipo') ?? 'Cotizacion')

  // La pestaña del navegador dice de qué cotización se trata: "COTIZACIÓN
  // 2026-0011 R0 · ACERINOX", para encontrarla entre varias abiertas.
  useEffect(() => {
    if (!empresaActual) return

    document.title = esNueva
      ? `${tipo} nueva · ${empresaActual.nombre}`
      : tituloDeConsulta({
          tipo,
          numero_con_revision: existente?.numero_con_revision ?? null,
          empresa: { nombre: empresaActual.nombre },
          estado: existente?.estado,
          emitida,
        })
  }, [esNueva, tipo, existente?.numero_con_revision, existente?.estado, emitida, empresaActual])
  const [cabecera, setCabecera] = useState({
    fecha: hoy(),
    validez_dias: 7,
    contacto_id: '' as string | number,
    moneda_id: '' as string | number,
    tipo_cambio: '',
    ajuste_dif_cambio: false,
    ajuste_dif_cambio_detalle: '',
    nro_factura: '',
    id_sistema: '',
    condicion_pago: '',
    lista_precios: '',
    nota: '',
    texto: '',
    solicitud_via: '',
    solicitud_nro: '',
    // El pedido llegó hoy salvo que digan otra cosa: es lo que pasa casi
    // siempre, y tipear la fecha del día en cada cotización es trabajo al pedo.
    solicitud_fecha: hoy(),
    solicitud_texto: '',
    juego_condiciones: '' as '' | JuegoDeCondiciones,
  })
  const [lineas, setLineas] = useState<LineaForm[]>([lineaVacia()])
  const [condiciones, setCondiciones] = useState<CondicionForm[]>([])
  // Que juego de condiciones se cargó. Cambiar de juego recarga; volver al
  // mismo no pisa lo que la persona haya editado.
  const condicionesPropuestas = useRef<string | null>(null)

  /*
    Avisar antes de perder lo cargado.

    "Cerrar sin hacer nada seria CANCELAR?" — si, pero en silencio: cerrar la
    pestaña o apretar Cancelar con media cotizacion escrita la tiraba sin
    preguntar nada. Media hora de trabajo se va con un clic.

    En vez de marcar a mano cada campo que se toca, se compara el formulario
    entero contra la foto de como quedo al abrirlo. Una sola comparacion, y no
    hay forma de olvidarse de un campo nuevo.
  */
  const sinGuardar = useRef<string | null>(null)
  const ahora = JSON.stringify({ tipo, cabecera, lineas, condiciones })

  if (sinGuardar.current === null) sinGuardar.current = ahora

  const hayCambios = sinGuardar.current !== ahora

  /*
    El aviso del navegador al cerrar o recargar. El texto lo pone el
    navegador: no se puede elegir, pero el cartel aparece.
  */
  useEffect(() => {
    if (!hayCambios) return

    const avisar = (e: BeforeUnloadEvent) => e.preventDefault()

    window.addEventListener('beforeunload', avisar)

    return () => window.removeEventListener('beforeunload', avisar)
  }, [hayCambios])

  /*
    Y lo mismo para la actualización automática: con una cotización a medio
    cargar NO se recarga sola, espera a que se guarde (ver lib/version.ts).
    Es la pantalla donde se pierde trabajo de verdad.
  */
  useEffect(() => {
    avisarTrabajoSinGuardar('cotizacion', hayCambios)

    return () => avisarTrabajoSinGuardar('cotizacion', false)
  }, [hayCambios])
  const [guardando, setGuardando] = useState(false)
  const [bajando, setBajando] = useState(false)
  // A quién mandársela cuando el contacto no tiene mail o teléfono cargado.
  const [pidiendo, setPidiendo] = useState<'WhatsApp' | 'Correo' | null>(null)
  const [destinoEscrito, setDestinoEscrito] = useState('')
  const [destinoMal, setDestinoMal] = useState<string | null>(null)
  // El texto que acompaña la hoja y si el correo sale desde el servidor.
  const { datos: envios } = useCarga(traerEnvios, [])
  const { user } = useAuth()
  const [error, setError] = useState<string | null>(null)
  const [aviso, setAviso] = useState<string | null>(alGuardar?.aviso ?? null)
  const [nuevaObs, setNuevaObs] = useState('')
  // La observacion que se esta corrigiendo: solo en un borrador.
  const [corrigiendo, setCorrigiendo] = useState<{ id: number; texto: string } | null>(null)
  const [precargando, setPrecargando] = useState(false)

  // Al abrir una existente, se cargan sus datos. La moneda viene por nombre,
  // asi que hay que buscarle el id en el catalogo.
  useEffect(() => {
    if (!existente) return
    const monedaId = catalogos?.monedas.find((m) => m.nombre === existente.moneda)?.id ?? ''
    setTipo(existente.tipo)
    // Una revisión en borrador de otro día sale con fecha de hoy: si no, la
    // validez corre desde que se empezó y puede nacer vencida (Roberto, 28-12-2026).
    const vieja = !!existente.revision_de_id && !existente.emitida && existente.fecha < hoy()
    if (vieja) setAviso(`La revisión se había empezado el ${fmtFecha(existente.fecha)}: la fecha pasó a hoy y la validez corre desde hoy.`)
    const fecha = vieja ? hoy() : existente.fecha
    // En un borrador, la fecha escrita en el bloque de validez sigue la fecha y los días de la
    // primera pantalla, como en una nueva (Roberto, 29-12-2026: la revisión vale 7 días desde hoy).
    const escrito = !existente.emitida && existente.vence_el ? existente.vence_el.split('-').reverse().join('-') : ''
    const ahora = (venceDe(fecha, existente.validez_dias) ?? '').split('-').reverse().join('-')
    setCabecera({
      fecha,
      validez_dias: existente.validez_dias,
      contacto_id: existente.contacto?.id ?? '',
      moneda_id: monedaId,
      tipo_cambio: existente.tipo_cambio ?? '',
      ajuste_dif_cambio: existente.ajuste_dif_cambio,
      ajuste_dif_cambio_detalle: existente.ajuste_dif_cambio_detalle ?? '',
      nro_factura: existente.nro_factura ?? '',
      id_sistema: existente.id_sistema ?? '',
      condicion_pago: existente.condicion_pago ?? '',
      lista_precios: existente.lista_precios ?? '',
      nota: existente.nota ?? '',
      texto: existente.texto ?? '',
      solicitud_via: existente.solicitud?.via ?? '',
      solicitud_nro: existente.solicitud?.nro ?? '',
      solicitud_fecha: existente.solicitud?.fecha ?? '',
      solicitud_texto: existente.solicitud?.texto ?? '',
      juego_condiciones: existente.juego_condiciones ?? '',
    })
    setLineas(desdeConsulta(existente, catalogos))
    // Se dejan afuera solo las sueltas que arma el sistema (la linea de
    // validez sin titulo). Los bloques con titulo son editables aunque hayan
    // entrado solos.
    setCondiciones(
      (existente.condiciones ?? [])
        .filter((c) => c.titulo !== null || c.origen !== 'Automatica')
        .map((c) => {
          // Los borradores de antes del 29-12 traen la fecha de la original: se toma la del comienzo.
          const plantilla =
            escrito !== '' && c.texto.includes(escrito)
              ? c.texto.replaceAll(escrito, '{vence}')
              : !existente.emitida && /^\d{2}-\d{2}-\d{4},/.test(c.texto)
                ? c.texto.replace(/^\d{2}-\d{2}-\d{4}/, '{vence}')
                : undefined

          return {
            titulo: c.titulo ?? '',
            texto: plantilla ? conLaFecha(plantilla, ahora) : c.texto,
            imprime: c.imprime,
            aMano: !plantilla,
            plantilla,
            // Sin esto, editar una cotización degradaría "De la ficha" a "Manual".
            deLaFicha: c.origen === 'De la ficha',
          }
        }),
    )
    condicionesPropuestas.current = existente.juego_condiciones ?? null
    // Recien cargado no hay nada cambiado: esta es la foto contra la que se
    // compara despues para saber si hay trabajo sin guardar.
    sinGuardar.current = null
  }, [existente, catalogos])

  // En una nueva, las condiciones de la ficha se proponen solas.
  useEffect(() => {
    if (!esNueva || !empresa) return
    const traer = (t: string) => (empresa.campos ?? []).find((c) => c.titulo === t && c.usar_al_cotizar)?.valor ?? ''
    setCabecera((c) => ({
      ...c,
      contacto_id: (empresa.contactos ?? []).find((x) => x.principal)?.id ?? '',
      // La de la ficha; si no tiene, el dato "Tipo de pago" de antes.
      condicion_pago: empresa.condicion_pago || traer('Tipo de pago'),
      lista_precios: traer('Lista de precios'),
    }))
  }, [esNueva, empresa])

  const venceEl = useMemo(() => venceDe(cabecera.fecha, cabecera.validez_dias), [cabecera.fecha, cabecera.validez_dias])

  // La fecha tal como se escribe en la hoja: 11-09-2026.
  const venceComoSeEscribe = venceEl ? venceEl.split('-').reverse().join('-') : ''

  /*
    Una cotización nueva arranca con las condiciones de siempre puestas.

    Son más de 2000 caracteres que la empresa repite en cada oferta; antes
    había que tipearlos o pegarlos. Se proponen y se editan: no son
    obligatorias, se sacan con la papelera como cualquier otra.

    La fecha del bloque de validez la completa el servidor al guardar, así que
    acá viaja el marcador y no una fecha que quedaría vieja si después cambian
    los días de validez.
  */
  useEffect(() => {
    if (!catalogos || !cabecera.juego_condiciones) return
    if (condicionesPropuestas.current === cabecera.juego_condiciones) return
    // La ficha de la empresa manda sobre el juego cuando hablan de lo mismo
    // (es la misma regla que aplica el servidor): hace falta tenerla cargada.
    if (!empresa) return

    const bloques = condicionesConLaFicha(
      (catalogos.condiciones_habituales ?? []).filter(
        (c) => c.por_defecto && c.juego === cabecera.juego_condiciones,
      ),
      {
        campos: empresa.campos ?? [],
        pagoDeLaCotizacion: cabecera.condicion_pago,
        pagoDeLaEmpresa: empresa.condicion_pago ?? '',
      },
    )

    if (bloques.length === 0) return

    condicionesPropuestas.current = cabecera.juego_condiciones
    setCondiciones(
      bloques.map((b) => ({
        titulo: b.titulo,
        texto: conLaFecha(b.texto, venceComoSeEscribe),
        imprime: true,
        plantilla: b.plantilla,
        deLaFicha: b.deLaFicha,
      })),
    )
  }, [catalogos, cabecera.juego_condiciones, empresa])

  /*
    Cambiar los días de validez actualiza la fecha escrita en las condiciones.

    Sólo en las que nadie editó: si alguien reescribió el párrafo, manda lo que
    escribió. Es la misma regla que con la medida y la descripción.
  */
  useEffect(() => {
    setCondiciones((previas) => {
      let cambio = false

      const nuevas = previas.map((c) => {
        if (c.aMano || !c.plantilla) return c

        const texto = conLaFecha(c.plantilla, venceComoSeEscribe)

        if (texto === c.texto) return c

        cambio = true

        return { ...c, texto }
      })

      return cambio ? nuevas : previas
    })
  }, [venceComoSeEscribe])

  // La moneda habitual de la ficha manda; si no tiene, la del sistema
  // (DOLAR BILLETE BNA VENDEDOR).
  const monedaPorNombre = useMemo(() => {
    const nombre = (empresa?.campos ?? []).find((c) => c.titulo === 'Moneda habitual')?.valor
    const deLaFicha = catalogos?.monedas.find((m) => m.nombre === nombre)?.id

    return deLaFicha ?? catalogos?.moneda_por_defecto ?? ''
  }, [catalogos, empresa])

  useEffect(() => {
    if (esNueva && monedaPorNombre && !cabecera.moneda_id) {
      setCabecera((c) => ({ ...c, moneda_id: monedaPorNombre }))
    }
  }, [esNueva, monedaPorNombre, cabecera.moneda_id])


  /*
    El total suma lo que se puede sacar. Las líneas sin cantidad —las traídas
    del sistema anterior, que tienen precio pero no dicen cuántos— no suman
    cero: quedan afuera y se avisa cuántas son, para que el total no se lea
    como si ya estuviera completo.
  */
  const [total, sinImporte] = useMemo(() => {
    // Las alternativas (1.1, 1.2) no suman: se ofrecen para que el cliente
    // elija, igual que en la hoja.
    const vivas = lineas.filter((l) => !l.quitada && !l.madreClave)
    const importes = vivas.map(calcularImporte)

    return [
      importes.reduce((suma: number, i) => suma + (i ?? 0), 0),
      importes.filter((i) => i === null).length,
    ] as const
  }, [lineas])

  const iguales = lineas.filter((l) => !l.quitada && !l.madreClave && l.igual_a_lo_pedido).length
  // Los renglones que nombran una norma sin el grado: hay que pedírselo al cliente.
  const incompletas = lineas
    .map((l, i) => ({ item: l.item_cliente || String(i + 1), pedir: !l.quitada && l.norma?.falta ? l.norma.pedir : null }))
    .filter((l): l is { item: string; pedir: string } => l.pedir !== null)
  const vigentes = lineas.filter((l) => !l.quitada && !l.madreClave).length

  // Cuántos kilos suman las líneas que se facturan por peso (sin alternativas).
  const kgId = catalogos?.unidades.find((u) => u.codigo === 'KG')?.id
  const totalKilos = useMemo(
    () =>
      lineas
        .filter((l) => !l.quitada && !l.madreClave && l.unidad_factura_id === kgId && l.factor_conversion)
        .reduce((s, l) => s + Number(l.cantidad ?? 0) * Number(l.factor_conversion ?? 0), 0),
    [lineas, kgId],
  )

  function cambiarLinea(clave: string, cambios: Partial<LineaForm>) {
    setLineas((prev) => prev.map((l) => (l.clave === clave ? { ...l, ...cambios } : l)))
  }

  async function guardar(imprimir = false, pestana: Window | null = null) {
    const conDatos = lineas.filter((l) => l.descripcion.trim() !== '')

    if (tipo !== 'Observacion' && conDatos.length === 0) {
      setError('Cargá al menos una línea con su descripción, que es lo que sale impreso.')

      return
    }

    if (tipo === 'Observacion' && !cabecera.texto.trim()) {
      setError('Escribí la observación.')

      return
    }

    setGuardando(true)
    setError(null)

    const datos = {
      tipo,
      fecha: cabecera.fecha,
      validez_dias: Number(cabecera.validez_dias) || 7,
      contacto_id: cabecera.contacto_id ? Number(cabecera.contacto_id) : null,
      moneda_id: cabecera.moneda_id ? Number(cabecera.moneda_id) : null,
      tipo_cambio: cabecera.tipo_cambio ? Number(cabecera.tipo_cambio) : null,
      ajuste_dif_cambio: cabecera.ajuste_dif_cambio,
      ajuste_dif_cambio_detalle: cabecera.ajuste_dif_cambio_detalle || null,
      nro_factura: cabecera.nro_factura || null,
      id_sistema: cabecera.id_sistema || null,
      condicion_pago: cabecera.condicion_pago || null,
      lista_precios: cabecera.lista_precios || null,
      nota: cabecera.nota || null,
      texto: cabecera.texto || null,
      solicitud_via: cabecera.solicitud_via || null,
      solicitud_nro: cabecera.solicitud_nro || null,
      solicitud_fecha: cabecera.solicitud_fecha || null,
      solicitud_texto: cabecera.solicitud_texto || null,
      // De la calculadora viajan las medidas, no el peso: el peso lo rehace el
      // servidor y lo guarda con la densidad y la formula que uso ese dia.
      lineas: conDatos.map(({
        clave: _clave,
        madreClave: _madre,
        calc,
        factorAMano: _fam,
        factorEscrito: _fe,
        dimensionesAMano: _dam,
        descripcionAMano: _desam,
        leidas: _leidas,
        norma: _norma,
        ...l
      }) => ({
        ...l,
        // Con el id el servidor actualiza la línea en vez de recrearla, y así
        // no pierde de dónde vino su factor.
        id: /^\d+$/.test(_clave) ? Number(_clave) : null,
        // La alternativa viaja como la POSICIÓN de su madre en esta lista, que
        // es lo que el servidor espera. Como las alternativas van agrupadas
        // debajo de su madre, su posición siempre es anterior.
        alternativa_de: _madre ? conDatos.findIndex((x) => x.clave === _madre) : null,
        // Lo impreso en "Se había pedido" sale de los casilleros de lo pedido.
        pedido_dimensiones: _madre ? l.pedido_dimensiones : dimensionesDeLoPedido(l, catalogos),
        calc_medidas: Object.keys(calc.medidas).length > 0 ? calc.medidas : null,
        // Vendiendo por unidad, las piezas del peso son la cantidad: el campo
        // Piezas ni se muestra, así que no puede quedar otro número guardado.
        calc_piezas:
          catalogos?.unidades.find((u) => u.id === l.unidad_venta_id)?.codigo === 'UN'
            ? Number(l.cantidad) || null
            : Number(calc.piezas) || null,
        calc_cano_id: calc.canoId,
      })),
      juego_condiciones: cabecera.juego_condiciones || null,
      condiciones: condiciones
        .filter((c) => sinFormato(c.texto).trim())
        .map((c) => ({
          titulo: c.titulo.trim() || null,
          texto: c.texto,
          imprime: c.imprime,
          // Lo que vino de la ficha se guarda como tal; el resto, como siempre.
          ...(c.deLaFicha ? { origen: 'De la ficha' } : {}),
        })),
    }

    try {
      const id = esNueva
        ? (await crearConsulta(empresaActual!.id, datos)).id
        : Number(consultaId)

      if (esNueva) {
        navigate(`/consultas/${id}`, {
          replace: true,
          state: { paso, aviso: 'Guardado. Ya figura en el historial de la empresa.' },
        })
      } else {
        await actualizarConsulta(id, datos)
        setAviso('Cambios guardados. Quedaron en el control de cambios.')
        recargar()
      }

      // Recien acá: si el guardado falla, los cambios siguen sin guardar y el
      // aviso tiene que seguir apareciendo.
      sinGuardar.current = null

      if (imprimir) {
        /*
          Emitir es mandarla: se numera y se congela ANTES de pedir la hoja.

          Se guarda primero, así sale con lo último que se cargó; después se
          emite, así la hoja sale con su número y no como borrador; y recién
          ahí se pide. Emitida, no se edita más: para cambiarla se hace una
          revisión.
        */
        const emitida = await emitirConsulta(id)

        const donde = await traerLaHoja(
          id,
          pestana,
          nombreDeLaHoja(emitida, empresaActual!.nombre),
        )

        setAviso(
          `Emitida como ${emitida.numero_con_revision}. ` +
            (donde === 'pestana'
              ? 'La hoja se abrió en otra pestaña.'
              : 'La hoja se descargó: el navegador no dejó abrir la pestaña.'),
        )

        if (!esNueva) recargar()
      }
    } catch (err) {
      // Si algo falló no queda una pestaña en blanco dando vueltas.
      pestana?.close()
      setError(mensajeDeError(err))
    } finally {
      setGuardando(false)
    }
  }

  /**
   * Baja la hoja con su nombre: "Cotización - 2026-0012 R0 - DIACROM - ...".
   *
   * Sin pestaña a proposito. Abierta en el visor del navegador, el archivo es
   * una direccion interna y el boton de bajar del visor lo guarda con ese
   * nombre: "ddcecb32-cb81-4c59-9610-59a9c78f1a6f.pdf" (Roberto, 20-10-2026).
   * Bajandolo derecho, el nombre lo ponemos nosotros.
   */
  async function descargar() {
    setBajando(true)

    try {
      await traerLaHoja(
        Number(consultaId),
        null,
        existente
          ? nombreDeLaHoja(existente, empresaActual!.nombre)
          : `${tipo} - ${empresaActual!.nombre}`,
      )
    } catch (err) {
      setError(mensajeDeError(err))
    } finally {
      setBajando(false)
    }
  }

  /**
   * Manda la hoja por WhatsApp o por correo, al contacto de la ficha.
   *
   * Sin teléfono o sin mail cargado no se abre una ventana vacía: se pide
   * ahí mismo a quién mandársela.
   */
  async function mandarla(via: 'WhatsApp' | 'Correo', escrito?: string) {
    const contacto =
      (empresaActual?.contactos ?? []).find((c) => c.id === Number(cabecera.contacto_id)) ??
      (empresaActual?.contactos ?? []).find((c) => c.principal) ??
      (empresaActual?.contactos ?? [])[0]

    const destino =
      escrito ?? (via === 'WhatsApp' ? contacto?.telefonos?.[0]?.valor : contacto?.mails?.[0]?.valor)

    /*
      Sin mail o sin teléfono cargado se pide ahí mismo. Antes llevaba a la
      pantalla de Imprimir y se perdía de vista la cotización: "si clickeás
      enviar por mail y no tenía el mail cargado, se va a otra página; que
      te pida un mail" (cliente, 29-10-2026).
    */
    if (!destino) {
      setPidiendo(via)
      setDestinoEscrito('')

      return
    }

    if (!envios) return

    setPidiendo(null)

    const nombre = existente
      ? nombreDeLaHoja(existente, empresaActual!.nombre)
      : `${tipo} - ${empresaActual!.nombre}`

    setBajando(true)

    try {
      // Con la casilla cargada el correo lo manda el servidor, con la hoja adjunta.
      if (via === 'Correo' && envios.correo_listo) {
        setAviso(await mandarPorCorreo(Number(consultaId), destino, nombre))

        return
      }

      await mandarLaHoja(
        Number(consultaId),
        via,
        destino,
        nombre,
        completarTexto(via === 'WhatsApp' ? envios.texto_whatsapp : envios.texto_correo, {
          empresa: empresaActual!.nombre,
          cotizacion: nombre,
          quien_manda: user?.name ?? '',
        }),
      )
    } catch (err) {
      setError(mensajeDeError(err))
    } finally {
      setBajando(false)
    }
  }

  /**
   * Hace una revisión: un borrador nuevo con todo lo de ésta.
   *
   * "Si está emitida no deja editar, pero sí te deja como base, y hace un
   * borrador". Si ya había una revisión a medio hacer, se abre esa: dos a la
   * vez de la misma cotización terminan emitidas con cambios que se pisan.
   */
  async function hacerRevision() {
    setGuardando(true)
    setError(null)

    try {
      const id = await nuevaRevision(Number(consultaId))

      navigate(`/consultas/${id}`)
    } catch (err) {
      setError(mensajeDeError(err))
    } finally {
      setGuardando(false)
    }
  }

  /**
   * "Usar como borrador": un borrador nuevo con todo lo de ésta, en la misma
   * empresa, y lo abre. Sirve para recotizar sin tocar la que ya salió.
   */
  const [usandoBorrador, setUsandoBorrador] = useState(false)
  async function usarComoBorradorAca() {
    if (!empresaActual) return

    setUsandoBorrador(true)
    setError(null)

    try {
      navigate(`/consultas/${await usarComoBorrador(Number(consultaId), empresaActual.id)}`)
    } catch (err) {
      setError(mensajeDeError(err))
      setUsandoBorrador(false)
    }
  }

  /**
   * Corregir el tipo de una ya emitida (se eligió mal Cotización/Pedido). El
   * selector de arriba queda bloqueado al emitir; esto lo cambia sin rehacerla.
   */
  const [cambiandoTipo, setCambiandoTipo] = useState(false)
  // El N° de pedido de una emitida se corrige sin revisión: null es que no se está editando.
  const [nroPedido, setNroPedido] = useState<string | null>(null)
  const [guardandoNro, setGuardandoNro] = useState(false)

  async function guardarNroDePedido() {
    if (nroPedido === null) return

    setGuardandoNro(true)
    setError(null)

    try {
      await cambiarNroDePedido(Number(consultaId), nroPedido)
      setNroPedido(null)
      recargar()
      setAviso('Listo: el N° de pedido quedó corregido, sin revisión nueva.')
    } catch (err) {
      setError(mensajeDeError(err))
    } finally {
      setGuardandoNro(false)
    }
  }

  // Anular una emitida que salió mal: null es que no se está anulando.
  const [motivoAnular, setMotivoAnular] = useState<string | null>(null)
  const [anulando, setAnulando] = useState(false)

  async function anular() {
    if (motivoAnular === null) return
    if (!motivoAnular.trim()) {
      setError('Escribí por qué se anula. Por ejemplo: salió con un error y se hizo la R1.')
      return
    }

    setAnulando(true)
    setError(null)

    try {
      await anularConsulta(Number(consultaId), motivoAnular.trim())
      setMotivoAnular(null)
      recargar()
      setAviso('Listo: quedó anulada. Ya no sale en los listados ni en las búsquedas; en la ficha de la empresa sigue, marcada.')
    } catch (err) {
      setError(mensajeDeError(err))
    } finally {
      setAnulando(false)
    }
  }

  async function reactivar() {
    if (!window.confirm('¿La volvemos a mostrar en los listados y las búsquedas?')) return

    setAnulando(true)
    setError(null)

    try {
      await reactivarConsulta(Number(consultaId))
      recargar()
      setAviso('Listo: ya no está anulada.')
    } catch (err) {
      setError(mensajeDeError(err))
    } finally {
      setAnulando(false)
    }
  }

  async function corregirTipo(nuevo: 'Cotizacion' | 'Pedido') {
    const comoSe = (t: string) => (t === 'Pedido' ? 'pedido' : 'cotización')
    if (!window.confirm(`Esta ${comoSe(tipo)} va a pasar a ${comoSe(nuevo)}. ¿Lo cambiamos?`)) return

    setCambiandoTipo(true)
    setError(null)

    try {
      await cambiarTipoDeConsulta(Number(consultaId), nuevo)
      recargar()
      setAviso(`Ahora figura como ${comoSe(nuevo)}.`)
    } catch (err) {
      setError(mensajeDeError(err))
    } finally {
      setCambiandoTipo(false)
    }
  }

  /**
   * Precarga: se pega el texto del cliente y el sistema propone las líneas.
   *
   * Reemplazan a las que hay. Antes se sumaban, y cada clic agregaba otra
   * tanda: con el mismo pedido Belén terminó con 3 líneas y Roberto con 1.
   */
  async function precargar(entrada?: string | File) {
    const esImagen = entrada instanceof File
    const texto = esImagen ? '' : cabecera.solicitud_texto.trim()

    if (!esImagen && !texto) {
      setError('Pegá el texto del mail o del WhatsApp en "Lo que pidió el cliente", o subí una captura.')

      return
    }

    const cargadas = lineas.filter((l) => l.descripcion.trim() !== '').length

    if (
      cargadas > 0 &&
      !window.confirm(
        `Ya hay ${cargadas === 1 ? 'una línea cargada' : `${cargadas} líneas cargadas`}. ` +
          'Se reemplazan por las que salen del texto. ¿Seguimos?',
      )
    ) {
      return
    }

    setPrecargando(true)
    setError(null)

    try {
      const r = await interpretarTexto(esImagen ? (entrada as File) : texto)

      // Lo que la IA leyó de la captura queda a la vista, para revisarlo.
      if (esImagen && r.texto) setCabecera((c) => ({ ...c, solicitud_texto: r.texto }))

      if (r.lineas.length === 0) {
        // El aviso dice POR QUE no salio: sin eso, un problema de la IA se lee
        // como si el texto del cliente estuviera mal escrito.
        setError([r.mensaje, r.aviso].filter(Boolean).join(' '))

        return
      }

      // Las claves se asignan antes del map: una alternativa viene como el
      // índice de su línea madre (`alternativa_de`), y así puede apuntar a la
      // clave de esa madre.
      const claves = r.lineas.map(() => claveUnica())

      const nuevas: LineaForm[] = r.lineas.map((l, i) => {
        const esAlternativa = l.alternativa_de != null

        // Las medidas que se entendieron, en los campos de su forma.
        const medidas = medidasDeLaLinea(
          l,
          catalogos?.formas.find((f) => f.id === l.forma_id) ?? null,
        )

        return {
        clave: claves[i],
        // Si es una alternativa, de qué línea cuelga. La vía y el plazo son lo
        // que la distingue.
        madreClave: esAlternativa ? claves[l.alternativa_de as number] : null,
        transporte: l.transporte ?? null,
        plazo_dias: l.plazo_dias ?? null,
        caracteristicas: l.caracteristicas ?? null,
        // La posición que el cliente le puso al renglón en su tabla ("10", "20").
        item_cliente: esAlternativa ? null : (l.item_cliente ?? null),
        // El renglón tal cual, a la vista en la línea: se compara sin subir hasta el pedido.
        renglon_cliente: esAlternativa ? null : l.descripcion,
        norma: esAlternativa ? null : (l.norma ?? null),
        descripcion: l.descripcion,
        material_id: l.material_id,
        forma_id: l.forma_id,
        dimensiones: l.dimensiones,
        diametro_mm: l.diametro_mm,
        // "En largos de 3 a 6 m": el rango queda puesto y la linea calcula
        // con el promedio.
        largo_min_mm: l.largo_min_mm ?? null,
        largo_max_mm: l.largo_max_mm ?? null,
        cantidad: l.cantidad,
        unidad_venta_id: l.unidad_venta_id,
        // Lo que dijo el lector: si no reconoció el material la línea queda sin
        // dar por buena, para que alguien la mire antes de mandarla. Una
        // alternativa no tiene pedido propio: es otra respuesta al mismo.
        igual_a_lo_pedido: esAlternativa ? true : (l.igual_a_lo_pedido ?? true),
        // Lo que el cliente escribió queda a la vista al lado de lo que se
        // cotiza: es la única forma de notar que pidió 316L y hay 316.
        pedido_material: esAlternativa ? null : l.pedido_material,
        // De una ficha de la web viene la forma que pidio: con ella el bloque
        // amarillo abre con Diametro, Largo y Piezas en vez de una caja suelta.
        pedido_forma: esAlternativa ? null : (l.pedido_forma ?? null),
        pedido_dimensiones: esAlternativa ? null : l.dimensiones,
        pedido_caracteristicas: !esAlternativa && l.igual_a_lo_pedido === false ? (l.caracteristicas ?? null) : null,
        /*
          Si la linea ya viene distinta, lo que pidio arranca con las medidas
          que se leyeron: salieron del pedido, asi que son las del cliente.
          Sin esto el bloque amarillo abria con Diametro y Largo vacios aunque
          el cliente hubiera escrito "Ø10mm x 3 metros". Destildar a mano ya
          las copiaba; venir distinta desde el lector no.
        */
        pedido_medidas:
          !esAlternativa && l.igual_a_lo_pedido === false && Object.keys(medidas).length > 0
            ? { ...medidas }
            : null,
        // Y lo mismo la cantidad y la unidad: "INCONEL, cant 3" abría lo que
        // pidió con la cantidad vacía.
        cantidad_pedida: !esAlternativa && l.igual_a_lo_pedido === false ? (l.cantidad ?? null) : null,
        unidad_pedida_id: !esAlternativa && l.igual_a_lo_pedido === false ? (l.unidad_venta_id ?? null) : null,
        // Lo que dijo el cliente, aparte: va a los casilleros de la forma que se
        // elija después.
        leidas: esAlternativa
          ? null
          : { diametro_mm: l.diametro_mm, espesor_mm: l.espesor_mm, ancho_mm: l.ancho_mm, largo_mm: l.largo_mm },
        precio_unitario: null,
        // Las medidas que se entendieron ya quedan puestas en la calculadora.
        calc: {
          ...calculadoraVacia(),
          // Las piezas son las que se piden: 3 barras pesan 3 barras. Con
          // piezas en 1 el peso de la linea sale por una sola.
          piezas: String(l.cantidad ?? 1),
          medidas,
          // «5" SCH 10S»: el caño de la tabla queda elegido, y la descripción sale como lo pidió.
          canoId: l.cano_id ?? null,
        },
        }
      })

      // Reemplaza todo: volver a leer el mismo texto no va sumando copias.
      // Agrupadas, cada alternativa queda debajo de su madre.
      setLineas(agruparAlternativas(nuevas))

      // Lo que sigue es revisarlas y ponerles precio.
      setPaso('lineas')

      // Se avisa si lo leyó la IA o las reglas, para que sepan qué revisar.
      const como = r.con_ia ? 'Lo leyó la IA' : 'Se leyó con las reglas'
      const pendientes =
        r.sin_reconocer.length > 0
          ? ` ${r.sin_reconocer.length} renglones no se reconocieron: revisalos.`
          : ''

      // La lectura a veces repite un renglon. No se borra —el cliente puede
      // haber pedido dos iguales— pero tiene que saltar a la vista.
      const repetidas =
        (r.repetidas?.length ?? 0) > 0
          ? ` OJO: ${r.repetidas.length === 1 ? 'hay una linea repetida' : `hay ${r.repetidas.length} lineas repetidas`}. Fijate si el cliente pidio dos o si se duplico.`
          : ''

      setAviso(`${como}: ${r.lineas.length} lineas cargadas.${pendientes}${repetidas} Revisalas antes de guardar.`)
    } catch (err) {
      setError(mensajeDeError(err))
    } finally {
      setPrecargando(false)
    }
  }

  async function sumarObservacion() {
    if (!nuevaObs.trim() || !consultaId) return

    try {
      await agregarObservacion(Number(consultaId), nuevaObs)
      setNuevaObs('')
      setAviso('Observación agregada. Es de uso interno: no se imprime.')
      recargar()
    } catch (err) {
      setError(mensajeDeError(err))
    }
  }

  async function guardarCorreccion() {
    if (!corrigiendo?.texto.trim()) return

    try {
      await editarObservacion(corrigiendo.id, corrigiendo.texto)
      setCorrigiendo(null)
      setAviso('Observación corregida.')
      recargar()
    } catch (err) {
      setError(mensajeDeError(err))
    }
  }

  async function quitarObservacion(id: number, numero: number) {
    if (!window.confirm(`¿Quitamos la observación ${numero}? No se puede deshacer.`)) return

    try {
      await borrarObservacion(id)
      setAviso('Observación quitada.')
      recargar()
    } catch (err) {
      setError(mensajeDeError(err))
    }
  }

  if (cargandoEmpresa || cargandoConsulta) return <Cargando texto="Abriendo…" />

  if (!empresaActual) {
    return (
      <SinResultados
        titulo="No encontramos la empresa"
        detalle="Volvé a la lista y entrá desde la ficha."
        accion={
          <Link to="/buscador">
            <Boton variante="suave">Volver a la lista</Boton>
          </Link>
        }
      />
    )
  }

  const idFicha = empresaActual.id

  // Un borrador se recorre por pasos; una emitida o una observacion, no.
  const porPasos = !emitida && tipo !== 'Observacion'
  // Sin guardar no hay hoja todavia: la vista previa aparece despues.
  const pasosVisibles = PASOS.filter((p) => p.clave !== 'hoja' || !esNueva)
  const ver = (seccion: Paso) => !porPasos || paso === seccion
  const mostrarHoja =
    !esNueva && tipo !== 'Observacion' && (emitida ? vista === 'hoja' : paso === 'hoja')
  const enCual = pasosVisibles.findIndex((p) => p.clave === paso)
  const anterior = pasosVisibles[enCual - 1]
  const siguiente = pasosVisibles[enCual + 1]

  /** Cambia de paso y lo pone arriba: el boton de siguiente queda abajo de todo. */
  function irAlPaso(destino: Paso) {
    setPaso(destino)
    barraDePasos.current?.scrollIntoView({ block: 'start', behavior: 'smooth' })
  }

  return (
    <div className="flex flex-col gap-[18px]">
      <PageHeader
        breadcrumb={
          <span className="flex items-center gap-1.5">
            <Link to="/empresas" className="hover:text-brand-600">
              Empresas
            </Link>
            <span>›</span>
            <Link to={`/empresas/${idFicha}`} className="hover:text-brand-600">
              {empresaActual.nombre}
            </Link>
          </span>
        }
        titulo={
          esNueva
            ? `${tipo} para ${empresa.nombre}`
            : tituloDeConsulta({
                tipo,
                numero_con_revision: existente?.numero_con_revision ?? null,
                empresa: { nombre: empresaActual.nombre },
                estado: existente?.estado,
                emitida,
              })
        }
        chips={
          // El mismo estado que afuera: emitida muestra su número; una
          // confirmada sin emitir es "Falta emisión", no "Borrador". Una
          // observación no se emite, así que no lleva chip.
          esNueva || tipo === 'Observacion' ? undefined : emitida ? (
            <Chip tono="verde">{existente?.numero_con_revision ?? 'Emitida'}</Chip>
          ) : existente?.revision_de_id && existente?.estado === 'Borrador' ? (
            <Chip tono="ambar">Revisión en borrador</Chip>
          ) : (
            <Chip tono={estadoDeConsulta({ estado: existente?.estado ?? 'Borrador', emitida: false }).tono}>
              {estadoDeConsulta({ estado: existente?.estado ?? 'Borrador', emitida: false }).texto}
            </Chip>
          )
        }
        bajada={
          tipo === 'Observacion'
            ? 'Una anotación en el historial de la empresa: lo que pasó y no es una cotización. No se emite ni se imprime.'
            : 'Se carga lo que pidió el cliente y lo que se le cotiza. Cuando es lo mismo, se completa solo. Lo que se escribe en NOTA y en las observaciones queda para adentro.'
        }
        acciones={
          emitida ? (
            /*
              Emitida: se baja, se manda, o se revisa. No hay "Guardar" porque
              no hay nada que guardar.

              "Mandar al cliente" reemplaza al viejo "Imprimir", que abría el
              PDF en una pestaña y ahí se terminaba: Roberto preguntó "¿cómo
              hago para enviarla al cliente? no veo ningún link desde donde
              terminé de cotizar" (20-10-2026). La pantalla de envío ya existía
              —con impresora, PDF, correo y WhatsApp, y deja registrado por
              dónde salió— pero no se llegaba a ella desde acá.
            */
            <>
              <Boton variante="suave" onClick={() => navigate(`/empresas/${idFicha}`)}>
                Volver
              </Boton>
              <Boton variante="suave" onClick={descargar} disabled={bajando}>
                <Download size={13} strokeWidth={2.4} />
                {bajando ? 'Bajando…' : 'Descargar'}
              </Boton>
              <Boton
                variante="suave"
                onClick={() => navigate(`/imprimir?empresa=${idFicha}&consulta=${consultaId}`)}
              >
                <Send size={13} strokeWidth={2.4} />
                Mandar al cliente
              </Boton>
              <Boton variante="primario" onClick={hacerRevision} disabled={guardando}>
                {guardando ? 'Abriendo…' : 'Hacer una revisión'}
              </Boton>
            </>
          ) : (
          <>
            {/*
              Cancelar es salir sin guardar, que es lo que preguntaban. Con
              algo escrito, pregunta antes: es la misma tecla que cierra la
              pestaña de al lado.
            */}
            <Boton
              variante="suave"
              onClick={() => {
                const seguro =
                  !hayCambios ||
                  window.confirm('Hay cambios sin guardar en esta cotizacion. ¿Los descartamos?')

                if (seguro) navigate(`/empresas/${idFicha}`)
              }}
            >
              Cancelar
            </Boton>
            {/* Una observación no se emite: guardarla es terminarla. */}
            <Boton
              variante={tipo === 'Observacion' ? 'primario' : 'suave'}
              onClick={() => guardar()}
              disabled={guardando}
            >
              {guardando ? 'Guardando…' : 'Guardar'}
            </Boton>
            {tipo !== 'Observacion' && <>
            {/*
              Al terminar una cotización lo que sigue es mandarla, así que este
              es el botón principal. Se llama "Emitir" y no "Guardar" porque
              no se puede deshacer: la numera y la congela. Por eso pregunta
              antes. "Guardar" a secas queda para cuando se deja a medias.
            */}
            <Boton
              variante="primario"
              onClick={() => {
                const seguro = window.confirm(
                  'Se va a emitir: toma su número y ya no se puede modificar. ' +
                    'Para cambiarla después hay que hacer una revisión. ¿Emitimos?',
                )

                // La pestaña se abre acá, dentro del clic. Si se abriera después
                // de guardar, el navegador la bloquearía por emergente.
                if (seguro) guardar(true, window.open('', '_blank'))
              }}
              disabled={guardando}
            >
              {guardando ? 'Emitiendo…' : 'Emitir e imprimir'}
            </Boton>
            </>}
          </>
          )
        }
      />

      {error && <Aviso tono="ambar">{error}</Aviso>}

      {existente?.anulada && (
        <Aviso tono="ambar">
          <span className="flex flex-wrap items-center gap-x-3 gap-y-1">
            <span>
              <b>Anulada</b> el {fmtFecha(existente.anulada.el)}
              {existente.anulada.por ? ` por ${existente.anulada.por}` : ''}
              {existente.anulada.motivo ? `: ${existente.anulada.motivo}` : ''}. No sale en los listados ni en las
              búsquedas; acá y en la ficha de la empresa sigue a la vista.
            </span>
            <Boton variante="texto" onClick={reactivar} disabled={anulando}>
              Reactivar
            </Boton>
          </span>
        </Aviso>
      )}

      {copiaSinRevisar && (
        <Aviso tono="ambar">
          Es una copia de la cotización de {existente?.copiada_de?.empresa ?? 'otra empresa'}. Revisá el destinatario
          acá en el encabezado y, en «Lo que pidió», el medio y el N° de pedido de esta empresa.
        </Aviso>
      )}

      {/*
        Corregir el tipo de una emitida: al emitir, el selector de arriba queda
        bloqueado, así que si se eligió mal (Cotización donde iba Pedido, o al
        revés) este es el único lugar para arreglarlo sin rehacerla.
      */}
      {emitida && tipo !== 'Observacion' && (
        <div className="flex flex-wrap items-center gap-2.5 rounded-[12px] border border-line bg-white p-2.5 text-[12.5px] shadow-[0_1px_2px_rgba(16,24,40,.04)]">
          <span className="pl-1 text-slate-600">
            Quedó cargada como <b className="text-ink">{tipo === 'Pedido' ? 'Pedido' : 'Cotización'}</b>.
          </span>
          <button
            type="button"
            onClick={() => corregirTipo(tipo === 'Pedido' ? 'Cotizacion' : 'Pedido')}
            disabled={cambiandoTipo}
            className="inline-flex items-center gap-1.5 rounded-[9px] border border-line-strong bg-white px-3 py-1.5 font-semibold text-slate-600 transition-colors hover:bg-app disabled:opacity-60"
          >
            {cambiandoTipo
              ? 'Cambiando…'
              : `Cambiar a ${tipo === 'Pedido' ? 'cotización' : 'pedido'}`}
          </button>
          {/* El N° de pedido del cliente se corrige acá, sin revisión nueva (cliente, 16-12-2026). */}
          <span className="ml-2 pl-1 text-slate-600">N° de pedido del cliente:</span>
          {nroPedido === null ? (
            <>
              <b className="text-ink">{existente?.solicitud?.nro || 'sin cargar'}</b>
              <button
                type="button"
                onClick={() => setNroPedido(existente?.solicitud?.nro ?? '')}
                className="font-semibold text-brand-600 hover:underline"
              >
                Corregir
              </button>
            </>
          ) : (
            <>
              <input
                aria-label="N° de pedido del cliente"
                autoFocus
                maxLength={60}
                value={nroPedido}
                onChange={(e) => setNroPedido(e.target.value)}
                onKeyDown={(e) => e.key === 'Enter' && guardarNroDePedido()}
                className="h-7 w-44 rounded-[7px] border border-line-strong px-2 text-[12.5px] text-ink"
              />
              <Boton variante="primario" onClick={guardarNroDePedido} disabled={guardandoNro}>
                {guardandoNro ? 'Guardando…' : 'Guardar'}
              </Boton>
              <Boton variante="texto" onClick={() => setNroPedido(null)}>
                Cancelar
              </Boton>
              <span className="text-[11.5px] text-muted">No genera revisión: la hoja no cambia.</span>
            </>
          )}
          {/* Anular la que salió mal (cliente, 16-12-2026): deja de listarse y buscarse. */}
          {!existente?.anulada && existente?.estado !== 'Vendida' && motivoAnular === null && (
            <Boton variante="texto" className="ml-auto" onClick={() => setMotivoAnular('')}>
              Anular
            </Boton>
          )}
          {motivoAnular !== null && (
            <span className="flex w-full flex-wrap items-center gap-2 border-t border-line pt-2">
              <span className="text-slate-600">¿Por qué se anula?</span>
              <input
                aria-label="Motivo de la anulación"
                autoFocus
                maxLength={500}
                placeholder="Por ejemplo: salió con un error y se hizo la R1"
                value={motivoAnular}
                onChange={(e) => setMotivoAnular(e.target.value)}
                onKeyDown={(e) => e.key === 'Enter' && anular()}
                className="h-7 min-w-[260px] flex-1 rounded-[7px] border border-line-strong px-2 text-[12.5px] text-ink"
              />
              <Boton variante="primario" onClick={anular} disabled={anulando}>
                {anulando ? 'Anulando…' : 'Anular'}
              </Boton>
              <Boton variante="texto" onClick={() => setMotivoAnular(null)}>
                Cancelar
              </Boton>
              <span className="w-full text-[11.5px] text-muted">
                No se borra: deja de salir en los listados y las búsquedas, y en la ficha de la empresa queda marcada
                como anulada. Se puede reactivar.
              </span>
            </span>
          )}
        </div>
      )}

      {/*
        Accesos directos, arriba de todo: reutilizar esta cotización sin tener
        que volver a la ficha. "Usar como borrador" arranca uno nuevo con todo
        lo de ésta; "Copiar a otra empresa" lleva a elegir empresas con o sin
        precios. Una observación no se cotiza, así que no los lleva.
      */}
      {!esNueva && tipo !== 'Observacion' && (
        <div className="flex flex-wrap items-center gap-2.5 rounded-[12px] border border-line bg-white p-2.5 shadow-[0_1px_2px_rgba(16,24,40,.04)]">
          <span className="pl-1 text-[10.5px] font-bold uppercase tracking-wide text-faint">
            Accesos directos
          </span>
          <button
            type="button"
            onClick={usarComoBorradorAca}
            disabled={usandoBorrador}
            className="inline-flex items-center gap-1.5 rounded-[9px] border border-brand-200 bg-[#f3f9fe] px-3 py-1.5 text-[12.5px] font-semibold text-brand-600 transition-colors hover:bg-brand-50 disabled:opacity-60"
          >
            <FilePlus2 size={14} strokeWidth={2.2} />
            {usandoBorrador ? 'Creando…' : 'Usar como borrador'}
          </button>
          <Link
            to={`/consultas/${consultaId}/copiar`}
            className="inline-flex items-center gap-1.5 rounded-[9px] border border-line-strong bg-white px-3 py-1.5 text-[12.5px] font-semibold text-slate-700 transition-colors hover:bg-app"
          >
            <Copy size={14} strokeWidth={2.2} />
            Copiar a otra empresa
            <span className="text-[10.5px] font-medium text-faint">· con o sin precios</span>
          </Link>
          {/* Compras: si no está en stock, se pide precio a los proveedores con los renglones de este borrador. */}
          <Link
            to={`/compras/pedidos?cotizacion=${consultaId}`}
            className="inline-flex items-center gap-1.5 rounded-[9px] border border-line-strong bg-white px-3 py-1.5 text-[12.5px] font-semibold text-slate-700 transition-colors hover:bg-app"
          >
            <ShoppingCart size={14} strokeWidth={2.2} />
            Pedir precio a proveedores
          </Link>
        </div>
      )}

      {/*
        Recién emitida: cómo se la mandamos al cliente.

        Es lo que sigue después de emitir y no estaba en ningún lado: "¿cómo
        hago para enviarla al cliente? no veo ningún link desde donde terminé
        de cotizar" (Roberto, 20-10-2026). WhatsApp abre la conversación con
        el texto escrito y la hoja ya bajada para adjuntar —un enlace no deja
        adjuntar—. El correo, con la casilla cargada en Configuración, lo manda
        el servidor con la hoja adjunta (29-10-2026); sin casilla, abre el mail
        como WhatsApp. Queda registrado por dónde salió.
      */}
      {emitida && tipo !== 'Observacion' && (
        <div className="flex flex-wrap items-center gap-2.5 rounded-[12px] border border-brand-200 bg-[#f3f9fe] p-2.5">
          <span className="pl-1 text-[10.5px] font-bold uppercase tracking-wide text-brand-600">
            Mandársela al cliente
          </span>
          <Boton variante="suave" onClick={() => mandarla('WhatsApp')} disabled={bajando || !envios}>
            <MessageCircle size={14} strokeWidth={2.2} />
            WhatsApp
          </Boton>
          <Boton variante="suave" onClick={() => mandarla('Correo')} disabled={bajando || !envios}>
            <Mail size={14} strokeWidth={2.2} />
            Correo
          </Boton>
          <Boton variante="suave" onClick={descargar} disabled={bajando}>
            <Download size={14} strokeWidth={2.2} />
            {bajando ? 'Bajando…' : 'Descargar el PDF'}
          </Boton>
          <span className="text-[11.5px] text-muted">
            {envios?.correo_listo
              ? 'Por correo sale con la hoja adjunta. Por WhatsApp se baja sola para que la adjuntes.'
              : 'La hoja se baja sola para que la adjuntes.'}
          </span>
          {pidiendo && (
            <form
              noValidate
              className="flex w-full flex-wrap items-end gap-2.5 border-t border-brand-200 pt-2.5"
              onSubmit={(e) => {
                e.preventDefault()
                const valor = destinoEscrito.trim()
                const bien =
                  pidiendo === 'Correo' ? /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(valor) : valor.replace(/\D/g, '').length >= 8
                if (!bien) {
                  setDestinoMal(
                    pidiendo === 'Correo'
                      ? 'Escribí el mail completo, por ejemplo nombre@empresa.com.'
                      : 'Escribí el número con la característica, por ejemplo 11 4496 5568.',
                  )
                  return
                }
                setDestinoMal(null)
                mandarla(pidiendo, valor)
              }}
            >
              <Texto
                className="min-w-[260px] flex-1"
                etiqueta={
                  pidiendo === 'Correo'
                    ? 'El contacto no tiene mail cargado. ¿A qué mail se la mandamos?'
                    : 'El contacto no tiene teléfono cargado. ¿A qué WhatsApp se la mandamos?'
                }
                type={pidiendo === 'Correo' ? 'email' : 'tel'}
                placeholder={pidiendo === 'Correo' ? 'nombre@empresa.com' : '11 4496 5568'}
                autoFocus
                value={destinoEscrito}
                onChange={(e) => setDestinoEscrito(e.target.value)}
                error={destinoMal ?? undefined}
              />
              <Boton variante="primario" type="submit" disabled={bajando}>
                {bajando ? 'Mandando…' : 'Mandar'}
              </Boton>
              <Boton
                variante="suave"
                type="button"
                onClick={() => {
                  setPidiendo(null)
                  setDestinoMal(null)
                }}
              >
                Cancelar
              </Boton>
            </form>
          )}
        </div>
      )}

      {/* Después de mandarla: vendida, cerrada o vencida. */}
      {emitida && tipo !== 'Observacion' && existente && (
        <ComoSiguio
          consulta={existente}
          onListo={(m) => {
            setAviso(m)
            recargar()
          }}
          onError={setError}
        />
      )}

      {/* La NOTA interna se corrige aunque esté emitida: no es parte de la oferta, no pide revisión. */}
      {emitida && tipo !== 'Observacion' && existente && (
        <NotaInterna
          key={existente.nota ?? ''}
          consultaId={existente.id}
          nota={existente.nota ?? ''}
          onListo={(m) => {
            setAviso(m)
            recargar()
          }}
          onError={setError}
        />
      )}

      {/* R0, R1, R2: las versiones de esta cotización, como solapas. */}
      {!esNueva && <Versiones consultaId={Number(consultaId)} />}

      {/*
        Emitida: se dice por qué no se puede tocar y qué hacer en su lugar.
        Un formulario que no responde sin explicar por qué parece roto.
      */}
      {emitida && (
        <Aviso tono="verde">
          <span className="inline-flex items-center gap-1.5 font-semibold">
            <Lock size={13} strokeWidth={2.4} />
            {/* Las del Access no tienen numero propio: no se deja el hueco. */}
            {existente?.numero_con_revision ? `Emitida como ${existente.numero_con_revision}` : 'Emitida'}
          </span>
          {existente?.emitida_el && ` el ${fmtFecha(existente.emitida_el)}`}
          {existente?.emitida_por && ` por ${existente.emitida_por}`}. Así la tiene el cliente, y
          así queda: no se modifica. Para cambiarla, hacé una revisión.
        </Aviso>
      )}

      {/*
        Lo emitido se ve pero no se toca. Un fieldset deshabilitado apaga
        todos los campos y botones de adentro de una vez: no hay que acordarse
        de marcar cada uno, y uno nuevo que se agregue mañana ya nace
        bloqueado. El servidor lo rechaza igual; esto es para que no se
        pueda empezar a escribir algo que después no se va a guardar.
      */}
      {/*
        Como se recorre la cotizacion. Emitida: la hoja o los datos cargados.
        Borrador: paso a paso, con la vista previa al final. Una observacion es
        un solo texto: no tiene pasos ni hoja.
      */}
      {emitida && tipo !== 'Observacion' && (
        <div className="flex flex-wrap items-center gap-2.5">
          <div role="tablist" aria-label="Como ver la cotizacion" className="inline-flex rounded-[10px] border border-line-strong bg-white p-1">
            {(
              [
                ['hoja', emitida ? 'La hoja' : 'Vista previa'],
                ['datos', emitida ? 'Datos cargados' : 'Editar'],
              ] as const
            ).map(([clave, texto]) => (
              <button
                key={clave}
                type="button"
                role="tab"
                aria-selected={vista === clave}
                onClick={() => setVista(clave)}
                className={`rounded-[7px] px-3.5 py-1.5 text-[12.5px] font-semibold transition-colors ${
                  vista === clave ? 'bg-brand text-white' : 'text-slate-600 hover:bg-app'
                }`}
              >
                {texto}
              </button>
            ))}
          </div>
          <span className="text-[11.5px] text-muted">
            {vista === 'hoja'
              ? emitida
                ? 'Así la tiene el cliente.'
                : hayCambios
                  ? 'Muestra lo último guardado: tenés cambios sin guardar.'
                  : 'Así va a salir. Dice BORRADOR hasta que se emita.'
              : emitida
                ? 'Todo lo que se cargó, sin poder cambiarlo.'
                : 'Se guarda con Guardar; la hoja sale al emitir.'}
          </span>
        </div>
      )}

      {porPasos && (
        <nav ref={barraDePasos} aria-label="Pasos de la cotizacion" className="flex flex-wrap items-center gap-1.5">
          {pasosVisibles.map((p, n) => {
            const actual = paso === p.clave
            // Cuantas hay, para saber de un vistazo si el paso tiene algo. La
            // linea en blanco con que nace una cotizacion no cuenta.
            const cuenta =
              p.clave === 'lineas'
                ? lineas.filter((l) => !l.quitada && l.descripcion.trim() !== '').length
                : p.clave === 'condiciones'
                  ? condiciones.filter((c) => c.texto.trim()).length
                  : 0

            return (
              <button
                key={p.clave}
                type="button"
                onClick={() => irAlPaso(p.clave)}
                aria-current={actual ? 'step' : undefined}
                className={`inline-flex items-center gap-2 rounded-[9px] border px-3 py-1.5 text-[12.5px] font-semibold transition-colors ${
                  actual ? 'border-brand bg-brand text-white' : 'border-line-strong bg-white text-slate-600 hover:bg-app'
                }`}
              >
                <span
                  className={`grid h-5 w-5 place-items-center rounded-full text-[11px] tabular-nums ${
                    actual ? 'bg-white/20' : 'bg-app text-muted'
                  }`}
                >
                  {n + 1}
                </span>
                {p.titulo}
                {cuenta > 0 && <span className={actual ? 'text-white/75' : 'text-faint'}>· {cuenta}</span>}
              </button>
            )
          })}
        </nav>
      )}

      {mostrarHoja && (
        <>
          {/* La hoja sale de lo guardado: si hay cambios, todavia no los muestra. */}
          {!emitida && hayCambios && (
            <Aviso tono="ambar">
              La hoja muestra lo último guardado y tenés cambios sin guardar.{' '}
              <button type="button" className="font-semibold underline" onClick={() => guardar()}>
                Guardar y actualizarla
              </button>
            </Aviso>
          )}
          <HojaPrevia
            consultaId={Number(consultaId)}
            recarga={existente}
            nombre={
              existente && empresaActual
                ? nombreDeLaHoja(existente, empresaActual.nombre)
                : undefined
            }
          />
        </>
      )}

      {/*
        Las partes se ocultan, no se sacan: lo escrito en un paso sigue ahi al
        volver, y el guardado de arriba guarda todo, este donde este.
      */}
      <fieldset disabled={emitida} hidden={mostrarHoja} className="m-0 flex min-w-0 flex-col gap-[18px] border-0 p-0">
      <div hidden={!ver('encabezado')}>
        {/* tipo */}
        <div className="flex flex-wrap items-center gap-2.5">
          {(['Cotizacion', 'Pedido', 'Observacion'] as const).map((t) => (
            <button
              key={t}
              type="button"
              onClick={() => setTipo(t)}
              className={`rounded-[9px] border px-4 py-2.5 text-[13px] font-semibold transition-colors ${
                tipo === t
                  ? 'border-brand bg-brand text-white'
                  : 'border-line-strong bg-white text-slate-600 hover:bg-app'
              }`}
            >
              {t}
            </button>
          ))}
          <span className="ml-auto text-[11.5px] text-faint">
            Los tres se guardan en el historial de la empresa, separados.
          </span>
        </div>
      </div>

      {tipo === 'Observacion' ? (
        <Card className="p-[22px]">
          <AreaTexto
            etiqueta="Observacion"
            ayuda="lo que pasó y no es una cotización"
            filas={5}
            value={cabecera.texto}
            onChange={(e) => setCabecera({ ...cabecera, texto: e.target.value })}
            placeholder="Por ejemplo: llamó por el pedido de níquel, pasar a verlo el mes que viene."
          />
        </Card>
      ) : (
        <>
          <div hidden={!ver('encabezado')}>
            <Encabezado
              tipo={tipo}
              cabecera={cabecera}
              setCabecera={setCabecera}
              empresa={empresaActual}
              catalogos={catalogos}
              venceEl={venceEl}
              onContactoNuevo={recargarEmpresa}
            />
          </div>
          <div hidden={!ver('pedido')}>
            <Solicitud
              cabecera={cabecera}
              setCabecera={setCabecera}
              catalogos={catalogos}
              onPrecargar={precargar}
              precargando={precargando}
            />
          </div>

          {/*
            En el paso de las lineas, lo que pidio el cliente sigue a la vista.

            Para eso lo subieron arriba de las lineas: para compararlo mientras
            se cotiza, sin ir a buscarlo. Un paso que lo escondiera desharia
            justo eso.
          */}
          {porPasos && paso === 'lineas' && cabecera.solicitud_texto.trim() !== '' && (
            <Card className="border-brand-200 bg-[#f3f9fe] px-[22px] py-3">
              <div className="flex items-center gap-2.5">
                <span className="text-[10.5px] font-bold uppercase tracking-wide text-brand-600">
                  Lo que pidió el cliente
                </span>
                <button
                  type="button"
                  onClick={() => irAlPaso('pedido')}
                  className="ml-auto text-[11.5px] font-medium text-brand-600 hover:underline"
                >
                  Verlo entero o cambiarlo
                </button>
              </div>
              <p className="mt-1.5 max-h-[132px] overflow-y-auto whitespace-pre-wrap text-[12.5px] leading-relaxed text-slate-700">
                {cabecera.solicitud_texto}
              </p>
            </Card>
          )}

          {/*
            Una norma sin el grado ("ASME SA-790" a secas) no se puede cotizar:
            antes de cargarlo se le pide al cliente que lo complete (Roberto, 28-12-2026).
          */}
          {ver('lineas') && incompletas.length > 0 && (
            <Card className="border-[#f3d9a6] bg-[#fff8ee] px-[22px] py-3">
              <div className="flex flex-wrap items-center gap-2.5">
                <span className="text-[10.5px] font-bold uppercase tracking-wide text-warning-ink">
                  Faltan datos para cotizar
                </span>
                <Boton
                  variante="suave"
                  className="ml-auto"
                  onClick={() =>
                    navigator.clipboard
                      .writeText(pedidoDeAclaracion(incompletas))
                      .then(() => setAviso('Listo: el pedido de aclaración quedó copiado. Pegalo en el mail o el WhatsApp al cliente.'))
                      .catch(() => setError('No se pudo copiar: seleccioná el texto y copialo a mano.'))
                  }
                >
                  Copiar el pedido de aclaración para el cliente
                </Boton>
              </div>
              <ul className="mt-1.5 list-disc pl-5 text-[12.5px] leading-relaxed text-slate-700">
                {incompletas.map((l) => (
                  <li key={l.item}>
                    Ítem {l.item}: {l.pedir}
                  </li>
                ))}
              </ul>
            </Card>
          )}

          <div hidden={!ver('lineas')}>
            <Lineas
              lineas={lineas}
              setLineas={setLineas}
              cambiarLinea={cambiarLinea}
              catalogos={catalogos}
              total={total}
              sinImporte={sinImporte}
              totalKilos={totalKilos}
              iguales={iguales}
              vigentes={vigentes}
            />
          </div>
          <div hidden={!ver('condiciones')}>
            <Condiciones
              condiciones={condiciones}
              setCondiciones={setCondiciones}
              validez={cabecera.validez_dias}
              vence={venceComoSeEscribe}
              juego={cabecera.juego_condiciones}
              onJuego={(j) => setCabecera({ ...cabecera, juego_condiciones: j })}
              nota={cabecera.nota}
              onNota={(v) => setCabecera({ ...cabecera, nota: v })}
              catalogos={catalogos}
            />
          </div>
        </>
      )}

      </fieldset>

      {/* Anterior y siguiente, abajo, donde termina lo que se estaba mirando. */}
      {porPasos && (anterior || siguiente) && (
        <div className="flex flex-wrap items-center gap-2.5">
          {anterior && (
            <Boton variante="suave" onClick={() => irAlPaso(anterior.clave)}>
              ← {anterior.titulo}
            </Boton>
          )}
          {siguiente && (
            <div className="ml-auto">
              <Boton variante="primario" onClick={() => irAlPaso(siguiente.clave)}>
                {siguiente.titulo} →
              </Boton>
            </div>
          )}
        </div>
      )}

      {/*
        De acá para abajo sigue habilitado aunque esté emitida: las
        observaciones son el seguimiento —"quedó en confirmar el lunes"— y no
        cambian lo que se le mandó al cliente.
      */}
      {!esNueva && <Relacionadas consultaId={Number(consultaId)} />}

      {/* Qué se cambió después de la primera vez, y quién. */}
      {!esNueva && <Revisiones consultaId={Number(consultaId)} />}

      {/* Observaciones internas — sólo cuando la consulta ya existe. */}
      {!esNueva && existente && (
        <Card className="overflow-hidden">
          <CardHeader
            titulo="Observaciones de esta cotizacion"
            cuenta={existente.observaciones?.length ?? 0}
            chips={<Chip tono="violeta">uso interno</Chip>}
            ayuda="Se van enlistando una debajo de la otra, con la fecha y quién la escribió. Así queda el hilo de cómo sigue."
          />

          <ul className="border-t border-[#eef2f6]">
            {(existente.observaciones ?? []).map((o) => (
              <li key={o.id} className="flex flex-col gap-1.5 border-b border-[#eef2f6] px-[22px] py-3">
                <div className="flex flex-wrap items-center gap-2.5">
                  <Chip tono="violeta">Observacion {o.numero}</Chip>
                  <span className="text-[11.5px] text-muted">{o.fecha}</span>
                  <span className="text-[11px] text-[#c3cdd6]">·</span>
                  <span className="text-[11.5px] text-muted">Quien lo escribio  {o.quien}</span>
                  {/* Mientras es borrador se corrige; emitida, queda el hilo como estaba. */}
                  {!emitida && corrigiendo?.id !== o.id && (
                    <span className="ml-auto flex gap-2">
                      <Boton variante="texto" onClick={() => setCorrigiendo({ id: o.id, texto: o.texto })}>
                        Modificar
                      </Boton>
                      <Boton variante="texto" onClick={() => quitarObservacion(o.id, o.numero)}>
                        Quitar
                      </Boton>
                    </span>
                  )}
                </div>
                {corrigiendo?.id === o.id ? (
                  <div className="flex flex-wrap items-end gap-2.5">
                    <AreaTexto
                      className="min-w-[280px] flex-1"
                      aria-label={`Observacion ${o.numero}`}
                      filas={2}
                      autoFocus
                      value={corrigiendo.texto}
                      onChange={(e) => setCorrigiendo({ id: o.id, texto: e.target.value })}
                    />
                    <Boton variante="primario" onClick={guardarCorreccion} disabled={!corrigiendo.texto.trim()}>
                      Guardar
                    </Boton>
                    <Boton variante="suave" onClick={() => setCorrigiendo(null)}>
                      Cancelar
                    </Boton>
                  </div>
                ) : (
                  <div className="rounded-lg border border-[#e4dcf7] bg-[#fbfafe] px-3.5 py-2.5 text-[12.5px] leading-relaxed text-slate-700">
                    {o.texto}
                  </div>
                )}
              </li>
            ))}
          </ul>

          <div className="flex flex-wrap items-end gap-3 px-[22px] py-4">
            <AreaTexto
              className="min-w-[280px] flex-1"
              etiqueta="Agregar una observacion"
              filas={2}
              value={nuevaObs}
              onChange={(e) => setNuevaObs(e.target.value)}
              placeholder="Por ejemplo: quedó en confirmar la semana que viene."
            />
            <Boton variante="suave" onClick={sumarObservacion} disabled={!nuevaObs.trim()}>
              <Plus size={15} strokeWidth={2.4} />
              Agregar
            </Boton>
          </div>

          <NotaPie>
            La empresa además tiene su propia observación general, que se ve arriba de todo en la
            ficha. Éstas son sólo de esta cotización y no se imprimen.
          </NotaPie>
        </Card>
      )}

      <Guardado mensaje={aviso} onCerrar={() => setAviso(null)} />
    </div>
  )
}

/* -------------------------------------------------- lo que pidió el cliente */

function Solicitud({
  cabecera,
  setCabecera,
  catalogos,
  onPrecargar,
  precargando,
}: {
  cabecera: Record<string, unknown>
  setCabecera: (v: never) => void
  catalogos: Catalogos | null
  onPrecargar: (entrada?: string | File) => void
  precargando: boolean
}) {
  const c = cabecera as {
    solicitud_via: string
    solicitud_nro: string
    solicitud_fecha: string
    solicitud_texto: string
  }
  const set = (k: string, v: string) => setCabecera({ ...cabecera, [k]: v } as never)

  return (
    <Card className="flex flex-col gap-3.5 border-brand-200 bg-[#f3f9fe] p-[22px]">
      {/*
        El título dice de quién son estas palabras, y el renglón de abajo dice
        contra qué se comparan. Sin eso, un recuadro con texto del cliente
        arriba de las líneas se lee como una nota más.
      */}
      <div>
        <div className="flex flex-wrap items-center gap-2.5">
          <h2 className="text-[16px] font-semibold text-brand-600">Lo que pidio el cliente</h2>
          <span className="ml-auto text-[11px] text-[#6c93ae]">
            Se guarda tal cual llegó, para poder volver a leerlo
          </span>
        </div>
        <p className="mt-1 text-[12px] leading-relaxed text-[#5a87a3]">
          Queda acá, pegado a las líneas: abajo va lo que le vamos a ofrecer contra esto.
        </p>
      </div>

      <div className="grid gap-3 lg:grid-cols-[180px_180px_180px]">
        <Lista
          etiqueta="Como llego"
          value={c.solicitud_via}
          onChange={(e) => set('solicitud_via', e.target.value)}
          opciones={(catalogos?.solicitud_vias ?? []).map((v) => ({ valor: v, texto: v }))}
        />
        <Texto
          etiqueta="N° de pedido"
          ayuda="del portal o la licitación"
          value={c.solicitud_nro}
          onChange={(e) => set('solicitud_nro', e.target.value)}
        />
        <Texto
          etiqueta="Fecha de la solicitud"
          type="date"
          value={c.solicitud_fecha}
          onChange={(e) => set('solicitud_fecha', e.target.value)}
        />
      </div>

      <AreaTexto
        etiqueta="Lo que mando el cliente"
        ayuda="pegalo tal cual, o pegá una captura (Ctrl+V)"
        // Seis y no cuatro: ahora se lee mientras se cargan las líneas de
        // abajo, así que un pedido de tres ítems tiene que entrar sin scroll.
        filas={6}
        value={c.solicitud_texto}
        onChange={(e) => set('solicitud_texto', e.target.value)}
        onPaste={(e) => {
          // Si lo pegado es SOLO una imagen (una captura), se lee la imagen;
          // si trae texto, gana el texto, como siempre.
          const imagen = imagenPegada(e)
          if (imagen) {
            e.preventDefault()
            onPrecargar(imagen)
          }
        }}
        placeholder={'Por ejemplo:\nHola Roberto, necesito cotizar:\n6 UN HASTELLOY C-276 BAR RED 38.1 X 145MM\n4 un AISI 316TI barra DIA 65 X 145MM'}
      />

      <div className="flex flex-wrap items-center gap-3">
        <Boton variante="primario" onClick={() => onPrecargar()} disabled={precargando}>
          <Wand2 size={15} strokeWidth={2.2} />
          {precargando ? 'Leyendo…' : 'Cargar las lineas'}
        </Boton>
        {catalogos?.ia_activa && (
          <label className="cursor-pointer text-[12px] font-semibold text-brand-600 underline">
            o subí una captura
            <input
              type="file"
              accept="image/png,image/jpeg,image/webp"
              className="hidden"
              onChange={(e) => {
                const imagen = e.target.files?.[0]
                e.target.value = ''
                if (imagen) onPrecargar(imagen)
              }}
            />
          </label>
        )}
        {catalogos?.ia_activa ? (
          <Chip tono="violeta">con IA</Chip>
        ) : (
          <Chip tono="neutro">sin IA</Chip>
        )}
        <p className="min-w-[260px] flex-1 text-[11.5px] leading-relaxed text-[#6c93ae]">
          Del texto o de una captura: separa cantidad, unidad, material, forma y medida. Son líneas
          propuestas para revisar.
        </p>
      </div>
    </Card>
  )
}

/* ------------------------------------------------------------- encabezado */

function Encabezado({
  tipo,
  cabecera,
  setCabecera,
  empresa,
  catalogos,
  venceEl,
  onContactoNuevo,
}: {
  /** Cotizacion, Pedido u Observacion: solo para mostrarlo. */
  tipo: string
  cabecera: Record<string, unknown>
  setCabecera: (v: never) => void
  empresa: Empresa
  catalogos: Catalogos | null
  venceEl: string | null
  /** Vuelve a traer la ficha: recién se cargó un contacto desde acá. */
  onContactoNuevo: () => void
}) {
  const c = cabecera as Record<string, string | number | boolean>
  const set = (k: string, v: string | number | boolean) =>
    setCabecera({ ...cabecera, [k]: v } as never)

  /*
    Dar de alta un contacto sin salir de la cotización.

    "Quiero seleccionar el contacto del cliente y no está cargado, no tengo
    opción de cargarlo sin salir de pantalla": había que ir a la ficha de la
    empresa, cargarlo, volver y empezar la cotización de nuevo.

    El modal es el mismo de la ficha. Al guardar se recarga la ficha y el
    contacto nuevo —el último— queda elegido, que es para lo que se cargó.
  */
  const [cargandoContacto, setCargandoContacto] = useState(false)
  const [eligeElNuevo, setEligeElNuevo] = useState(false)
  const contactos = empresa?.contactos ?? []

  useEffect(() => {
    if (!eligeElNuevo || contactos.length === 0) return

    const ultimo = contactos.reduce((a, b) => (b.id > a.id ? b : a))

    set('contacto_id', ultimo.id)
    setEligeElNuevo(false)
    // set() se rearma en cada render del padre: incluirlo dispararía de nuevo.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [eligeElNuevo, contactos.length])

  return (
    <Card className="flex flex-col gap-3.5 p-[22px]">
      <div className="flex flex-wrap items-center gap-2.5">
        <h2 className="text-[15px] font-semibold text-ink">Encabezado</h2>
        <span className="ml-auto text-[11px] text-faint">
          Los campos en celeste se tomaron de la ficha de esta empresa
        </span>
      </div>

      <ModalContacto
        abierto={cargandoContacto}
        empresaId={empresa.id}
        onCerrar={() => setCargandoContacto(false)}
        onGuardado={() => {
          setCargandoContacto(false)
          setEligeElNuevo(true)
          onContactoNuevo()
        }}
      />

      {/* Para quien es. Antes solo estaba en la miga de pan, chiquito: con
          varias cotizaciones abiertas no se sabia cual era cual. */}
      <div className="flex flex-wrap items-baseline gap-x-2.5 gap-y-1 rounded-[7px] border border-brand-200 bg-[#f3f9fe] px-[13px] py-2.5">
        <span className="text-[11px] uppercase tracking-[.3px] text-faint">{tipo} para</span>
        <span className="text-[15px] font-semibold text-ink">{empresa.nombre}</span>
        {empresa.localidad && (
          <span className="text-[12px] text-muted">
            · {empresa.localidad}
            {empresa.provincia ? `, ${empresa.provincia}` : ''}
          </span>
        )}
      </div>

      <div className="grid gap-3 lg:grid-cols-5">
        <div className="flex min-w-0 flex-col lg:col-span-2">
          <Lista
            etiqueta="Contactar a:"
            value={c.contacto_id as string}
            vacio="Sin elegir"
            onChange={(e) => set('contacto_id', e.target.value)}
            opciones={contactos.map((k) => ({
              valor: k.id,
              texto: k.sector ? `${k.nombre} · ${k.sector}` : k.nombre,
            }))}
          />
          <button
            type="button"
            onClick={() => setCargandoContacto(true)}
            className="mt-1 self-start text-[11px] font-semibold text-brand-600 hover:text-brand"
          >
            + Cargar un contacto nuevo
          </button>
        </div>
        <Texto
          etiqueta="Fecha"
          type="date"
          value={c.fecha as string}
          onChange={(e) => set('fecha', e.target.value)}
        />
        <Texto
          etiqueta="Validez"
          ayuda="en dias"
          type="number"
          min={0}
          value={c.validez_dias as number}
          onChange={(e) => set('validez_dias', Number(e.target.value))}
        />
        <div className="flex min-w-0 flex-col">
          <Etiqueta>Vence el</Etiqueta>
          <div className="flex h-[36px] items-center rounded-[7px] border border-line-strong bg-app px-[11px] text-[12.5px] text-muted">
            {venceEl ? fmtFecha(venceEl) : '—'}
          </div>
        </div>
      </div>

      <div className="grid gap-3 lg:grid-cols-5">
        <Lista
          etiqueta="Moneda"
          className="lg:col-span-2"
          value={c.moneda_id as string}
          onChange={(e) => set('moneda_id', e.target.value)}
          opciones={(catalogos?.monedas ?? []).map((m) => ({ valor: m.id, texto: m.nombre }))}
        />
        <Texto
          etiqueta="Tipo de cambio"
          ayuda="si es venta"
          value={c.tipo_cambio as string}
          onChange={(e) => set('tipo_cambio', e.target.value)}
          placeholder="1412,00"
        />
        <Texto
          etiqueta="Nro. de Factura"
          value={c.nro_factura as string}
          onChange={(e) => set('nro_factura', e.target.value)}
          placeholder="Si corresponde"
        />
        <Texto
          etiqueta="ID del sistema"
          value={c.id_sistema as string}
          onChange={(e) => set('id_sistema', e.target.value)}
          placeholder="C-2026-0741"
        />
      </div>

      <div className="grid gap-3 lg:grid-cols-4">
        {/*
          Se elige de la lista o se escribe. "No hay cargado, no deja agregar":
          la lista estaba vacia y era un desplegable, asi que no habia por
          donde. Lo que se escriba queda guardado para la proxima cotizacion.
        */}
        <Combo
          id="condicion-pago"
          etiqueta="Condicion de pago"
          value={(c.condicion_pago as string) ?? ''}
          onChange={(e) => set('condicion_pago', e.target.value)}
          placeholder="Elegi una o escribi la que acordaron"
          opciones={(catalogos?.condiciones_pago ?? []).map((x) => x.nombre)}
        />
        <Texto
          etiqueta="Lista de precios"
          value={c.lista_precios as string}
          onChange={(e) => set('lista_precios', e.target.value)}
        />
        <div className="flex flex-col gap-2 lg:col-span-2">
          <Etiqueta>Ajuste por diferencia de cambio</Etiqueta>
          <div className="flex flex-wrap items-center gap-2.5">
            <Casilla
              marcada={Boolean(c.ajuste_dif_cambio)}
              onChange={(v) => set('ajuste_dif_cambio', v)}
            >
              Lleva ajuste
            </Casilla>
            {Boolean(c.ajuste_dif_cambio) && (
              <Lista
                aria-label="Se ajusta"
                className="w-[220px]"
                value={c.ajuste_dif_cambio_detalle as string}
                vacio="Contra qué se ajusta"
                onChange={(e) => set('ajuste_dif_cambio_detalle', e.target.value)}
                opciones={(catalogos?.ajuste_dif_cambio ?? []).map((a) => ({ valor: a, texto: a }))}
              />
            )}
          </div>
        </div>
      </div>

      <Aviso tono="info">
        La validez arranca en 7 días y el sistema calcula solo la fecha de vencimiento. La línea
        &quot;Validez de la oferta&quot; se arma sola al imprimir.
      </Aviso>
    </Card>
  )
}

/* ------------------------------------------------------------------ líneas */

/**
 * Los kilos que pesa un metro de esa forma.
 *
 * Es la misma calculadora de peso, pidiendole el peso de un metro. Antes esta
 * pantalla tenia su propia copia de las cuentas y podia terminar diciendo algo
 * distinto que el servidor para la misma barra.
 *
 * Si la forma no tiene formula o faltan medidas devuelve null: no se inventa
 * un numero.
 */
/**
 * Las medidas sueltas de la linea, puestas donde las espera cada forma.
 *
 * La linea guarda diametro, espesor, ancho y largo porque es lo que se carga a
 * mano. Cada forma las nombra a su manera: el "diametro" de una cuadrada es el
 * lado, y el de una hexagonal la distancia entre caras.
 */
function medidasDeLaLinea(
  l: {
    diametro_mm?: number | null
    espesor_mm?: number | null
    ancho_mm?: number | null
    largo_mm?: number | null
    // La salida de una reducción.
    diametro2_mm?: number | null
    espesor2_mm?: number | null
  },
  forma: Forma | null,
  largoForzadoMm?: number,
): Record<string, { valor: string; unidad: string }> {
  const medidas: Record<string, { valor: string; unidad: string }> = {}

  for (const campo of forma?.campos ?? []) {
    const valor =
      campo.clave === 'length'
        ? (largoForzadoMm ?? l.largo_mm)
        : ['diameter', 'outer', 'side', 'across'].includes(campo.clave)
          ? l.diametro_mm
          : ['wall', 'height'].includes(campo.clave)
            ? l.espesor_mm
            : campo.clave === 'width'
              ? l.ancho_mm
              : campo.clave === 'outer2'
                ? l.diametro2_mm
                : campo.clave === 'wall2'
                  ? l.espesor2_mm
                  : null

    medidas[campo.clave] = { valor: valor ? String(valor) : '', unidad: 'mm' }
  }

  return medidas
}

/**
 * La forma de lo que pidió el cliente: la que nombró, y si no está en el
 * catálogo o no la nombró, la que se ofrece — casi siempre es la misma, y así
 * lo pedido se carga en los mismos casilleros.
 */
function formaDeLoPedido(
  l: Pick<LineaForm, 'pedido_forma' | 'forma_id'>,
  catalogos: Catalogos | null,
): Forma | null {
  return (
    catalogos?.formas.find((f) => f.nombre === l.pedido_forma) ??
    catalogos?.formas.find((f) => f.id === l.forma_id) ??
    null
  )
}

/**
 * El caño de unas medidas: se reconoce por su diámetro exterior y su pared.
 *
 * El de lo pedido, y el de la salida de una reducción (outer2 y wall2). Entre
 * los schedules de la misma pared —STD, 40 y 40S en 2"— devuelve el del grupo,
 * el mismo que se guarda al elegirlo de la lista, así la medida se escribe igual.
 */
function canoDeLasMedidas(
  medidas: LineaForm['pedido_medidas'],
  catalogos: Catalogos | null,
  salida = false,
): CanoEstandar | null {
  const o = medidas?.[salida ? 'outer2' : 'outer']?.valor
  const w = medidas?.[salida ? 'wall2' : 'wall']?.valor

  if (!o || !w) return null

  const canos = catalogos?.canos ?? []
  const coincide = canos.find((c) => Number(c.diametro_mm) === Number(o) && Number(c.pared_mm) === Number(w))

  if (!coincide) return null

  const grupo = schedulesAgrupados(canos.filter((c) => c.nombre === coincide.nombre)).find(
    (g) => Number(g.pared) === Number(coincide.pared_mm),
  )

  return canos.find((c) => c.id === grupo?.id) ?? coincide
}

/**
 * Elegir un caño de la tabla: primero la medida, después el schedule.
 *
 * Son dos celdas sueltas, no una caja: en el renglón de medidas la medida cae
 * encima del diámetro exterior y el schedule encima de la pared, que es lo que
 * completan. Lo usan lo pedido y lo ofrecido, la entrada y la salida.
 *
 * Elegir "medida especial" se avisa con null: quien lo usa decide si vacía el
 * diámetro y la pared para escribirlos a mano.
 */
function SelectorDeCano({
  etiqueta,
  cano,
  catalogos,
  onElegir,
  aria,
}: {
  etiqueta: string
  cano: CanoEstandar | null
  catalogos: Catalogos | null
  onElegir: (elegido: CanoEstandar | null) => void
  aria: string
}) {
  const canos = catalogos?.canos ?? []
  const medidas = [...new Map(canos.map((c) => [c.nombre, c])).values()]
  const schedules = schedulesAgrupados(canos.filter((c) => c.nombre === cano?.nombre))
  const porId = (id: number | null | undefined) => canos.find((c) => c.id === id) ?? null
  const clase =
    'h-7 w-full rounded-[7px] border border-line-strong bg-white px-2.5 text-[12.5px] outline-none focus:border-brand disabled:bg-soft disabled:text-faint'

  return (
    <>
      <div className="min-w-0">
        <Etiqueta>{etiqueta}</Etiqueta>
        <select
          aria-label={['Medida del caño', aria].filter(Boolean).join(' ')}
          value={cano?.nombre ?? ''}
          onChange={(e) =>
            onElegir(
              e.target.value
                ? porId(schedulesAgrupados(canos.filter((c) => c.nombre === e.target.value))[0]?.id)
                : null,
            )
          }
          className={clase}
        >
          <option value="">Medida especial (a mano)</option>
          {medidas.map((m) => (
            <option key={m.nombre} value={m.nombre}>
              {m.nombre} · Ø{m.diametro_mm} mm
            </option>
          ))}
        </select>
      </div>
      <div className="min-w-0">
        <Etiqueta>Schedule</Etiqueta>
        <select
          aria-label={['Schedule del caño', aria].filter(Boolean).join(' ')}
          value={schedules.find((g) => Number(g.pared) === Number(cano?.pared_mm))?.id ?? ''}
          disabled={!cano}
          onChange={(e) => onElegir(porId(e.target.value ? Number(e.target.value) : null))}
          className={clase}
        >
          <option value="">{cano ? 'Elegí el schedule' : '—'}</option>
          {schedules.map((g) => (
            <option key={g.id} value={g.id}>
              SCH {g.etiqueta} · pared {g.pared} mm
            </option>
          ))}
        </select>
      </div>
    </>
  )
}

/**
 * Un renglón de medidas: el mismo en lo pedido y en lo ofrecido.
 *
 * La cantidad y la unidad van primero, a la izquierda, y las medidas pegadas a
 * continuación (Roberto, 23-10-2026: "compacto, que vaya al lado de las
 * medidas, cantidad unidad... Cantidad quedó mal desalineado. Ponerlo a la
 * izquierda"). Iban en la quinta y la sexta columna: una barra, con dos
 * medidas, dejaba dos casilleros vacíos en el medio, y una forma con cinco
 * bajaba la quinta y la cantidad quedaba sola arriba.
 *
 * Siguen alineadas arriba y abajo con cualquier forma ("todo siempre
 * alineado", 14-10): la cantidad está siempre en las dos primeras columnas y
 * las medidas empiezan siempre en la tercera. El renglón de los selectores de
 * caño, que no lleva cantidad, deja esas dos columnas vacías: así el selector
 * cae encima de lo que completa.
 *
 * Y en un solo renglón, aunque la forma pida cinco o seis: las columnas se
 * angostan en lugar de bajar a otra fila ("si son más de 5 no se rompe y se
 * compacta, pero alineado arriba y abajo", 23-10-2026). Cuántas son lo decide
 * la línea, mirando lo pedido y lo ofrecido, y todos sus renglones usan las
 * mismas: así las columnas de arriba y de abajo coinciden.
 */
function RenglonDeMedidas({
  medidas,
  cantidad,
  columnas,
  className,
}: {
  medidas: ReactNode
  cantidad?: ReactNode
  /** Las columnas de medidas de la línea: las mismas en todos sus renglones. */
  columnas: number
  className?: string
}) {
  return (
    <div
      style={{ '--columnas': columnas + 2 } as CSSProperties}
      className={`grid items-end gap-1.5 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-[repeat(var(--columnas),minmax(0,1fr))] ${className ?? ''}`}
    >
      {cantidad ?? <div aria-hidden="true" className="hidden xl:col-span-2 xl:block" />}
      <div className="grid items-end gap-1.5 sm:col-span-2 sm:grid-cols-2 lg:col-span-4 lg:grid-cols-4 xl:contents">{medidas}</div>
    </div>
  )
}

/**
 * Un parámetro que no es una medida: el schedule, el rating, el tipo.
 *
 * Se escribe, con lo habitual para elegir. Sin lista propia, el diámetro
 * nominal y el schedule ofrecen los de la tabla de caños.
 */
function ParametroDeTexto({
  campo,
  valor,
  catalogos,
  aria,
  onCambio,
}: {
  campo: CampoDeForma
  valor: string
  catalogos: Catalogos | null
  aria: string
  onCambio: (valor: string) => void
}) {
  const id = useId()
  const canos = catalogos?.canos ?? []
  const opciones = campo.opciones?.length
    ? campo.opciones
    : [
        ...new Set(
          ['dn', 'dn2'].includes(campo.clave)
            ? canos.map((c) => c.nombre)
            : ['schedule', 'schedule2'].includes(campo.clave)
              ? canos.map((c) => c.schedule)
              : [],
        ),
      ]

  return (
    <div>
      <Etiqueta>{campo.label}</Etiqueta>
      <input
        list={opciones.length ? id : undefined}
        aria-label={aria}
        value={valor}
        onChange={(e) => onCambio(e.target.value)}
        className="h-7 w-full rounded-[7px] border border-line-strong bg-white px-[11px] text-[12.5px] outline-none focus:border-brand"
      />
      {opciones.length > 0 && (
        <datalist id={id}>
          {opciones.map((o) => (
            <option key={o} value={o} />
          ))}
        </datalist>
      )}
    </div>
  )
}

/** El diámetro y la pared de un caño elegido, o vacíos para cargarlos a mano. */
function medidasDelCano(
  medidas: Record<string, { valor: string; unidad: string }>,
  cano: CanoEstandar | null,
  salida = false,
) {
  return {
    ...medidas,
    [salida ? 'outer2' : 'outer']: { valor: cano ? String(cano.diametro_mm) : '', unidad: 'mm' },
    [salida ? 'wall2' : 'wall']: { valor: cano ? String(cano.pared_mm) : '', unidad: 'mm' },
  }
}

/**
 * Lo que sale impreso en "Se había pedido".
 *
 * Con la forma y sus casilleros cargados se arma de ellos, siempre. Era un
 * texto guardado aparte que solo se rearmaba al tocar una medida: en TOSAMA
 * (14-10) la pantalla decía 114 x 105 y la hoja "114 mm", lo que había dejado
 * el lector. Sin casilleros —una forma fuera del catálogo— queda el texto.
 */
function dimensionesDeLoPedido(
  l: Pick<LineaForm, 'pedido_forma' | 'forma_id' | 'pedido_medidas' | 'pedido_dimensiones'>,
  catalogos: Catalogos | null,
): string | null {
  const forma = formaDeLoPedido(l, catalogos)
  const medidas = l.pedido_medidas ?? {}

  if (!forma?.campos?.length || !Object.values(medidas).some((m) => m?.valor)) {
    return l.pedido_dimensiones ?? null
  }

  return (
    armarDimensiones(
      forma,
      medidas,
      canoDeLasMedidas(medidas, catalogos),
      undefined,
      canoDeLasMedidas(medidas, catalogos, true),
    ) ||
    l.pedido_dimensiones ||
    null
  )
}

/** Donde guarda la linea, en milimetros, cada medida de la forma. */
const COLUMNA_DE_MEDIDA: Record<string, 'diametro_mm' | 'espesor_mm' | 'ancho_mm' | 'largo_mm'> = {
  diameter: 'diametro_mm',
  outer: 'diametro_mm',
  side: 'diametro_mm',
  across: 'diametro_mm',
  wall: 'espesor_mm',
  height: 'espesor_mm',
  width: 'ancho_mm',
  length: 'largo_mm',
}

/**
 * Las medidas de la calculadora, pasadas a las columnas sueltas de la linea.
 *
 * La linea las guarda en milimetros porque es lo que lee el resto del sistema
 * —el factor que saca el servidor, la busqueda, los reportes— mientras que la
 * calculadora las tiene con la unidad en que se escribieron ("25,4 mm", "1 in").
 *
 * Se llenan mientras se escribe y no al guardar: antes el servidor era el unico
 * que las completaba, asi que hasta el primer guardado la linea decia no tener
 * largo aunque estuviera a la vista.
 */
function planasDeLasMedidas(
  medidas: EstadoCalculadora['medidas'],
): Pick<LineaForm, 'diametro_mm' | 'espesor_mm' | 'ancho_mm' | 'largo_mm'> {
  const planas: Record<string, number | null> = {
    diametro_mm: null,
    espesor_mm: null,
    ancho_mm: null,
    largo_mm: null,
  }

  for (const [clave, m] of Object.entries(medidas)) {
    const columna = COLUMNA_DE_MEDIDA[clave]

    if (!columna) continue

    const mm = aMilimetros(m.valor, m.unidad)
    planas[columna] = mm > 0 ? mm : null
  }

  return planas
}

/** Milímetros que mide una unidad de largo. */
const LARGO_EN_MM: Record<string, number> = { MT: 1000, M: 1000, FT: 304.8, INCH: 25.4 }

/** Kilos que pesa una unidad de peso. */
const PESO_EN_KG: Record<string, number> = { KG: 1, TN: 1000, G: 0.001, LB: 0.45359237 }

/**
 * Cuánto entra de la unidad en que se factura dentro de UNA unidad de venta.
 *
 * Esto es lo que dice el rótulo del campo —"MT por UN"— y durante un tiempo no
 * fue lo que devolvía: la cuenta daba kilos siempre, sin mirar en qué unidad se
 * facturaba. Vendiendo por UN y facturando en MT, una barra de 3,21 m devolvía
 * 2,0169, que eran sus kilos rotulados como metros, y de ahí salían mal la
 * cantidad a facturar, el precio unitario y el importe.
 */
function factorAutomatico(
  l: LineaForm,
  catalogos: Catalogos | null,
): { factor: number | null; motivo: string | null } {
  const material = catalogos?.materiales.find((m) => m.id === l.material_id)
  const forma = catalogos?.formas.find((f) => f.id === l.forma_id)

  if (!forma) return { factor: null, motivo: 'Falta elegir la forma' }

  const codigo = (id: number | null | undefined) =>
    catalogos?.unidades.find((u) => u.id === id)?.codigo ?? ''
  const venta = codigo(l.unidad_venta_id)
  const factura = codigo(l.unidad_factura_id)

  /*
    Las medidas salen de la calculadora de la linea —lo que se esta
    escribiendo— y no de las columnas sueltas diametro_mm/largo_mm, que el
    servidor recien completa al guardar. Leyendolas de ahi, la pantalla avisaba
    "falta el largo de la pieza" con el largo cargado a la vista, y el factor
    no se calculaba nunca hasta despues de guardar.
  */
  const enMm = (clave: string) => {
    const m = l.calc.medidas[clave]

    return m ? aMilimetros(m.valor, m.unidad) : 0
  }

  // Milimetros que mide una unidad de venta, cuando se vende por largo.
  const largoDeUnaVenta = LARGO_EN_MM[venta] ?? null

  // Se factura por largo: el factor es el largo de la pieza, no su peso.
  if (LARGO_EN_MM[factura]) {
    if (largoDeUnaVenta) {
      return { factor: largoDeUnaVenta / LARGO_EN_MM[factura], motivo: null }
    }

    const largo = enMm('length')

    return largo
      ? { factor: largo / LARGO_EN_MM[factura], motivo: null }
      : { factor: null, motivo: 'Falta el largo de la pieza' }
  }

  if (!PESO_EN_KG[factura]) {
    return {
      factor: null,
      motivo: `No sabemos cuantos ${factura} entran en un ${venta}: escribi el factor a mano`,
    }
  }

  if (!largoDeUnaVenta && !enMm('length') && necesitaLargo(forma)) {
    return { factor: null, motivo: 'Falta el largo de la pieza' }
  }

  const medidas = largoDeUnaVenta
    ? { ...l.calc.medidas, length: { valor: String(largoDeUnaVenta), unidad: 'mm' } }
    : l.calc.medidas

  const r = calcularPeso({
    densidad: material?.densidad ? Number(material.densidad) : null,
    expresion: forma.expresion,
    campos: forma.campos ?? [],
    medidas,
    piezas: '1',
    unidadResultado: 'kg',
    usaCano: Boolean(forma.usa_cano),
    cano: null,
  })

  // Una sola pieza: su peso ES el factor, pasado a la unidad que se factura.
  return {
    factor: r.pesoPorPiezaKg === null ? null : r.pesoPorPiezaKg / PESO_EN_KG[factura],
    motivo: r.motivo,
  }
}

/** Si la forma lleva largo entre sus medidas. Un disco o una arandela no. */
function necesitaLargo(forma: Forma): boolean {
  return (forma.campos ?? []).some((c) => c.clave === 'length')
}

/**
 * El importe de la línea, o null si no hay con qué sacarlo.
 *
 * Sin cantidad no hay importe. Antes se tomaba la cantidad vacía como cero y
 * la pantalla mostraba "0,00", que no es lo mismo: las líneas traídas del
 * sistema anterior tienen su precio unitario pero no dicen cuántos, y la
 * cotización aparecía valiendo cero. El cero hay que ganárselo.
 */
function calcularImporte(l: LineaForm): number | null {
  if (l.cantidad === null || l.cantidad === undefined) return null

  const cant = Number(l.cantidad)

  if (!Number.isFinite(cant)) return null

  if (l.unidad_factura_id && l.unidad_venta_id && l.unidad_factura_id !== l.unidad_venta_id) {
    const factor = Number(l.factor_conversion ?? 0)
    // Como el servidor: los kilos a facturar con 3 decimales.
    const kilos = Math.round(cant * factor * 1000) / 1000

    if (l.precio_por_kilo) return Math.round(kilos * Number(l.precio_por_kilo) * 100) / 100
  }

  return Math.round(cant * Number(l.precio_unitario ?? 0) * 100) / 100
}

function Lineas({
  lineas,
  setLineas,
  cambiarLinea,
  catalogos,
  total,
  sinImporte,
  totalKilos,
  iguales,
  vigentes,
}: {
  lineas: LineaForm[]
  setLineas: (f: (p: LineaForm[]) => LineaForm[]) => void
  cambiarLinea: (clave: string, cambios: Partial<LineaForm>) => void
  catalogos: Catalogos | null
  total: number
  sinImporte: number
  totalKilos: number
  iguales: number
  vigentes: number
}) {
  const agregar = () => setLineas((p) => [...p, lineaVacia()])

  /*
    Diez barras del mismo material y distinto largo son diez líneas casi
    iguales. Se copia todo menos el precio: el precio depende de la medida y
    arrastrarlo en silencio es cotizar mal.
  */
  const copiarLaUltima = () =>
    setLineas((p) => {
      const ultima = p[p.length - 1]

      if (!ultima) return [...p, lineaVacia()]

      return [
        ...p,
        {
          ...ultima,
          clave: claveUnica(),
          precio_unitario: null,
          precio_por_kilo: null,
          quitada: false,
          no_cotizada: false,
          motivo_no_cotiza: null,
          // Una copia es una línea aparte, no una alternativa de la anterior.
          madreClave: null,
          calc: { ...ultima.calc, medidas: { ...ultima.calc.medidas } },
        },
      ]
    })

  /*
    Crear alternativa: el mismo ítem cotizado de otra manera —otra medida
    cercana, marítimo o aéreo—. Cuelga de la última línea (o de su madre, si la
    última ya es una alternativa) y sale debajo, como 1.1, 1.2. Hereda lo
    ofrecido pero sin precio ni pedido: es otra respuesta, no otro renglón.
  */
  const crearAlternativa = (deClave?: string) =>
    setLineas((p) => {
      if (p.length === 0) return p

      // La línea que se pidió, o la última si no se dijo cuál.
      const base = (deClave ? p.find((l) => l.clave === deClave) : null) ?? p[p.length - 1]
      const madre = base.madreClave ? (p.find((l) => l.clave === base.madreClave) ?? base) : base

      const nueva: LineaForm = {
        ...madre,
        clave: claveUnica(),
        madreClave: madre.clave,
        precio_unitario: null,
        precio_por_kilo: null,
        quitada: false,
        no_cotizada: false,
        motivo_no_cotiza: null,
        transporte: null,
        plazo_dias: null,
        igual_a_lo_pedido: true,
        pedido_material: null,
        pedido_forma: null,
        pedido_dimensiones: null,
        pedido_medidas: null,
        pedido_caracteristicas: null,
        cantidad_pedida: null,
        unidad_pedida_id: null,
        motivo_cambio: null,
        calc: { ...madre.calc, medidas: { ...madre.calc.medidas } },
      }

      // Después del último miembro del grupo de la madre (ella y sus alternativas).
      const grupo = p.filter((l) => l.clave === madre.clave || l.madreClave === madre.clave)
      const idx = p.indexOf(grupo[grupo.length - 1])

      return [...p.slice(0, idx + 1), nueva, ...p.slice(idx + 1)]
    })

  return (
    <Card className="overflow-hidden">
      <CardHeader
        titulo="Lineas"
        chips={
          vigentes > 0 ? <Chip tono="neutro">{`${iguales} de ${vigentes} iguales a lo pedido`}</Chip> : undefined
        }
        ayuda="La tilde verde quiere decir que se cotiza igual a lo que pidieron. Al destildarla se abre arriba lo que pidió el cliente y el motivo del cambio, y abajo queda lo que se le ofrece."
        acciones={
          <Accion onClick={agregar}>+ Agregar linea</Accion>
        }
      />

      <div className="flex flex-col gap-3 border-t border-[#eef2f6] px-[22px] py-4">
        {(() => {
          const etiquetas = etiquetasDeItem(lineas)

          return lineas.map((l, i) => (
            <LineaFila
              key={l.clave}
              etiqueta={etiquetas[i]}
              esAlternativa={Boolean(l.madreClave)}
              linea={l}
              catalogos={catalogos}
              onCambio={(c) => cambiarLinea(l.clave, c)}
              onQuitar={() => setLineas((p) => p.filter((x) => x.clave !== l.clave))}
              onAlternativa={() => crearAlternativa(l.clave)}
            />
          ))
        })()}

        {/*
          Los mismos botones abajo. Con diez líneas cargadas, agregar la once
          obligaba a subir hasta el título y volver a bajar.
        */}
        <div className="flex flex-wrap items-center gap-3 pt-0.5">
          <Accion onClick={agregar}>+ Agregar linea</Accion>
          {lineas.length > 0 && (
            <>
              <Accion onClick={copiarLaUltima}>+ Copiar la anterior, sin precio</Accion>
              {/*
                Dice de cuál la hace. Antes era "+ Crear alternativa" a secas y
                siempre la colgaba de la última, sin que se viera por qué.
                Cada línea tiene la suya arriba, al lado de "Quitar".
              */}
              <Accion onClick={() => crearAlternativa()}>+ Alternativa de la ultima linea</Accion>
            </>
          )}
        </div>
      </div>

      <div className="flex flex-wrap items-center gap-3 border-t border-[#eef2f6] bg-[#f8fafc] px-[22px] py-3">
        <span className="min-w-[240px] flex-1 text-[11.5px] text-muted">
          {vigentes - iguales > 0
            ? `${vigentes - iguales} ${vigentes - iguales === 1 ? 'línea se cotiza' : 'líneas se cotizan'} distinto a lo que pidieron. En la hoja del cliente sale aclarado.`
            : 'Todas las líneas se cotizan tal cual lo pidieron.'}
        </span>

        {/* Cuántos kilos suman las líneas que se facturan por peso. */}
        {totalKilos > 0 && (
          <span className="inline-flex items-center gap-2 rounded-lg border border-brand-200 bg-[#f3f9fe] px-3 py-1.5">
            <Scale size={14} strokeWidth={2} className="text-brand-600" />
            <span className="text-[11px] font-medium text-brand-600">Total de kilos</span>
            <span className="text-[13px] font-bold text-brand-600">{fmtCantidad(totalKilos)} KG</span>
          </span>
        )}

        {sinImporte > 0 && (
          <span className="text-[11px] text-warning-ink">
            {sinImporte === 1
              ? '1 línea sin cantidad: no suma al total'
              : `${sinImporte} líneas sin cantidad: no suman al total`}
          </span>
        )}

        <span className="text-[11.5px] font-medium text-muted">Total</span>
        <span className="w-28 text-right text-[14px] font-bold text-ink">{plata(total)}</span>
      </div>
    </Card>
  )
}

/**
 * Las medidas que pide la forma elegida.
 *
 * Aparecen y desaparecen con la forma: si es ALAMBRE pide diámetro y largo, si
 * es CHAPA pide ancho, espesor y largo. Cada una con su unidad, porque el
 * cliente manda pulgadas tan seguido como milímetros.
 *
 * Las definiciones vienen de la tabla de formas: agregar una forma nueva o
 * cambiarle las medidas no toca esta pantalla.
 */
/**
 * El material de la linea: se elige de la lista o se escribe.
 *
 * El catalogo del sistema anterior todavia no esta cargado, asi que la lista no
 * tiene todo lo que piden los clientes: "Titanio Grado 7" no figura y la linea
 * quedaba en "Sin elegir" — sin densidad, sin peso, sin factor y sin importe,
 * aunque el pedido dijera clarito que material era.
 *
 * Ahora lo escrito queda elegido igual. Al guardar, el servidor da de alta ese
 * material SIN densidad (no se inventa ninguna) y a partir de ahi aparece en la
 * lista para la proxima cotizacion. El peso sigue sin calcularse hasta que la
 * empresa cargue la densidad, y la pantalla lo dice en lugar de callarselo.
 */
/** "Ti-Ta" y "tita" se comparan igual: sin acentos, sin simbolos, en minuscula. */
function sinAcentos(t: string): string {
  return t
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9]/g, '')
}

function ElegirMaterial({
  linea,
  catalogos,
  onCambio,
}: {
  linea: LineaForm
  catalogos: Catalogos | null
  onCambio: (c: Partial<LineaForm>) => void
}) {
  const materiales = catalogos?.materiales ?? []
  const elegido = materiales.find((m) => m.id === linea.material_id) ?? null
  const escrito = (linea.material_nuevo ?? '').trim()
  const esNuevo = !elegido && escrito !== ''
  const sinDensidad = Boolean(elegido) && !elegido?.densidad

  const [editor, setEditor] = useState<
    { modo: 'nuevo'; nombre: string } | { modo: 'editar'; material: Catalogos['materiales'][number] } | null
  >(null)

  function escribir(valor: string) {
    /*
      Puede ser uno de la lista escrito a mano. Se compara ignorando mayusculas
      y acentos —igual que la base— para no dar de alta "titanio gr2" al lado
      del "TITANIO GR2" que ya existe.

      Se compara lo escrito TAL CUAL, sin recortar. Recortado, "acero " daba
      "Acero" —que está en el catálogo—, el campo mostraba el nombre de la lista
      y el espacio desaparecía: no había forma de escribir "acero aisi 310s"
      (Roberto, 14-10). Lo que quede a medias se engancha al salir del campo.
    */
    const enLista = materiales.find(
      (m) => m.nombre.localeCompare(valor, 'es', { sensitivity: 'base' }) === 0,
    )

    onCambio(
      enLista
        ? { material_id: enLista.id, material_nuevo: null }
        : { material_id: null, material_nuevo: valor.trim() === '' ? null : valor },
    )
  }

  /*
    Al salir del campo, lo escrito a medias se engancha al de la lista.

    Escribir "tita" y pasar al siguiente campo daba de alta un material
    llamado "tita". El desplegable filtra mientras se escribe, pero si nadie
    elige, lo tipeado queda como esta. Ahora, si lo escrito aparece en UNO
    solo del catalogo, se toma ese; si aparece en varios o en ninguno, queda
    como material nuevo con su aviso, que es lo que se decidio en su momento.
  */
  function alSalir() {
    if (elegido || escrito === '') return

    // Primero el nombre exacto: "acero " con el espacio del final es "Acero".
    const exacto = materiales.find(
      (m) => m.nombre.localeCompare(escrito, 'es', { sensitivity: 'base' }) === 0,
    )
    const parecidos = materiales.filter((m) => sinAcentos(m.nombre).includes(sinAcentos(escrito)))
    const unico = exacto ?? (parecidos.length === 1 ? parecidos[0] : null)

    if (unico) {
      onCambio({ material_id: unico.id, material_nuevo: null })
    } else if (escrito !== linea.material_nuevo) {
      // Material nuevo: se guarda sin los espacios de las puntas.
      onCambio({ material_nuevo: escrito })
    }
  }

  return (
    <div className="flex min-w-0 flex-col gap-1">
      <Combo
        id={`material-${linea.clave}`}
        etiqueta="MATERIAL"
        onBlur={alSalir}
        ayuda={esNuevo ? 'no esta en el catalogo' : undefined}
        aviso={
          esNuevo
            ? 'Material nuevo, sin densidad: no se calcula el peso hasta cargarla.'
            : sinDensidad
              ? `${elegido?.nombre} no tiene densidad cargada: no se calcula el peso.`
              : undefined
        }
        value={elegido?.nombre ?? linea.material_nuevo ?? ''}
        onChange={(e) => escribir(e.target.value)}
        placeholder="Elegi de la lista o escribi el que pidieron"
        opciones={materiales.map((m) => m.nombre)}
      />

      {esNuevo && (
        <Accion onClick={() => setEditor({ modo: 'nuevo', nombre: escrito })}>
          <span className="inline-flex items-center gap-1">
            <Plus size={12} strokeWidth={2.6} />
            Agregar “{escrito}” al catálogo con sus datos
          </span>
        </Accion>
      )}
      {!esNuevo && sinDensidad && elegido && (
        <Accion onClick={() => setEditor({ modo: 'editar', material: elegido })}>
          Cargar los datos de {elegido.nombre}
        </Accion>
      )}

      {editor && (
        <EditorDeMaterial
          key={editor.modo === 'editar' ? `editar-${editor.material.id}` : 'nuevo'}
          modo={editor.modo}
          inicial={
            editor.modo === 'editar'
              ? {
                  id: editor.material.id,
                  nombre: editor.material.nombre,
                  familia: editor.material.familia,
                  densidad: editor.material.densidad,
                }
              : { nombre: editor.nombre, familia: null, densidad: null }
          }
          formas={catalogos?.formas ?? []}
          onCerrar={() => setEditor(null)}
          onGuardado={(m) => {
            onCambio({ material_id: m.id, material_nuevo: null })
            setEditor(null)
          }}
        />
      )}
    </div>
  )
}

/**
 * Alta o completado de un material desde la misma cotización.
 *
 * Un material nuevo nace con todos sus datos (familia, forma habitual,
 * densidad), y a uno que ya existe pero le falta algo —típico: la densidad— se
 * lo completa acá. Lo que se escribe se guarda en el catálogo para siempre; un
 * campo que se deja vacío al editar NO se toca, así no se pisa lo que ya tenía.
 */
function EditorDeMaterial({
  modo,
  inicial,
  formas,
  onCerrar,
  onGuardado,
}: {
  modo: 'nuevo' | 'editar'
  inicial: { id?: number; nombre: string; familia: string | null; densidad: string | null }
  formas: { id: number; nombre: string }[]
  onCerrar: () => void
  onGuardado: (m: Catalogos['materiales'][number]) => void
}) {
  // Se monta fresco cada vez que se abre (con key en el padre), así los campos
  // arrancan de "inicial" y no hace falta un efecto que los resetee.
  const [nombre, setNombre] = useState(inicial.nombre)
  const [familia, setFamilia] = useState(inicial.familia ?? '')
  const [formaId, setFormaId] = useState('')
  const [densidad, setDensidad] = useState(inicial.densidad ?? '')
  const [guardando, setGuardando] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function guardar() {
    const nom = nombre.trim()
    if (nom === '') {
      setError('Falta el nombre.')

      return
    }

    // Sólo se manda lo que tiene valor: al editar, un campo vacío queda como estaba.
    const datos: DatosDeMaterial = {}
    if (modo === 'nuevo' || nom !== inicial.nombre) datos.nombre = nom
    if (familia.trim() !== '') datos.familia = familia.trim()
    if (formaId !== '') datos.forma_habitual_id = Number(formaId)

    const d = densidad.trim().replace(',', '.')
    if (d !== '') {
      const n = Number(d)
      if (Number.isNaN(n) || n < 0) {
        setError('La densidad tiene que ser un número (por ejemplo 8,83).')

        return
      }
      datos.densidad = n
    }

    setGuardando(true)
    setError(null)
    try {
      const m =
        modo === 'nuevo' ? await crearMaterial(datos) : await actualizarMaterial(inicial.id as number, datos)
      onGuardado(m)
    } catch (err) {
      setError(mensajeDeError(err))
    } finally {
      setGuardando(false)
    }
  }

  return (
    <Modal
      abierto
      titulo={modo === 'nuevo' ? 'Nuevo material' : 'Datos del material'}
      bajada="Queda en el catálogo para todas las cotizaciones."
      onCerrar={onCerrar}
      onGuardar={guardar}
      guardando={guardando}
      ancho="max-w-lg"
    >
      <div className="flex flex-col gap-4">
        {error && <Aviso tono="ambar">{error}</Aviso>}

        <Texto etiqueta="Nombre" obligatorio value={nombre} onChange={(e) => setNombre(e.target.value)} />

        <div className="grid gap-3 sm:grid-cols-2">
          <Texto
            etiqueta="Familia"
            ayuda="níquel, inoxidable, titanio…"
            value={familia}
            onChange={(e) => setFamilia(e.target.value)}
          />
          <Texto
            etiqueta="Densidad"
            ayuda="g/cm³ · para el peso (opcional si cotizás por precio)"
            value={densidad}
            onChange={(e) => setDensidad(e.target.value)}
            placeholder="ej: 8,83"
          />
        </div>

        <Lista
          etiqueta="Forma habitual"
          ayuda="cómo viene normalmente (opcional)"
          value={formaId}
          onChange={(e) => setFormaId(e.target.value)}
          opciones={formas.map((f) => ({ valor: f.id, texto: f.nombre }))}
        />
      </div>
    </Modal>
  )
}

function MedidasDeLaForma({
  linea,
  catalogos,
  onCambio,
  alLado,
  piezasAparte,
  columnas,
}: {
  linea: LineaForm
  catalogos: Catalogos | null
  onCambio: (c: Partial<LineaForm>) => void
  /** Cantidad y unidad, en el mismo renglón que las medidas. */
  alLado: ReactNode
  /** Las columnas de medidas de la línea (ver RenglonDeMedidas). */
  columnas: number
  /** Vendiendo al peso o por metro las piezas no son la cantidad: van aparte. */
  piezasAparte: boolean
}) {
  const forma = catalogos?.formas.find((f) => f.id === linea.forma_id) ?? null
  const campos = camposEnOrden(forma?.campos ?? [])
  const cano = catalogos?.canos?.find((c) => c.id === linea.calc.canoId) ?? null

  // Una reducción: entra un caño y sale otro, cada uno de la tabla.
  const conSalida = Boolean(forma?.usa_cano) && campos.some((c) => c.clave === 'outer2')
  const cano2 = canoDeLasMedidas(linea.calc.medidas, catalogos, true)

  function elegirCanoSalida(elegido: CanoEstandar | null) {
    onCambio({ calc: { ...linea.calc, medidas: medidasDelCano(linea.calc.medidas, elegido, true) } })
  }

  function cambiarMedida(clave: string, cambios: Partial<{ valor: string; unidad: string }>) {
    const actual = linea.calc.medidas[clave] ?? { valor: '', unidad: 'mm' }
    const medidas = { ...linea.calc.medidas, [clave]: { ...actual, ...cambios } }

    onCambio({
      calc: { ...linea.calc, medidas },
      // Las columnas sueltas van con la calculadora: son la misma medida.
      ...planasDeLasMedidas(medidas),
    })
  }

  /*
    Largos variables.

    Las barras y los caños no vienen todos del mismo largo: se ofrecen "de 2,80
    a 3,20 m". El peso, el factor y la cantidad a facturar necesitan UN largo, y
    el que corresponde es el promedio: por arriba se cobra de más y por abajo se
    entrega de más.

    Que el largo sea variable es tener los dos extremos cargados; no hay un
    campo aparte que pueda quedar marcado con el rango vacío.
  */
  // != y no !==: las líneas que arma el lector no traen el rango, y con
  // undefined la casilla aparecía tildada en todas.
  const largoVariable = linea.largo_min_mm != null || linea.largo_max_mm != null

  /**
   * Pasa milímetros a la unidad en la que se está escribiendo. El 0 con que
   * arranca un rango sin largo se ve vacío: escrito encima quedaba "03200".
   */
  const desdeMm = (mm: number | null, unidad: string) =>
    !mm ? '' : String(Number((mm / (A_MILIMETROS[unidad] ?? 1)).toFixed(4)))

  /**
   * Deja el rango y el promedio de una sola vez.
   *
   * Los extremos se guardan siempre en milímetros y el promedio va a la
   * calculadora en la unidad que se está usando, así cambiar de mm a m no
   * mueve el largo: sólo cambia cómo se lee.
   */
  function ponerRango(minMm: number | null, maxMm: number | null, unidad: string) {
    const promedioMm = minMm !== null && maxMm !== null ? (minMm + maxMm) / 2 : (minMm ?? maxMm)

    const medidas =
      promedioMm === null
        ? linea.calc.medidas
        : {
            ...linea.calc.medidas,
            length: {
              valor: String(Number((promedioMm / (A_MILIMETROS[unidad] ?? 1)).toFixed(4))),
              unidad,
            },
          }

    onCambio({
      largo_min_mm: minMm,
      largo_max_mm: maxMm,
      calc: { ...linea.calc, medidas },
      ...planasDeLasMedidas(medidas),
    })
  }

  function alternarLargoVariable(prende: boolean) {
    if (!prende) {
      onCambio({ largo_min_mm: null, largo_max_mm: null })

      return
    }

    // Arranca con el largo que ya estaba en los dos extremos: el promedio no
    // se mueve y sólo queda abrir el rango.
    const cargada = linea.calc.medidas.length
    const mm = cargada ? aMilimetros(cargada.valor, cargada.unidad) : 0

    ponerRango(mm, mm, cargada?.unidad ?? 'mm')
  }

  /** Elegir un caño completa el diámetro exterior y la pared. */
  function elegirCano(id: number | null) {
    const elegido = catalogos?.canos?.find((c) => c.id === id) ?? null

    const medidas = elegido
      ? {
          ...linea.calc.medidas,
          outer: { valor: String(elegido.diametro_mm), unidad: 'mm' },
          wall: { valor: String(elegido.pared_mm), unidad: 'mm' },
        }
      : linea.calc.medidas

    onCambio({
      calc: { ...linea.calc, canoId: id, medidas },
      ...planasDeLasMedidas(medidas),
    })
  }

  // Sin forma, o con una forma sin medidas configuradas, el renglón es el
  // mismo: la cantidad y la unidad quedan en su columna.
  if (!forma || campos.length === 0) {
    return (
      <RenglonDeMedidas
        columnas={columnas}
        className="mt-1.5"
        medidas={
          !forma ? (
            <p className="col-span-full pb-1.5 text-[11.5px] text-faint xl:col-span-4">
              Elegí la forma y aparecen las medidas que le corresponden.
            </p>
          ) : (
            /*
              La medida va como texto, en el mismo lugar que en lo que pidió el
              cliente. El aviso decía "va en DIMENSIONES" y ese casillero no
              estaba en la pantalla: la medida de una brida no tenía dónde ir.
            */
            <Texto
              etiqueta="Medida"
              ayuda={`${forma.nombre} no tiene medidas configuradas: va como texto`}
              className="sm:col-span-2"
              value={linea.dimensiones ?? ''}
              onChange={(e) => onCambio({ dimensiones: e.target.value || null, dimensionesAMano: true })}
              placeholder='4" CLASE 300'
            />
          )
        }
        cantidad={alLado}
      />
    )
  }

  return (
    <div className="mt-1.5">
      {/*
        Dos pasos: primero la medida, después el schedule. En una sola lista son
        324 renglones. Y los schedules que comparten pared van juntos —para 2"
        el STD, el 40 y el 40S son los mismos 3,91 mm—, así que la lista de una
        medida pasa de diez renglones a seis.

        Cada selector cae encima de lo que completa: la medida sobre el
        diámetro exterior, el schedule sobre la pared. En una reducción, la
        entrada y después la salida.
      */}
      {forma.usa_cano && (
        <RenglonDeMedidas
          columnas={columnas}
          className="mb-1.5"
          medidas={
            <>
              <SelectorDeCano
                etiqueta={conSalida ? 'Entrada' : 'Caño'}
                cano={cano}
                catalogos={catalogos}
                aria={conSalida ? 'de entrada' : ''}
                onElegir={(c) => elegirCano(c?.id ?? null)}
              />
              {conSalida && (
                <SelectorDeCano etiqueta="Salida" cano={cano2} catalogos={catalogos} aria="de salida" onElegir={elegirCanoSalida} />
              )}
            </>
          }
        />
      )}

      <RenglonDeMedidas
        columnas={columnas}
        medidas={
          campos.map((campo) => {
            const cargada = linea.calc.medidas[campo.clave] ?? { valor: '', unidad: 'mm' }
            const puestoPorCano =
              (Boolean(cano) && (campo.clave === 'outer' || campo.clave === 'wall')) ||
              (Boolean(cano2) && (campo.clave === 'outer2' || campo.clave === 'wall2'))

            if (campo.tipo === 'texto') {
              return (
                <ParametroDeTexto
                  key={campo.clave}
                  campo={campo}
                  valor={cargada.valor}
                  catalogos={catalogos}
                  aria={campo.label}
                  onCambio={(valor) => cambiarMedida(campo.clave, { valor })}
                />
              )
            }

            // Con largo variable, en lugar del largo van los dos extremos.
            if (campo.clave === 'length' && largoVariable) {
              const leer = (v: string) => (v === '' ? null : aMilimetros(v, cargada.unidad))

              return (
                <div key={campo.clave} className="lg:col-span-2">
                  <Etiqueta ayuda="el peso se saca del promedio">Largo, de mínimo a máximo</Etiqueta>
                  <div className="flex">
                    <input
                      type="number"
                      step="any"
                      min="0"
                      aria-label="Largo mínimo"
                      value={desdeMm(linea.largo_min_mm ?? null, cargada.unidad)}
                      onChange={(e) =>
                        ponerRango(leer(e.target.value), linea.largo_max_mm ?? null, cargada.unidad)
                      }
                      className="h-7 min-w-0 flex-1 rounded-l-[7px] border border-line-strong bg-white px-[11px] text-[12.5px] tabular-nums outline-none focus:border-brand"
                    />
                    <span className="flex h-7 items-center border-y border-line-strong bg-app px-2 text-[11px] text-muted">
                      a
                    </span>
                    <input
                      type="number"
                      step="any"
                      min="0"
                      aria-label="Largo máximo"
                      value={desdeMm(linea.largo_max_mm ?? null, cargada.unidad)}
                      onChange={(e) =>
                        ponerRango(linea.largo_min_mm ?? null, leer(e.target.value), cargada.unidad)
                      }
                      className="h-7 min-w-0 flex-1 border-y border-line-strong bg-white px-[11px] text-[12.5px] tabular-nums outline-none focus:border-brand"
                    />
                    <select
                      aria-label="Unidad del largo"
                      value={cargada.unidad}
                      onChange={(e) =>
                        ponerRango(
                          linea.largo_min_mm ?? null,
                          linea.largo_max_mm ?? null,
                          e.target.value,
                        )
                      }
                      className="h-7 rounded-r-[7px] border border-l-0 border-line-strong bg-white px-1.5 text-[11px] text-muted outline-none focus:border-brand"
                    >
                      {UNIDADES_MEDIDA.map((u) => (
                        <option key={u} value={u}>
                          {u}
                        </option>
                      ))}
                    </select>
                  </div>
                </div>
              )
            }

            return (
              // "Lo pone el caño" va al pasar el mouse: escrito al lado del
              // nombre partía las etiquetas en dos renglones, y el gris ya dice
              // que ese casillero no se escribe.
              <div key={campo.clave} title={puestoPorCano ? 'Lo pone el caño elegido arriba' : undefined}>
                <Etiqueta>{campo.label}</Etiqueta>
                <div className="flex">
                  <input
                    type="number"
                    step="any"
                    min="0"
                    value={cargada.valor}
                    onChange={(e) => cambiarMedida(campo.clave, { valor: e.target.value })}
                    disabled={puestoPorCano}
                    className="h-7 min-w-0 flex-1 rounded-l-[7px] border border-line-strong bg-white px-[11px] text-[12.5px] tabular-nums outline-none focus:border-brand disabled:bg-[#f1f5f9] disabled:text-muted"
                  />
                  <select
                    value={cargada.unidad}
                    onChange={(e) => cambiarMedida(campo.clave, { unidad: e.target.value })}
                    disabled={puestoPorCano}
                    className="h-7 rounded-r-[7px] border border-l-0 border-line-strong bg-white px-1.5 text-[11px] text-muted outline-none focus:border-brand disabled:bg-[#f1f5f9]"
                  >
                    {UNIDADES_MEDIDA.map((u) => (
                      <option key={u} value={u}>
                        {u}
                      </option>
                    ))}
                  </select>
                </div>
              </div>
            )
          }).concat(
            /*
              Vendiendo al peso o por metro las piezas no son la cantidad: van
              al final de las medidas, así la cantidad no se corre y lo de
              arriba sigue alineado.
            */
            piezasAparte ? (
              <div key="piezas">
                <Etiqueta ayuda="para el peso">Piezas</Etiqueta>
                <input
                  type="number"
                  step="any"
                  min="0"
                  value={linea.calc.piezas}
                  onChange={(e) => onCambio({ calc: { ...linea.calc, piezas: e.target.value } })}
                  className="h-7 w-full rounded-[7px] border border-line-strong bg-white px-[11px] text-[12.5px] tabular-nums outline-none focus:border-brand"
                />
              </div>
            ) : [],
          )
        }
        cantidad={
          <>
            {/*
              En lugar de "Piezas", la cantidad y su unidad (Roberto, 11-10 y
              14-10): "Piezas" parecía la cantidad pero solo la usaba el cálculo
              del peso, y lo escrito ahí no llegaba a la cotización — en TOSAMA se
              corrigió a 1 y la línea siguió pidiendo 114.
            */}
            {alLado}
          </>
        }
      />

      {/* Sólo donde tiene sentido: un disco o una esfera no llevan largo. */}
      {campos.some((c) => c.clave === 'length') && (
        <div className="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1">
          <Casilla marcada={largoVariable} onChange={alternarLargoVariable}>
            Largos variables
          </Casilla>
          {linea.largo_min_mm != null && linea.largo_max_mm != null && (
            <span className="text-[11px] text-muted">
              Se calcula con {fmtCantidad((linea.largo_min_mm + linea.largo_max_mm) / 2 / 1000)} m, el
              promedio del rango. El rango sale impreso en la hoja del cliente.
            </span>
          )}
        </div>
      )}
    </div>
  )
}

function LineaFila({
  etiqueta,
  esAlternativa,
  linea,
  catalogos,
  onCambio,
  onQuitar,
  onAlternativa,
}: {
  etiqueta: string
  esAlternativa: boolean
  linea: LineaForm
  catalogos: Catalogos | null
  onCambio: (c: Partial<LineaForm>) => void
  onQuitar: () => void
  /** Crea una alternativa DE ESTA línea, no de la última de la cotización. */
  onAlternativa: () => void
}) {
  const cambiaUnidad =
    Boolean(linea.unidad_factura_id) &&
    Boolean(linea.unidad_venta_id) &&
    linea.unidad_factura_id !== linea.unidad_venta_id

  const unidades = catalogos?.unidades ?? []
  const codigo = (id?: number | null) => unidades.find((u) => u.id === id)?.codigo ?? ''
  const [calculando, setCalculando] = useState(false)

  /*
    La medida y la descripción se van armando con lo que se carga: material,
    forma y medidas. Es lo que hoy se escribe a mano en cada línea.

    Se dejan de pisar en cuanto alguien las corrige — la descripción es lo que
    sale impreso y manda quien cotiza.
  */
  const formaElegida = catalogos?.formas.find((f) => f.id === linea.forma_id) ?? null
  const canoElegido = catalogos?.canos?.find((c) => c.id === linea.calc.canoId) ?? null
  const material = catalogos?.materiales.find((m) => m.id === linea.material_id) ?? null
  // El nombre manda, este o no en el catalogo: es lo que sale impreso.
  const nombreMaterial = material?.nombre ?? linea.material_nuevo ?? null

  const dimArmada = armarDimensiones(
    formaElegida,
    linea.calc.medidas,
    canoElegido,
    { min: linea.largo_min_mm, max: linea.largo_max_mm },
    canoDeLasMedidas(linea.calc.medidas, catalogos, true),
  )
  // La característica ofrecida —"s/c", "ASTM B348"— entra en la descripción
  // impresa, salvo que ya esté escrita a mano. Una forma sin medidas
  // configuradas lleva la medida que se escribió en su casillero "Medida".
  const descArmada = armarDescripcion(
    nombreMaterial,
    formaElegida,
    formaElegida?.campos?.length ? dimArmada : (linea.dimensiones ?? ''),
    linea.caracteristicas,
  )

  useEffect(() => {
    const cambios: Partial<LineaForm> = {}

    if (!linea.dimensionesAMano && dimArmada && dimArmada !== linea.dimensiones) {
      cambios.dimensiones = dimArmada
    }

    if (!linea.descripcionAMano && descArmada && descArmada !== linea.descripcion) {
      cambios.descripcion = descArmada
    }

    if (Object.keys(cambios).length > 0) onCambio(cambios)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [dimArmada, descArmada, linea.dimensionesAMano, linea.descripcionAMano])

  // Se vende al peso: los kilos calculados SON la cantidad.
  const seVendeAlPeso = ['KG', 'TN'].includes(codigo(linea.unidad_venta_id))

  // Por unidad, las piezas del peso son la cantidad. En cualquier otra —kilos,
  // metros, un lote— son otra cosa y se cargan aparte.
  const piezasAparte = Boolean(linea.unidad_venta_id) && codigo(linea.unidad_venta_id) !== 'UN'

  // El factor lo propone el sistema segun la forma; se puede corregir a mano.
  const automatico = cambiaUnidad ? factorAutomatico(linea, catalogos) : { factor: null, motivo: null }
  // Solo se anuncia si el servidor ya lo guardó como cargado a mano.
  const factorAMano = cambiaUnidad && linea.factor_conversion ? linea.factorAMano : null
  const sinFactor = cambiaUnidad && !linea.factor_conversion && automatico.factor === null

  /*
    La propuesta sigue a las medidas mientras nadie escriba el factor.

    Antes se ponía una sola vez, con lo primero que hubiera: al escribir el
    largo 3200, la primera tecla ("3") daba 3 mm = 0,003 MT, y ahí quedaba
    aunque después el largo dijera 3,35 m. Lo que escribió una persona —en
    esta pantalla o guardado— no se toca.
  */
  useEffect(() => {
    if (!cambiaUnidad || automatico.factor === null) return
    if (linea.factorEscrito || (linea.factor_conversion && linea.factorAMano)) return
    if (Number(linea.factor_conversion ?? 0).toFixed(4) === automatico.factor.toFixed(4)) return

    // Vista previa de lo que va a aplicar el servidor.
    onCambio({ factor_conversion: automatico.factor, aplicar_calculo_al_factor: true })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [cambiaUnidad, automatico.factor, linea.factorEscrito])

  const importe = sinFactor ? null : calcularImporte(linea)
  const kilos = cambiaUnidad
    ? Number(linea.cantidad ?? 0) * Number(linea.factor_conversion ?? 0)
    : null

  /*
    Destildar "igual a lo que pidio" copia la linea al bloque amarillo, que
    aparece arriba: lo que pidio el cliente.

    Al reves no tenia sentido y confundia: el lector carga la linea CON LO QUE
    PIDIO EL CLIENTE —lo saca de su mail—, asi que al destildar el bloque
    amarillo aparecia vacio y habia que volver a tipear ahi lo que ya estaba
    escrito en la linea. Ahora se copia solo, y abajo queda para cambiar lo
    que se le va a ofrecer, que es lo unico que falta.

    Lo ya escrito a mano no se pisa: solo se completa lo que esta vacio.
  */
  /*
    Los campos de medida de la forma que pidio el cliente.

    pedido_forma es un nombre y no un id —se puede escribir una forma que no
    esta en el catalogo— asi que se busca por nombre. Si no aparece, no
    sabemos que medidas lleva y queda la caja de texto libre.
  */
  // Si la forma pedida no está cargada aparte, se usa la de lo ofrecido: casi
  // siempre es la misma, y así las medidas de lo pedido salen con sus campos
  // (Diametro, Largo, Piezas) y no como una caja de texto suelta.
  const formaPedida = formaDeLoPedido(linea, catalogos)
  const camposDeLoPedido = camposEnOrden(formaPedida?.campos ?? [])

  /*
    Cuántas columnas de medidas lleva la línea: las mismas en lo pedido y en
    lo ofrecido, para que queden alineados, y todas en un renglón aunque la
    forma pida cinco o seis. Nunca menos de cuatro: una barra, con dos, no se
    estira. El largo variable ocupa dos y las piezas una más; sin medidas,
    la caja de texto ocupa dos.
  */
  const lugares = (campos: CampoDeForma[], conRango: boolean) =>
    campos.length === 0 ? 2 : campos.length + (conRango && campos.some((c) => c.clave === 'length') ? 1 : 0)
  const columnas = Math.max(
    4,
    lugares(formaElegida?.campos ?? [], linea.largo_min_mm != null || linea.largo_max_mm != null) + (piezasAparte ? 1 : 0),
    linea.igual_a_lo_pedido ? 0 : lugares(camposDeLoPedido, false),
  )

  // El caño que pidió el cliente, para que el selector arranque donde quedó.
  const canoPedido = useMemo(
    () => canoDeLasMedidas(linea.pedido_medidas, catalogos),
    [linea.pedido_medidas, catalogos],
  )
  // La salida, si lo pedido es una reducción.
  const canoPedido2 = useMemo(
    () => canoDeLasMedidas(linea.pedido_medidas, catalogos, true),
    [linea.pedido_medidas, catalogos],
  )
  const pedidoConSalida = Boolean(formaPedida?.usa_cano) && camposDeLoPedido.some((c) => c.clave === 'outer2')

  /**
   * Cambia una medida de lo pedido y rearma el texto que sale impreso.
   *
   * pedido_dimensiones sigue siendo lo que se imprime: se arma con la misma
   * funcion que el de lo que se ofrece, asi las dos mitades se escriben
   * igual y se pueden comparar.
   */
  function cambiarMedidaPedida(clave: string, cambios: Partial<{ valor: string; unidad: string }>) {
    const actual = linea.pedido_medidas?.[clave] ?? { valor: '', unidad: 'mm' }
    const medidas = { ...(linea.pedido_medidas ?? {}), [clave]: { ...actual, ...cambios } }

    onCambio({
      pedido_medidas: medidas,
      pedido_dimensiones: armarDimensiones(formaPedida, medidas, canoPedido, undefined, canoPedido2) || null,
    })
  }

  /** Elegir un caño pedido —la entrada o la salida— completa su diámetro y su pared. */
  function elegirCanoPedido(elegido: CanoEstandar | null, salida = false) {
    const medidas = medidasDelCano(linea.pedido_medidas ?? {}, elegido, salida)

    onCambio({
      pedido_medidas: medidas,
      pedido_dimensiones:
        armarDimensiones(
          formaPedida,
          medidas,
          salida ? canoPedido : elegido,
          undefined,
          salida ? elegido : canoPedido2,
        ) || null,
    })
  }

  function alternarIgualALoPedido() {
    // Estaba en distinto: vuelve a ser igual. Lo que el cliente pidió y todavía
    // no está en lo cotizado pasa para allá: antes el material se perdía al
    // tildar (su nombre no estaba en el catálogo y la línea quedaba sin material).
    if (! linea.igual_a_lo_pedido) {
      const forma = catalogos?.formas.find((f) => f.nombre === linea.pedido_forma)

      onCambio({
        igual_a_lo_pedido: true,
        ...(!linea.material_id && !linea.material_nuevo && linea.pedido_material
          ? { material_nuevo: linea.pedido_material }
          : {}),
        ...(!linea.forma_id && forma ? { forma_id: forma.id } : {}),
        ...(linea.cantidad == null && linea.cantidad_pedida != null
          ? { cantidad: linea.cantidad_pedida, unidad_venta_id: linea.unidad_venta_id ?? linea.unidad_pedida_id }
          : {}),
        ...(!linea.caracteristicas && linea.pedido_caracteristicas
          ? { caracteristicas: linea.pedido_caracteristicas }
          : {}),
      })

      return
    }

    const material = catalogos?.materiales.find((m) => m.id === linea.material_id)
    const forma = catalogos?.formas.find((f) => f.id === linea.forma_id)

    onCambio({
      igual_a_lo_pedido: false,
      pedido_material: linea.pedido_material ?? material?.nombre ?? linea.material_nuevo ?? null,
      pedido_forma: linea.pedido_forma ?? forma?.nombre ?? null,
      pedido_dimensiones: linea.pedido_dimensiones ?? linea.dimensiones ?? null,
      // Las características también: quedaban en blanco arriba (Roberto, 16-12-2026).
      pedido_caracteristicas: linea.pedido_caracteristicas ?? linea.caracteristicas ?? null,
      // Las medidas arrancan en las que ya estaban cargadas: lo que leyó el
      // lector del pedido ES lo que pidió el cliente. Sólo hay que corregir
      // lo que se vaya a cotizar distinto.
      pedido_medidas:
        linea.pedido_medidas ??
        (Object.keys(linea.calc.medidas).length > 0 ? linea.calc.medidas : null),
      cantidad_pedida: linea.cantidad_pedida ?? linea.cantidad ?? null,
      unidad_pedida_id: linea.unidad_pedida_id ?? linea.unidad_venta_id ?? null,
    })
  }

  return (
    <div
      /*
        Línea compacta: los inputs de los componentes compartidos (Combo, Texto,
        Lista) miden 36px en toda la app; acá, con la cotización llena de
        renglones, se bajan a 28px (h-7) y texto 12px SOLO dentro de la línea,
        para aprovechar el ancho y no mover tanto el ojo. El resto sigue igual.
      */
      className={`overflow-hidden rounded-[10px] border p-2.5 [&_input]:h-7 [&_select]:h-7 [&_input]:text-[12px] [&_select]:text-[12px] ${
        linea.quitada
          ? 'border-line bg-[#fcfaf6] opacity-70'
          : esAlternativa
            ? 'ml-5 border-brand-200 bg-[#f7fbff]'
            : linea.no_cotizada
              ? 'border-[#f3d9a6] bg-[#fffaf0]'
              : 'border-line bg-white'
      }`}
    >
      <div className="mb-2 flex flex-wrap items-center gap-2.5">
        <span
          className={`grid h-6 min-w-[24px] place-items-center rounded-md px-1 text-[11px] font-bold ${
            esAlternativa ? 'bg-brand-100 text-brand-600' : 'bg-slate-100 text-slate-500'
          }`}
        >
          {etiqueta}
        </span>

        {esAlternativa ? (
          <span className="inline-flex items-center gap-1.5 rounded-lg border border-brand-200 bg-[#eef6fe] px-3 py-1.5 text-[12px] font-semibold text-brand-600">
            <Layers size={13} strokeWidth={2.2} />
            Alternativa de lo que se ofrece
          </span>
        ) : (
          <button
            type="button"
            onClick={alternarIgualALoPedido}
            className={`inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-[12px] font-semibold transition-colors ${
              linea.igual_a_lo_pedido
                ? 'border-[#cdebd8] bg-[#f4fbf6] text-success-ink'
                : 'border-[#f3d9a6] bg-[#fff8ee] text-warning-ink'
            }`}
          >
            <span
              className={`grid h-4 w-4 place-items-center rounded-[5px] border ${
                linea.igual_a_lo_pedido
                  ? 'border-success-ink bg-success-ink text-white'
                  : 'border-[#e0b57a] bg-white'
              }`}
            >
              {linea.igual_a_lo_pedido && <Check size={10} strokeWidth={3.5} />}
            </span>
            {linea.igual_a_lo_pedido ? 'Igual a lo que pidio' : 'Distinto a lo que pidio'}
          </button>
        )}

        {linea.quitada && <Chip tono="neutro">quitada</Chip>}
        {linea.no_cotizada && <Chip tono="ambar">No se cotiza</Chip>}

        {/* Lo que escribió el cliente, en la misma línea: se compara sin subir hasta el pedido (Roberto, 28-12-2026). */}
        {linea.renglon_cliente && !esAlternativa && (
          <div className="basis-full rounded-[8px] border border-line bg-app px-2.5 py-1.5 text-[12px] leading-relaxed text-slate-600">
            <span className="font-semibold text-ink">El cliente escribió: </span>
            {linea.renglon_cliente}
            {linea.norma?.falta && (
              <span className="mt-1 block font-semibold text-warning-ink">
                Falta el grado del material: {linea.norma.pedir}. Pedíselo al cliente antes de cotizar.
              </span>
            )}
            {linea.norma && !linea.norma.falta && (
              <span className="mt-1 block text-success-ink">
                {linea.norma.texto}: {linea.norma.grado && /^S\d{5}$/.test(linea.norma.grado) ? `UNS ${linea.norma.grado}` : linea.norma.grado}
                {linea.norma.comun ? ` (${linea.norma.comun})` : ''}
              </span>
            )}
          </div>
        )}

        <div className="ml-auto flex items-center gap-3">
          {/*
            La alternativa se crea DESDE la línea, no desde el pie.

            Abajo hay un "+ Crear alternativa" que la cuelga de la última
            línea: con varias cargadas no había forma de hacerle una a la
            primera. "La linea 1 de las cotizaciones no tiene la posibilidad de
            crear alternativa, a partir de la linea 2 aparece esa opcion"
            (Roberto, 03-11-2026).
          */}
          {!linea.quitada && (
            <Accion onClick={onAlternativa}>+ Alternativa</Accion>
          )}
          <Accion onClick={() => onCambio({ quitada: !linea.quitada })} apagado={!linea.quitada}>
            {linea.quitada ? 'Volver a poner' : 'Quitar de la cotizacion'}
          </Accion>
          <button
            type="button"
            aria-label={`Borrar la linea ${etiqueta}`}
            onClick={onQuitar}
            className="text-faint transition-colors hover:text-danger"
          >
            <Trash2 size={14} strokeWidth={2} />
          </button>
        </div>
      </div>

      {/*
        Lo que pidió el cliente, ARRIBA de lo que se le ofrece: "pidió esto,
        ofrecí aquello" (Roberto, 01-10). El 26-09 se había bajado, para que lo
        primero fuera lo que se cotiza; leído al revés, la línea arrancaba por
        la respuesta. El motivo del cambio queda al final de lo pedido, justo
        antes de lo que se ofrece.

        Los campos son los mismos, en el mismo orden y en las mismas columnas
        que abajo: material, forma y características; medidas, cantidad y
        unidad.
      */}
      {!linea.igual_a_lo_pedido && (
        /*
          Lo que pidió el cliente: una banda a sangre completa (-mx-2.5 px-2.5)
          que arranca en el mismo borde que lo de abajo. Así "pidió" y "ofrece"
          se leen en paralelo —material sobre material, cantidad sobre cantidad—
          en vez de ser una cajita corrida hacia adentro.
        */
        <div className="-mx-2.5 mb-1.5 border-y border-[#f3d9a6] bg-[#fff8ee] px-2.5 py-1.5">
          <p className="mb-1 text-[10.5px] font-bold uppercase tracking-wide text-warning-ink">
            Lo que pidió el cliente
          </p>
          {/*
            Mismo renglón y mismas columnas que lo ofrecido: material sobre
            material, forma sobre forma, características sobre características
            (lista del cliente, 14-10). Transporte y entrega son de la oferta:
            esas columnas quedan vacías.
          */}
          <div className="grid items-end gap-1.5 lg:grid-cols-[1.4fr_1.4fr_1.4fr_130px_96px]">
            <Combo
              id={`pedido-material-${linea.clave}`}
              etiqueta="Material"
              value={linea.pedido_material ?? ''}
              onChange={(e) => onCambio({ pedido_material: e.target.value || null })}
              placeholder="Elegi de la lista o escribi lo que pidio"
              opciones={(catalogos?.materiales ?? []).map((m) => m.nombre)}
            />
            <Combo
              id={`pedido-forma-${linea.clave}`}
              etiqueta="Forma"
              value={linea.pedido_forma ?? ''}
              onChange={(e) => onCambio({ pedido_forma: e.target.value || null })}
              placeholder="BARRA REDONDA"
              opciones={(catalogos?.formas ?? []).map((f) => f.nombre)}
            />
            <Combo
              id={`pedido-caracteristicas-${linea.clave}`}
              etiqueta="Caracteristicas que pidio"
              ayuda="s/c, norma"
              value={linea.pedido_caracteristicas ?? ''}
              onChange={(e) => onCambio({ pedido_caracteristicas: e.target.value || null })}
              placeholder="con/sin costura, laminada, norma"
              opciones={catalogos?.caracteristicas ?? []}
            />
          </div>

          {/* El caño que pidió el cliente, como en lo que se ofrece y en el
              mismo lugar: la medida encima del diámetro exterior, el schedule
              encima de la pared. Una reducción tiene dos, entrada y salida. */}
          {formaPedida?.usa_cano && (
            <RenglonDeMedidas
              columnas={columnas}
              className="mt-1.5"
              medidas={
                <>
                  <SelectorDeCano
                    etiqueta={pedidoConSalida ? 'Entrada' : 'Caño'}
                    cano={canoPedido}
                    catalogos={catalogos}
                    aria="pedido"
                    onElegir={(c) => elegirCanoPedido(c)}
                  />
                  {pedidoConSalida && (
                    <SelectorDeCano
                      etiqueta="Salida"
                      cano={canoPedido2}
                      catalogos={catalogos}
                      aria="pedido de salida"
                      onElegir={(c) => elegirCanoPedido(c, true)}
                    />
                  )}
                </>
              }
            />
          )}

          {/*
            Las medidas de lo pedido, con los nombres que les pone la forma, en
            el mismo renglón que las de lo ofrecido (ver RenglonDeMedidas): la
            cantidad y la unidad caen siempre sobre las de abajo. Con una forma
            que no está en el catálogo queda la caja de texto.
          */}
          <RenglonDeMedidas
            columnas={columnas}
            className="mt-1.5"
            medidas={
              camposDeLoPedido.length > 0 ? (
                camposDeLoPedido.map((campo) => {
                  const cargada = linea.pedido_medidas?.[campo.clave] ?? { valor: '', unidad: 'mm' }
                  const puestoPorCano =
                    (Boolean(canoPedido) && (campo.clave === 'outer' || campo.clave === 'wall')) ||
                    (Boolean(canoPedido2) && (campo.clave === 'outer2' || campo.clave === 'wall2'))

                  if (campo.tipo === 'texto') {
                    return (
                      <ParametroDeTexto
                        key={campo.clave}
                        campo={campo}
                        valor={cargada.valor}
                        catalogos={catalogos}
                        aria={`${campo.label} pedido`}
                        onCambio={(valor) => cambiarMedidaPedida(campo.clave, { valor })}
                      />
                    )
                  }

                  return (
                    <div key={campo.clave} title={puestoPorCano ? 'Lo pone el caño elegido arriba' : undefined}>
                      <Etiqueta>{campo.label}</Etiqueta>
                      <div className="flex">
                        <input
                          type="number"
                          step="any"
                          min="0"
                          aria-label={`${campo.label} pedido`}
                          value={cargada.valor}
                          onChange={(e) => cambiarMedidaPedida(campo.clave, { valor: e.target.value })}
                          disabled={puestoPorCano}
                          className="h-7 min-w-0 flex-1 rounded-l-[7px] border border-line-strong bg-white px-[11px] text-[12.5px] tabular-nums outline-none focus:border-brand disabled:bg-[#f1f5f9] disabled:text-muted"
                        />
                        <select
                          aria-label={`Unidad de ${campo.label.toLowerCase()} pedido`}
                          value={cargada.unidad}
                          onChange={(e) => cambiarMedidaPedida(campo.clave, { unidad: e.target.value })}
                          disabled={puestoPorCano}
                          className="h-7 rounded-r-[7px] border border-l-0 border-line-strong bg-white px-1.5 text-[11px] text-muted outline-none focus:border-brand disabled:bg-[#f1f5f9]"
                        >
                          {UNIDADES_MEDIDA.map((u) => (
                            <option key={u} value={u}>
                              {u}
                            </option>
                          ))}
                        </select>
                      </div>
                    </div>
                  )
                })
              ) : (
                <Texto
                  etiqueta="Medida"
                  className="sm:col-span-2"
                  value={linea.pedido_dimensiones ?? ''}
                  onChange={(e) => onCambio({ pedido_dimensiones: e.target.value || null })}
                  placeholder="DIA 65 X 145 MM"
                />
              )
            }
            cantidad={
              <>
                <Texto
                  etiqueta="Cantidad"
                  type="number"
                  step="any"
                  value={linea.cantidad_pedida ?? ''}
                  onChange={(e) =>
                    onCambio({ cantidad_pedida: e.target.value ? Number(e.target.value) : null })
                  }
                />
                <Lista
                  etiqueta="Unidad"
                  value={linea.unidad_pedida_id ?? ''}
                  onChange={(e) =>
                    onCambio({ unidad_pedida_id: e.target.value ? Number(e.target.value) : null })
                  }
                  opciones={unidades.map((u) => ({ valor: u.id, texto: u.codigo }))}
                />
              </>
            }
          />
          {/*
            El motivo se elige o se escribe, y lo escrito queda en la lista.

            "Agregar mas opciones de motivos de cambio, debe ser mas
            administrable". Era un desplegable cerrado con siete opciones:
            agregar una octava era tocar el codigo. Igual que la condicion de
            pago, la primera vez se escribe y de ahi en mas esta en la lista.
          */}
          <div className="mt-1.5">
            <Combo
              id={`motivo-${linea.clave}`}
              etiqueta="Motivo del cambio"
              value={linea.motivo_cambio ?? ''}
              onChange={(e) => onCambio({ motivo_cambio: e.target.value || null })}
              placeholder="Elegi de la lista o escribi por que se cotiza distinto"
              opciones={catalogos?.motivos_cambio ?? []}
            />
          </div>
        </div>
      )}

      {!linea.igual_a_lo_pedido && (
        <p className="mb-1.5 text-[10.5px] font-bold uppercase tracking-wide text-brand-600">
          Lo que se le ofrece
        </p>
      )}

      <div className="grid items-end gap-1.5 lg:grid-cols-[1.4fr_1.4fr_1.4fr_130px_96px]">
        <ElegirMaterial linea={linea} catalogos={catalogos} onCambio={onCambio} />
        <Lista
          etiqueta="FORMA"
          value={linea.forma_id ?? ''}
          onChange={(e) => {
            const id = e.target.value ? Number(e.target.value) : null
            const nueva = catalogos?.formas.find((f) => f.id === id) ?? null

            /*
              Lo que leyó el lector va a los casilleros de la forma que se
              elija, mientras nadie haya escrito una medida a mano: el cliente
              escribió "Diámetro 114, Largo 105" y eso no cambia de significado
              al elegir BARRA REDONDA. Antes se borraba y había que volver a
              tipearlo (TOSAMA, 14-10). Y en cada cambio, no solo el primero:
              tipeando en el desplegable se pasa por BARRA CUADRADA y BARRA
              RECTANGULAR antes de llegar a REDONDA.
            */
            const leidas = linea.leidas ?? null
            const intactas =
              leidas !== null &&
              (sinMedidas(linea.calc.medidas) ||
                mismasMedidas(linea.calc.medidas, medidasDeLaLinea(leidas, formaElegida)))
            const nuevas = intactas ? medidasDeLaLinea(leidas, nueva) : {}

            // Lo que pidió el cliente, lo mismo: si sigue como lo dejó el lector,
            // pasa a los casilleros de su forma (que es esta, si no nombró otra).
            const pedidoIntacto =
              leidas !== null &&
              !linea.igual_a_lo_pedido &&
              (sinMedidas(linea.pedido_medidas) ||
                mismasMedidas(linea.pedido_medidas, medidasDeLaLinea(leidas, formaPedida)))
            const pedidas = pedidoIntacto
              ? medidasDeLaLinea(leidas, formaDeLoPedido({ ...linea, forma_id: id }, catalogos))
              : {}

            /*
              El largo sobrevive al cambio de forma.

              Es la única medida que significa lo mismo en todas: 3900 mm de
              largo son 3900 mm en un tubo, en un caño y en una barra. Se
              perdía al pasar TUBO a CAÑO y había que volver a tipearlo
              (Roberto, 20-10-2026). El diámetro NO se arrastra, y es a
              propósito: el "diámetro" de una redonda y el "lado" de una
              cuadrada son el mismo número con otro significado.

              Si lo que se ofrece todavía no tiene largo, se toma el de lo que
              pidió el cliente: el largo es lo que el cliente necesita, y al
              cotizar distinto lo que cambia es el diámetro o la pared.
            */
            const largo =
              linea.calc.medidas.length?.valor || linea.pedido_medidas?.length?.valor || ''
            const llevaLargo = (nueva?.campos ?? []).some((c) => c.clave === 'length')
            const medidas =
              llevaLargo && largo ? { ...nuevas, length: { valor: largo, unidad: 'mm' } } : nuevas
            const hayMedidas = !sinMedidas(medidas)

            onCambio({
              forma_id: id,
              // Las medidas escritas a mano, en cambio, se van con la forma
              // anterior, el caño elegido también, y la previsualización
              // arranca de cero.
              //
              // No se conserva nada aunque el nombre coincida: el "diametro" de
              // una barra redonda y el "lado" de una cuadrada son el mismo
              // numero con otro significado, y arrastrarlo en silencio saca un
              // peso equivocado que nadie revisa.
              //
              // Las piezas siguen a la cantidad mientras se vende por unidad:
              // ahí no se ven, y volver a 1 pesaba una barra en vez de tres.
              calc: {
                ...calculadoraVacia(),
                medidas,
                piezas: piezasAparte ? linea.calc.piezas : String(linea.cantidad ?? 1),
              },
              ...(hayMedidas
                ? planasDeLasMedidas(medidas)
                : { diametro_mm: null, espesor_mm: null, ancho_mm: null, largo_mm: null }),
              ...(!sinMedidas(pedidas) ? { pedido_medidas: pedidas } : {}),
              factor_conversion: null,
            })
          }}
          opciones={(catalogos?.formas ?? []).map((f) => ({ valor: f.id, texto: f.nombre }))}
        />
        {/*
          Características, transporte y entrega entran en el mismo renglón que
          material y forma: aprovecha el ancho y se ahorra un renglón aparte.
        */}
        <Combo
          id={`caracteristicas-${linea.clave}`}
          etiqueta="Caracteristicas"
          ayuda="s/c, norma"
          value={linea.caracteristicas ?? ''}
          onChange={(e) => onCambio({ caracteristicas: e.target.value || null })}
          placeholder="SIN COSTURA · ASTM B348"
          opciones={catalogos?.caracteristicas ?? []}
        />
        <Lista
          etiqueta="Transporte"
          value={linea.transporte ?? ''}
          onChange={(e) => onCambio({ transporte: e.target.value || null })}
          opciones={[
            { valor: '', texto: '— sin via —' },
            ...(catalogos?.transportes ?? []).map((t) => ({ valor: t, texto: t })),
          ]}
        />
        <Texto
          etiqueta="Entrega"
          ayuda="dias"
          value={linea.plazo_dias != null ? String(linea.plazo_dias) : ''}
          onChange={(e) => onCambio({ plazo_dias: e.target.value ? Number(e.target.value) : null })}
          placeholder="40"
        />
      </div>

      {/*
        Las medidas las pone la forma: una barra pide diametro y largo, una
        chapa ancho, espesor y largo.
      */}
      <MedidasDeLaForma
        linea={linea}
        catalogos={catalogos}
        onCambio={onCambio}
        piezasAparte={piezasAparte}
        columnas={columnas}
        alLado={
          <>
            <Texto
              etiqueta="Cantidad"
              type="number"
              value={linea.cantidad ?? ''}
              onChange={(e) => {
                const cantidad = e.target.value ? Number(e.target.value) : null

                // Vendiendo por unidad, las piezas del peso son la cantidad: si
                // se cotizan 3 barras, el peso es el de 3. Al peso o por metro
                // son otra cosa —150 kg son 3 barras— y se escriben aparte.
                onCambio(
                  piezasAparte
                    ? { cantidad }
                    : { cantidad, calc: { ...linea.calc, piezas: String(cantidad ?? 1) } },
                )
              }}
            />
            <Lista
              etiqueta="Unidad"
              value={linea.unidad_venta_id ?? ''}
              onChange={(e) => {
                const venta = e.target.value ? Number(e.target.value) : null
                const porUnidad = codigo(venta) === 'UN'

                // Se factura en lo mismo que se vende, que es el caso normal. Si
                // hace falta otra —cotizar por metro y facturar por kilo— se
                // cambia abajo. Y al volver a vender por unidad, las piezas
                // vuelven a ser la cantidad: escondidas, no pueden quedar otras.
                onCambio({
                  unidad_venta_id: venta,
                  unidad_factura_id: linea.unidad_factura_id ?? venta,
                  ...(porUnidad ? { calc: { ...linea.calc, piezas: String(linea.cantidad ?? 1) } } : {}),
                })
              }}
              opciones={unidades
                .filter((u) => u.sirve_para_vender)
                .map((u) => ({ valor: u.id, texto: u.codigo }))}
            />
          </>
        }
      />

      <div className="mt-1.5 grid items-end gap-1.5 lg:grid-cols-4">
        <Lista
          etiqueta="Se factura en"
          ayuda="si es distinta"
          value={linea.unidad_factura_id ?? ''}
          onChange={(e) =>
            onCambio({ unidad_factura_id: e.target.value ? Number(e.target.value) : null })
          }
          opciones={unidades
            .filter((u) => u.sirve_para_facturar)
            .map((u) => ({ valor: u.id, texto: u.codigo }))}
        />
        {cambiaUnidad ? (
          <>
            <Texto
              etiqueta="Factor"
              ayuda={`${codigo(linea.unidad_factura_id)} por ${codigo(linea.unidad_venta_id)}`}
              type="number"
              step="0.0001"
              value={linea.factor_conversion ?? ''}
              onChange={(e) =>
                onCambio({
                  factor_conversion: e.target.value ? Number(e.target.value) : null,
                  // Lo escribió una persona: ya no es el de la calculadora, y
                  // la propuesta deja de seguir a las medidas. Si lo borra,
                  // vuelve a proponerse.
                  aplicar_calculo_al_factor: false,
                  factorEscrito: Boolean(e.target.value),
                })
              }
            />
            <Texto
              etiqueta={`Precio por ${codigo(linea.unidad_factura_id).toLowerCase() || 'kilo'} (sin IVA)`}
              type="number"
              step="0.01"
              value={linea.precio_por_kilo ?? ''}
              onChange={(e) =>
                onCambio({ precio_por_kilo: e.target.value ? Number(e.target.value) : null })
              }
            />
          </>
        ) : (
          <Texto
            etiqueta="Precio unitario (sin IVA)"
            className="lg:col-span-2"
            type="number"
            step="0.01"
            value={linea.precio_unitario ?? ''}
            onChange={(e) =>
              onCambio({ precio_unitario: e.target.value ? Number(e.target.value) : null })
            }
          />
        )}
        <div className="flex min-w-0 flex-col">
          <Etiqueta>Importe</Etiqueta>
          <div
            className={`flex h-7 items-center justify-end rounded-[7px] border px-[11px] text-[12.5px] font-semibold ${
              sinFactor || importe === null
                ? 'border-[#f3d9a6] bg-[#fff8ee] text-warning-ink'
                : 'border-line-strong bg-app text-ink'
            }`}
          >
            {sinFactor ? 'no disponible' : importe === null ? 'sin cantidad' : plata(importe)}
          </div>
        </div>
      </div>

      {sinFactor && (
        <div className="mt-1.5 flex flex-wrap items-center gap-1.5 rounded-lg border border-[#f3d9a6] bg-[#fff8ee] px-3 py-2">
          <span className="text-[9.5px] font-bold text-warning-ink">Sin factor</span>
          <span className="min-w-0 flex-1 text-[11.5px] text-[#7a5a1e]">
            {automatico.motivo}. Se puede cargar el factor a mano, o cobrar por{' '}
            {codigo(linea.unidad_venta_id) || 'la unidad de venta'}, que no necesita el peso.
          </span>
          {/*
            Sin densidad no hay peso, y sin peso no hay kilos que cobrar. Pero
            cobrar por la unidad en que se vende no necesita ninguna de las dos
            cosas: importe = cantidad x precio. Antes habia que darse cuenta de
            que la salida era vaciar "se factura en", que dice "si es distinta".
          */}
          {linea.unidad_venta_id && (
            <Accion onClick={() => onCambio({ unidad_factura_id: null, factor_conversion: null })}>
              Cobrar por {codigo(linea.unidad_venta_id)}
            </Accion>
          )}
        </div>
      )}

      {/*
        Un factor cargado a mano queda identificado como tal, con quién lo puso
        y cuándo. Cuando un peso a mano termina en una factura y el número no
        cierra, hay que poder preguntarle a esa persona de dónde lo sacó.
      */}
      {factorAMano && (
        <div className="mt-1.5 flex flex-wrap items-center gap-1.5 rounded-lg border border-line bg-app px-3 py-1.5">
          <span className="text-[9.5px] font-bold uppercase tracking-wide text-muted">
            Factor cargado a mano
          </span>
          <span className="text-[11.5px] text-muted">
            No lo sacó la cuenta
            {factorAMano.quien && ` · lo puso ${factorAMano.quien}`}
            {factorAMano.cuando && ` el ${fmtFecha(factorAMano.cuando)}`}
          </span>
        </div>
      )}

      {cambiaUnidad && !sinFactor && (
        <p className="mt-1.5 text-[11px] text-brand-600">
          {fmtCantidad(linea.cantidad)} {codigo(linea.unidad_venta_id)} ×{' '}
          {fmtCantidad(linea.factor_conversion)} = {fmtCantidad(kilos)}{' '}
          {codigo(linea.unidad_factura_id)} × {plata(linea.precio_por_kilo)} por{' '}
          {codigo(linea.unidad_factura_id).toLowerCase()} = {plata(importe)}
        </p>
      )}

      <div className="mt-1.5">
        <Texto
          etiqueta="Descripcion — es lo que sale impreso"
          ayuda={
            linea.descripcionAMano
              ? 'la escribiste vos: ya no se actualiza sola'
              : 'se arma con el material, la forma y las medidas'
          }
          obligatorio
          value={linea.descripcion}
          onChange={(e) => onCambio({ descripcion: e.target.value, descripcionAMano: true })}
          placeholder="HASTELLOY C-276 BAR RED 38.1 X 145MM"
        />
        {linea.descripcionAMano && descArmada && descArmada !== linea.descripcion && (
          <button
            type="button"
            onClick={() =>
              onCambio({
                descripcion: descArmada,
                descripcionAMano: false,
                dimensiones: dimArmada,
                dimensionesAMano: false,
              })
            }
            className="mt-1 text-[11px] font-semibold text-brand-600 hover:text-brand"
          >
            Volver a armarla con los datos cargados: {descArmada}
          </button>
        )}
      </div>

      {/*
        Con qué reconoce el cliente este ítem. Sale de su requerimiento y va
        impreso: es lo que le permite comparar la oferta renglón por renglón
        contra lo que pidió, y después contra lo que recibe.
      */}
      <div className="mt-1.5 grid items-end gap-1.5 lg:grid-cols-[130px_1fr]">
        <Texto
          etiqueta="Item del cliente"
          value={linea.item_cliente ?? ''}
          onChange={(e) => onCambio({ item_cliente: e.target.value || null })}
          placeholder="21"
        />
        <Texto
          etiqueta="Codigo de articulo del cliente"
          value={linea.codigo_cliente ?? ''}
          onChange={(e) => onCambio({ codigo_cliente: e.target.value || null })}
          placeholder="SUO1413884-21"
        />
      </div>

      <div className="mt-1.5">
        <AreaConFormato
          etiqueta="Nota del articulo — sale impresa"
          ayuda="plano, posicion, tratamiento: lo que haya que aclarar de este item"
          rows={2}
          value={linea.nota ?? ''}
          onTexto={(v) => onCambio({ nota: sinFormato(v) ? v : null })}
          placeholder="Por ejemplo: plano SUO1413884/1, posición 21."
        />
      </div>

      {/*
        Marcas y stock. Se guardaban desde siempre y salian impresas, pero no
        habia donde verlas ni corregirlas al editar: la unica forma de poner
        una colada era el sistema anterior.
      */}
      <div className="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-lg border border-line bg-app px-3 py-2">
        <Casilla marcada={Boolean(linea.aprox)} onChange={(v) => onCambio({ aprox: v })}>
          Medida y peso aproximados
        </Casilla>
        <Casilla
          marcada={Boolean(linea.desde_stock)}
          onChange={(v) => onCambio({ desde_stock: v, ...(v ? {} : { deposito: null, colada: null }) })}
        >
          Sale de stock
        </Casilla>

        {/* No se cotiza: al lado de las otras marcas, no arriba. El motivo
            aparece acá mismo, como lista para elegir (sale impreso al lado del
            ítem). Las alternativas no se declinan. */}
        {!esAlternativa && (
          <Casilla
            marcada={Boolean(linea.no_cotizada)}
            onChange={(v) => onCambio({ no_cotizada: v, ...(v ? {} : { motivo_no_cotiza: null }) })}
          >
            No se cotiza
          </Casilla>
        )}

        {!esAlternativa && linea.no_cotizada && (
          <div className="basis-full">
            <Lista
              etiqueta="Por qué no se cotiza"
              ayuda="sale impreso al lado del ítem"
              vacio="Elegí el motivo"
              className="max-w-md"
              value={linea.motivo_no_cotiza ?? ''}
              onChange={(e) => onCambio({ motivo_no_cotiza: e.target.value || null })}
              opciones={(catalogos?.motivos_no_cotiza ?? []).map((m) => ({ valor: m, texto: m }))}
            />
          </div>
        )}

        {/* Deposito y colada solo tienen sentido si sale de stock. */}
        {linea.desde_stock && (
          <div className="flex flex-1 flex-wrap items-end gap-2.5">
            <Texto
              etiqueta="Codigo de stock"
              className="min-w-[150px] flex-1"
              value={linea.deposito ?? ''}
              onChange={(e) => onCambio({ deposito: e.target.value || null })}
              placeholder="A-1204"
            />
            <Texto
              etiqueta="Colada"
              className="min-w-[150px] flex-1"
              value={linea.colada ?? ''}
              onChange={(e) => onCambio({ colada: e.target.value || null })}
              placeholder="H19798"
            />
          </div>
        )}
      </div>

      <div className="mt-2">
        <button
          type="button"
          onClick={() => setCalculando((v) => !v)}
          className="flex items-center gap-1.5 text-[11.5px] font-semibold text-brand-600 hover:text-brand"
        >
          <Calculator size={13} strokeWidth={2.2} />
          {calculando ? 'Cerrar la calculadora' : 'Calcular el peso'}
          {linea.calc.medidas && Object.keys(linea.calc.medidas).length > 0 && !calculando && (
            <span className="text-[10.5px] font-normal text-faint">· hay medidas cargadas</span>
          )}
        </button>

        {calculando && (
          <div className="mt-2">
            <CalculadoraDePeso
              catalogos={catalogos}
              materialId={linea.material_id ?? null}
              formaId={linea.forma_id ?? null}
              estado={linea.calc}
              medidasArriba
              onCambio={(calc) => onCambio({ calc })}
              aprox={linea.aprox}
              onAprox={(v) => onCambio({ aprox: v })}
              /*
                El boton solo aparece si los kilos tienen adonde ir: como
                factor cuando se factura en otra unidad, o como cantidad cuando
                se vende al peso. Un caño que se vende por metro y se factura
                por metro no lleva kilos a ningun lado — antes el boton pisaba
                los metros con los kilos y quedaba una cotizacion sin sentido.
              */
              onUsarPeso={cambiaUnidad || seVendeAlPeso ? (pesoKg) => {
                /*
                  El factor son los kilos de UNA unidad de venta.

                  Si se vende por metro, los kilos de un metro. Si se vende por
                  unidad, los de una pieza. No da igual: una barra Ø127 de
                  titanio pesa 57,13 kg el metro y 1,451 kg si la pieza mide
                  25,4 mm — cuarenta veces de diferencia en la factura.
                */
                const piezas = Number(linea.calc.piezas) || 1
                const largo = linea.calc.medidas.length
                const metros = largo ? aMilimetros(largo.valor, largo.unidad) / 1000 : 0
                const unidadVenta = catalogos?.unidades.find((u) => u.id === linea.unidad_venta_id)
                const porMetro = unidadVenta?.codigo === 'MT'
                const porUnidad = porMetro ? piezas * metros : piezas

                if (cambiaUnidad && porUnidad > 0) {
                  // Se le pide al servidor que aplique el cálculo. El número que
                  // se muestra es una vista previa: el que se guarda lo saca él,
                  // y por eso queda marcado como venido de la calculadora.
                  onCambio({
                    aplicar_calculo_al_factor: true,
                    factor_conversion: Math.round((pesoKg / porUnidad) * 10000) / 10000,
                  })

                  return
                }

                onCambio({ cantidad: pesoKg })
              } : undefined}
            />
          </div>
        )}
      </div>
    </div>
  )
}

/* -------------------------------------------------------- condiciones y nota */

/**
 * La NOTA interna de una emitida: se edita sin generar una revisión nueva
 * (pedido del cliente, 03-11-2026). No se imprime; lo demás de la hoja sigue
 * congelado.
 */
function NotaInterna({
  consultaId,
  nota,
  onListo,
  onError,
}: {
  consultaId: number
  nota: string
  onListo: (mensaje: string) => void
  onError: (mensaje: string) => void
}) {
  const [texto, setTexto] = useState(nota)
  const [guardando, setGuardando] = useState(false)

  async function guardar() {
    setGuardando(true)
    try {
      onListo(await guardarNotaInterna(consultaId, texto))
    } catch (err) {
      onError(mensajeDeError(err))
    } finally {
      setGuardando(false)
    }
  }

  return (
    <Card className="flex flex-col gap-3 border-[#f3d9a6] bg-[#fffdf7] p-[18px]">
      <div className="flex flex-wrap items-center gap-2.5">
        <h2 className="text-[14px] font-semibold text-warning-ink">NOTA</h2>
        <Chip tono="ambar">no se imprime</Chip>
        <span className="text-[11.5px] text-muted">Se corrige sin hacer una revisión nueva.</span>
      </div>
      <AreaTexto
        aria-label="NOTA interna"
        filas={3}
        value={texto}
        onChange={(e) => setTexto(e.target.value)}
        placeholder="Lo interno: de dónde sale el material, el stock, el proveedor."
      />
      <div>
        <Boton variante="primario" onClick={guardar} disabled={guardando || texto === nota}>
          {guardando ? 'Guardando…' : 'Guardar la nota'}
        </Boton>
      </div>
    </Card>
  )
}

function Condiciones({
  condiciones,
  setCondiciones,
  validez,
  vence,
  juego,
  onJuego,
  nota,
  onNota,
  catalogos,
}: {
  condiciones: CondicionForm[]
  setCondiciones: (f: CondicionForm[]) => void
  validez: number
  vence: string
  juego: '' | JuegoDeCondiciones
  onJuego: (j: '' | JuegoDeCondiciones) => void
  nota: string
  onNota: (v: string) => void
  catalogos: Catalogos | null
}) {
  const cambiar = (i: number, campo: keyof CondicionForm, valor: string) =>
    setCondiciones(
      // aMano: a partir de acá la escribió una persona y deja de rehacerse.
      condiciones.map((c, k) => (k === i ? { ...c, [campo]: valor, aMano: true } : c)),
    )

  /*
    Qué queda por agregar.

    Sólo lo que falta y sólo lo del juego elegido: los dos juegos tienen los
    mismos títulos, así que sin filtrar aparecía cada condición dos veces. Las
    que no son de ningún juego —como el ensayo, que se agrega cuando el cliente
    lo pide— se ofrecen siempre.
  */
  const porAgregar = (catalogos?.condiciones_habituales ?? []).filter(
    (c) =>
      c.titulo !== null &&
      !condiciones.some((puesta) => puesta.titulo === c.titulo) &&
      (c.juego === null || c.juego === juego),
  )

  // El bloque de validez ya dice hasta cuándo vale; la línea que arma el
  // sistema sería lo mismo escrito dos veces.
  const hayBloqueDeValidez = condiciones.some((c) => c.titulo.toLowerCase().includes('validez'))

  return (
    <div className="grid gap-[18px] lg:grid-cols-[1fr_520px]">
      <Card className="flex flex-col gap-3 p-[22px]">
        <div className="flex flex-wrap items-center gap-2.5">
          <h2 className="text-[15px] font-semibold text-ink">Condiciones</h2>
          <span className="ml-auto text-[11px] text-faint">Estas sí salen en el papel</span>
        </div>
        <p className="-mt-1 text-[11.5px] text-muted">
          Para resaltar algo: ponelo entre asteriscos, así: *esto*. Sale en negrita, y abajo del
          cuadro elegís el color.
        </p>

        {/*
          Importación o stock: cambian el plazo de entrega y la forma de pago,
          así que no hay uno por defecto. Elegir carga los ocho bloques de ese
          juego; cambiar de juego los reemplaza.
        */}
        <div className="flex flex-wrap items-center gap-2 rounded-[7px] border border-line bg-soft px-[11px] py-2">
          <span className="text-[12px] text-muted">Condiciones de</span>
          {JUEGOS_DE_CONDICIONES.map((j) => (
            <button
              key={j}
              type="button"
              onClick={() => onJuego(j)}
              aria-pressed={juego === j}
              className={
                juego === j
                  ? 'rounded-[5px] bg-brand-600 px-[10px] py-1 text-[12px] font-semibold text-white'
                  : 'rounded-[5px] border border-line px-[10px] py-1 text-[12px] text-ink transition-colors hover:border-brand-200'
              }
            >
              {j === 'Importacion' ? 'Importación' : j}
            </button>
          ))}
          {!juego && (
            <span className="text-[11px] text-warning-ink">
              Elegí uno: cambian el plazo de entrega y la forma de pago.
            </span>
          )}
        </div>

        {condiciones.length === 0 && (
          <p className="text-[12px] text-muted">
            Al elegir arriba entran los ocho párrafos que la empresa manda en cada oferta.
            Después se corrige cualquiera, o se saca con la papelera.
          </p>
        )}

        {condiciones.map((condicion, i) => (
          <div key={i} className="flex items-start gap-2">
            <div className="flex flex-1 flex-col gap-1.5">
              <Texto
                aria-label={`Titulo de la condicion ${i + 1}`}
                placeholder="Título (Entrega, Precios, Forma de Pago…)"
                className="font-semibold"
                value={condicion.titulo}
                onChange={(e) => cambiar(i, 'titulo', e.target.value)}
              />
              <AreaConFormato
                aria-label={`Condicion ${i + 1}`}
                rows={condicion.texto.length > 220 ? 5 : 2}
                value={condicion.texto}
                onTexto={(v) => cambiar(i, 'texto', v)}
                barra="al-tocar"
              />
              {!condicion.imprime && (
                <span className="text-[11px] text-warning-ink">
                  Para uso interno: no sale en la hoja del cliente.
                </span>
              )}
            </div>
            <div className="mt-2 flex flex-col items-center gap-2">
              <button
                type="button"
                aria-label="Quitar condicion"
                onClick={() => setCondiciones(condiciones.filter((_, k) => k !== i))}
                className="text-faint transition-colors hover:text-danger"
              >
                <Trash2 size={14} strokeWidth={2} />
              </button>
              {/*
                Hay renglones que no son condiciones comerciales sino
                referencias que la empresa cruza con su otro sistema, como
                "1RA FILA X 1.10". Se guardan pero no salen impresas.
              */}
              <button
                type="button"
                aria-pressed={!condicion.imprime}
                title={
                  condicion.imprime
                    ? 'Sale en la hoja del cliente. Tocá para que no salga.'
                    : 'No sale en la hoja: es para uso interno.'
                }
                onClick={() =>
                  setCondiciones(
                    condiciones.map((c, k) => (k === i ? { ...c, imprime: !c.imprime } : c)),
                  )
                }
                className={
                  condicion.imprime
                    ? 'text-faint transition-colors hover:text-brand-600'
                    : 'text-warning-ink'
                }
              >
                {condicion.imprime ? <Eye size={14} strokeWidth={2} /> : <EyeOff size={14} strokeWidth={2} />}
              </button>
            </div>
          </div>
        ))}

        {!hayBloqueDeValidez && (
          <div className="flex items-center justify-between rounded-[7px] border border-brand-200 bg-[#f3f9fe] px-[11px] py-2">
            <span className="text-[12px] text-brand-600">
              Validez de la oferta: {validez} dias{vence ? ` — vence el ${vence}` : ''}
            </span>
            <Chip tono="brand">se agrega sola</Chip>
          </div>
        )}

        <div className="flex flex-wrap items-center gap-2">
          <Accion onClick={() => setCondiciones([...condiciones, { titulo: '', texto: '', imprime: true, aMano: true }])}>
            + Escribir una condicion
          </Accion>
          {porAgregar.map((c) => (
            <Accion
              key={c.id}
              apagado
              onClick={() =>
                setCondiciones([
                  ...condiciones,
                  {
                    titulo: c.titulo ?? '',
                    texto: conLaFecha(c.texto, vence),
                    imprime: true,
                    plantilla: c.texto,
                  },
                ])
              }
            >
              {/* El texto puede tener 700 caracteres: en el botón va el título. */}
              + {c.titulo}
            </Accion>
          ))}
        </div>
      </Card>

      <Card className="flex flex-col gap-3 border-[#f3d9a6] bg-[#fffdf7] p-[22px]">
        <div className="flex flex-wrap items-center gap-2.5">
          <h2 className="text-[15px] font-semibold text-warning-ink">NOTA</h2>
          <div className="ml-auto">
            <Chip tono="ambar">no se imprime</Chip>
          </div>
        </div>

        <AreaTexto
          aria-label="NOTA"
          filas={4}
          value={nota}
          onChange={(e) => onNota(e.target.value)}
          // Una indicación y no un ejemplo: "(stock) bn — proveedor…" parecía una nota escrita (29-10-2026).
          placeholder="Escribí acá lo interno: de dónde sale el material, el stock, el proveedor."
        />

        <p className="text-[11.5px] leading-relaxed text-warning-ink">
          Es el mismo campo NOTA de hoy. El motivo de haber cotizado otra medida ya no va acá: tiene
          su propio campo en la línea.
        </p>
      </Card>
    </div>
  )
}
