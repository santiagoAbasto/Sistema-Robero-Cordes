import {
  LayoutGrid,
  Briefcase,
  Package,
  FileText,
  ShoppingCart,
  Boxes,
  Mail,
  Upload,
  Search,
  History,
  BarChart3,
  SlidersHorizontal,
} from 'lucide-react'
import type { NavNode } from '../types'

/**
 * Sidebar tree — mirrors the CORDES Figma. Top-level entries with `children`
 * render as expandable groups; entries with `to` are direct links.
 */
export const NAVIGATION: NavNode[] = [
  { key: 'dashboard', label: 'Dashboard', icon: LayoutGrid, to: '/dashboard' },
  // Reemplaza a los cuatro buscadores de Empresas: Cons./Modif. Registros, Busq. Registros p/Cond., Consultas por fecha y Busq. Consultas p/Cond.
  { key: 'buscador', label: 'Buscador', icon: Search, to: '/buscador', badge: 'IA' },
  // Antecedentes: se pega el pedido del cliente y muestra si ya se cotizo algo parecido.
  { key: 'antecedentes', label: 'Antecedentes', icon: History, to: '/antecedentes', badge: 'IA' },
  {
    key: 'empresas',
    label: 'Empresas',
    icon: Briefcase,
    children: [
      // Los nombres son los mismos del Indice Telefonico que ya usan.
      { key: 'indice', label: 'Indice Telefonico', to: '/empresas' },
      { key: 'imprimir', label: 'Imprimir Indice / Cons.', to: '/imprimir' },
    ],
  },
  {
    key: 'materiales',
    label: 'Materiales',
    icon: Package,
    children: [
      { key: 'catalogo', label: 'Catálogo', to: '/materiales' },
      { key: 'familias', label: 'Familias', to: '/materiales/familias' },
      { key: 'formas', label: 'Formas', to: '/materiales/formas' },
    ],
  },
  {
    key: 'cotizaciones',
    label: 'Cotizaciones',
    icon: FileText,
    children: [
      { key: 'seguimiento', label: 'Vencimientos y seguimiento', to: '/cotizaciones/seguimiento' },
      { key: 'cot_cli', label: 'A clientes', to: '/cotizaciones/clientes' },
      { key: 'cot_prov', label: 'De proveedores', to: '/cotizaciones/proveedores' },
      { key: 'buscar', label: 'Buscar material', to: '/cotizaciones/buscar' },
      { key: 'requerimiento', label: 'Requerimiento', to: '/cotizaciones/requerimiento' },
      { key: 'despiece', label: 'Despiece', to: '/cotizaciones/despiece' },
      { key: 'mezcla', label: 'Mezcla x cont.', to: '/cotizaciones/mezcla' },
      { key: 'comparativa', label: 'Comparativa', to: '/cotizaciones/comparativa' },
      { key: 'comparador', label: 'Comparador', to: '/cotizaciones/comparador' },
      { key: 'costeo', label: 'Costeo', to: '/cotizaciones/costeo' },
      { key: 'variantes', label: 'Variantes', to: '/cotizaciones/variantes' },
    ],
  },
  {
    key: 'compras',
    label: 'Compras',
    icon: ShoppingCart,
    children: [
      { key: 'rfq', label: 'Pedidos a proveedores', to: '/compras/pedidos' },
      { key: 'ordenes', label: 'Órdenes de compra', to: '/compras/ordenes' },
      { key: 'seguimiento', label: 'Seguimiento OC', to: '/compras/seguimiento' },
      { key: 'pagar', label: 'A pagar', to: '/compras/pagar' },
      { key: 'facturas', label: 'Facturas y remitos', to: '/compras/facturas' },
    ],
  },
  {
    key: 'stock',
    label: 'Stock',
    icon: Boxes,
    children: [
      { key: 'existencias', label: 'Existencias', to: '/stock' },
      { key: 'transito', label: 'En tránsito', to: '/stock/transito' },
      { key: 'produccion', label: 'Producción', to: '/stock/produccion' },
      { key: 'movimientos', label: 'Movimientos', to: '/stock/movimientos' },
    ],
  },
  {
    key: 'correos',
    label: 'Correos',
    icon: Mail,
    children: [
      { key: 'bandeja', label: 'Bandeja inteligente', to: '/correos/bandeja' },
      { key: 'cuentas', label: 'Cuentas conectadas', to: '/correos/cuentas' },
      { key: 'adjuntos', label: 'Adjuntos', to: '/correos/adjuntos' },
    ],
  },
  {
    key: 'importaciones',
    label: 'Importaciones',
    icon: Upload,
    children: [
      { key: 'importar', label: 'Importar Excel', to: '/importaciones/importar' },
      { key: 'historial', label: 'Historial', to: '/importaciones/historial' },
    ],
  },
  { key: 'reportes', label: 'Reportes', icon: BarChart3, to: '/reportes' },
  {
    key: 'config',
    label: 'Configuración',
    icon: SlidersHorizontal,
    /*
      Los nombres dicen qué hay adentro (14-10-2026): "Listas" o "Formas y
      formulas" no le decían nada al equipo. Primero lo que se toca al
      cotizar, después la gente y la empresa, al final la importación.
    */
    children: [
      {
        key: 'condiciones',
        label: 'Condiciones de cotización',
        to: '/config/condiciones',
        ayuda: 'Los párrafos de Importación, Stock y Reventa que salen al pie de la cotización',
      },
      {
        key: 'condiciones_ficha',
        label: 'Condiciones de la ficha',
        to: '/config/condiciones-de-la-ficha',
        ayuda: 'La lista de condiciones de trabajo (tipo de pago, flete…) que se eligen en la ficha de cada empresa',
      },
      {
        key: 'listas',
        label: 'Características y motivos',
        to: '/config/listas',
        ayuda: 'Lo que se elige al cotizar: características, motivos de cambio y de "no se cotiza"',
      },
      {
        key: 'formas',
        label: 'Formas y cálculo de peso',
        to: '/config/formas',
        ayuda: 'Qué medidas pide cada forma y con qué fórmula se calcula el peso. Se baja y se sube en Excel',
      },
      {
        key: 'envios',
        label: 'Envío de cotizaciones',
        to: '/config/envios',
        ayuda: 'El texto que acompaña la hoja por WhatsApp y por correo, y la casilla desde la que sale el correo',
      },
      {
        key: 'usuarios',
        label: 'Usuarios y permisos',
        to: '/config/usuarios',
        ayuda: 'Quién entra al sistema y qué puede ver cada uno',
      },
      {
        key: 'empresa',
        label: 'Datos de nuestra empresa',
        to: '/config/empresa',
        ayuda: 'Los datos de Roberto Cordes S.A. que salen en las cotizaciones',
      },
      {
        key: 'config_ia',
        label: 'Lectura con IA',
        to: '/config/ia',
        ayuda: 'Cómo viene leyendo los pedidos y qué aprendió de lo corregido a mano',
      },
      {
        key: 'migracion',
        label: 'Importar sistema anterior',
        to: '/config/migracion',
        ayuda: 'Trae las empresas, las cotizaciones y los materiales del Access',
      },
      // TEMPORAL: para revisar la carga. Se saca cuando CORDES dé el visto bueno.
      {
        key: 'antes_y_ahora',
        label: 'Revisar lo importado',
        to: '/config/antes-y-ahora',
        ayuda: 'Cada ficha del sistema anterior al lado de cómo quedó en este',
      },
    ],
  },
]

