import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ArrowLeft } from 'lucide-react'
import {
  Aviso,
  Card,
  CardHeader,
  Cargando,
  Chip,
  NotaPie,
  PageHeader,
  SinResultados,
  cx,
} from '../../components/ui'
import { fecha as fmtFecha, mensajeDeError, plata, useCarga } from '../../lib/indice'
import {
  ESTADOS_ORDEN,
  cambiarEstadoOrden,
  cambiarOrigenOrden,
  verOrdenCompra,
  type EstadoOrden,
  type Origen,
  type OrdenCompra as Orden,
} from '../../lib/compras'

export default function OrdenCompra() {
  const { id } = useParams<{ id: string }>()
  const { datos, cargando } = useCarga(() => verOrdenCompra(id!), [id])

  const [orden, setOrden] = useState<Orden | null>(null)
  const [guardando, setGuardando] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const actual = orden ?? datos

  if (cargando) return <Cargando texto="Abriendo la orden…" />
  if (!actual) return <SinResultados titulo="No encontramos la orden" detalle="Volvé a la lista de órdenes de compra." />

  async function mover(estado: EstadoOrden) {
    if (!actual || estado === actual.estado) return
    setGuardando(true)
    setError(null)
    try {
      setOrden(await cambiarEstadoOrden(actual.id, estado))
    } catch (e) {
      setError(mensajeDeError(e))
    } finally {
      setGuardando(false)
    }
  }

  async function origen(o: Origen) {
    if (!actual || o === actual.origen) return
    setGuardando(true)
    setError(null)
    try {
      setOrden(await cambiarOrigenOrden(actual.id, o))
    } catch (e) {
      setError(mensajeDeError(e))
    } finally {
      setGuardando(false)
    }
  }

  const con = (v: number | null) => (v != null ? `${actual.moneda ?? ''} ${plata(v)}`.trim() : '—')

  return (
    <div className="mx-auto flex max-w-4xl flex-col gap-5">
      <PageHeader
        breadcrumb={
          <Link to="/compras/ordenes" className="flex items-center gap-1.5 hover:text-brand-600">
            <ArrowLeft className="h-3.5 w-3.5" /> Órdenes de compra
          </Link>
        }
        titulo={actual.numero ?? `Orden #${actual.id}`}
        bajada={`Proveedor: ${actual.proveedor ?? '—'} · ${fmtFecha(actual.fecha)}`}
      />

      {error && <Aviso tono="ambar">{error}</Aviso>}

      <Card className="flex flex-col gap-3 p-4">
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-[12px] font-semibold text-muted">Estado:</span>
          {ESTADOS_ORDEN.map((e) => (
            <button
              key={e}
              type="button"
              disabled={guardando}
              onClick={() => mover(e)}
              className={cx(
                'rounded-full px-3 py-[4px] text-[11.5px] font-semibold transition-colors',
                e === actual.estado ? 'bg-brand text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200',
              )}
            >
              {e}
            </button>
          ))}
          <span className="ml-4 text-[12px] font-semibold text-muted">Compra:</span>
          {(['Nacional', 'Importada'] as const).map((o) => (
            <button
              key={o}
              type="button"
              disabled={guardando}
              onClick={() => origen(o)}
              className={cx(
                'rounded-full px-3 py-[4px] text-[11.5px] font-semibold transition-colors',
                o === actual.origen ? 'bg-brand text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200',
              )}
            >
              {o}
            </button>
          ))}
        </div>
        <div className="flex flex-wrap gap-x-6 gap-y-1 text-[12.5px] text-muted">
          {actual.consulta_id && (
            <span>
              Cotización:{' '}
              <Link to={`/consultas/${actual.consulta_id}`} className="font-semibold text-brand-600 hover:underline">
                {actual.consulta_numero ?? `#${actual.consulta_id}`}
              </Link>
            </span>
          )}
          {actual.oferta_id && (
            <Link to={`/compras/ofertas/${actual.oferta_id}`} className="font-semibold text-brand-600 hover:underline">
              Oferta de origen
            </Link>
          )}
          {actual.usuario && <span>Hecho por {actual.usuario}</span>}
        </div>
        {actual.observaciones && (
          <p className="rounded-[7px] bg-app px-3 py-2 text-[12.5px] text-ink">{actual.observaciones}</p>
        )}
      </Card>

      <Card className="overflow-hidden">
        <CardHeader titulo="Renglones" cuenta={`${actual.lineas.length}`} />
        {actual.lineas.length === 0 ? (
          <NotaPie>Esta orden no tiene renglones.</NotaPie>
        ) : (
          <table className="w-full text-[12.5px]">
            <thead>
              <tr className="border-b border-line bg-app text-left text-[11px] uppercase tracking-wide text-faint">
                <th className="px-4 py-2.5 font-semibold">Material</th>
                <th className="px-4 py-2.5 text-right font-semibold">Cantidad</th>
                <th className="px-4 py-2.5 text-right font-semibold">Precio unitario</th>
                <th className="px-4 py-2.5 text-right font-semibold">Importe</th>
              </tr>
            </thead>
            <tbody>
              {actual.lineas.map((l) => (
                <tr key={l.id} className="border-b border-line last:border-0 align-top">
                  <td className="px-4 py-2.5">
                    <span className="font-semibold text-ink">{l.material ?? l.descripcion ?? '—'}</span>
                    {l.material && l.descripcion && <p className="mt-0.5 text-[11.5px] text-muted">{l.descripcion}</p>}
                  </td>
                  <td className="px-4 py-2.5 text-right text-muted">
                    {l.cantidad != null ? `${l.cantidad}${l.unidad ? ` ${l.unidad}` : ''}` : '—'}
                  </td>
                  <td className="px-4 py-2.5 text-right">{con(l.precio_unitario)}</td>
                  <td className="px-4 py-2.5 text-right font-semibold text-ink">{con(l.importe)}</td>
                </tr>
              ))}
            </tbody>
            <tfoot>
              <tr className="border-t border-line-strong bg-app">
                <td className="px-4 py-2.5 font-semibold text-ink" colSpan={3}>Total</td>
                <td className="px-4 py-2.5 text-right font-semibold text-ink">{con(actual.total)}</td>
              </tr>
            </tfoot>
          </table>
        )}
      </Card>

      {!actual.oferta_id && <Chip tono="neutro">Orden cargada a mano, sin oferta de origen</Chip>}
    </div>
  )
}
