import { useState, type FormEvent } from 'react'
import { useNavigate } from 'react-router-dom'
import { Sparkles, Search, ArrowRight, ImageUp, X } from 'lucide-react'
import {
  Aviso,
  Boton,
  Card,
  Chip,
  Cargando,
  PageHeader,
  SinResultados,
  cx,
} from '../../components/ui'
import {
  buscarEmpresas,
  interpretarTexto,
  imagenPegada,
  mensajeDeError,
  useCarga,
  useCatalogos,
  useDebounce,
} from '../../lib/indice'
import {
  armarDesdeAntecedentes,
  buscarAntecedentes,
  type Antecedente,
  type LineaDeAntecedente,
  type LineaParaBuscar,
  type RespuestaDeAntecedentes,
} from '../../lib/antecedentes'
import type { LineaInterpretada } from '../../types/indice'

/* ---------------------------------------------------------------------------
   Antecedentes: "¿esto ya lo cotizamos?".

   Se pega lo que pidió el cliente; el sistema lo lee (reusa la misma lectura
   de la precarga de una cotización) y, antes de armar nada, muestra las
   cotizaciones más parecidas del historial —de cualquier cliente— con su
   precio y su estado. De ahí se elige una "como base": se clona y se cambian
   los datos. La lectura y la clonación son las de siempre; lo nuevo es el
   parecido.
--------------------------------------------------------------------------- */

const EJEMPLO = `Buenos días, necesito cotizar:
- 50 kg de alambre de platino Ø 0,5 mm
- 10 barras de titanio hexagonal 20 mm x 1000

Saludos`

/** El color del estado de una cotización. */
function tonoDeEstado(estado: string | null): 'verde' | 'brand' | 'ambar' | 'rojo' | 'neutro' {
  if (estado === 'Vendida') return 'verde'
  if (estado === 'Confirmada') return 'brand'
  if (estado?.startsWith('Vencida')) return 'ambar'
  if (estado === 'Declinada' || estado?.startsWith('Cerrada')) return 'rojo'
  return 'neutro'
}

const TOLERANCIAS: { valor: number; etiqueta: string }[] = [
  { valor: 0.02, etiqueta: 'Exacta' },
  { valor: 0.05, etiqueta: 'Normal' },
  { valor: 0.1, etiqueta: 'Amplia' },
]

/** Una línea elegida de una cotización vieja, con de dónde salió. */
type Elegida = LineaDeAntecedente & { de: string }

function textoDeLinea(l: LineaDeAntecedente): string {
  return [[l.material, l.forma].filter(Boolean).join(' '), l.medidas ? `${l.medidas} mm` : l.texto].filter(Boolean).join(' ')
}

function paraBuscar(l: LineaInterpretada): LineaParaBuscar {
  return {
    material_id: l.material_id,
    // El material tal cual lo escribió el cliente: si el lector no lo reconoció,
    // el motor lo resuelve contra el catálogo (ej. "AISI 420" → Acero AISI 420).
    pedido_material: l.pedido_material,
    forma_id: l.forma_id,
    diametro_mm: l.diametro_mm,
    espesor_mm: l.espesor_mm,
    ancho_mm: l.ancho_mm,
    largo_mm: l.largo_mm,
    // El renglón: puede nombrar una forma más precisa ("alambre trenzado").
    descripcion: l.descripcion,
  }
}

