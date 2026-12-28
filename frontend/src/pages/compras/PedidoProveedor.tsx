import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { ArrowLeft, Mail, Plus, Send, Sparkles } from 'lucide-react'
import {
  Aviso,
  Boton,
  Card,
  CardHeader,
  Cargando,
  Chip,
  NotaPie,
  PageHeader,
  SinResultados,
  cx,
} from '../../components/ui'
import { Lista } from '../../components/ui/form'
import { EditorDeCorreo, borradorInicial, type BorradorDeCorreo } from './EditorDeCorreo'
import { fecha as fmtFecha, mensajeDeError, plata, useCarga, useCatalogos } from '../../lib/indice'
import {
  ESTADOS_PEDIDO,
  cambiarEstadoPedido,
  crearOferta,
  enviarPedido,
  leerRespuestaProveedor,
  listarOfertasDelPedido,
  verPedidoProveedor,
  type EstadoPedido,
  type PedidoProveedor as Pedido,
} from '../../lib/compras'

export default function PedidoProveedor() {
  const { id } = useParams<{ id: string }>()
  const { datos, cargando } = useCarga(() => verPedidoProveedor(id!), [id])

  const [pedido, setPedido] = useState<Pedido | null>(null)
  const [guardando, setGuardando] = useState(false)
  const [error, setError] = useState<string | null>(null)

  // useCarga trae el pedido; lo volcamos a estado local para poder mover el estado.
  const actual = pedido ?? datos

  if (cargando) return <Cargando texto="Abriendo el pedido…" />
  if (!actual) return <SinResultados titulo="No encontramos el pedido" detalle="Volvé a la lista de pedidos a proveedores." />

  async function mover(estado: EstadoPedido) {
    if (!actual || estado === actual.estado) return
    setGuardando(true)
    setError(null)
    try {
      setPedido(await cambiarEstadoPedido(actual.id, estado))
    } catch (e) {
      setError(mensajeDeError(e))
    } finally {
      setGuardando(false)
    }
  }

  return (
    <div className="mx-auto flex max-w-4xl flex-col gap-5">
      <PageHeader
        breadcrumb={
          <Link to="/compras/pedidos" className="flex items-center gap-1.5 hover:text-brand-600">
            <ArrowLeft className="h-3.5 w-3.5" /> Pedidos a proveedores
          </Link>
        }
        titulo={actual.numero ?? `Pedido #${actual.id}`}
        bajada={`Proveedor: ${actual.proveedor ?? '—'} · ${fmtFecha(actual.fecha)}`}
      />

      {error && <Aviso tono="ambar">{error}</Aviso>}

      <Card className="flex flex-col gap-3 p-4">
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-[12px] font-semibold text-muted">Estado:</span>
          {ESTADOS_PEDIDO.map((e) => (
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
        </div>
        <div className="flex flex-wrap gap-x-6 gap-y-1 text-[12.5px] text-muted">
          {actual.consulta_id && (
            <span>
              Cotización de origen:{' '}
              <Link to={`/consultas/${actual.consulta_id}`} className="font-semibold text-brand-600 hover:underline">
                {actual.consulta_numero ?? `#${actual.consulta_id}`}
              </Link>
            </span>
          )}
          {actual.consulta_id && (
            <Link to={`/compras/comparador/${actual.consulta_id}`} className="font-semibold text-brand-600 hover:underline">
              Comparar ofertas de la cotización
            </Link>
          )}
          {actual.usuario && <span>Hecho por {actual.usuario}</span>}
        </div>
        {actual.observaciones && (
          <p className="rounded-[7px] bg-app px-3 py-2 text-[12.5px] text-ink">{actual.observaciones}</p>
        )}
      </Card>

      <CorreoAlProveedor pedido={actual} onCambio={setPedido} />

      <Card className="overflow-hidden">
        <CardHeader titulo="Renglones" cuenta={`${actual.lineas.length}`} />
        {actual.lineas.length === 0 ? (
          <NotaPie>Este pedido no tiene renglones. Se pueden cargar copiándolos de una cotización al crearlo.</NotaPie>
        ) : (
          <table className="w-full text-[12.5px]">
            <thead>
              <tr className="border-b border-line bg-app text-left text-[11px] uppercase tracking-wide text-faint">
                <th className="px-4 py-2.5 font-semibold">Material</th>
                <th className="px-4 py-2.5 font-semibold">Forma</th>
                <th className="px-4 py-2.5 font-semibold">Medidas</th>
                <th className="px-4 py-2.5 font-semibold">Cantidad</th>
              </tr>
            </thead>
            <tbody>
              {actual.lineas.map((l) => (
                <tr key={l.id} className="border-b border-line last:border-0 align-top">
                  <td className="px-4 py-2.5">
                    <span className="font-semibold text-ink">{l.material ?? '—'}</span>
                    {l.descripcion && <p className="mt-0.5 text-[11.5px] text-muted">{l.descripcion}</p>}
                  </td>
                  <td className="px-4 py-2.5">{l.forma ?? '—'}</td>
                  <td className="px-4 py-2.5 text-muted">{l.medidas || '—'}</td>
                  <td className="px-4 py-2.5">
                    {l.cantidad != null ? `${l.cantidad}${l.unidad ? ` ${l.unidad}` : ''}` : '—'}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </Card>

      {!actual.consulta_id && (
        <Chip tono="neutro">Pedido cargado a mano, sin cotización de origen</Chip>
      )}

      <OfertasDelPedido pedido={actual} />
    </div>
  )
}

/** Las ofertas que respondieron a este pedido, y el panel para cargar una nueva. */
function OfertasDelPedido({ pedido }: { pedido: Pedido }) {
  const navegar = useNavigate()
  const [abierto, setAbierto] = useState(false)
  const { datos: lista, cargando } = useCarga(() => listarOfertasDelPedido(pedido.id), [pedido.id])
  const ofertas = lista?.data ?? []

  return (
    <Card className="overflow-hidden">
      <CardHeader
        titulo="Ofertas recibidas"
        cuenta={`${ofertas.length}`}
        acciones={
          pedido.lineas.length > 0 && (
            <Boton variante="primario" onClick={() => setAbierto((a) => !a)}>
              <Plus className="h-4 w-4" /> Cargar oferta
            </Boton>
          )
        }
      />

      {abierto && (
        <CargarOferta
          pedido={pedido}
          onCreada={(id) => navegar(`/compras/ofertas/${id}`)}
          onCancelar={() => setAbierto(false)}
        />
      )}

      {cargando && <Cargando texto="Cargando ofertas…" />}

      {!cargando && ofertas.length === 0 && (
        <NotaPie>
          {pedido.lineas.length > 0
            ? 'Todavía no cargaste ninguna oferta. Usá «Cargar oferta» cuando el proveedor responda con precios.'
            : 'Este pedido no tiene renglones, así que no se le puede cargar una oferta con precios.'}
        </NotaPie>
      )}

      {!cargando && ofertas.length > 0 && (
        <table className="w-full text-[12.5px]">
          <thead>
            <tr className="border-b border-line bg-app text-left text-[11px] uppercase tracking-wide text-faint">
              <th className="px-4 py-2.5 font-semibold">Fecha</th>
              <th className="px-4 py-2.5 font-semibold">Validez</th>
              <th className="px-4 py-2.5 font-semibold">Entrega</th>
              <th className="px-4 py-2.5 font-semibold">Renglones</th>
            </tr>
          </thead>
          <tbody>
            {ofertas.map((o) => (
              <tr
                key={o.id}
                onClick={() => navegar(`/compras/ofertas/${o.id}`)}
                className="cursor-pointer border-b border-line last:border-0 hover:bg-app"
              >
                <td className="px-4 py-2.5 font-semibold text-ink">{fmtFecha(o.fecha)}</td>
                <td className="px-4 py-2.5 text-muted">{o.validez_dias != null ? `${o.validez_dias} días` : '—'}</td>
                <td className="px-4 py-2.5 text-muted">{o.plazo_entrega ?? '—'}</td>
                <td className="px-4 py-2.5 text-muted">{o.lineas_cuenta ?? 0}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </Card>
  )
}

function CargarOferta({
  pedido,
  onCreada,
  onCancelar,
}: {
  pedido: Pedido
  onCreada: (id: number) => void
  onCancelar: () => void
}) {
  const catalogos = useCatalogos()
  const [precios, setPrecios] = useState<Record<number, string>>({})
  // El plazo de cada ítem, si el proveedor lo da distinto del general (Roberto, 28-12-2026).
  const [plazos, setPlazos] = useState<Record<number, string>>({})
  // null = sin tocar: arranca en la moneda por defecto del sistema.
  const [monedaElegida, setMonedaElegida] = useState<string | null>(null)
  const moneda = monedaElegida ?? String(catalogos?.moneda_por_defecto ?? '')
  const [validez, setValidez] = useState('')
  const [plazo, setPlazo] = useState('')
  const [observaciones, setObservaciones] = useState('')
  const [guardando, setGuardando] = useState(false)
  const [error, setError] = useState<string | null>(null)
  // La respuesta del proveedor pegada: la IA propone los precios y queda guardada con la oferta.
  const [respuesta, setRespuesta] = useState('')
  const [leyendo, setLeyendo] = useState(false)
  const [lectura, setLectura] = useState<string | null>(null)
  // O el archivo que mandó: foto, captura, PDF o Excel. Queda guardado con la oferta.
  const [archivo, setArchivo] = useState<File | null>(null)
  const [guardado, setGuardado] = useState<{ ruta: string; nombre: string } | null>(null)

  async function leer() {
    if (!respuesta.trim() && !archivo) {
      setError('Pegá el texto con que contestó el proveedor o subí el archivo que mandó.')

      return
    }
    setLeyendo(true)
    setError(null)
    setLectura(null)
    try {
      const r = await leerRespuestaProveedor(pedido.id, respuesta, archivo)
      if (r.archivo) setGuardado({ ruta: r.archivo, nombre: r.archivo_nombre ?? archivo?.name ?? 'archivo' })
      if (r.lineas.length > 0) {
        setPrecios((p) => ({
          ...p,
          ...Object.fromEntries(r.lineas.map((l) => [l.pedido_proveedor_linea_id, String(l.precio_unitario).replace('.', ',')])),
        }))
        setPlazos((p) => ({
          ...p,
          ...Object.fromEntries(r.lineas.filter((l) => l.plazo).map((l) => [l.pedido_proveedor_linea_id, l.plazo as string])),
        }))
      }
      if (r.moneda_id) setMonedaElegida(String(r.moneda_id))
      if (r.validez_dias != null) setValidez(String(r.validez_dias))
      if (r.plazo_entrega) setPlazo(r.plazo_entrega)
      setLectura(
        r.aviso ??
          `Leí ${r.lineas.length} de ${pedido.lineas.length} precios. Revisalos antes de guardar.` +
            (r.descartados > 0 ? ` Descarté ${r.descartados} que no estaban escritos en el texto.` : ''),
      )
    } catch (e) {
      setError(mensajeDeError(e))
    } finally {
      setLeyendo(false)
    }
  }

  const num = (s: string) => {
    const n = Number(s.replace(',', '.'))

    return s.trim() === '' || Number.isNaN(n) ? null : n
  }

  // Lo que iría a totalizar, para mostrarlo mientras se carga.
  const total = pedido.lineas.reduce((acc, l) => {
    const p = num(precios[l.id] ?? '')

    return acc + (p != null ? p * (l.cantidad ?? 0) : 0)
  }, 0)

  async function guardar() {
    setGuardando(true)
    setError(null)
    try {
      const oferta = await crearOferta({
        pedido_proveedor_id: pedido.id,
        moneda_id: moneda ? Number(moneda) : null,
        validez_dias: num(validez),
        plazo_entrega: plazo.trim() || undefined,
        observaciones: observaciones.trim() || undefined,
        respuesta_original: respuesta.trim() || undefined,
        respuesta_archivo: guardado?.ruta,
        respuesta_archivo_nombre: guardado?.nombre,
        lineas: pedido.lineas.map((l) => ({
          pedido_proveedor_linea_id: l.id,
          precio_unitario: num(precios[l.id] ?? ''),
          plazo: plazos[l.id]?.trim() || null,
        })),
      })
      onCreada(oferta.id)
    } catch (e) {
      setError(mensajeDeError(e))
    } finally {
      setGuardando(false)
    }
  }

  return (
    <div className="flex flex-col gap-4 border-b border-line bg-app p-4">
      <h3 className="text-[13px] font-semibold text-ink">Cargar oferta del proveedor</h3>

      {error && <Aviso tono="ambar">{error}</Aviso>}

      {/* Lo más rápido: pegar el mail del proveedor y que la IA llene los precios. */}
      <div className="flex flex-col gap-1.5">
        <label className="text-[12px] font-semibold text-muted">
          Respuesta del proveedor <span className="font-normal text-faint">(pegá su mail o subí lo que mandó, y la IA llena los precios; o cargalos a mano abajo)</span>
        </label>
        <textarea
          value={respuesta}
          onChange={(e) => setRespuesta(e.target.value)}
          rows={4}
          placeholder={'Ej.: Buenos días, la barra Ø25 sale US$ 185 c/u, la de Ø32 US$ 210. Validez 15 días, entrega 10 días hábiles.'}
          className="w-full resize-y rounded-[7px] border border-line-strong bg-white px-3 py-2 text-[12.5px] outline-none focus:border-brand focus:ring-4 focus:ring-brand-50"
        />
        <label className="flex flex-wrap items-center gap-2 text-[12px] text-muted">
          <span className="font-semibold">Archivo del proveedor:</span>
          <input
            type="file"
            accept="image/*,.pdf,.xlsx,.csv"
            onChange={(e) => {
              setArchivo(e.target.files?.[0] ?? null)
              setGuardado(null)
            }}
            className="text-[12px] file:mr-2 file:rounded-[7px] file:border file:border-line-strong file:bg-white file:px-3 file:py-1.5 file:text-[12px] file:font-semibold file:text-ink hover:file:bg-app"
          />
          <span className="text-faint">foto o captura, PDF, Excel (.xlsx) o CSV, hasta 10 MB</span>
        </label>
        <div className="flex flex-wrap items-center gap-3">
          <Boton variante="suave" onClick={leer} disabled={leyendo} type="button">
            <Sparkles className="h-4 w-4" />
            {leyendo ? 'Leyendo…' : 'Leer con IA'}
          </Boton>
          {lectura && <span className="text-[12px] text-muted">{lectura}</span>}
        </div>
      </div>

      <div className="overflow-hidden rounded-[7px] border border-line bg-white">
        <table className="w-full text-[12.5px]">
          <thead>
            <tr className="border-b border-line bg-app text-left text-[11px] uppercase tracking-wide text-faint">
              <th className="px-3 py-2 font-semibold">Renglón</th>
              <th className="px-3 py-2 text-right font-semibold">Cantidad</th>
              <th className="px-3 py-2 text-right font-semibold">Precio unitario</th>
              <th className="px-3 py-2 text-right font-semibold">Importe</th>
              <th className="px-3 py-2 font-semibold">Plazo de este ítem</th>
            </tr>
          </thead>
          <tbody>
            {pedido.lineas.map((l) => (
              <tr key={l.id} className="border-b border-line last:border-0 align-top">
                <td className="px-3 py-2">
                  <span className="font-semibold text-ink">{l.material ?? l.descripcion ?? '—'}</span>
                  {/* Muchos renglones viejos traen las medidas sólo en el texto. */}
                  {(l.medidas || (l.material && l.descripcion)) && (
                    <p className="mt-0.5 text-[11px] text-muted">{l.medidas || l.descripcion}</p>
                  )}
                </td>
                <td className="px-3 py-2 text-right text-muted">
                  {l.cantidad != null ? `${l.cantidad}${l.unidad ? ` ${l.unidad}` : ''}` : '—'}
                </td>
                <td className="px-3 py-2 text-right">
                  <input
                    value={precios[l.id] ?? ''}
                    onChange={(e) => setPrecios((p) => ({ ...p, [l.id]: e.target.value.replace(/[^0-9.,]/g, '') }))}
                    inputMode="decimal"
                    placeholder="0,00"
                    className="h-[32px] w-28 rounded-[6px] border border-line-strong px-2 text-right text-[12.5px] outline-none focus:border-brand focus:ring-4 focus:ring-brand-50"
                  />
                </td>
                <td className="px-3 py-2 text-right text-muted">
                  {num(precios[l.id] ?? '') != null && l.cantidad != null ? plata((num(precios[l.id] ?? '') ?? 0) * l.cantidad) : '—'}
                </td>
                <td className="px-3 py-2">
                  <input
                    value={plazos[l.id] ?? ''}
                    onChange={(e) => setPlazos((p) => ({ ...p, [l.id]: e.target.value }))}
                    maxLength={60}
                    placeholder="el general"
                    aria-label="Plazo de este ítem"
                    className="h-[32px] w-32 rounded-[6px] border border-line-strong px-2 text-[12.5px] outline-none focus:border-brand focus:ring-4 focus:ring-brand-50"
                  />
                </td>
              </tr>
            ))}
          </tbody>
          <tfoot>
            <tr className="border-t border-line-strong bg-app">
              <td className="px-3 py-2 font-semibold text-ink" colSpan={3}>Total estimado</td>
              <td className="px-3 py-2 text-right font-semibold text-ink">{plata(total)}</td>
              <td />
            </tr>
          </tfoot>
        </table>
      </div>

      <div className="flex flex-wrap gap-4">
        <Lista
          etiqueta="Moneda de la oferta"
          className="w-60"
          value={moneda}
          onChange={(e) => setMonedaElegida(e.target.value)}
          opciones={(catalogos?.monedas ?? []).map((m) => ({ valor: m.id, texto: m.nombre }))}
        />
        <div className="flex flex-col gap-1.5">
          <label className="text-[12px] font-semibold text-muted">Validez (días) <span className="font-normal text-faint">(opcional)</span></label>
          <input
            value={validez}
            onChange={(e) => setValidez(e.target.value.replace(/[^0-9]/g, ''))}
            inputMode="numeric"
            placeholder="30"
            className="h-[38px] w-28 rounded-[7px] border border-line-strong bg-white px-3 text-[12.5px] outline-none focus:border-brand focus:ring-4 focus:ring-brand-50"
          />
        </div>
        <div className="flex flex-1 flex-col gap-1.5">
          <label className="text-[12px] font-semibold text-muted">Plazo de entrega <span className="font-normal text-faint">(opcional)</span></label>
          <input
            value={plazo}
            onChange={(e) => setPlazo(e.target.value)}
            placeholder="Ej.: 7 días hábiles"
            className="h-[38px] w-full rounded-[7px] border border-line-strong bg-white px-3 text-[12.5px] outline-none focus:border-brand focus:ring-4 focus:ring-brand-50"
          />
        </div>
      </div>

      <div className="flex flex-col gap-1.5">
        <label className="text-[12px] font-semibold text-muted">Observaciones <span className="font-normal text-faint">(opcional)</span></label>
        <textarea
          value={observaciones}
          onChange={(e) => setObservaciones(e.target.value)}
          rows={2}
          placeholder="Condiciones, descuentos, lo que aclaró el proveedor."
          className="w-full resize-y rounded-[7px] border border-line-strong bg-white px-3 py-2 text-[12.5px] outline-none focus:border-brand focus:ring-4 focus:ring-brand-50"
        />
      </div>

      <div className="flex items-center justify-end gap-2">
        <Boton variante="texto" onClick={onCancelar} type="button">
          Cancelar
        </Boton>
        <Boton variante="primario" onClick={guardar} disabled={guardando} type="button">
          {guardando ? 'Guardando…' : 'Guardar oferta'}
        </Boton>
      </div>
    </div>
  )
}

/**
 * El correo con que se le pide precio al proveedor.
 *
 * Mientras Outlook no esté conectado el envío es de prueba: el correo se arma
 * y queda guardado acá, pero no le llega a nadie. La tarjeta lo dice siempre.
 */
function CorreoAlProveedor({ pedido, onCambio }: { pedido: Pedido; onCambio: (p: Pedido) => void }) {
  // Sin mandar: el correo que arma el sistema, para revisarlo y editarlo. Mandado: se muestra tal cual salió.
  const [borrador, setBorrador] = useState<BorradorDeCorreo | null>(pedido.enviado_el ? null : borradorInicial(pedido))
  const [mandando, setMandando] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function mandar() {
    if (!borrador) return
    setMandando(true)
    setError(null)
    try {
      onCambio(
        await enviarPedido(pedido.id, borrador.para.trim(), {
          asunto: borrador.asunto,
          cuerpo: borrador.cuerpo,
          medidas: borrador.medidas,
        }),
      )
      setBorrador(null)
    } catch (e) {
      setError(mensajeDeError(e))
    } finally {
      setMandando(false)
    }
  }

  return (
    <Card className="flex flex-col gap-3 p-4">
      <div className="flex flex-wrap items-center gap-2">
        <Mail className="h-4 w-4 text-brand-600" />
        <h2 className="text-[14px] font-semibold text-ink">Correo al proveedor</h2>
        {pedido.envio_simulado && <Chip tono="ambar">De prueba: no salió a nadie</Chip>}
        {pedido.enviado_el && <Chip tono="neutro">{pedido.medidas === 'pulgadas' ? 'en pulgadas' : 'en mm'}</Chip>}
      </div>

      {error && <Aviso tono="ambar">{error}</Aviso>}

      {pedido.enviado_el && (
        <>
          <p className="text-[12.5px] text-muted">
            Mandado el {pedido.enviado_el.replace(' ', ' a las ')}{' '}
            {pedido.enviado_a ? (
              <>
                a <span className="font-semibold text-ink">{pedido.enviado_a}</span>.
              </>
            ) : (
              <>sin destinatario: este proveedor no tiene mail en su ficha.</>
            )}
          </p>
          {!borrador && (
            <div className="rounded-[7px] border border-line bg-app px-3 py-2.5 text-[12.5px] text-ink">
              <p className="mb-1.5 font-semibold">{pedido.correo_asunto}</p>
              <p className="whitespace-pre-wrap">{pedido.correo_cuerpo}</p>
            </div>
          )}
        </>
      )}

      {borrador ? (
        <>
          {!pedido.enviado_el && (
            <p className="text-[12.5px] text-muted">
              Todavía no se le mandó. Este es el correo que arma el sistema: revisalo y cambiá lo que haga falta antes de
              mandarlo.
            </p>
          )}
          <EditorDeCorreo pedido={pedido} valor={borrador} onCambio={setBorrador} />
          <div className="flex flex-wrap justify-end gap-2">
            {pedido.enviado_el && (
              <Boton variante="texto" onClick={() => setBorrador(null)} type="button">
                Cancelar
              </Boton>
            )}
            <Boton variante="primario" onClick={mandar} disabled={mandando} type="button">
              <Send className="h-4 w-4" />
              {mandando ? 'Mandando…' : pedido.enviado_el ? 'Volver a mandar' : 'Mandar al proveedor'}
            </Boton>
          </div>
        </>
      ) : (
        <div className="flex justify-end">
          <Boton
            variante="suave"
            type="button"
            onClick={() =>
              setBorrador({
                medidas: pedido.medidas,
                idioma: pedido.idioma,
                para: pedido.enviado_a ?? '',
                asunto: pedido.correo_asunto ?? pedido.correo_propuesto[pedido.medidas].asunto,
                cuerpo: pedido.correo_cuerpo ?? pedido.correo_propuesto[pedido.medidas].cuerpo,
              })
            }
          >
            <Send className="h-4 w-4" /> Editar y volver a mandar
          </Boton>
        </div>
      )}
    </Card>
  )
}