/** Las que ya están hechas: el resto sigue mostrando el placeholder. */
export const HECHAS = [
  '/antecedentes',
  '/buscador',
  '/compras/facturas',
  '/compras/ordenes',
  '/compras/pedidos',
  '/cotizaciones/buscar',
  '/cotizaciones/clientes',
  '/config/antes-y-ahora',
  '/config/condiciones',
  '/config/condiciones-de-la-ficha',
  '/config/envios',
  '/config/formas',
  '/config/ia',
  '/config/listas',
  '/config/migracion',
  '/config/usuarios',
  '/cotizaciones/seguimiento',
  '/dashboard',
  '/empresas',
  '/empresas/nueva',
  '/imprimir',
  '/reportes',
]

/**
 * En local (npm run dev) lo que está en construcción se ve en gris y no se
 * puede abrir: muestra todo el alcance sin entrar a pantallas vacías. En la VM
 * (build de producción) sigue como siempre, con la página "en construcción".
 */
export function bloqueada(to: string | undefined): boolean {
  return import.meta.env.DEV && !!to && !HECHAS.includes(to)
}

/** Flattened list of every routable leaf, used to register routes. */
export const NAV_ROUTES: { to: string; label: string; parent?: string; ayuda?: string }[] = NAVIGATION.flatMap(
  (node) => {
    if (node.children) {
      return node.children.map((c) => ({ to: c.to, label: c.label, parent: node.label, ayuda: c.ayuda }))
    }
    return node.to ? [{ to: node.to, label: node.label }] : []
  },
)
