import { useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { Plus, Search, Send, ShoppingCart } from 'lucide-react'
import {
  Aviso,
  Boton,
  Card,
  Cargando,
  Chip,
  PageHeader,
  SinResultados,
} from '../../components/ui'
import Paginador from '../../components/Paginador'
import { fecha as fmtFecha, mensajeDeError, useCarga } from '../../lib/indice'
import {
  crearPedidosVarios,
  enviarPedido,
  listarPedidosProveedor,
  listarProveedoresParaPedir,
  type EstadoPedido,
  type PedidoProveedor,
} from '../../lib/compras'
import { EditorDeCorreo, borradorInicial, type BorradorDeCorreo } from './EditorDeCorreo'

/**
 * Compras · Pedidos de cotización a proveedores (RFQ).
 *
 * Se eligen uno o varios proveedores y, si se quiere, la cotización al cliente
 * de la que se copian los renglones: un pedido por proveedor. Antes de mandar
 * se revisa y se edita el correo de cada uno (en mm o en pulgadas, según a
 * quién va). Por ahora el envío es simulado: no le llega a nadie.
 */

function tonoEstado(e: EstadoPedido): 'neutro' | 'brand' | 'verde' | 'ambar' {
  if (e === 'Enviado') return 'brand'
  if (e === 'Respondido') return 'verde'
  if (e === 'Cerrado') return 'ambar'
  return 'neutro'
}

export default function PedidosProveedor() {
  const navegar = useNavigate()
  const [pagina, setPagina] = useState(1)
  // Desde la cotización ("Pedir precio a un proveedor"): el formulario abre con su número puesto.
  const [params] = useSearchParams()
  const desdeCotizacion = (params.get('cotizacion') ?? '').replace(/[^0-9]/g, '')
  const [abierto, setAbierto] = useState(desdeCotizacion !== '')
  const [creados, setCreados] = useState<{ cuantos: number; enviados: boolean } | null>(null)

  const { datos: lista, cargando } = useCarga(() => listarPedidosProveedor({ page: pagina }), [pagina, creados])

  return (
    <div className="mx-auto flex max-w-5xl flex-col gap-5">
      <PageHeader
        titulo="Pedidos a proveedores"
        bajada="Pedidos de cotización (RFQ): se le pide precio a un proveedor por una lista de materiales, en general la de una cotización al cliente."
        acciones={
          <Boton variante="primario" onClick={() => setAbierto((a) => !a)}>
            <Plus className="h-4 w-4" /> Nuevo pedido
          </Boton>
        }
      />

      {abierto && (
        <NuevoPedido
          cotizacionInicial={desdeCotizacion}
          onCreado={(ids, enviados) => {
            // Uno solo: directo a su pedido. Varios: quedan arriba en la lista.
            if (ids.length === 1) {
              navegar(`/compras/pedidos/${ids[0]}`)

              return
            }
            setAbierto(false)
            setPagina(1)
            setCreados({ cuantos: ids.length, enviados })
          }}
          onCancelar={() => setAbierto(false)}
        />
      )}

      {creados && (
        <Aviso tono="verde">
          Se crearon {creados.cuantos} pedidos, uno por proveedor
          {creados.enviados ? ', y se mandaron (de prueba: el correo quedó guardado en cada pedido, no le llegó a nadie).' : '. Quedaron en Borrador: se mandan desde cada pedido.'}
        </Aviso>
      )}

      {cargando && <Cargando texto="Cargando pedidos…" />}

      {!cargando && lista && lista.data.length === 0 && (
        <SinResultados
          titulo="Todavía no hay pedidos a proveedores"
          detalle="Creá el primero con el botón «Nuevo pedido»: elegí el proveedor y, si querés, la cotización de la que se copian los renglones."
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
              {lista.data.map((p) => (
                <tr
                  key={p.id}
                  onClick={() => navegar(`/compras/pedidos/${p.id}`)}
                  className="cursor-pointer border-b border-line last:border-0 hover:bg-app"
                >
                  <td className="px-4 py-2.5 font-semibold text-ink">{p.numero ?? `#${p.id}`}</td>
                  <td className="px-4 py-2.5">{p.proveedor ?? '—'}</td>
                  <td className="px-4 py-2.5 text-muted">{fmtFecha(p.fecha)}</td>
                  <td className="px-4 py-2.5 text-muted">{p.lineas_cuenta ?? 0}</td>
                  <td className="px-4 py-2.5 text-muted">{p.consulta_numero ?? (p.consulta_id ? `#${p.consulta_id}` : '—')}</td>
                  <td className="px-4 py-2.5">
                    <Chip tono={tonoEstado(p.estado)}>{p.estado}</Chip>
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
            que="pedidos"
          />
        </Card>
      )}
    </div>
  )
}

function NuevoPedido({
  cotizacionInicial = '',
  onCreado,
  onCancelar,
}: {
  cotizacionInicial?: string
  /** ids de los pedidos creados, y si se mandaron. */
  onCreado: (ids: number[], enviados: boolean) => void
  onCancelar: () => void
}) {
  const [filtro, setFiltro] = useState('')
  const [elegidos, setElegidos] = useState<number[]>([])
  const [consultaId, setConsultaId] = useState(cotizacionInicial)
  const [observaciones, setObservaciones] = useState('')
  const [creando, setCreando] = useState(false)
  const [error, setError] = useState<string | null>(null)
  // Creados y sin mandar todavía: el correo de cada uno, para revisarlo antes de mandar.
  const [aRevisar, setARevisar] = useState<PedidoProveedor[] | null>(null)
  const [borradores, setBorradores] = useState<Record<number, BorradorDeCorreo>>({})
  const [mandando, setMandando] = useState(false)

  // Todos los proveedores (una Empresa con relacion 'Proveedor'), con el mail de su ficha.
  const { datos: proveedores, cargando } = useCarga(() => listarProveedoresParaPedir(), [])
  const plano = (t: string) => t.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
  const visibles = (proveedores ?? []).filter((p) => plano(p.nombre).includes(plano(filtro.trim())))
  const todosVisiblesElegidos = visibles.length > 0 && visibles.every((p) => elegidos.includes(p.id))

  function alternar(id: number) {
    setElegidos((e) => (e.includes(id) ? e.filter((x) => x !== id) : [...e, id]))
  }

  function alternarVisibles() {
    const ids = visibles.map((p) => p.id)
    setElegidos((e) => (todosVisiblesElegidos ? e.filter((x) => !ids.includes(x)) : [...new Set([...e, ...ids])]))
  }

  async function crear(revisar: boolean) {
    if (elegidos.length === 0) {
      setError('Elegí al menos un proveedor.')

      return
    }
    setCreando(true)
    setError(null)
    try {
      const creados = await crearPedidosVarios({
        empresa_ids: elegidos,
        consulta_id: consultaId.trim() ? Number(consultaId.trim()) : null,
        observaciones: observaciones.trim() || undefined,
        enviar: false,
      })
      if (revisar) {
        setARevisar(creados)
        setBorradores(Object.fromEntries(creados.map((c) => [c.id, borradorInicial(c)])))
      } else {
        onCreado(
          creados.map((c) => c.id),
          false,
        )
      }
    } catch (e) {
      setError(mensajeDeError(e))
    } finally {
      setCreando(false)
    }
  }

  async function mandarTodos() {
    if (!aRevisar) return
    setMandando(true)
    setError(null)
    try {
      for (const p of aRevisar) {
        const b = borradores[p.id]
        await enviarPedido(p.id, b.para.trim(), { asunto: b.asunto, cuerpo: b.cuerpo, medidas: b.medidas })
      }
      onCreado(
        aRevisar.map((p) => p.id),
        true,
      )
    } catch (e) {
      setError(mensajeDeError(e))
    } finally {
      setMandando(false)
    }
  }

  const sinMail = (proveedores ?? []).filter((p) => elegidos.includes(p.id) && !p.correo).length

  // Segundo paso: los pedidos ya están creados; se revisa el correo de cada uno y se manda.
  if (aRevisar) {
    return (
      <Card className="flex flex-col gap-4 p-4">
        <div className="flex items-center gap-2">
          <Send className="h-4 w-4 text-brand-600" />
          <h2 className="text-[14px] font-semibold text-ink">Revisá el correo a cada proveedor</h2>
        </div>
        <Aviso titulo="¿Qué hago ahora?">
          Se crearon {aRevisar.length === 1 ? 'el pedido' : `los ${aRevisar.length} pedidos`}. Abajo está el correo que
          va a cada uno: elegí milímetros o pulgadas según el proveedor, cambiá lo que haga falta y tocá{' '}
          <span className="font-semibold">Mandar</span>. Si lo dejás para después, quedan en la lista sin mandar.
        </Aviso>
        {error && <Aviso tono="ambar">{error}</Aviso>}
        {aRevisar.map((p, i) => (
          <details key={p.id} open={i === 0} className="rounded-[7px] border border-line">
            <summary className="flex cursor-pointer flex-wrap items-center gap-2 px-3 py-2.5">
              <span className="font-semibold text-ink">{p.proveedor}</span>
              <Chip tono="neutro">{p.numero}</Chip>
              <Chip tono={borradores[p.id]?.medidas === 'pulgadas' ? 'brand' : 'neutro'}>
                {borradores[p.id]?.medidas === 'pulgadas' ? 'en pulgadas' : 'en mm'}
              </Chip>
            </summary>
            <div className="border-t border-line p-3">
              <EditorDeCorreo
                pedido={p}
                valor={borradores[p.id]}
                onCambio={(b) => setBorradores((todos) => ({ ...todos, [p.id]: b }))}
              />
            </div>
          </details>
        ))}
        <div className="flex flex-wrap items-center justify-end gap-2">
          <Boton
            variante="texto"
            type="button"
            onClick={() =>
              onCreado(
                aRevisar.map((p) => p.id),
                false,
              )
            }
          >
            Dejarlos sin mandar
          </Boton>
          <Boton variante="primario" onClick={mandarTodos} disabled={mandando} type="button">
            <Send className="h-4 w-4" />
            {mandando
              ? 'Mandando…'
              : `Mandar a ${aRevisar.length} ${aRevisar.length === 1 ? 'proveedor' : 'proveedores'}`}
          </Boton>
        </div>
      </Card>
    )
  }

  return (
    <Card className="flex flex-col gap-4 p-4">
      <div className="flex items-center gap-2">
        <ShoppingCart className="h-4 w-4 text-brand-600" />
        <h2 className="text-[14px] font-semibold text-ink">Pedir precio a proveedores</h2>
      </div>

      <Aviso tono="ambar">
        Por ahora el envío es de prueba: el correo se arma y queda guardado en cada pedido, pero no le llega a
        ningún proveedor. Sale de verdad cuando conectemos el Outlook de la empresa.
      </Aviso>

      {error && <Aviso tono="ambar">{error}</Aviso>}

      {/* Proveedores: se eligen uno, varios o todos. Se crea un pedido por cada uno. */}
      <div className="flex flex-col gap-2">
        <div className="flex items-end justify-between gap-2">
          <label className="text-[12px] font-semibold text-muted">
            Proveedores <span className="font-normal text-faint">· {elegidos.length} elegidos</span>
          </label>
          <button
            type="button"
            onClick={alternarVisibles}
            disabled={visibles.length === 0}
            className="text-[12px] font-semibold text-brand-600 hover:underline disabled:opacity-50"
          >
            {todosVisiblesElegidos ? 'Quitar los de la lista' : `Elegir los ${visibles.length} de la lista`}
          </button>
        </div>
        <div className="relative">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-faint" />
          <input
            value={filtro}
            onChange={(e) => setFiltro(e.target.value)}
            placeholder="Filtrar por nombre"
            className="h-[38px] w-full rounded-[7px] border border-line-strong bg-white pl-9 pr-3 text-[12.5px] outline-none focus:border-brand focus:ring-4 focus:ring-brand-50"
          />
        </div>
        {cargando && <Cargando texto="Cargando proveedores…" />}
        {!cargando && (
          <div className="max-h-64 overflow-y-auto rounded-[7px] border border-line">
            {visibles.map((p) => (
              <label
                key={p.id}
                className="flex cursor-pointer items-center gap-2.5 border-b border-line px-3 py-2 last:border-0 hover:bg-app"
              >
                <input type="checkbox" checked={elegidos.includes(p.id)} onChange={() => alternar(p.id)} />
                <span className="flex-1 font-semibold text-ink">{p.nombre}</span>
                <span className={`text-[11px] ${p.correo ? 'text-muted' : 'text-faint'}`}>
                  {p.correo ?? 'sin mail en la ficha'}
                </span>
              </label>
            ))}
            {visibles.length === 0 && (
              <p className="px-3 py-3 text-[11.5px] text-faint">
                Ningún proveedor con ese nombre. En la ficha de la empresa marcá la relación «Proveedor».
              </p>
            )}
          </div>
        )}
        {sinMail > 0 && (
          <p className="text-[11px] text-faint">
            {sinMail === 1 ? '1 de los elegidos no tiene' : `${sinMail} de los elegidos no tienen`} mail en la ficha:
            su pedido se crea igual, y el mail se carga en la ficha o al mandarlo.
          </p>
        )}
      </div>

      {/* Cotización de origen (opcional) */}
      <div className="flex flex-col gap-1.5">
        <label className="text-[12px] font-semibold text-muted">
          Copiar los renglones de la cotización <span className="font-normal text-faint">(opcional)</span>
        </label>
        <input
          value={consultaId}
          onChange={(e) => setConsultaId(e.target.value.replace(/[^0-9]/g, ''))}
          inputMode="numeric"
          placeholder="N.° interno de la cotización"
          className="h-[38px] w-full max-w-[280px] rounded-[7px] border border-line-strong bg-white px-3 text-[12.5px] outline-none focus:border-brand focus:ring-4 focus:ring-brand-50"
        />
        <p className="text-[11px] text-faint">
          Se copian los renglones vigentes (material, forma, medidas y cantidad). Si lo dejás en blanco, el pedido queda sin renglones para cargarlos después.
        </p>
      </div>

      {/* Observaciones */}
      <div className="flex flex-col gap-1.5">
        <label className="text-[12px] font-semibold text-muted">Observaciones <span className="font-normal text-faint">(opcional, van en el correo)</span></label>
        <textarea
          value={observaciones}
          onChange={(e) => setObservaciones(e.target.value)}
          rows={2}
          placeholder="Plazo, forma de entrega, lo que haga falta aclararle al proveedor."
          className="w-full resize-y rounded-[7px] border border-line-strong bg-white px-3 py-2 text-[12.5px] outline-none focus:border-brand focus:ring-4 focus:ring-brand-50"
        />
      </div>

      <div className="flex flex-wrap items-center justify-end gap-2">
        <Boton variante="texto" onClick={onCancelar} type="button">
          Cancelar
        </Boton>
        <Boton variante="suave" onClick={() => crear(false)} disabled={creando || elegidos.length === 0} type="button">
          Crear sin mandar
        </Boton>
        <Boton variante="primario" onClick={() => crear(true)} disabled={creando || elegidos.length === 0} type="button">
          <Send className="h-4 w-4" />
          {creando ? 'Creando…' : 'Crear y revisar el correo'}
        </Boton>
      </div>
    </Card>
  )
}
