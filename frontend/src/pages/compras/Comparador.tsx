import { useEffect, useMemo, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ArrowLeft, Check, FileSpreadsheet, Trophy } from 'lucide-react'
import {
  Aviso,
  Boton,
  Card,
  Cargando,
  Chip,
  PageHeader,
  SinResultados,
  cx,
} from '../../components/ui'
import { fecha, mensajeDeError, plata, useCarga } from '../../lib/indice'
import {
  bajarExcelDeCosteo,
  subirPlanillaDeCosteo,
  crearOrdenesDesdeComparador,
  verComparador,
  type Comparador as Datos,
  type ComparadorProveedor,
  type OrdenCompra,
  type Origen,
} from '../../lib/compras'

/**
 * Compras · Comparador de ofertas de una cotización.
 *
 * Una fila por ítem, una columna por proveedor (su última oferta). Casi nunca
 * todos cotizan todo, así que el total de cada columna no sirve para elegir:
 * se elige ítem por ítem. De ahí salen una o varias órdenes de compra, una por
 * proveedor (la chapa a uno, el caño a otro, los tornillos a un tercero).
 */
export default function Comparador() {
  const { consultaId } = useParams<{ consultaId: string }>()
  const { datos, cargando } = useCarga(() => verComparador(consultaId!), [consultaId])

  if (cargando) return <Cargando texto="Armando el comparador…" />
  if (!datos) return <SinResultados titulo="No encontramos la cotización" detalle="Volvé a los pedidos a proveedores." />

  return <Tablero datos={datos} />
}

