import { useEffect, useMemo, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { AnimatePresence, motion } from 'motion/react'
import { Building2, CornerDownLeft, Search } from 'lucide-react'
import { NAV_ROUTES, bloqueada } from '../data/navigation'
import { buscarEmpresas, useDebounce, useUltimasVistas } from '../lib/indice'
import type { EmpresaVista } from '../lib/indice'
import { Chip } from './ui'

/* ---------------------------------------------------------------------------
   Ir a cualquier lado escribiendo, sin recorrer el menú.

   El menú tiene ocho secciones y cincuenta entradas: encontrar "Formas y
   fórmulas" es bajar, abrir Configuración y leer. Acá se escribe "form" y se
   entra con Enter.

   Se busca por el nombre de la entrada Y por el de su sección, así que "cotiz"
   trae todo lo de Cotizaciones aunque la palabra no esté en cada etiqueta.

   LAS EMPRESAS SE LE PIDEN AL SERVIDOR. Antes se buscaban entre las últimas
   que ese navegador había abierto, que son seis: Roberto escribía "ypf" y no
   aparecía nada porque la había cargado Ricardo, en otra máquina. Parecía un
   problema de permisos y era que la búsqueda nunca salía del navegador.

   LAS EMPRESAS DADAS DE BAJA TAMBIÉN APARECEN, AL FINAL Y EN ROJO. Antes
   desaparecían: Roberto daba de baja una empresa, la buscaba arriba y no
   estaba, como si se hubiera borrado. Se piden aparte (las activas por un
   lado y las dadas de baja por otro) para que salgan siempre, aunque haya
   muchas activas que coincidan: primero las activas, al final las inactivas.
--------------------------------------------------------------------------- */

/** Una empresa de la lista: las que se dieron de baja se ven, pero marcadas. */
type EmpresaDePaleta = EmpresaVista & { activa: boolean }

/** Las pantallas a las que se puede ir (en local, sin las que están en construcción). */
const RUTAS = NAV_ROUTES.filter((r) => !bloqueada(r.to))

/** Sin acentos y en minúscula: "fórmulas" tiene que encontrarse con "formulas". */
function plano(t: string): string {
  return t.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
}

export default function PaletaRapida({
  abierta,
  onCerrar,
}: {
  abierta: boolean
  onCerrar: () => void
}) {
  const navigate = useNavigate()
  const [texto, setTexto] = useState('')
  const [activo, setActivo] = useState(0)
  const campo = useRef<HTMLInputElement>(null)
  // Las últimas que abrió, con su estado de hoy: se vuelve a preguntar cada vez que se abre la paleta.
  const ultimas = useUltimasVistas(abierta)

  const resultados = useMemo(() => {
    const q = plano(texto.trim())

    if (!q) return RUTAS.slice(0, 8)

    // También en la ayuda: con los nombres nuevos, "formula" o "listas"
    // tienen que seguir encontrando su pantalla.
    return RUTAS.filter((d) => plano(`${d.parent ?? ''} ${d.label} ${d.ayuda ?? ''} ${d.to}`).includes(q)).slice(0, 8)
  }, [texto])

  /*
    Con el campo vacío, las últimas que abrió: es lo que uno busca casi
    siempre y no cuesta un viaje al servidor. Con texto, las 968.
  */
  const [encontradas, setEncontradas] = useState<EmpresaDePaleta[]>([])
  const buscado = useDebounce(texto.trim(), 250)

  useEffect(() => {
    if (buscado.length < 2) {
      setEncontradas([])

      return
    }

    let vigente = true

    const aLaLista = (activa: boolean) => (e: { id: number; nombre: string }): EmpresaDePaleta => ({
      id: e.id,
      nombre: e.nombre,
      relaciones: [],
      localidad: null,
      activa,
    })

    Promise.all([
      buscarEmpresas({ buscar: buscado }),
      // Las dadas de baja van aparte: si esta consulta falla, las activas se muestran igual.
      buscarEmpresas({ buscar: buscado, inactivas: true }).catch(() => null),
    ])
      .then(([activas, dadasDeBaja]) => {
        if (!vigente) return

        // Seis activas y, al final, hasta tres dadas de baja.
        setEncontradas([
          ...activas.data.slice(0, 6).map(aLaLista(true)),
          ...(dadasDeBaja?.data ?? []).slice(0, 3).map(aLaLista(false)),
        ])
      })
      // Que falle la búsqueda no puede trabar la paleta: queda el menú.
      .catch(() => vigente && setEncontradas([]))

    return () => {
      vigente = false
    }
  }, [buscado])

  const empresas = useMemo<EmpresaDePaleta[]>(() => {
    if (texto.trim()) return encontradas

    // Hasta cuatro activas y, al final, hasta dos dadas de baja (las que no se sabe cómo están cuentan como activas).
    const conEstado = ultimas.map((e) => ({ ...e, activa: e.activa !== false }))

    return [...conEstado.filter((e) => e.activa).slice(0, 4), ...conEstado.filter((e) => !e.activa).slice(0, 2)]
  }, [texto, encontradas, ultimas])

  function ir(item: { to: string }) {
    navigate(item.to)
    onCerrar()
  }

  const todo = useMemo(
    () => [
      ...empresas.map((e) => ({
        tipo: 'empresa' as const,
        label: e.nombre,
        to: `/empresas/${e.id}`,
        activa: e.activa,
        // "visitada" sólo si es de las últimas que abrió esta persona (campo
        // vacío). Lo que devuelve la búsqueda no es "visitado": Roberto veía
        // "visitada" en empresas que nunca había abierto.
        reciente: !texto.trim(),
      })),
      ...resultados.map((d) => ({
        tipo: 'menu' as const,
        label: d.label,
        seccion: d.parent ?? '',
        to: d.to,
      })),
    ],
    [empresas, resultados, texto],
  )

  useEffect(() => {
    if (abierta) {
      setTexto('')
      setActivo(0)
      // El foco va después del montaje, si no el input todavía no existe.
      requestAnimationFrame(() => campo.current?.focus())
    }
  }, [abierta])

  useEffect(() => setActivo(0), [texto])

  function teclas(e: React.KeyboardEvent) {
    if (e.key === 'Escape') return onCerrar()

    if (e.key === 'ArrowDown') {
      e.preventDefault()

      return setActivo((i) => (todo.length ? (i + 1) % todo.length : 0))
    }

    if (e.key === 'ArrowUp') {
      e.preventDefault()

      return setActivo((i) => (todo.length ? (i - 1 + todo.length) % todo.length : 0))
    }

    if (e.key === 'Enter' && todo[activo]) {
      e.preventDefault()
      ir(todo[activo])
    }
  }

  return (
    <AnimatePresence>
      {abierta && (
        <motion.div
          initial={{ opacity: 0 }}
          animate={{ opacity: 1 }}
          exit={{ opacity: 0 }}
          transition={{ duration: 0.12 }}
          onClick={onCerrar}
          className="fixed inset-0 z-[60] flex items-start justify-center bg-black/25 px-4 pt-[12vh]"
        >
          <motion.div
            initial={{ opacity: 0, y: -10, scale: 0.98 }}
            animate={{ opacity: 1, y: 0, scale: 1 }}
            exit={{ opacity: 0, y: -10, scale: 0.98 }}
            transition={{ duration: 0.14 }}
            onClick={(e) => e.stopPropagation()}
            role="dialog"
            aria-label="Ir a"
            className="w-full max-w-[560px] overflow-hidden rounded-[14px] border border-line bg-white shadow-2xl"
          >
            <label className="flex items-center gap-2.5 border-b border-line px-4 py-3">
              <Search size={17} strokeWidth={2} className="shrink-0 text-faint" />
              <input
                ref={campo}
                value={texto}
                onChange={(e) => setTexto(e.target.value)}
                onKeyDown={teclas}
                placeholder="Ir a una pantalla o a una empresa…"
                className="w-full min-w-0 bg-transparent text-[14px] text-ink placeholder:text-faint focus:outline-none"
              />
              <kbd className="shrink-0 rounded-md border border-line bg-app px-1.5 py-0.5 text-[10.5px] text-faint">
                esc
              </kbd>
            </label>

            {todo.length === 0 ? (
              <p className="px-4 py-8 text-center text-[13px] text-muted">
                Nada con “{texto}”.
              </p>
            ) : (
              <div className="max-h-[360px] overflow-y-auto py-1.5">
                {todo.map((item, i) => (
                  <button
                    key={`${item.tipo}-${item.to}-${i}`}
                    type="button"
                    onMouseEnter={() => setActivo(i)}
                    onClick={() => ir(item)}
                    className={`flex w-full items-center gap-2.5 px-4 py-2 text-left transition-colors ${
                      i === activo ? 'bg-brand-50' : 'hover:bg-app'
                    }`}
                  >
                    {item.tipo === 'empresa' && (
                      <Building2 size={14} strokeWidth={2} className="shrink-0 text-brand-600" />
                    )}

                    <span
                      className={`min-w-0 flex-1 truncate text-[13.5px] ${
                        item.tipo === 'empresa' && !item.activa ? 'text-[#b91c1c]' : 'text-ink'
                      }`}
                    >
                      {item.label}
                    </span>

                    {item.tipo === 'empresa' && !item.activa && <Chip tono="rojo">Inactiva</Chip>}

                    {item.tipo === 'menu' && item.seccion && (
                      <span className="shrink-0 text-[11.5px] text-faint">{item.seccion}</span>
                    )}
                    {item.tipo === 'empresa' && item.reciente && (
                      <span className="shrink-0 text-[11.5px] text-faint">visitada</span>
                    )}

                    {i === activo && (
                      <CornerDownLeft size={13} strokeWidth={2} className="shrink-0 text-brand-600" />
                    )}
                  </button>
                ))}
              </div>
            )}
          </motion.div>
        </motion.div>
      )}
    </AnimatePresence>
  )
}
