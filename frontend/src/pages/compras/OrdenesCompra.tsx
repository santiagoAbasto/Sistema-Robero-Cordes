import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import {
  Card,
  Cargando,
  Chip,
  PageHeader,
  SinResultados,
} from '../../components/ui'
import Paginador from '../../components/Paginador'
import { fecha as fmtFecha, useCarga } from '../../lib/indice'
import { listarOrdenesCompra, type EstadoOrden } from '../../lib/compras'

/**
 * Compras · Órdenes de compra. Se emiten desde una oferta (botón en el detalle
 * de la oferta), así que acá sólo se listan y se abren.
 */

function tonoEstado(e: EstadoOrden): 'neutro' | 'brand' | 'verde' | 'ambar' {
  if (e === 'Emitida') return 'brand'
  if (e === 'Recibida') return 'verde'
  if (e === 'Cerrada') return 'ambar'
  return 'neutro'
}

export default function OrdenesCompra() {
  const navegar = useNavigate()
  const [pagina, setPagina] = useState(1)
  const { datos: lista, cargando } = useCarga(() => listarOrdenesCompra({ page: pagina }), [pagina])

  return (
    <div className="mx-auto flex max-w-5xl flex-col gap-5">
      <PageHeader
        titulo="Órdenes de compra"
        bajada="El pedido en firme al proveedor, cuando el cliente confirmó la compra. Se emiten desde el comparador, ítem por ítem: una orden por proveedor."
      />

      {cargando && <Cargando texto="Cargando órdenes…" />}

      {!cargando && lista && lista.data.length === 0 && (
        <SinResultados
          titulo="Todavía no hay órdenes de compra"
          detalle="Se emiten desde el comparador de ofertas de la cotización, cuando el cliente confirma la compra («La compró»): una por proveedor elegido."
        />
      )}

      {!cargando && lista && lista.data.length > 0 && (
        <Card className="overflow-hidden">
          <table className="w-full text-[12.5px]">
            <thead>
              <tr className="border-b border-line bg-app text-left text-[11px] uppercase tracking-wide text-faint">
                <th className="px-4 py-2.5 font-semibold">Número</th>
                <th className="px-4 py-2.5 font-semibold">Proveedor</th>
                <th className="px-4 py-2.5 font-semibold">Fecha</th>
                <th className="px-4 py-2.5 font-semibold">Renglones</th>
                <th className="px-4 py-2.5 font-semibold">Cotización</th>
                <th className="px-4 py-2.5 font-semibold">Estado</th>
              </tr>
            </thead>
            <tbody>
              {lista.data.map((o) => (
                <tr
                  key={o.id}
                  onClick={() => navegar(`/compras/ordenes/${o.id}`)}
                  className="cursor-pointer border-b border-line last:border-0 hover:bg-app"
                >
                  <td className="px-4 py-2.5 font-semibold text-ink">{o.numero ?? `#${o.id}`}</td>
                  <td className="px-4 py-2.5">
                    {o.proveedor ?? '—'}
                    {o.origen && <span className="ml-1.5 text-[11px] text-faint">· {o.origen}</span>}
                  </td>
                  <td className="px-4 py-2.5 text-muted">{fmtFecha(o.fecha)}</td>
                  <td className="px-4 py-2.5 text-muted">{o.lineas_cuenta ?? 0}</td>
                  <td className="px-4 py-2.5 text-muted">{o.consulta_numero ?? (o.consulta_id ? `#${o.consulta_id}` : '—')}</td>
                  <td className="px-4 py-2.5">
                    <Chip tono={tonoEstado(o.estado)}>{o.estado}</Chip>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>

          <Paginador
            pagina={lista.meta.current_page}
            paginas={lista.meta.last_page}
            total={lista.meta.total}
            porPagina={lista.meta.per_page}
            onIr={setPagina}
            que="órdenes"
          />
        </Card>
      )}
    </div>
  )
}