function Tablero({ datos }: { datos: Datos }) {
  const { consulta, proveedores, items } = datos
  // Ítem → oferta elegida. Arranca con el más barato; lo que el cliente no compró, sin elegir.
  const [elegida, setElegida] = useState<Record<number, number | null>>({})
  const [origenes, setOrigenes] = useState<Record<number, Origen>>({})
  const [emitiendo, setEmitiendo] = useState(false)
  const [emitidas, setEmitidas] = useState<OrdenCompra[] | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [planilla, setPlanilla] = useState(datos.planilla_costeo)
  const [subiendo, setSubiendo] = useState(false)

  useEffect(() => {
    setElegida(
      Object.fromEntries(
        items.map((it) => [
          it.consulta_linea_id,
          it.comprada === false
            ? null
            : (it.mejor_oferta_id ??
              proveedores.find((p) => it.precios[String(p.oferta_id)]?.precio_unitario != null)?.oferta_id ??
              null),
        ]),
      ),
    )
  }, [items, proveedores])

  const nadie = items.filter((it) => proveedores.every((p) => it.precios[String(p.oferta_id)]?.precio_unitario == null))

  // Cuánto pesa cada ítem en la compra: el importe del más barato (en la moneda que se compara). No solo
  // el precio unitario: un ítem barato por unidad puede ser el que más plata mueve (Roberto, 28-12-2026).
  const [porImporte, setPorImporte] = useState(false)
  const valor = (it: (typeof items)[number]) =>
    (it.mejor_oferta_id != null ? it.precios[String(it.mejor_oferta_id)]?.importe : null) ?? 0
  const totalValor = items.reduce((acc, it) => acc + valor(it), 0)
  const parte = (it: (typeof items)[number]) => (totalValor > 0 ? Math.round((valor(it) / totalValor) * 100) : 0)
  const filas = porImporte ? [...items].sort((a, b) => valor(b) - valor(a)) : items

  // Una orden por proveedor con algo elegido.
  const ordenes = useMemo(
    () =>
      proveedores
        .map((p) => {
          const suyos = items.filter((it) => elegida[it.consulta_linea_id] === p.oferta_id)

          return {
            p,
            suyos,
            total: suyos.reduce((acc, it) => acc + (it.precios[String(p.oferta_id)]?.importe ?? 0), 0),
          }
        })
        .filter((o) => o.suyos.length > 0),
    [elegida, proveedores, items],
  )
  const sinElegir = items.filter((it) => elegida[it.consulta_linea_id] == null && it.comprada !== false).length

  function todoA(ofertaId: number) {
    setElegida((e) => ({
      ...e,
      ...Object.fromEntries(
        items
          .filter((it) => it.comprada !== false && it.precios[String(ofertaId)]?.precio_unitario != null)
          .map((it) => [it.consulta_linea_id, ofertaId]),
      ),
    }))
  }

  async function emitir() {
    setEmitiendo(true)
    setError(null)
    try {
      setEmitidas(
        await crearOrdenesDesdeComparador({
          consulta_id: consulta.id,
          elegidas: Object.entries(elegida)
            .filter(([, of]) => of != null)
            .map(([clid, of]) => ({ consulta_linea_id: Number(clid), oferta_proveedor_id: of! })),
          origenes,
        }),
      )
    } catch (e) {
      setError(mensajeDeError(e))
    } finally {
      setEmitiendo(false)
    }
  }

  async function excel(p?: ComparadorProveedor) {
    setError(null)
    try {
      await bajarExcelDeCosteo(consulta.id, elegida, p && { oferta_id: p.oferta_id, nombre: p.proveedor })
    } catch (e) {
      setError(mensajeDeError(e, 'No se pudo armar la planilla de costeo.'))
    }
  }

  async function subirPlanilla(archivo: File | undefined) {
    if (!archivo) return
    setError(null)
    setSubiendo(true)
    try {
      setPlanilla(await subirPlanillaDeCosteo(archivo))
    } catch (e) {
      setError(mensajeDeError(e, 'No se pudo subir la planilla.'))
    } finally {
      setSubiendo(false)
    }
  }

  const con = (moneda: string | null, v: number | null) => (v != null ? `${moneda ?? ''} ${plata(v)}`.trim() : '—')
  const numeroCot = consulta.numero ?? `#${consulta.id}`

  return (
    <div className="mx-auto flex max-w-6xl flex-col gap-5">
      <PageHeader
        breadcrumb={
          <Link to="/compras/pedidos" className="flex items-center gap-1.5 hover:text-brand-600">
            <ArrowLeft className="h-3.5 w-3.5" /> Pedidos a proveedores
          </Link>
        }
        titulo="Comparador de ofertas"
        bajada="Se elige ítem por ítem a quién comprarle. Sale una orden de compra por cada proveedor elegido."
      />

      <p className="-mt-2 text-[12.5px] text-muted">
        Cotización{' '}
        <Link to={`/consultas/${consulta.id}`} className="font-semibold text-brand-600 hover:underline">
          {numeroCot}
        </Link>{' '}
        · <span className="text-ink">{consulta.vendida ? 'el cliente la compró' : consulta.estado}</span>
      </p>

      {proveedores.length === 0 ? (
        <SinResultados
          titulo="Todavía no hay ofertas para comparar"
          detalle="Cargá al menos una oferta de proveedor para esta cotización desde el pedido correspondiente."
        />
      ) : (
        <>
          {/* Qué hacer ahora, según cómo está la cotización. */}
          <Aviso titulo="¿Qué hago ahora?">
            {consulta.vendida ? (
              <>
                El cliente confirmó la compra. Revisá lo elegido en cada ítem (tocá otro precio para cambiarlo) y tocá{' '}
                <a href="#ordenes" className="font-semibold underline">
                  Emitir órdenes de compra
                </a>
                .
              </>
            ) : (
              <>
                En cada ítem quedó elegido el más barato; tocá otro precio si conviene por plazo o por comprarle todo a
                uno. Con eso se baja la planilla de costeo (abajo, en cada proveedor) y se
                vuelve a la{' '}
                <Link to={`/consultas/${consulta.id}`} className="font-semibold underline">
                  cotización {numeroCot}
                </Link>{' '}
                a poner el precio de venta y emitirla. Las órdenes de compra se emiten cuando el cliente confirma: ahí se
                marca «La compró» y se vuelve acá.
              </>
            )}
          </Aviso>

          {error && <Aviso tono="ambar">{error}</Aviso>}

          {nadie.length > 0 && (
            <Aviso tono="ambar">
              {nadie.length === 1 ? 'Un ítem no lo cotizó' : `${nadie.length} ítems no los cotizó`} ningún proveedor:{' '}
              {nadie.map((it) => it.material ?? it.descripcion ?? '—').join(', ')}. Hay que pedírselo a otro proveedor.
            </Aviso>
          )}

          <div className="-mb-2 flex flex-wrap items-center gap-2 text-[12px] text-muted">
            <span>Ordenar los ítems:</span>
            {[
              { v: false, t: 'como en la cotización' },
              { v: true, t: 'por lo que más vale' },
            ].map((o) => (
              <button
                key={o.t}
                type="button"
                aria-pressed={porImporte === o.v}
                onClick={() => setPorImporte(o.v)}
                className={cx(
                  'rounded-[7px] border px-2.5 py-1 font-semibold',
                  porImporte === o.v ? 'border-brand bg-brand-50 text-brand-700' : 'border-line-strong text-ink hover:bg-app',
                )}
              >
                {o.t}
              </button>
            ))}
          </div>

          <Card className="overflow-x-auto">
            <table className="w-full min-w-[720px] text-[12.5px]">
              <thead>
                <tr className="border-b border-line bg-app text-left text-[11px] uppercase tracking-wide text-faint">
                  <th className="px-4 py-2.5 font-semibold">Ítem</th>
                  <th className="px-4 py-2.5 text-right font-semibold">Cantidad</th>
                  {proveedores.map((p) => (
                    <th key={p.oferta_id} className="px-4 py-2.5 text-right align-top font-semibold">
                      <div className="text-ink normal-case">{p.proveedor ?? '—'}</div>
                      <div className="font-normal normal-case text-faint">
                        {[p.moneda, p.validez_dias != null ? `vale ${p.validez_dias} d` : null, p.plazo_entrega]
                          .filter(Boolean)
                          .join(' · ')}
                      </div>
                      <div className="mt-1 flex flex-wrap justify-end gap-1 normal-case">
                        <Chip tono={p.items_cotizados === items.length ? 'verde' : 'ambar'}>
                          cotizó {p.items_cotizados} de {items.length}
                        </Chip>
                        <Chip tono="neutro">{p.origen}</Chip>
                        {!p.se_compara && <Chip tono="ambar">otra moneda</Chip>}
                      </div>
                      <div className="mt-1 flex flex-col items-end gap-0.5 normal-case">
                        {/* En otra pestaña, para no perder lo elegido acá: condiciones, certificado, embalaje, su archivo. */}
                        <Link
                          to={`/compras/ofertas/${p.oferta_id}`}
                          target="_blank"
                          rel="noopener"
                          className="text-[11px] font-semibold text-brand-600 hover:underline"
                        >
                          Ver su oferta{p.pedido_numero ? ` (${p.pedido_numero})` : ''}
                        </Link>
                        <button
                          type="button"
                          onClick={() => todoA(p.oferta_id)}
                          className="text-[11px] font-semibold text-brand-600 hover:underline"
                        >
                          Todo lo que cotizó, a este
                        </button>
                      </div>
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {filas.map((it) => (
                  <tr
                    key={it.consulta_linea_id}
                    className={cx('border-b border-line last:border-0 align-top', it.comprada === false && 'opacity-60')}
                  >
                    <td className="px-4 py-2.5">
                      <span className="font-semibold text-ink">{it.material ?? it.descripcion ?? '—'}</span>
                      {/* Muchos renglones viejos traen las medidas sólo en el texto. */}
                      {(it.medidas || (it.material && it.descripcion)) && (
                        <p className="mt-0.5 text-[11.5px] text-muted">{it.medidas || it.descripcion}</p>
                      )}
                      {it.comprada === false && <p className="mt-0.5 text-[11px] text-faint">El cliente no lo compró</p>}
                      {parte(it) > 0 && (
                        <p className="mt-1">
                          <Chip tono={parte(it) >= 20 ? 'ambar' : 'neutro'}>
                            {parte(it) >= 20 ? `de los que más pesan: ${parte(it)} %` : `${parte(it)} % del total`}
                          </Chip>
                        </p>
                      )}
                    </td>
                    <td className="px-4 py-2.5 text-right text-muted">
                      {it.cantidad != null ? `${it.cantidad}${it.unidad ? ` ${it.unidad}` : ''}` : '—'}
                    </td>
                    {proveedores.map((p) => {
                      const celda = it.precios[String(p.oferta_id)]
                      const mejor = it.mejor_oferta_id === p.oferta_id
                      const esta = elegida[it.consulta_linea_id] === p.oferta_id
                      if (celda?.precio_unitario == null) {
                        return (
                          <td key={p.oferta_id} className="px-4 py-2.5 text-right text-faint">
                            no cotizó
                          </td>
                        )
                      }

                      return (
                        <td key={p.oferta_id} className="px-2 py-1.5 text-right">
                          <button
                            type="button"
                            aria-pressed={esta}
                            title={esta ? 'Elegido: tocá de nuevo para no comprarlo' : 'Comprarle este ítem a este proveedor'}
                            onClick={() =>
                              setElegida((e) => ({ ...e, [it.consulta_linea_id]: esta ? null : p.oferta_id }))
                            }
                            className={cx(
                              'inline-flex w-full items-center justify-end gap-1.5 rounded-[7px] border px-2 py-1.5 transition-colors',
                              esta
                                ? 'border-brand bg-brand-50 font-semibold text-brand-700'
                                : 'border-transparent text-ink hover:border-line-strong',
                            )}
                          >
                            {esta && <Check className="h-3.5 w-3.5" />}
                            {mejor && <Trophy className="h-3 w-3 text-success-ink" aria-label="el más barato" />}
                            <span className="flex flex-col items-end whitespace-nowrap leading-tight">
                              <span>{con(p.moneda, celda.precio_unitario)} c/u</span>
                              <span className="text-[11px] font-normal text-muted">importe {con(p.moneda, celda.importe)}</span>
                              {celda.plazo && <span className="text-[11px] font-normal text-muted">entrega {celda.plazo}</span>}
                            </span>
                          </button>
                        </td>
                      )
                    })}
                  </tr>
                ))}
              </tbody>
              <tfoot>
                <tr className="border-t border-line-strong bg-app">
                  <td className="px-4 py-2.5 font-semibold text-ink" colSpan={2}>
                    Total de lo elegido
                  </td>
                  {proveedores.map((p) => (
                    <td key={p.oferta_id} className="px-4 py-2.5 text-right font-semibold text-ink">
                      {con(p.moneda, ordenes.find((o) => o.p.oferta_id === p.oferta_id)?.total ?? null)}
                    </td>
                  ))}
                </tr>
              </tfoot>
            </table>
          </Card>

          <Card id="ordenes" className="flex flex-col gap-3 p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="text-[14px] font-semibold text-ink">
                {ordenes.length === 1 ? '1 orden de compra' : `${ordenes.length} órdenes de compra`}
              </h2>
              {!planilla && (
                <Boton variante="suave" onClick={() => excel()} type="button">
                  <FileSpreadsheet className="h-4 w-4" /> Bajar Excel de costeo
                </Boton>
              )}
            </div>

            <p className="text-[11.5px] text-muted">
              {planilla ? (
                <>
                  Planilla de costeo: <span className="font-semibold text-ink">{planilla.nombre}</span> (subida el{' '}
                  {fecha(planilla.subida_el)}). Cada proveedor baja la suya con lo elegido: material, forma, medidas,
                  cantidad, unidad, precio FOB, peso y plazo; las fórmulas son las de ustedes.{' '}
                </>
              ) : (
                <>Subí la planilla de costeo de ustedes (.xlt) y cada proveedor baja la suya ya llenada. </>
              )}
              <label className="cursor-pointer font-semibold text-brand-600 hover:underline">
                {subiendo ? 'Subiendo…' : planilla ? 'Cambiar la planilla' : 'Subir la planilla de costeo'}
                <input
                  type="file"
                  accept=".xlt,.xls"
                  className="hidden"
                  disabled={subiendo}
                  onChange={(e) => {
                    subirPlanilla(e.target.files?.[0])
                    e.target.value = ''
                  }}
                />
              </label>
            </p>

            {sinElegir > 0 && (
              <p className="text-[11.5px] text-faint">
                {sinElegir === 1 ? '1 ítem queda' : `${sinElegir} ítems quedan`} sin proveedor elegido: no entran en ninguna orden.
              </p>
            )}

            {ordenes.map(({ p, suyos, total }) => (
              <div key={p.oferta_id} className="flex flex-wrap items-center gap-3 rounded-[7px] border border-line px-3 py-2.5">
                <div className="min-w-[200px] flex-1">
                  <p className="font-semibold text-ink">{p.proveedor}</p>
                  <p className="text-[11.5px] text-muted">
                    {suyos.map((it) => it.material ?? it.descripcion).join(' · ')}
                    {p.plazo_entrega ? ` · entrega ${p.plazo_entrega}` : ''}
                  </p>
                </div>
                <select
                  value={origenes[p.oferta_id] ?? p.origen}
                  onChange={(e) => setOrigenes((o) => ({ ...o, [p.oferta_id]: e.target.value as Origen }))}
                  className="h-[34px] rounded-[7px] border border-line-strong bg-white px-2 text-[12.5px]"
                  aria-label={`Origen de la compra a ${p.proveedor}`}
                >
                  <option value="Nacional">Nacional</option>
                  <option value="Importada">Importada</option>
                </select>
                <span className="w-32 text-right font-semibold text-ink">{con(p.moneda, total)}</span>
                {planilla && (
                  <Boton variante="suave" onClick={() => excel(p)} type="button">
                    <FileSpreadsheet className="h-4 w-4" /> Planilla de costeo
                  </Boton>
                )}
              </div>
            ))}

            {emitidas ? (
              <Aviso tono="verde">
                Listo: {emitidas.length === 1 ? 'se emitió la orden' : `se emitieron ${emitidas.length} órdenes`}{' '}
                {emitidas.map((o, i) => (
                  <span key={o.id}>
                    {i > 0 && ', '}
                    <Link to={`/compras/ordenes/${o.id}`} className="font-semibold underline">
                      {o.numero}
                    </Link>{' '}
                    ({o.proveedor})
                  </span>
                ))}
                .
              </Aviso>
            ) : (
              <div className="flex flex-wrap items-center justify-end gap-3">
                {!consulta.vendida && (
                  <p className="text-[11.5px] text-faint">
                    Se emiten cuando el cliente confirma la compra (en la cotización: «La compró»).
                  </p>
                )}
                <Boton
                  variante="primario"
                  onClick={emitir}
                  disabled={!consulta.vendida || ordenes.length === 0 || emitiendo}
                  type="button"
                >
                  {emitiendo
                    ? 'Emitiendo…'
                    : `Emitir ${ordenes.length === 1 ? '1 orden de compra' : `${ordenes.length} órdenes de compra`}`}
                </Boton>
              </div>
            )}
          </Card>
        </>
      )}
    </div>
  )
}
