import {
  LayoutDashboard, BellRing, ShoppingCart, Truck, BookOpen, Users, Boxes, Factory, Bot, Wallet, SlidersHorizontal, ScrollText,
  ArrowLeftRight, ReceiptIndianRupee, Landmark, BarChart3, Mail, MessageCircle, Settings, Calculator, FileText, HandCoins, Package,
  Warehouse, PackageOpen, Gauge, AlarmClock, Percent, Scale, ClipboardCheck, CalendarDays, FileQuestion, AlertTriangle, Award,
} from 'lucide-react'

/** The ERP menu: the sidebar, the header search, the open-page tabs and the shortcuts list all read this. */
export type Item = { to: string; label: string; icon: any; money?: boolean; owner?: boolean; roles?: readonly string[]; badge?: 'needs' }
export type Module = { label: string; icon: any; items: Item[] }
const SALES_ROLES = ['sales', 'manager', 'accountant']
const DISPATCH_ROLES = ['store', 'manager', 'accountant']

export function allowedItem(i: Item, role: string, seesMoney: boolean, isOwner: boolean) {
  const roleAllowed = isOwner || (i.roles ? i.roles.includes(role) : role !== 'sales' && role !== 'qc')
  return roleAllowed && (!i.money || seesMoney) && (!i.owner || isOwner)
}

export const TOP: Item[] = [
  { to: '/', label: 'Dashboard', icon: LayoutDashboard },
  { to: '/needs-you', label: 'Needs you', icon: BellRing, money: true, badge: 'needs' },
]
export const MODULES: Module[] = [
  { label: 'Purchase', icon: ShoppingCart, items: [
    { to: '/purchase/deals', label: 'Deals', icon: ShoppingCart },
    { to: '/purchase/checklist', label: 'Purchase checklist', icon: ClipboardCheck, money: true },
    { to: '/purchase/lorries', label: 'Lorries & documents', icon: Truck, roles: ['manager', 'accountant', 'mill', 'store', 'qc'] },
    { to: '/purchase/qc', label: 'QC queue', icon: ClipboardCheck, roles: ['qc', 'mill', 'manager'] },
    { to: '/purchase/incidents', label: 'Problem Box & Watchlist', icon: AlertTriangle, roles: ['manager', 'mill', 'store', 'qc'] },
    { to: '/purchase/bills', label: 'Purchase bills', icon: FileText, money: true },
    { to: '/purchase/payments', label: 'Supplier payments', icon: HandCoins, money: true },
    { to: '/purchase/suppliers', label: 'Suppliers', icon: Users },
  ] },
  { label: 'Inventory', icon: Boxes, items: [
    { to: '/stock', label: 'Stock summary', icon: Boxes },
    { to: '/inventory/movement', label: 'Stock movement', icon: ArrowLeftRight, money: true },
    { to: '/inventory/items', label: 'Items', icon: Package },
    { to: '/inventory/godowns', label: 'Godowns', icon: Warehouse },
    { to: '/inventory/stock-count', label: 'Stock count', icon: ClipboardCheck },
  ] },
  { label: 'Production', icon: Factory, items: [
    { to: '/milling', label: 'Milling batches', icon: Factory },
    { to: '/production/repack', label: 'Repack', icon: PackageOpen },
    { to: '/production/yield', label: 'Yield standards', icon: Gauge },
  ] },
  { label: 'Sales', icon: ReceiptIndianRupee, items: [
    { to: '/sales/orders', label: 'Orders', icon: ClipboardCheck, roles: ['store', ...SALES_ROLES] },
    { to: '/sales/dispatch', label: 'Dispatch', icon: Truck, roles: DISPATCH_ROLES },
    { to: '/sales', label: 'Invoices', icon: ReceiptIndianRupee, money: true },
    { to: '/sales/dues', label: 'Dues', icon: AlarmClock, money: true },
    { to: '/sales/receipts', label: 'Receipts', icon: HandCoins, money: true },
    { to: '/sales/customers', label: 'Customers', icon: Users, roles: SALES_ROLES },
    { to: '/sales/visits', label: 'Visits', icon: CalendarDays, roles: SALES_ROLES },
  ] },
  { label: 'Accounts', icon: Calculator, items: [
    { to: '/vouchers', label: 'Day Book', icon: BookOpen, money: true },
    { to: '/accounts/expenses', label: 'Expenses', icon: Wallet, money: true },
    { to: '/ledgers', label: 'Ledgers', icon: Users, money: true },
    { to: '/bank', label: 'Bank reconciliation', icon: Landmark, money: true },
  ] },
  { label: 'Reports', icon: BarChart3, items: [
    { to: '/reports', label: 'All reports', icon: BarChart3 },
    { to: '/reports/staff-kpi', label: 'Staff KPI & Batta', icon: Award, roles: ['manager'] },
    { to: '/reports/gstr1', label: 'GST returns', icon: Percent, money: true },
    { to: '/reports/trial-balance', label: 'Trial balance', icon: Scale, money: true },
    { to: '/reports/receivables', label: 'Outstandings', icon: HandCoins, money: true },
  ] },
  { label: 'Settings', icon: Settings, items: [
    { to: '/settings', label: 'All settings', icon: Settings, money: true },
    { to: '/settings/ai', label: 'AI assistant', icon: Bot, owner: true },
    { to: '/settings/rules', label: 'Checks & limits', icon: SlidersHorizontal, money: true },
    { to: '/settings/purchase-rules', label: 'Agent purchase rules', icon: SlidersHorizontal, owner: true },
    { to: '/settings/automations', label: 'Automations', icon: AlarmClock, owner: true },
    { to: '/settings/email', label: 'Email', icon: Mail, owner: true },
    { to: '/settings/whatsapp', label: 'WhatsApp', icon: MessageCircle, owner: true },
    { to: '/settings/import-export', label: 'Import / Export', icon: ArrowLeftRight, money: true },
    { to: '/settings/audit', label: 'Audit log', icon: ScrollText, owner: true },
  ] },
]

