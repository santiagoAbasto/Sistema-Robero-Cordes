/* Tipos del Índice Telefónico — reflejan lo que devuelve la API. */

export type Relacion = 'Cliente' | 'Proveedor' | 'Servicio' | 'Empleado' | 'Agenda general'

export type TipoConsulta = 'Cotizacion' | 'Pedido' | 'Observacion'

export type EstadoConsulta =
  | 'Borrador'
  | 'Sin cotizar'
  | 'Confirmada'
  | 'Vendida'
  | 'Cerrada por declinacion'
  | 'Vencida por tiempo'
  | 'O/C rechazada'

export interface Medio {
  id: number
  valor: string
  principal: boolean
  nota: string | null
}

export interface Contacto {
  id: number
  nombre: string
  sector: string | null
  cargo: string | null
  principal: boolean
  activo: boolean
  observacion: string | null
  telefonos: Medio[]
  celulares?: Medio[]
  whatsapps: Medio[]
  mails: Medio[]
  /**
   * Todos los medios, de cualquier tipo, para editarlos.
   *
   * Los grupos de arriba no traen el fax: armar el modal con ellos y guardar
   * borraba el fax de 128 contactos. Para editar se usa esta lista entera.
   */
  medios?: (Medio & { tipo_medio_id: number; tipo: string | null })[]
}

export interface RazonSocial {
  id: number
  razon_social: string
  cuit: string
  condicion_iva: string | null
  iibb_condicion: string | null
  iibb_provincia_sede: string | null
  iibb_numero: string | null
  inicio_actividades: string | null
  direccion_fiscal: string | null
  localidad: string | null
  habitual: boolean
  activa: boolean
}

export interface CampoEmpresa {
  id: number
  titulo: string
  valor: string | null
  usar_al_cotizar: boolean
  /** La condición y el dato de la lista de la que salen el título y el dato. */
  tipo_de_condicion_id: number | null
  opcion_de_condicion_id: number | null
  /** Escrito a mano, de antes de la lista: se ve igual pero hay que elegirlo de la lista. */
  fuera_de_la_lista: boolean
}

/** Una condición de trabajo que se puede cargar en una ficha, con sus datos posibles. */
export interface CondicionDeLaFicha {
  id: number
  nombre: string
  proponer_al_cotizar: boolean
  opciones: { id: number; texto: string }[]
}

export interface LineaPedida {
  material: string | null
  forma: string | null
  dimensiones: string | null
  /**
   * Las medidas campo por campo, con la misma estructura que las de la
   * calculadora. Las líneas viejas no las tienen y usan `dimensiones`.
   */
  medidas: Record<string, { valor: string; unidad: string }> | null
  cantidad: string | null
  unidad: string | null
  /** El código es para mostrar; el id es el que elige el desplegable al abrir. */
  unidad_id: number | null
  texto: string | null
  /** Con o sin costura, la norma que pidió el cliente. */
  caracteristicas: string | null
}

/** La norma de material que nombra el renglón y si alcanza para cotizar (SA-790 a secas no alcanza). */
export interface NormaDelRenglon {
  texto: string
  grado: string | null
  comun: string | null
  falta: boolean
  /** Qué pedirle al cliente cuando falta el grado. */
  pedir: string | null
}

