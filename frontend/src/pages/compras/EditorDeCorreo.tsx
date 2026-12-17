import { cx } from '../../components/ui'
import type { Medidas, PedidoProveedor } from '../../lib/compras'

/**
 * El correo al proveedor, editable antes de mandarlo. El sistema lo arma solo
 * (renglones, referencia y lo que se le pide), en milímetros o en pulgadas y
 * pies según a quién va: a Europa en mm, a Estados Unidos en pulgadas
 * (50 mm se pide como 2"). Se puede tocar todo el texto.
 */
export type BorradorDeCorreo = { medidas: Medidas; asunto: string; cuerpo: string; para: string }

export function borradorInicial(p: PedidoProveedor): BorradorDeCorreo {
  return { medidas: p.medidas, para: '', ...p.correo_propuesto[p.medidas] }
}

const SISTEMAS: { valor: Medidas; titulo: string; ejemplo: string }[] = [
  { valor: 'mm', titulo: 'Milímetros', ejemplo: 'Europa y el resto: Ø50 × 1.000 mm' },
  { valor: 'pulgadas', titulo: 'Pulgadas y pies', ejemplo: 'Estados Unidos: Ø2" × 3,3 ft' },
]

export function EditorDeCorreo({
  pedido,
  valor,
  onCambio,
}: {
  pedido: PedidoProveedor
  valor: BorradorDeCorreo
  onCambio: (b: BorradorDeCorreo) => void
}) {
  const campo =
    'w-full rounded-[7px] border border-line-strong bg-white px-3 text-[12.5px] outline-none focus:border-brand focus:ring-4 focus:ring-brand-50'

  return (
    <div className="flex flex-col gap-3">
      <div className="flex flex-col gap-1.5">
        <span className="text-[12px] font-semibold text-muted">Medidas en el correo</span>
        <div className="flex flex-wrap gap-2">
          {SISTEMAS.map((s) => (
            <button
              key={s.valor}
              type="button"
              aria-pressed={valor.medidas === s.valor}
              // Cambiar el sistema rearma el texto con las medidas convertidas.
              onClick={() => onCambio({ ...valor, medidas: s.valor, ...pedido.correo_propuesto[s.valor] })}
              className={cx(
                'flex flex-col items-start rounded-[7px] border px-3 py-1.5 text-left transition-colors',
                valor.medidas === s.valor ? 'border-brand bg-brand-50' : 'border-line-strong hover:bg-app',
              )}
            >
              <span className="text-[12.5px] font-semibold text-ink">{s.titulo}</span>
              <span className="text-[11px] text-muted">{s.ejemplo}</span>
            </button>
          ))}
        </div>
        <p className="text-[11px] text-faint">
          Cambiar las medidas rearma el texto. Las pulgadas van redondeadas a la medida comercial, con los milímetros
          entre paréntesis: revisalas antes de mandar.
        </p>
      </div>

      <div className="flex flex-col gap-1.5">
        <label className="text-[12px] font-semibold text-muted">
          Mail <span className="font-normal text-faint">(opcional: si no, el de su ficha)</span>
        </label>
        <input
          value={valor.para}
          onChange={(e) => onCambio({ ...valor, para: e.target.value })}
          type="email"
          placeholder="ventas@proveedor.com"
          className={cx(campo, 'h-[38px] max-w-sm')}
        />
      </div>

      <div className="flex flex-col gap-1.5">
        <label className="text-[12px] font-semibold text-muted">Asunto</label>
        <input value={valor.asunto} onChange={(e) => onCambio({ ...valor, asunto: e.target.value })} className={cx(campo, 'h-[38px]')} />
      </div>

      <div className="flex flex-col gap-1.5">
        <label className="text-[12px] font-semibold text-muted">
          Texto <span className="font-normal text-faint">(se puede cambiar todo: medidas, normas, aclaraciones)</span>
        </label>
        <textarea
          value={valor.cuerpo}
          onChange={(e) => onCambio({ ...valor, cuerpo: e.target.value })}
          rows={Math.min(18, valor.cuerpo.split('\n').length + 2)}
          className={cx(campo, 'resize-y py-2 font-mono text-[12px]')}
        />
      </div>
    </div>
  )
}