/** Tally-style keys: F9 purchase deals, F8 sales invoice, F5 ledgers (payments), F4 lorries, F10 Day Book, Alt+J Kynetropo Agent. */
export const KEYS: Record<string, string> = { F9: '/purchase/deals', F8: '/sales/new', F5: '/ledgers', F4: '/purchase/lorries', F10: '/vouchers' }

/** The page a path belongs to: the longest menu address it starts with. */
export function bestMatch(path: string, urls: string[]): string | null {
  let best: string | null = null
  for (const u of urls) {
    const hit = u === '/' ? path === '/' : path === u || path.startsWith(u + '/')
    if (hit && (!best || u.length > best.length)) best = u
  }
  return best
}


/** Every page the user may open, with its module, in menu order. */
export function pagesFor(role: string, seesMoney: boolean, isOwner: boolean) {
  const ok = (i: Item) => allowedItem(i, role, seesMoney, isOwner)
  return [...TOP.filter(ok).map((i) => ({ ...i, group: 'Home' })),
    ...MODULES.flatMap((m) => m.items.filter(ok).map((i) => ({ ...i, group: m.label })))]
}

const ALL_ITEMS = [...TOP, ...MODULES.flatMap((m) => m.items)]

/** A tab's title: the page's menu name, plus "New" or the record number for pages inside it. */
export function routeTitle(path: string): string {
  const hit = bestMatch(path, ALL_ITEMS.map((i) => i.to))
  const item = ALL_ITEMS.find((i) => i.to === hit)
  if (!item) return path.split('/').filter(Boolean).map((p) => p.replace(/-/g, ' ')).join(' · ') || 'Dashboard'
  const rest = path.slice(item.to === '/' ? 1 : item.to.length).split('/').filter(Boolean)
  if (!rest.length) return item.label
  const last = rest[rest.length - 1]
  return `${item.label} · ${last === 'new' ? 'New' : /^\d+$/.test(last) ? `#${last}` : last.replace(/-/g, ' ')}`
}

export function routeIcon(path: string) {
  const hit = bestMatch(path, ALL_ITEMS.map((i) => i.to))
  return ALL_ITEMS.find((i) => i.to === hit)?.icon ?? FileQuestion
}