export interface ConsultaLinea {
  id: number
  orden: number
  /** El renglón como lo escribió el cliente. No se imprime. */
  renglon_cliente?: string | null
  norma?: NormaDelRenglon | null
  material: string | null
  material_id: number | null
  forma: string | null
  forma_id: number | null
  dimensiones: string | null
  descripcion: string
  /** El codigo con el que el cliente llama a este articulo. */
  codigo_cliente: string | null
  /** El numero de item dentro del requerimiento del cliente. */
  item_cliente: string | null
  /** Datos extra del articulo (plano, posicion). Sale impresa, a diferencia
   *  de la NOTA de la cotizacion, que es interna. */
  nota: string | null
  /** El check: si se cotiza tal cual lo pidieron. */
  igual_a_lo_pedido: boolean
  motivo_cambio: string | null
  pedido: LineaPedida | null
  cantidad: string | null
  unidad: string | null
  unidad_factura: string | null
  /** El código es para mostrar; el id es el que elige el desplegable al abrir. */
  unidad_venta_id: number | null
  unidad_factura_id: number | null
  factor_conversion: string | null
  /** Si el factor lo calculó el sistema según la forma, o lo pusieron a mano. */
  factor_calculado: boolean
  /**
   * De dónde salió el factor. Lo decide el servidor por la operación que se
   * usó, no comparando el valor con el que da la fórmula: que un número
   * coincida no prueba de dónde vino.
   */
  origen_factor: 'calculadora' | 'manual' | null
  /** Cuando se cargó a mano: quién lo puso y cuándo. Vacío si es el calculado. */
  factor_cargado_por: string | null
  factor_cargado_el: string | null
  diametro_mm: string | null
  espesor_mm: string | null
  ancho_mm: string | null
  largo_mm: string | null
  /**
   * Los extremos del rango, cuando la barra o el caño vienen de largo variable.
   * Cargados los dos, largo_mm guarda el promedio: es con el que se calcula.
   */
  largo_min_mm: string | null
  largo_max_mm: string | null
  /** Lo que pesa lo cotizado, si se calculó. */
  peso_kg: string | null
  /** Con o sin costura, laminada, la norma: lo ofrecido, que sale impreso. */
  caracteristicas: string | null
  /**
   * Alternativas: cada una es una línea entera que cuelga de otra. En la hoja
   * va como 1.1, 1.2 debajo de su línea y no suma al total. `alternativa_de_id`
   * apunta a la línea madre; la vía y el plazo son lo suyo.
   */
  alternativa_de_id: number | null
  transporte: string | null
  plazo_dias: number | null
  /** La foto del calculo: medidas, densidad y formula del dia que se cotizo. */
  calculo: CalculoDePeso | null
  cantidad_facturar: string | null
  /** Se cotiza en una unidad y se factura en otra (por metro, a facturar por kilo). */
  cambia_de_unidad: boolean
  precio_unitario: string | null
  precio_por_kilo: string | null
  importe: string | null
  aprox: boolean
  idem: boolean
  quitada: boolean
  /** Se compró esta línea (compra parcial). */
  comprada?: boolean
  no_cotizada: boolean
  motivo_no_cotiza: string | null
  desde_stock: boolean
  deposito: string | null
  colada: string | null
}

export interface Observacion {
  id: number
  numero: number
  fecha: string
  quien: string | null
  texto: string
}

export interface Impresion {
  id: number
  fecha: string
  nombre_en_pdf: string
  contacto: string | null
  telefono: string | null
  mail: string | null
  via: string
  quien: string | null
  vencida_al_mandar: boolean
}

/**
 * Una condición de la cotización.
 *
 * Los bloques que manda CORDES llevan título ("Entrega", "Forma de Pago") y
 * pasan los 700 caracteres. Las sueltas de una línea siguen valiendo: van sin
 * título y en la hoja salen como viñeta.
 */
export const JUEGOS_DE_CONDICIONES = ['Importacion', 'Stock', 'Reventa'] as const

/**
 * Los dos juegos de condiciones.
 *
 * Importación y stock difieren en el plazo de entrega —120 días corridos
 * contra 2 a 4 hábiles— y en la forma de pago. No hay uno por defecto: elegir
 * mal manda la oferta con las condiciones del otro caso.
 */
export type JuegoDeCondiciones = (typeof JUEGOS_DE_CONDICIONES)[number]

export interface CondicionDeCotizacion {
  id: number
  titulo: string | null
  texto: string
  /**
   * Si sale en la hoja del cliente.
   *
   * Algunas líneas son referencias internas —"1RA FILA X 1.10" y parecidas,
   * que la empresa usa para cruzar con su otro sistema—: se ven en pantalla
   * pero no se imprimen.
   */
  imprime: boolean
  origen: string
}

