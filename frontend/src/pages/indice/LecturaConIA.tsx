import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Aviso, Card, CardHeader, Cargando, NotaPie, PageHeader, cx } from '../../components/ui'
import { useCarga } from '../../lib/indice'
import api from '../../lib/api'

/**
 * Configuración · Lectura con IA: cómo viene leyendo los pedidos de los
 * clientes y qué aprendió.
 *
 * Cada pedido pegado queda anotado con lo que propuso el sistema; cada hora se
 * compara con lo que la persona guardó (lo corregido a mano es lo correcto).
 * De ahí sale en qué se equivoca, y cómo escriben los clientes los materiales,
 * las formas y las unidades, que aprende solo.
 */
type Informe = {
  dias: number
  lecturas: number
  guardadas: number
  pendientes: number
  lineas: number
  lineas_bien: number
  por_campo: { campo: string; corregidas: number }[]
  ultimas: {
    fecha: string
    consulta_id: number | null
    descripcion: string
    cambios: { campo: string; leido: string; guardado: string }[]
  }[]
  // id: solo los de forma y unidad, que se pueden dejar de usar desde acá.
  aprendidos: { id: number | null; que: string; alias: string; es: string | null; activo: boolean; fecha: string | null }[]
}

const PERIODOS = [30, 90, 365]

