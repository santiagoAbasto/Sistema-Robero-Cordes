import api from './api'
import type { LineaInterpretada } from '../types/indice'

/* ---------------------------------------------------------------------------
   Antecedentes: "¿esto ya lo cotizamos?".

   El texto del cliente lo lee interpretarTexto (lib/indice), que ya existe.
   Acá va sólo la segunda parte: con las líneas ya leídas, el servidor devuelve
   las cotizaciones más parecidas del historial, de cualquier cliente, para
   usar una como base.
--------------------------------------------------------------------------- */

export type LineaDeAntecedente = {
  indice_pedido: number
  /** La línea de la cotización vieja: se elige para armar una nueva. */
  id: number
  material: string | null
  forma: string | null
  medidas: string
  /** Sin medidas cargadas: el renglón tal cual, donde se ve por qué coincide. */
  texto: string | null
  cantidad: number | null
  unidad: string | null
  precio_unitario: number | null
  precio_por_kilo: number | null
}

export type Antecedente = {
  consulta_id: number
  numero: string | null
  empresa: string | null
  razon_social: string | null
  fecha: string | null
  estado: string | null
  moneda: string | null
  cubre: { cubiertas: number; de: number }
  cercania: number
  lineas: LineaDeAntecedente[]
}

export type RespuestaDeAntecedentes = {
  antecedentes: Antecedente[]
  /** Renglones del pedido que no tienen material reconocido: no se pueden buscar. */
  lineas_sin_material: number
  /** Cuántas cotizaciones parecidas hay en total (se muestran las mejores). */
  total: number
  /** Material que el motor resolvió donde el lector no lo reconoció: {índice: nombre}. */
  resueltos: Record<number, string | null>
  /** Forma más precisa que la leída, que es la que se buscó: {índice: nombre}. */
  formas: Record<number, string>
  /** Renglones sin material escrito: se buscó esa forma en cualquier material. */
  cualquier_material: number[]
  mensaje: string
}

/** Lo que el motor necesita de cada renglón para buscar parecidos. */
export type LineaParaBuscar = Pick<
  LineaInterpretada,
  'material_id' | 'pedido_material' | 'forma_id' | 'diametro_mm' | 'espesor_mm' | 'ancho_mm' | 'largo_mm' | 'descripcion'
>

export async function buscarAntecedentes(
  lineas: LineaParaBuscar[],
  opciones?: { tolerancia?: number; excluirConsulta?: number },
) {
  const { data } = await api.post<RespuestaDeAntecedentes>('/antecedentes/buscar', {
    lineas,
    tolerancia: opciones?.tolerancia,
    excluir_consulta: opciones?.excluirConsulta,
  })

  return data
}

/** Un borrador nuevo para una empresa, con las líneas elegidas de una o varias cotizaciones viejas. */
export async function armarDesdeAntecedentes(datos: {
  empresa_id: number
  lineas: number[]
  con_precios: boolean
  solicitud_texto?: string
}) {
  const { data } = await api.post<{ mensaje: string; consulta_id: number; sin_precio: number }>(
    '/antecedentes/armar',
    datos,
  )

  return data
}