/** Una condición de la lista, lista para agregar a una cotización. */
export interface CondicionHabitual {
  id: number
  titulo: string | null
  /** Importacion o Stock. Null: sirve para los dos. */
  juego: JuegoDeCondiciones | null
  texto: string
  /** Las que entran solas en cada cotización nueva. */
  por_defecto: boolean
}

export interface Consulta {
  id: number
  tipo: TipoConsulta
  fecha: string
  validez_dias: number
  vence_el: string | null
  esta_vencida: boolean
  /** Cuantos dias faltan. Negativo si ya vencio, null si no tiene vencimiento. */
  dias_para_vencer: number | null
  /** Notas del hilo mas envios de la hoja. Solo viene en las listas. */
  seguimientos?: number
  estado: EstadoConsulta
  empresa?: { id: number; nombre: string }
  contacto?: { id: number; nombre: string; sector: string | null } | null
  razon_social?: string | null
  quien_lo_hizo?: string | null
  moneda?: string | null
  tipo_cambio: string | null
  ajuste_dif_cambio: boolean
  ajuste_dif_cambio_detalle: string | null
  nro_factura: string | null
  nro_pedido_interno?: string | null
  /** Cuando paso cada cosa de la venta. La del remito y la factura pueden no coincidir. */
  fecha_pedido?: string | null
  nro_remito?: string | null
  fecha_remito?: string | null
  fecha_factura?: string | null
  tipo_cambio_factura?: number | null
  /** Comentario del pedido (a quién se encargó, su N° de orden): editable, siempre a la vista. */
  comentario_venta?: string | null
  id_sistema: string | null
  /** 2026-0001. Se lo pone el sistema al emitirla. */
  numero: string | null
  /**
   * Versiones: 2026-0001 R0, R1, R2.
   *
   * Emitida es que ya salió: no se edita, se revisa. La revisión nace como un
   * borrador con todo lo de la base y se numera recién al emitirse.
   */
  revision: number
  numero_con_revision: string | null
  revision_de_id: number | null
  emitida: boolean
  emitida_el: string | null
  emitida_por?: string | null
  condicion_pago: string | null
  lista_precios: string | null
  nota: string | null
  texto: string | null
  solicitud: { via: string | null; nro: string | null; fecha: string | null; texto: string | null } | null
  copiada_de?: { id: number; empresa: string | null; fecha: string | null } | null
  /** Anulada: no se lista ni se busca; en la ficha sale marcada. */
  anulada?: { el: string; por: string | null; motivo: string | null } | null
  total: number
  /** Sólo cuando hay líneas que se facturan por peso. */
  total_kilos: number | null
  lineas_iguales_a_lo_pedido: string | null
  lineas?: ConsultaLinea[]
  /** Qué se compró, si está vendida. Parcial: compraron algunos ítems, no todos. */
  compra?: { parcial: boolean; compradas: number; total: number; importe: number | null } | null
  /** Los comprobantes de la compra, uno por renglón. */
  comprobantes?: Comprobante[]
  /** Lo que mandó el cliente: su pedido, su orden de compra. */
  archivos?: ArchivoDelCliente[]
  juego_condiciones: JuegoDeCondiciones | null
  condiciones?: CondicionDeCotizacion[]
  observaciones?: Observacion[]
  impresiones?: Impresion[]
}

export interface EmpresaLista {
  id: number
  nombre: string
  codigo_indice: string | null
  codigo_isis: string | null
  cuit: string | null
  relaciones: Relacion[]
  localidad: string | null
  provincia: string | null
  rubro: string | null
  contacto_principal: { nombre: string; sector: string | null } | null
  otros_contactos: number
  tambien_factura_como: string | null
  otras_razones: number
  razon_social_habitual: string | null
  cotizaciones: number
  activa: boolean
}

export interface Enlace {
  id: number
  tipo: string
  url: string
  url_completa: string
  etiqueta: string | null
}