export default function Antecedentes() {
  const navegar = useNavigate()
  const catalogos = useCatalogos()
  const iaActiva = catalogos?.ia_activa ?? false
  const [texto, setTexto] = useState('')
  const [leyendo, setLeyendo] = useState(false)
  const [lineas, setLineas] = useState<LineaInterpretada[] | null>(null)
  const [resp, setResp] = useState<RespuestaDeAntecedentes | null>(null)
  const [tol, setTol] = useState(0.05)
  const [error, setError] = useState<string | null>(null)
  const [elegidas, setElegidas] = useState<Record<number, Elegida>>({})

  function alternar(a: Antecedente, l: LineaDeAntecedente) {
    setElegidas((antes) => {
      const { [l.id]: yaEstaba, ...resto } = antes
      if (yaEstaba) return resto
      return { ...antes, [l.id]: { ...l, de: `${a.empresa ?? 'Sin empresa'} · ${a.numero ?? `#${a.consulta_id}`}` } }
    })
  }

  async function buscarCon(ls: LineaInterpretada[], tolerancia: number) {
    setTol(tolerancia)
    const r = await buscarAntecedentes(ls.map(paraBuscar), { tolerancia })
    setResp(r)
  }

  /** Lee el pedido (texto pegado o captura) y busca los antecedentes. */
  async function leerYbuscar(entrada: string | File) {
    const esImagen = entrada instanceof File
    if (!esImagen && entrada.trim().length < 5) return
    setError(null)
    setLeyendo(true)
    setResp(null)
    setElegidas({})
    try {
      const leido = await interpretarTexto(entrada)
      // De una captura: dejamos a la vista lo que la IA transcribió, para revisarlo.
      if (esImagen && leido.texto) setTexto(leido.texto)
      setLineas(leido.lineas)
      if (!leido.lineas.length) {
        setError(
          [leido.mensaje, leido.aviso].filter(Boolean).join(' ') ||
            'No reconocimos ningún renglón. Revisá que diga el material y la medida.',
        )
        return
      }
      await buscarCon(leido.lineas, 0.05)
    } catch (e) {
      const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message
      setError(msg ?? 'No se pudo leer el pedido. Probá de nuevo en un momento.')
    } finally {
      setLeyendo(false)
    }
  }

  function analizar(e: FormEvent) {
    e.preventDefault()
    void leerYbuscar(texto)
  }

  async function cambiarTolerancia(tolerancia: number) {
    if (!lineas || tolerancia === tol) return
    setLeyendo(true)
    try {
      await buscarCon(lineas, tolerancia)
    } catch {
      setError('No se pudo rehacer la búsqueda.')
    } finally {
      setLeyendo(false)
    }
  }

  function nuevo() {
    setTexto('')
    setLineas(null)
    setResp(null)
    setError(null)
    setElegidas({})
  }

  // Reconocido = el lector lo resolvió, o el motor lo resolvió del texto (resueltos).
  // Sin forma escrita se busca el material en cualquier forma: también cuenta como reconocido.
  const reconocidas = lineas?.filter((l, i) => (l.material_id || resp?.resueltos?.[i]) && (l.forma_id || resp?.formas?.[i])).length ?? 0

  return (
    <div className="mx-auto flex max-w-5xl flex-col gap-5">
      <PageHeader
        titulo="Antecedentes"
        chips={<Chip tono="brand"><Sparkles className="mr-1 h-3 w-3" /> IA</Chip>}
        bajada="Pegá lo que pidió el cliente. El sistema lo lee y te muestra si ya cotizaste algo parecido —a cualquier cliente— para usarlo como base."
      />

      <Card className="p-4">
        <form onSubmit={analizar} className="flex flex-col gap-3">
          <textarea
            value={texto}
            onChange={(e) => {
              setTexto(e.target.value)
              if (lineas) {
                setLineas(null)
                setResp(null)
              }
            }}
            onPaste={(e) => {
              // Si se pega una captura (sin texto), se lee la imagen.
              const img = imagenPegada(e)
              if (img) {
                e.preventDefault()
                void leerYbuscar(img)
              }
            }}
            rows={6}
            placeholder={EJEMPLO}
            className="w-full resize-y rounded-lg border border-line-strong bg-white px-3.5 py-3 text-[13px] leading-relaxed text-ink placeholder:text-faint focus:border-brand focus:outline-none"
          />
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="flex min-w-0 items-center gap-3">
              {iaActiva && (
                <label className="inline-flex shrink-0 cursor-pointer items-center gap-1.5 text-[12px] font-semibold text-brand-600 hover:text-brand-700">
                  <ImageUp className="h-4 w-4" />
                  Subir una captura
                  <input
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    className="hidden"
                    onChange={(e) => {
                      const img = e.target.files?.[0]
                      e.target.value = ''
                      if (img) void leerYbuscar(img)
                    }}
                  />
                </label>
              )}
              <span className="text-[11.5px] text-faint">
                Un mail, un WhatsApp, una captura (Ctrl+V) o una lista de medidas. Nada se guarda.
              </span>
            </div>
            <div className="flex shrink-0 items-center gap-2">
              {resp && (
                <Boton type="button" variante="texto" onClick={nuevo}>
                  Limpiar
                </Boton>
              )}
              <Boton type="submit" variante="primario" disabled={leyendo || texto.trim().length < 5}>
                <Search className="h-4 w-4" /> Buscar antecedentes
              </Boton>
            </div>
          </div>
        </form>
      </Card>

      {error && <Aviso tono="ambar">{error}</Aviso>}

      {leyendo && <Cargando texto="Leyendo el pedido y buscando parecidos…" />}

      {!leyendo && lineas && lineas.length > 0 && (
        <div className="flex flex-col gap-1.5">
          <p className="text-[12px] font-semibold text-muted">
            Entendí {lineas.length} {lineas.length === 1 ? 'renglón' : 'renglones'}
            {reconocidas < lineas.length && ` (${reconocidas} con material reconocido)`}:
          </p>
          <div className="flex flex-wrap gap-2">
            {lineas.map((l, i) => {
              const material =
                l.material ?? resp?.resueltos?.[i] ?? (resp?.cualquier_material?.includes(i) ? 'Cualquier material' : null)
              const reconocido = Boolean((l.material_id || resp?.resueltos?.[i]) && (l.forma_id || resp?.formas?.[i]))
              return (
                <Chip key={i} tono={reconocido ? 'neutro' : 'ambar'}>
                  {[material, resp?.formas?.[i] ?? l.forma, l.dimensiones].filter(Boolean).join(' · ') || l.descripcion || '—'}
                </Chip>
              )
            })}
          </div>
        </div>
      )}

      {!leyendo && resp && (
        <div className="flex flex-col gap-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <p className="text-[12.5px] text-muted">{resp.mensaje}</p>
            <div className="flex items-center gap-1.5">
              <span className="text-[11px] text-faint">Tolerancia de medidas:</span>
              {TOLERANCIAS.map((t) => (
                <button
                  key={t.valor}
                  type="button"
                  onClick={() => cambiarTolerancia(t.valor)}
                  className={cx(
                    'rounded-full px-2.5 py-[3px] text-[10.5px] font-semibold transition-colors',
                    t.valor === tol
                      ? 'bg-brand text-white'
                      : 'bg-slate-100 text-slate-600 hover:bg-slate-200',
                  )}
                >
                  {t.etiqueta} ±{Math.round(t.valor * 100)}%
                </button>
              ))}
            </div>
          </div>

          {resp.lineas_sin_material > 0 && (
            <Aviso tono="ambar">
              {resp.lineas_sin_material}{' '}
              {resp.lineas_sin_material === 1 ? 'renglón no tiene' : 'renglones no tienen'} material o forma
              reconocidos, así que no se buscan antecedentes para {resp.lineas_sin_material === 1 ? 'ese' : 'esos'}.
            </Aviso>
          )}

          {resp.cualquier_material?.length > 0 && (
            <Aviso tono="ambar">
              {resp.cualquier_material.length === 1 ? 'Un renglón no dice' : `${resp.cualquier_material.length} renglones no dicen`}{' '}
              el material: buscamos esa forma y medida en cualquier material. Fijate el material de cada línea antes de usarla.
            </Aviso>
          )}

          {resp.antecedentes.length === 0 ? (
            <SinResultados
              titulo="No encontramos nada parecido"
              detalle="No hay cotizaciones con el mismo material, forma y medida en el historial. Probá con una tolerancia más amplia o armala desde cero."
            />
          ) : (
            <>
              {/* ¿Qué hago ahora?, según lo que ya se eligió. */}
              <Aviso titulo="¿Qué hago ahora?">
                {Object.keys(elegidas).length === 0 ? (
                  <>
                    Si una cotización cubre todo, tocá <b>Usar como base</b>. Si coinciden algunas líneas, marcalas
                    (pueden ser de varias cotizaciones) y armá con ellas una cotización nueva para tu cliente.
                  </>
                ) : (
                  <>
                    Elegiste {Object.keys(elegidas).length}{' '}
                    {Object.keys(elegidas).length === 1 ? 'línea' : 'líneas'}. Ahora{' '}
                    <a href="#armar" className="font-semibold underline">
                      elegí la empresa abajo
                    </a>{' '}
                    y tocá <b>Crear borrador</b>.
                  </>
                )}
              </Aviso>
              {resp.antecedentes.map((a) => (
                <FilaAntecedente
                  key={a.consulta_id}
                  a={a}
                  onUsar={() => navegar(`/consultas/${a.consulta_id}/copiar`)}
                  elegida={(id) => id in elegidas}
                  onAlternar={(l) => alternar(a, l)}
                />
              ))}
              {Object.keys(elegidas).length > 0 && lineas && (
                <ArmarCotizacion
                  elegidas={Object.values(elegidas).sort((x, y) => x.indice_pedido - y.indice_pedido)}
                  pedido={lineas}
                  texto={texto}
                  onQuitar={(id) =>
                    setElegidas(({ [id]: _quitada, ...resto }) => resto)
                  }
                />
              )}
            </>
          )}
        </div>
      )}
    </div>
  )
}

function FilaAntecedente({
  a,
  onUsar,
  elegida,
  onAlternar,
}: {
  a: Antecedente
  onUsar: () => void
  elegida: (id: number) => boolean
  onAlternar: (l: LineaDeAntecedente) => void
}) {
  return (
    <Card className="p-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-[14px] font-bold text-ink">{a.empresa ?? 'Sin empresa'}</span>
            <Chip tono={tonoDeEstado(a.estado)}>{a.estado ?? '—'}</Chip>
            {a.cubre.de > 1 && (
              <Chip tono="neutro">
                cubre {a.cubre.cubiertas} de {a.cubre.de}
              </Chip>
            )}
          </div>
          <p className="mt-0.5 text-[11.5px] text-faint">
            {a.numero ? `Cotización ${a.numero}` : `Cotización #${a.consulta_id}`}
            {a.fecha && ` · ${a.fecha}`}
            {a.razon_social && a.razon_social !== a.empresa && ` · ${a.razon_social}`}
          </p>
        </div>
        <Boton variante="primario" onClick={onUsar}>
          Usar como base <ArrowRight className="h-4 w-4" />
        </Boton>
      </div>

      <div className="mt-3 flex flex-col gap-1.5 border-t border-line pt-3">
        {a.lineas.map((l) => {
          const marcada = elegida(l.id)
          return (
            <button
              key={l.id}
              type="button"
              onClick={() => onAlternar(l)}
              aria-pressed={marcada}
              title={marcada ? 'Quitar de la cotización nueva' : 'Usar esta línea en una cotización nueva'}
              className={cx(
                '-mx-2 flex flex-wrap items-baseline gap-x-2 gap-y-0.5 rounded-md px-2 py-1 text-left text-[12.5px] transition-colors',
                marcada ? 'bg-[#f3f9fe]' : 'hover:bg-app',
              )}
            >
              <span
                className={cx(
                  'grid h-4 w-4 shrink-0 place-items-center self-center rounded-[5px] border',
                  marcada ? 'border-brand bg-brand text-white' : 'border-slate-300 bg-white',
                )}
              >
                {marcada && <span className="text-[9px] font-bold">✓</span>}
              </span>
              <span className="font-semibold text-ink">{[l.material, l.forma].filter(Boolean).join(' ')}</span>
              {l.medidas && <span className="text-muted">{l.medidas} mm</span>}
              {!l.medidas && l.texto && <span className="min-w-0 text-left text-[11px] text-faint">«{l.texto}»</span>}
              {l.cantidad != null && (
                <span className="text-faint">
                  · {l.cantidad} {l.unidad ?? ''}
                </span>
              )}
              <span className="ml-auto font-semibold text-ink">{precio(l.precio_por_kilo, l.precio_unitario, a.moneda)}</span>
            </button>
          )
        })}
      </div>
    </Card>
  )
}

/** El precio comparable: por kilo si lo hay, si no por unidad. */
function precio(porKilo: number | null, unitario: number | null, moneda: string | null): string {
  const m = moneda ? `${moneda} ` : ''
  if (porKilo) return `${m}${porKilo.toLocaleString('es-AR')}/kg`
  if (unitario) return `${m}${unitario.toLocaleString('es-AR')}/u`
  return 'sin precio'
}

/**
 * Armar una cotización nueva con las líneas elegidas, de una o varias
 * cotizaciones viejas: se elige la empresa y sale un borrador con esas líneas
 * y el texto del cliente en «Lo que pidió el cliente».
 */
function ArmarCotizacion({
  elegidas,
  pedido,
  texto,
  onQuitar,
}: {
  elegidas: Elegida[]
  pedido: LineaInterpretada[]
  texto: string
  onQuitar: (id: number) => void
}) {
  const navegar = useNavigate()
  const [busqueda, setBusqueda] = useState('')
  const busquedaDif = useDebounce(busqueda, 300)
  const [empresa, setEmpresa] = useState<{ id: number; nombre: string } | null>(null)
  const [conPrecios, setConPrecios] = useState(true)
  const [creando, setCreando] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const { datos: listado, cargando } = useCarga(
    async () => (busquedaDif.trim().length >= 2 ? buscarEmpresas({ buscar: busquedaDif, page: 1 }) : null),
    [busquedaDif],
  )

  // Los renglones del pedido que no tienen ninguna línea elegida.
  const faltan = pedido.filter((_, i) => !elegidas.some((e) => e.indice_pedido === i))

  async function crear() {
    if (!empresa) return
    setCreando(true)
    setError(null)
    try {
      const r = await armarDesdeAntecedentes({
        empresa_id: empresa.id,
        lineas: elegidas.map((e) => e.id),
        con_precios: conPrecios,
        solicitud_texto: texto.trim() || undefined,
      })
      navegar(`/consultas/${r.consulta_id}`)
    } catch (e) {
      setError(mensajeDeError(e, 'No se pudo crear el borrador. Probá de nuevo.'))
      setCreando(false)
    }
  }

  return (
    <Card id="armar" className="flex scroll-mt-4 flex-col gap-4 p-4">
      <div>
        <h2 className="text-[15px] font-semibold text-ink">Armar una cotización con las líneas elegidas</h2>
        <p className="mt-0.5 text-[11.5px] text-faint">
          Sale un borrador para la empresa que elijas, con estas líneas y lo que pegaste del cliente en «Lo que pidió
          el cliente». Nada se emite todavía.
        </p>
      </div>

      <div className="flex flex-col gap-1">
        <span className="text-[11px] font-semibold uppercase tracking-wide text-faint">1 · Lo elegido</span>
        {elegidas.map((e) => (
          <div key={e.id} className="flex flex-wrap items-baseline gap-x-2 text-[12.5px]">
            <span className="font-semibold text-ink">{textoDeLinea(e)}</span>
            <span className="text-faint">· de {e.de}</span>
            <button
              type="button"
              onClick={() => onQuitar(e.id)}
              className="ml-auto inline-flex items-center gap-1 text-[11.5px] font-semibold text-muted hover:text-ink"
            >
              <X className="h-3 w-3" /> Quitar
            </button>
          </div>
        ))}
        {faltan.length > 0 && (
          <p className="mt-1 text-[11.5px] text-amber-700">
            {faltan.length === 1 ? 'Falta 1 renglón' : `Faltan ${faltan.length} renglones`} del pedido:{' '}
            {faltan.map((l) => [l.material, l.forma, l.dimensiones].filter(Boolean).join(' ') || l.descripcion).join('; ')}.
            Se agrega a mano en el borrador o se pide precio a proveedores desde ahí.
          </p>
        )}
      </div>

      <div className="flex flex-col gap-2">
        <span className="text-[11px] font-semibold uppercase tracking-wide text-faint">2 · Para qué empresa</span>
        {empresa ? (
          <div className="flex items-center gap-2">
            <Chip tono="brand">{empresa.nombre}</Chip>
            <button
              type="button"
              onClick={() => setEmpresa(null)}
              className="text-[11.5px] font-semibold text-muted hover:text-ink"
            >
              Cambiar
            </button>
          </div>
        ) : (
          <>
            <input
              value={busqueda}
              onChange={(e) => setBusqueda(e.target.value)}
              placeholder="Escribí el nombre de la empresa"
              className="h-[38px] w-full rounded-[7px] border border-line-strong px-3 text-[12.5px] outline-none focus:border-brand focus:ring-4 focus:ring-brand-50"
            />
            {cargando && busquedaDif.trim().length >= 2 && <span className="text-[11.5px] text-faint">Buscando…</span>}
            {listado && listado.data.length === 0 && (
              <span className="text-[11.5px] text-faint">No hay empresas con ese nombre.</span>
            )}
            {listado && listado.data.length > 0 && (
              <div className="flex flex-col divide-y divide-line rounded-[7px] border border-line">
                {listado.data.slice(0, 8).map((e) => (
                  <button
                    key={e.id}
                    type="button"
                    onClick={() => setEmpresa({ id: e.id, nombre: e.nombre })}
                    className="flex flex-wrap items-baseline gap-x-2 px-3 py-2 text-left text-[12.5px] hover:bg-app"
                  >
                    <span className="font-semibold text-ink">{e.nombre}</span>
                    {/* Hay nombres repetidos: lo demás ayuda a distinguirlas. */}
                    <span className="text-[11px] text-faint">
                      {[e.relaciones.join(' · '), [e.localidad, e.provincia].filter(Boolean).join(', '), e.rubro]
                        .filter(Boolean)
                        .join(' — ')}
                    </span>
                  </button>
                ))}
              </div>
            )}
          </>
        )}
      </div>

      <div className="flex flex-col gap-2">
        <span className="text-[11px] font-semibold uppercase tracking-wide text-faint">3 · Con o sin precios</span>
        <div className="flex gap-1.5">
          {[
            { on: true, etiqueta: 'Con los precios de antes' },
            { on: false, etiqueta: 'Sin precios' },
          ].map((o) => (
            <button
              key={o.etiqueta}
              type="button"
              onClick={() => setConPrecios(o.on)}
              className={cx(
                'rounded-full px-3 py-1 text-[11.5px] font-semibold transition-colors',
                conPrecios === o.on ? 'bg-brand text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200',
              )}
            >
              {o.etiqueta}
            </button>
          ))}
        </div>
      </div>

      {error && <Aviso tono="ambar">{error}</Aviso>}

      <div className="flex justify-end">
        <Boton variante="primario" onClick={crear} disabled={!empresa || creando}>
          {creando ? 'Creando…' : 'Crear borrador'} <ArrowRight className="h-4 w-4" />
        </Boton>
      </div>
    </Card>
  )
}
