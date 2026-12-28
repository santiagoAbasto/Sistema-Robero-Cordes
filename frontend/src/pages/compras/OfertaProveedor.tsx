import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { ArrowLeft, ShoppingCart } from 'lucide-react'
import {
  Aviso,
  Boton,
  Card,
  CardHeader,
  Cargando,
  NotaPie,
  PageHeader,
  SinResultados,
} from '../../components/ui'
import { fecha as fmtFecha, mensajeDeError, plata, useCarga } from '../../lib/indice'
import { bajarArchivoDeOferta, crearOrdenDesdeOferta, verOferta } from '../../lib/compras'

/**
 * Compras · Detalle de una oferta de proveedor: el precio que puso a cada
 * renglón del pedido, con su importe y el total. Desde acá se emite la orden
 * de compra a este proveedor.
 */
export default function OfertaProveedor() {
  const { id } = useParams<{ id: string }>()
  const navegar = useNavigate()
  const { datos: o, cargando } = useCarga(() => verOferta(id!), [id])
  const [emitiendo, setEmitiendo] = useState(false)
  const [error, setError] = useState<string | null>(null)

  if (cargando) return <Cargando texto="Abriendo la oferta…" />
  if (!o) return <SinResultados titulo="No encontramos la oferta" detalle="Volvé al pedido y a sus ofertas." />

  const con = (v: number | null) => (v != null ? `${o.moneda ?? ''} ${plata(v)}`.trim() : '—')

  async function emitirOrden() {
    if (!o) return
    setEmitiendo(true)
    setError(null)
    try {
      const orden = await crearOrdenDesdeOferta({ oferta_proveedor_id: o.id })
      navegar(`/compras/ordenes/${orden.id}`)
    } catch (e) {
      setError(mensajeDeError(e))
      setEmitiendo(false)
    }
  }

  return (
    <div className="mx-auto flex max-w-4xl flex-col gap-5">
      <PageHeader
        breadcrumb={
          <Link to={`/compras/pedidos/${o.pedido_proveedor_id}`} className="flex items-center gap-1.5 hover:text-brand-600">
            <ArrowLeft className="h-3.5 w-3.5" /> {o.pedido_numero ?? 'Pedido'}
          </Link>
        }
        titulo={`Oferta de ${o.proveedor ?? '—'}`}
        bajada={fmtFecha(o.fecha)}
        acciones={
          o.lineas.length > 0 && (
            <Boton variante="primario" onClick={emitirOrden} disabled={emitiendo}>
              <ShoppingCart className="h-4 w-4" /> {emitiendo ? 'Emitiendo…' : 'Generar orden de compra'}
            </Boton>
          )
        }
      />

      {error && <Aviso tono="ambar">{error}</Aviso>}

      <Card className="flex flex-col gap-3 p-4">
        <div className="flex flex-wrap gap-x-6 gap-y-1 text-[12.5px] text-muted">
          {o.validez_dias != null && <span>Validez: {o.validez_dias} días</span>}
          {o.plazo_entrega && <span>Entrega: {o.plazo_entrega}</span>}
          {o.moneda && <span>Moneda: {o.moneda}</span>}
          {o.consulta_id && (
            <span>
              Cotización:{' '}
              <Link to={`/consultas/${o.consulta_id}`} className="font-semibold text-brand-600 hover:underline">
                {o.consulta_numero ?? `#${o.consulta_id}`}
              </Link>
              {o.cliente && ` · ${o.cliente}`}
            </span>
          )}
          {o.usuario && <span>Cargada por {o.usuario}</span>}
        </div>
        {o.observaciones && (
          <p className="rounded-[7px] bg-app px-3 py-2 text-[12.5px] text-ink">{o.observaciones}</p>
        )}
        {o.respuesta_original && (
          <details className="rounded-[7px] border border-line px-3 py-2 text-[12.5px]">
            <summary className="cursor-pointer font-semibold text-muted">Mail original del proveedor</summary>
            <p className="mt-2 whitespace-pre-wrap text-ink">{o.respuesta_original}</p>
          </details>
        )}
        {o.respuesta_archivo_nombre && (
          <button
            type="button"
            onClick={() => bajarArchivoDeOferta(o.id, o.respuesta_archivo_nombre!).catch((e) => setError(mensajeDeError(e)))}
            className="self-start text-[12.5px] font-semibold text-brand-600 hover:underline"
          >
            Archivo que mandó el proveedor: {o.respuesta_archivo_nombre}
          </button>
        )}
      </Card>

      <Card className="overflow-hidden">
        <CardHeader titulo="Renglones" cuenta={`${o.lineas.length}`} />
        {o.lineas.length === 0 ? (
          <NotaPie>Esta oferta no tiene renglones.</NotaPie>
        ) : (
          <table className="w-full text-[12.5px]">
            <thead>
              <tr className="border-b border-line bg-app text-left text-[11px] uppercase tracking-wide text-faint">
                <th className="px-4 py-2.5 font-semibold">Material</th>
                <th className="px-4 py-2.5 font-semibold">Medidas</th>
                <th className="px-4 py-2.5 text-right font-semibold">Cantidad</th>
                <th className="px-4 py-2.5 text-right font-semibold">Precio unit.</th>
                <th className="px-4 py-2.5 text-right font-semibold">Importe</th>
                <th className="px-4 py-2.5 font-semibold">Plazo</th>
              </tr>
            </thead>
            <tbody>
              {o.lineas.map((l) => (
                <tr key={l.id} className="border-b border-line last:border-0 align-top">
                  <td className="px-4 py-2.5">
                    <span className="font-semibold text-ink">{l.material ?? '—'}</span>
                    {l.descripcion && <p className="mt-0.5 text-[11.5px] text-muted">{l.descripcion}</p>}
                  </td>
                  <td className="px-4 py-2.5 text-muted">{l.medidas || '—'}</td>
                  <td className="px-4 py-2.5 text-right">
                    {l.cantidad != null ? `${l.cantidad}${l.unidad ? ` ${l.unidad}` : ''}` : '—'}
                  </td>
                  <td className="whitespace-nowrap px-4 py-2.5 text-right">{con(l.precio_unitario)}</td>
                  <td className="px-4 py-2.5 whitespace-nowrap text-right font-semibold text-ink">{con(l.importe)}</td>
                  <td className="px-4 py-2.5 text-muted">{l.plazo ?? o.plazo_entrega ?? '—'}</td>
                </tr>
              ))}
            </tbody>
            <tfoot>
              <tr className="border-t border-line-strong bg-app">
                <td className="px-4 py-2.5 font-semibold text-ink" colSpan={4}>Total</td>
                <td className="px-4 py-2.5 whitespace-nowrap text-right font-semibold text-ink">{con(o.total)}</td>
                <td />
              </tr>
            </tfoot>
          </table>
        )}
      </Card>
    </div>
  )
}