export interface Empresa {
  id: number
  nombre: string
  codigo_indice: string | null
  codigo_isis: string | null
  cuit: string | null
  direccion: string | null
  localidad: string | null
  localidad_id: number | null
  provincia: string | null
  provincia_id: number | null
  pais: string | null
  pais_id: number | null
  codigo_postal: string | null
  rubro: string | null
  rubro_id: number | null
  condicion_iva?: string | null
  condicion_pago?: string | null
  activa: boolean
  visible_para: string
  relaciones: { id: number; relacion: Relacion; desde: string | null; activa: boolean }[]
  observacion_general: string | null
  enlaces: Enlace[]
  /** Se arma con la dirección cargada. */
  mapa: string | null
  contactos: Contacto[]
  razones_sociales: RazonSocial[]
  campos: CampoEmpresa[]
  cotizaciones: Consulta[]
  pedidos: Consulta[]
  observaciones_empresa: Consulta[]
}

export interface Forma {
  id: number
  /** El nombre corto y estable: "barra_redonda". El visible puede cambiar. */
  clave: string
  nombre: string
  medidas_habituales: string | null
  medidas_necesarias: string | null
  /** Las medidas que pide esta forma, con el nombre que usa la formula. */
  campos: CampoDeForma[] | null
  /** La cuenta que da el volumen en cm3. Null: no tiene calculo automatico. */
  expresion: string | null
  usa_cano: boolean
}

/**
 * Lo que pide una forma: una medida, que se pasa a milímetros, o un parámetro
 * de texto como el schedule o el rating, con lo habitual para elegir.
 */
export interface CampoDeForma {
  clave: string
  label: string
  tipo?: 'numero' | 'texto'
  opciones?: string[]
}

export interface CanoEstandar {
  id: number
  nombre: string
  schedule: string
  diametro_mm: string
  pared_mm: string
}

/**
 * La foto del calculo que quedo guardada con la linea.
 *
 * Guarda con que se calculo, no solo el resultado: si mañana se corrige una
 * densidad o una formula, esta linea sigue diciendo lo que dijo el dia que se
 * cotizo. Nunca se recalcula.
 */
export interface CalculoDePeso {
  ok: boolean
  motivo: string | null
  material_id: number | null
  material: string | null
  densidad_g_cm3: number | null
  uns: string | null
  w_nr: string | null
  forma_id: number | null
  forma: string | null
  formula: string | null
  cano: string | null
  cano_id: number | null
  medidas: Record<string, { label: string; valor: number; unidad: string; valor_mm: number }>
  piezas: number
  /** Lo que da la formula para UNA pieza. */
  volumen_por_pieza_cm3: number | null
  /** El unitario por la cantidad de piezas. */
  volumen_total_cm3: number | null
  peso_por_pieza_kg: number | null
  peso_total_kg: number | null
  /** El peso total en la unidad que eligieron (kg, g, lb, ton). */
  resultado: number | null
  unidad_resultado: string
}

export interface ArchivoDelCliente {
  id: number
  nombre: string
  fecha: string | null
}

export interface Comprobante {
  id: number
  tipo: string
  /** A, CrA (Crédito A) o B: cada una tiene su numerador. */
  letra: string | null
  numero: string | null
  fecha: string | null
  nota: string | null
  /** Lo que dice el comprobante, en la moneda de la cotización. Sin cargar: null. */
  importe: number | null
  /** Los PDF que hay en la carpeta de red: 'emitido' y, de un remito, 'escaneado'. */
  pdfs?: ('emitido' | 'escaneado')[]
}