export default function LecturaConIA() {
  const [dias, setDias] = useState(90)
  const { datos, cargando, recargar } = useCarga(
    async () => (await api.get<Informe>('/ia/aprendizaje', { params: { dias } })).data,
    [dias],
  )
  const pct = (a: number, b: number) => (b > 0 ? Math.round((a / b) * 100) : 0)
  const usar = async (id: number, activo: boolean) => {
    await api.put(`/ia/aprendidos/${id}`, { activo })
    recargar()
  }

  return (
    <div className="mx-auto flex max-w-5xl flex-col gap-5">
      <PageHeader
        titulo="Lectura con IA"
        bajada="Cómo viene leyendo los pedidos de los clientes y qué aprendió de lo que se corrigió a mano."
        acciones={
          <div className="flex gap-1">
            {PERIODOS.map((d) => (
              <button
                key={d}
                type="button"
                onClick={() => setDias(d)}
                className={cx(
                  'rounded-full px-3 py-[4px] text-[11.5px] font-semibold',
                  d === dias ? 'bg-brand text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200',
                )}
              >
                {d === 365 ? 'Último año' : `Últimos ${d} días`}
              </button>
            ))}
          </div>
        }
      />

      <Aviso titulo="Cómo aprende">
        Cada vez que se pega el pedido de un cliente, el sistema anota lo que leyó. Cuando la cotización se guarda, lo
        compara con lo que quedó: si hubo que corregir el material, la forma o la unidad porque el cliente lo escribió
        distinto (por ejemplo «INCO 625» por INCONEL 625, o «3 LIBRAS» por LB), lo aprende y la próxima vez lo
        reconoce solo. Las medidas y las cantidades que se corrigen quedan acá abajo para ver en qué se equivoca. Si
        algo aprendido está mal, tocá «Dejar de usar»: no se borra y no lo vuelve a aprender.
      </Aviso>

      {cargando && <Cargando texto="Armando el informe…" />}

      {datos && (
        <>
          <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
            {[
              ['Pedidos leídos', datos.lecturas, `${datos.guardadas} se guardaron`],
              ['Líneas comparadas', datos.lineas, 'con lo que se guardó'],
              ['Bien de entrada', `${pct(datos.lineas_bien, datos.lineas)}%`, `${datos.lineas_bien} sin tocar nada`],
              ['Por revisar', datos.pendientes, 'se comparan cada hora'],
            ].map(([titulo, valor, pie]) => (
              <Card key={String(titulo)} className="flex flex-col gap-0.5 p-4">
                <span className="text-[11.5px] font-semibold text-muted">{titulo}</span>
                <span className="text-[22px] font-semibold text-ink">{valor}</span>
                <span className="text-[11px] text-faint">{pie}</span>
              </Card>
            ))}
          </div>

          <Card className="overflow-hidden">
            <CardHeader titulo="Qué hubo que corregir" />
            {datos.lineas === 0 ? (
              <NotaPie>Todavía no hay pedidos comparados en este período.</NotaPie>
            ) : (
              <div className="flex flex-col gap-2 p-4">
                {datos.por_campo.map((c) => (
                  <div key={c.campo} className="flex items-center gap-3 text-[12.5px]">
                    <span className="w-24 text-muted">{c.campo}</span>
                    <div className="h-2.5 flex-1 overflow-hidden rounded-full bg-slate-100">
                      <div className="h-full rounded-full bg-amber-400" style={{ width: `${pct(c.corregidas, datos.lineas)}%` }} />
                    </div>
                    <span className="w-28 text-right text-ink">
                      {c.corregidas} {c.corregidas === 1 ? 'vez' : 'veces'} · {pct(c.corregidas, datos.lineas)}%
                    </span>
                  </div>
                ))}
              </div>
            )}
          </Card>

          <Card className="overflow-hidden">
            <CardHeader titulo="Últimas correcciones" cuenta={`${datos.ultimas.length}`} />
            {datos.ultimas.length === 0 ? (
              <NotaPie>Ninguna corrección en este período.</NotaPie>
            ) : (
              <table className="w-full text-[12.5px]">
                <thead>
                  <tr className="border-b border-line bg-app text-left text-[11px] uppercase tracking-wide text-faint">
                    <th className="px-4 py-2 font-semibold">Renglón del cliente</th>
                    <th className="px-4 py-2 font-semibold">Leyó → quedó</th>
                  </tr>
                </thead>
                <tbody>
                  {datos.ultimas.map((u, i) => (
                    <tr key={i} className="border-b border-line align-top last:border-0">
                      <td className="px-4 py-2">
                        <span className="text-ink">{u.descripcion}</span>
                        <p className="text-[11px] text-faint">
                          {u.fecha}
                          {u.consulta_id && (
                            <>
                              {' · '}
                              <Link to={`/consultas/${u.consulta_id}`} className="text-brand-600 hover:underline">
                                cotización #{u.consulta_id}
                              </Link>
                            </>
                          )}
                        </p>
                      </td>
                      <td className="px-4 py-2">
                        {u.cambios.map((c) => (
                          <p key={c.campo}>
                            <span className="text-muted">{c.campo}:</span> <span className="text-faint line-through">{c.leido}</span>{' '}
                            → <span className="font-semibold text-ink">{c.guardado}</span>
                          </p>
                        ))}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </Card>

          <Card className="overflow-hidden">
            <CardHeader titulo="Lo que aprendió" cuenta={`${datos.aprendidos.length}`} />
            {datos.aprendidos.length === 0 ? (
              <NotaPie>Todavía no aprendió ningún nombre nuevo.</NotaPie>
            ) : (
              <ul className="divide-y divide-line text-[12.5px]">
                {datos.aprendidos.map((a) => (
                  <li
                    key={`${a.que}-${a.alias}`}
                    className={cx('flex flex-wrap items-center gap-2 px-4 py-2', !a.activo && 'opacity-60')}
                  >
                    <span className="font-semibold text-ink">«{a.alias}»</span>
                    <span className="text-muted">es {a.que === 'Material' ? 'el material' : a.que === 'Forma' ? 'la forma' : 'la unidad'}</span>
                    <span className="text-ink">{a.es}</span>
                    {!a.activo && <span className="text-[11px] text-faint">(no se usa)</span>}
                    <span className="ml-auto text-[11px] text-faint">{a.fecha}</span>
                    {a.id !== null && (
                      <button
                        type="button"
                        onClick={() => usar(a.id as number, !a.activo)}
                        className="text-[11.5px] font-semibold text-brand-600 hover:underline"
                      >
                        {a.activo ? 'Dejar de usar' : 'Volver a usar'}
                      </button>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </>
      )}
    </div>
  )
}