export interface Catalogos {
  relaciones: Relacion[]
  motivos_cambio: string[]
  /** Motivos predeterminados por los que no se cotiza un ítem. */
  motivos_no_cotiza: string[]
  tipos_consulta: TipoConsulta[]
  /** Factura, remito, nota de crédito...: se editan en Configuración. */
  tipos_comprobante: string[]
  estados: EstadoConsulta[]
  solicitud_vias: string[]
  /** Las de las razones sociales (4): así las guarda su columna. */
  condiciones_iva: string[]
  /** Las de la ficha de la empresa (6): de ellas depende si la hoja sale más IVA o con IVA incluido. */
  condiciones_iva_empresa: string[]
  /** La lista de condiciones de trabajo de la ficha: la ficha sólo elige de acá. */
  condiciones_de_la_ficha: CondicionDeLaFicha[]
  iibb_condiciones: string[]
  vias_envio: string[]
  ajuste_dif_cambio: string[]
  validez_por_defecto: number
  /** Si hay credencial de IA cargada. */
  ia_activa: boolean
  /** Si los predictivos de direccion estan configurados. */
  direcciones_activas: boolean
  rubros: { id: number; nombre: string }[]
  /** Con o sin costura, laminada, las normas: sugerencias que crecen con el uso. */
  caracteristicas: string[]
  /** Las vías de una alternativa de transporte: Marítimo, Aéreo. */
  transportes: string[]
  formas: Forma[]
  materiales: {
    id: number
    nombre: string
    familia: string | null
    densidad: string | null
    uns: string | null
    w_nr: string | null
  }[]
  /** Caños de medida comercial: al elegir uno se completan diametro y pared. */
  canos: CanoEstandar[]
  unidades: {
    id: number
    codigo: string
    nombre: string
    sirve_para_vender: boolean
    sirve_para_facturar: boolean
  }[]
  monedas: {
    id: number
    nombre: string
    moneda_base: string
    referencia: string | null
    por_defecto: boolean
  }[]
  moneda_por_defecto: number | null
  condiciones_pago: { id: number; nombre: string }[]
  tipos_enlace: string[]
  paises: { id: number; nombre: string }[]
  tipos_medio: { id: number; nombre: string }[]
  provincias: { id: number; nombre: string }[]
  localidades: { id: number; nombre: string; provincia_id: number }[]
  condiciones_habituales: CondicionHabitual[]
  usuarios: { id: number; name: string; iniciales: string | null; role: string }[]
}

/** Cotizaciones relacionadas por cómo se generó ésta, no por parecido. */
export interface ConsultaHermana {
  id: number
  empresa: string | null
  empresa_id: number
  fecha: string | null
  estado: string
  quien: string | null
  total: number
  lineas: number
}

export interface Relacionadas {
  madre: ConsultaHermana | null
  hermanas: ConsultaHermana[]
  hijas: ConsultaHermana[]
}

export interface LineaInterpretada {
  descripcion: string
  material_id: number | null
  material: string | null
  forma_id: number | null
  forma: string | null
  dimensiones: string | null
  diametro_mm: number | null
  espesor_mm: number | null
  ancho_mm: number | null
  largo_mm: number | null
  /** El caño de la tabla («5" SCH 10S»), y la salida de una reducción, cuando el lector los supo. */
  cano_id?: number | null
  diametro2_mm?: number | null
  espesor2_mm?: number | null
  /** Los extremos del rango, cuando la barra o el caño vienen de largo variable. */
  largo_min_mm: number | null
  largo_max_mm: number | null
  cantidad: number | null
  unidad_venta_id: number | null
  unidad: string | null
  /** Lo que el cliente escribió como material, antes de buscarlo en el catálogo. */
  pedido_material: string | null
  /**
   * La forma que pidio, si vino de una ficha de la web con el material sin
   * reconocer. Sirve para abrir el bloque amarillo con sus medidas por campo.
   */
  pedido_forma?: string | null
  /** Arranca siempre igual: si se cotiza distinto lo decide el equipo. */
  igual_a_lo_pedido: boolean
  /** La norma que nombra el renglón, si nombra una. */
  norma?: NormaDelRenglon
  /** Con o sin costura, la norma: lo que ya venía escrito en el renglón. */
  caracteristicas?: string | null
  /** Su número de ítem ("Posición 10" en la tabla del cliente): sale impreso como "Su item". */
  item_cliente?: string | null
  /**
   * Las variantes que pidió el cliente son líneas aparte: la primera es la
   * madre y cada otra cuelga de ella. `alternativa_de` es la posición de su
   * madre en la lista; la vía y el plazo son lo que las distingue.
   */
  alternativa_de?: number | null
  transporte?: string | null
  plazo_dias?: number | null
}

export interface Paginado<T> {
  data: T[]
  meta: { current_page: number; last_page: number; total: number; per_page: number }
}
