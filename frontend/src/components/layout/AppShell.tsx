import { lazy, Suspense, useEffect, useLayoutEffect, useMemo, useRef, useState, type CSSProperties } from 'react'
import { Link, Outlet, useLocation, useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import {
  LayoutDashboard, BellRing, ShoppingCart, Truck, BookOpen, Users, Boxes, Factory, Bot, Wallet, SlidersHorizontal, ScrollText,
  Sparkles, LogOut, Search, Bell, ArrowLeftRight, ReceiptIndianRupee, Landmark, BarChart3, Mail, MessageCircle, KeyRound, ChevronDown, ChevronRight,
  Maximize2, Minimize2, Settings, Calculator, FileText, HandCoins, Package, Warehouse, PackageOpen, Gauge, AlarmClock, Percent, Scale, ClipboardCheck, CalendarDays,
} from 'lucide-react'
import { ChangePassword } from './ChangePassword'
import { useAuth } from '@/contexts/Auth'
import { api } from '@/lib/api'
import { askAI } from '@/lib/askAI'
import { ago } from '@/lib/format'
import { cn } from '@/lib/utils'
import { Popover, PopoverAnchor, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'
import { UpdateBar } from './UpdateBar'
import { AskBar } from './AskBar'
import { CorrectionFlowProvider } from '@/components/agent/CorrectionFlow'
import { PageLoader, SectionLoader } from '@/components/ui/loader'
import { NavLink } from '@/components/shared/NavLink'
import {
  Sidebar, SidebarContent, SidebarGroup, SidebarGroupContent, SidebarMenu, SidebarMenuButton, SidebarMenuItem, SidebarProvider,
  SidebarTrigger, useSidebar,
} from '@/components/ui/sidebar'
import '@/styles/app-shell.css'
import '@/styles/enterprise.css'
import '@/styles/agent.css'

const AgentPanel = lazy(() => import('@/components/agent/AgentPanel').then((m) => ({ default: m.AgentPanel })))

type Item = { to: string; label: string; icon: any; money?: boolean; owner?: boolean; roles?: readonly string[]; badge?: 'needs' }
type Module = { label: string; icon: any; items: Item[] }
const SALES_ROLES = ['sales', 'manager', 'accountant']
const DISPATCH_ROLES = ['store', 'manager', 'accountant']

function allowedItem(i: Item, role: string, seesMoney: boolean, isOwner: boolean) {
  const roleAllowed = isOwner || (i.roles ? i.roles.includes(role) : role !== 'sales')
  return roleAllowed && (!i.money || seesMoney) && (!i.owner || isOwner)
}

const TOP: Item[] = [
  { to: '/', label: 'Dashboard', icon: LayoutDashboard },
  { to: '/needs-you', label: 'Needs you', icon: BellRing, money: true, badge: 'needs' },
]
const MODULES: Module[] = [
  { label: 'Purchase', icon: ShoppingCart, items: [
    { to: '/purchase/deals', label: 'Deals', icon: ShoppingCart },
    { to: '/purchase/checklist', label: 'Purchase checklist', icon: ClipboardCheck, money: true },
    { to: '/purchase/lorries', label: 'Lorries & documents', icon: Truck },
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
const KEYS: Record<string, string> = { F9: '/purchase/deals', F8: '/sales/new', F5: '/ledgers', F4: '/purchase/lorries', F10: '/vouchers' }

/** The page a path belongs to: the longest menu address it starts with. */
function bestMatch(path: string, urls: string[]): string | null {
  let best: string | null = null
  for (const u of urls) {
    const hit = u === '/' ? path === '/' : path === u || path.startsWith(u + '/')
    if (hit && (!best || u.length > best.length)) best = u
  }
  return best
}

const ACTIVE_ITEM_OVERRIDE = 'data-[active=true]:bg-sidebar-primary data-[active=true]:text-sidebar-primary-foreground data-[active=true]:hover:bg-sidebar-primary data-[active=true]:hover:text-sidebar-primary-foreground data-[active=true]:[&>svg]:text-sidebar-primary-icon data-[active=true]:font-semibold'
const ACTIVE_LINK = 'bg-sidebar-primary text-sidebar-primary-foreground font-semibold hover:bg-sidebar-primary [&>svg]:text-sidebar-primary-icon'
const IDLE_LINK = 'flex items-center gap-3 px-3 py-2.5 rounded-nav font-semibold text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground transition-colors'
const SUB_LINK = 'flex items-center gap-2.5 px-3 py-2 rounded-nav text-sm font-medium text-sidebar-foreground/75 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground transition-colors'
const COLLAPSED_ICON_CELL = 'group-data-[collapsible=icon]:!h-auto group-data-[collapsible=icon]:!w-full group-data-[collapsible=icon]:!flex-col group-data-[collapsible=icon]:!items-center group-data-[collapsible=icon]:!justify-center group-data-[collapsible=icon]:!gap-1 group-data-[collapsible=icon]:!px-1 group-data-[collapsible=icon]:!py-2 group-data-[collapsible=icon]:[&>svg]:!size-5'
const COLLAPSED_LABEL = 'flex-1 group-data-[collapsible=icon]:flex-none group-data-[collapsible=icon]:w-full group-data-[collapsible=icon]:text-center group-data-[collapsible=icon]:text-[10px] group-data-[collapsible=icon]:leading-tight group-data-[collapsible=icon]:line-clamp-1'

function AppSidebar({ needs }: { needs: number | null }) {
  const { me, seesMoney, isOwner } = useAuth()
  const { state, toggleSidebar, isMobile, setOpenMobile } = useSidebar()
  const collapsed = state === 'collapsed'
  const { pathname } = useLocation()
  const role = me?.role ?? ''
  const allowed = (i: Item) => allowedItem(i, role, seesMoney, isOwner)
  const top = TOP.filter(allowed)
  const modules = useMemo(() => MODULES.map((m) => ({ ...m, items: m.items.filter(allowed) })).filter((m) => m.items.length), [role, seesMoney, isOwner]) // eslint-disable-line react-hooks/exhaustive-deps
  const active = bestMatch(pathname, [...top, ...modules.flatMap((m) => m.items)].map((i) => i.to))
  const here = modules.find((m) => m.items.some((i) => i.to === active))?.label ?? null
  const [opened, setOpened] = useState<string | null | undefined>(undefined)
  useEffect(() => { setOpened(undefined) }, [here])
  const openLabel = opened === undefined ? here : opened
  const done = () => { if (isMobile) setOpenMobile(false) }
  // Collapsed rail: the module whose pages show beside it while the mouse rests on it.
  const [flyout, setFlyout] = useState<string | null>(null)
  const timer = useRef<number>(0)
  const hover = (label: string) => { if (!collapsed || isMobile) return; window.clearTimeout(timer.current); timer.current = window.setTimeout(() => setFlyout(label), 60) }
  const leave = () => { window.clearTimeout(timer.current); timer.current = window.setTimeout(() => setFlyout(null), 150) }
  useEffect(() => { setFlyout(null) }, [pathname, collapsed])

  const badge = (i: Item) => i.badge === 'needs' && needs
    ? <span className="ml-auto rounded-full bg-destructive px-1.5 text-[10px] font-semibold leading-4 text-white group-data-[collapsible=icon]:absolute group-data-[collapsible=icon]:right-2 group-data-[collapsible=icon]:top-1">{needs}</span>
    : null

  return (
    <Sidebar collapsible="icon" className="border-r-sidebar-border group-data-[collapsible=icon]:overflow-hidden">
      <button type="button" onClick={toggleSidebar} aria-label={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
        className="flex h-14 w-full shrink-0 items-center gap-2.5 px-3 text-left transition-colors hover:bg-sidebar-accent group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:px-1">
        <span aria-hidden className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-primary text-[13px] font-bold tracking-tight text-primary-foreground">SA</span>
        <span className="flex min-w-0 flex-col leading-tight group-data-[collapsible=icon]:hidden">
          <span className="truncate text-base font-bold tracking-tight text-sidebar-foreground">Shri Amman Dhall Mill</span>
          <span className="mt-0.5 truncate text-xs font-medium text-primary">Theni · FY 2026-27</span>
        </span>
      </button>

      <SidebarContent className="eco-noscrollbar group-data-[collapsible=icon]:!overflow-y-auto">
        <SidebarGroup className="pt-3 group-data-[collapsible=icon]:px-1">
          <SidebarGroupContent>
            <SidebarMenu>
              {top.map((i) => (
                <SidebarMenuItem key={i.to}>
                  <SidebarMenuButton asChild isActive={i.to === active} className={`${ACTIVE_ITEM_OVERRIDE} ${COLLAPSED_ICON_CELL} relative`}>
                    <NavLink to={i.to} end onClick={done} className={IDLE_LINK} activeClassName={ACTIVE_LINK} title={collapsed ? i.label : undefined}>
                      <i.icon className="h-5 w-5 shrink-0" /><span className={COLLAPSED_LABEL}>{i.label}</span>{badge(i)}
                    </NavLink>
                  </SidebarMenuButton>
                </SidebarMenuItem>
              ))}
            </SidebarMenu>
          </SidebarGroupContent>
        </SidebarGroup>
        <div className="mx-3 my-2 h-px bg-sidebar-border" />
        {modules.map((m) => {
          const open = openLabel === m.label
          const press = () => {
            if (collapsed) { setFlyout(null); toggleSidebar(); setOpened(m.label); return }
            setOpened(open ? null : m.label)
          }
          return (
            <SidebarGroup key={m.label} className="py-0 group-data-[collapsible=icon]:px-1">
              {collapsed && !isMobile ? (
                <Popover open={flyout === m.label} onOpenChange={(o) => !o && setFlyout((f) => (f === m.label ? null : f))}>
                  <PopoverAnchor asChild>
                  <button type="button" onClick={press} aria-expanded={collapsed ? undefined : open} onMouseEnter={() => hover(m.label)} onMouseLeave={leave}
                    className={cn('flex w-full items-center gap-3 rounded-nav px-3 py-2.5 text-left text-[15px] font-bold text-sidebar-foreground transition-colors hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                      'group-data-[collapsible=icon]:flex-col group-data-[collapsible=icon]:gap-1 group-data-[collapsible=icon]:px-1 group-data-[collapsible=icon]:py-2',
                      collapsed ? (m.label === here || flyout === m.label) && 'bg-sidebar-accent text-sidebar-primary' : open && 'text-sidebar-primary')}>
                    <span className="hidden h-8 w-8 shrink-0 place-items-center group-data-[collapsible=icon]:grid"><m.icon className="h-[18px] w-[18px]" /></span>
                    <span className={COLLAPSED_LABEL}>{m.label}</span>
                    <ChevronDown aria-hidden className={cn('ml-auto h-4 w-4 shrink-0 text-sidebar-muted transition-transform group-data-[collapsible=icon]:hidden', open && 'rotate-180')} />
                  </button>
                  </PopoverAnchor>
                  {/* Collapsed rail: resting the mouse on a module shows its pages beside the rail. */}
                  <PopoverContent side="right" align="start" sideOffset={10} collisionPadding={12} onMouseEnter={() => hover(m.label)} onMouseLeave={leave}
                    onOpenAutoFocus={(e) => e.preventDefault()} className="w-60 rounded-xl p-2">
                    <div className="px-2.5 pb-1.5 pt-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{m.label}</div>
                    <nav aria-label={m.label} className="flex flex-col gap-0.5">
                      {m.items.map((i) => (
                        <Link key={i.to} to={i.to} onClick={() => setFlyout(null)} aria-current={i.to === active ? 'page' : undefined}
                          className={cn('flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm font-medium transition-colors',
                            i.to === active ? 'bg-sidebar-primary font-semibold text-sidebar-primary-foreground' : 'text-foreground/80 hover:bg-muted hover:text-foreground')}>
                          <i.icon className="h-4 w-4 shrink-0" /><span className="truncate">{i.label}</span>
                        </Link>
                      ))}
                    </nav>
                  </PopoverContent>
                </Popover>
              ) : (
                <button type="button" onClick={press} aria-expanded={collapsed ? undefined : open} 
                  className={cn('flex w-full items-center gap-3 rounded-nav px-3 py-2.5 text-left text-[15px] font-bold text-sidebar-foreground transition-colors hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                    'group-data-[collapsible=icon]:flex-col group-data-[collapsible=icon]:gap-1 group-data-[collapsible=icon]:px-1 group-data-[collapsible=icon]:py-2',
                    collapsed ? m.label === here && 'bg-sidebar-accent text-sidebar-primary' : open && 'text-sidebar-primary')}>
                  <span className="hidden h-8 w-8 shrink-0 place-items-center group-data-[collapsible=icon]:grid"><m.icon className="h-[18px] w-[18px]" /></span>
                  <span className={COLLAPSED_LABEL}>{m.label}</span>
                  <ChevronDown aria-hidden className={cn('ml-auto h-4 w-4 shrink-0 text-sidebar-muted transition-transform group-data-[collapsible=icon]:hidden', open && 'rotate-180')} />
                </button>
              )}
              {open && !collapsed && (
                <SidebarGroupContent>
                  <SidebarMenu className="mb-1 ml-4 mr-2 w-auto gap-0.5 border-l border-sidebar-border pl-2">
                    {m.items.map((i) => (
                      <SidebarMenuItem key={i.to}>
                        <SidebarMenuButton asChild isActive={i.to === active} className={ACTIVE_ITEM_OVERRIDE}>
                          <NavLink to={i.to} end onClick={done} className={SUB_LINK} activeClassName={ACTIVE_LINK}>
                            <i.icon className="h-4 w-4 shrink-0" /><span className="flex-1 truncate">{i.label}</span>
                          </NavLink>
                        </SidebarMenuButton>
                      </SidebarMenuItem>
                    ))}
                  </SidebarMenu>
                </SidebarGroupContent>
              )}
            </SidebarGroup>
          )
        })}
      </SidebarContent>
    </Sidebar>
  )
}

function TopNavbar({ notes, aiOpen, onToggleAi }: { notes: any[]; aiOpen: boolean; onToggleAi: () => void }) {
  const { me, logout } = useAuth()
  const [full, setFull] = useState(false)
  const [account, setAccount] = useState(false)
  const [pwOpen, setPwOpen] = useState(false)
  const unread = notes.filter((n) => !n.read_at).length
  useEffect(() => {
    const f = () => setFull(!!document.fullscreenElement)
    document.addEventListener('fullscreenchange', f)
    return () => document.removeEventListener('fullscreenchange', f)
  }, [])
  const toggleFull = () => { if (!document.fullscreenElement) document.documentElement.requestFullscreen().catch(() => {}); else void document.exitFullscreen() }
  const initials = ((me?.name ?? '').replace(/[^\p{L}\s]/gu, ' ').trim().split(/\s+/).filter(Boolean).map((p) => p[0]).join('').slice(0, 2) || '?').toUpperCase()

  const { pathname } = useLocation()
  const { seesMoney, isOwner } = useAuth()
  const crumb = useMemo(() => {
    const items = [...TOP, ...MODULES.flatMap((m) => m.items)].filter((i) => allowedItem(i, me?.role ?? '', seesMoney, isOwner))
    const hit = bestMatch(pathname, items.map((i) => i.to))
    const mod = MODULES.find((m) => m.items.some((i) => i.to === hit))
    const page = items.find((i) => i.to === hit)
    return { mod, page }
  }, [pathname, me?.role, seesMoney, isOwner])
  const iconBtn = 'relative grid h-9 w-9 place-items-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground'
  const tip = (label: string, node: React.ReactNode) => (
    <Tooltip><TooltipTrigger asChild>{node}</TooltipTrigger><TooltipContent side="bottom">{label}</TooltipContent></Tooltip>
  )

  return (
    <header className="shrink-0 border-b bg-card shadow-sm">
      <div className="flex h-14 items-center justify-between gap-2 bg-gradient-to-r from-primary/[0.09] via-primary/[0.03] to-transparent px-3 md:px-6">
        <div className="flex min-w-0 items-center gap-2">
          <SidebarTrigger className="shrink-0 lg:hidden" />
          {/* Where you are, as plain text: module › page. */}
          <nav aria-label="Breadcrumb" className="flex min-w-0 items-center gap-1.5 text-sm">
            {crumb.mod && <><crumb.mod.icon className="h-4 w-4 shrink-0 text-primary" /><span className="hidden truncate font-medium text-muted-foreground sm:inline">{crumb.mod.label}</span><ChevronRight className="hidden h-3.5 w-3.5 shrink-0 text-muted-foreground sm:block" /></>}
            {!crumb.mod && crumb.page && <crumb.page.icon className="h-4 w-4 shrink-0 text-primary" />}
            <span className="truncate font-semibold text-foreground">{crumb.page?.label ?? ''}</span>
          </nav>
        </div>
        <div className="flex shrink-0 items-center gap-0.5 md:gap-1">
          {me?.role !== 'sales' && tip('Search: a lorry, Ref, party or anything (Alt J)',
            <button type="button" aria-label="Search everything" onClick={() => askAI()} className={iconBtn}><Search className="h-5 w-5" /></button>)}
          <Popover>
            <Tooltip><TooltipTrigger asChild>
              <PopoverTrigger asChild>
                <button className={iconBtn} aria-label="Notifications">
                  <Bell className="h-5 w-5" />{unread > 0 && <span className="absolute right-0.5 top-0.5 grid h-4 min-w-4 place-items-center rounded-full bg-destructive px-1 text-[10px] font-semibold text-white">{unread}</span>}
                </button>
              </PopoverTrigger>
            </TooltipTrigger><TooltipContent side="bottom">Notifications</TooltipContent></Tooltip>
            <PopoverContent align="end" className="w-80 p-0">
              <div className="border-b px-3 py-2 text-sm font-semibold">Notifications</div>
              <ul className="max-h-80 divide-y overflow-y-auto">
                {notes.length === 0 && <li className="px-3 py-4 text-sm text-muted-foreground">Nothing new.</li>}
                {notes.map((n) => (
                  <li key={n.id} className="px-3 py-2">
                    <div className="text-[13px] font-medium">{n.title}</div>
                    {n.body && <div className="whitespace-pre-line text-xs text-muted-foreground">{n.body}</div>}
                    <div className="mt-1 flex items-center gap-3 text-xs">
                      <span className="text-muted-foreground">{ago(n.created_at)}</span>
                      {n.link && <Link to={n.link} className="font-medium text-primary hover:underline">Open</Link>}
                      {n.kind === 'customer_follow_ups' && <button className="font-medium text-primary hover:underline" onClick={async () => {
                        try {
                          await navigator.clipboard.writeText(n.body.split('\n\n').slice(1).join('\n\n'))
                          toast.success('Reminder copied')
                        } catch { toast.error('Select the reminder text and copy it.') }
                      }}>Copy reminder</button>}
                    </div>
                  </li>
                ))}
              </ul>
            </PopoverContent>
          </Popover>
          {tip(full ? 'Exit fullscreen' : 'Fullscreen',
            <button type="button" onClick={toggleFull} aria-label={full ? 'Exit fullscreen' : 'Enter fullscreen'} className={cn(iconBtn, 'hidden sm:grid')}>
              {full ? <Minimize2 className="h-5 w-5" /> : <Maximize2 className="h-5 w-5" />}
            </button>)}
          {me?.role !== 'sales' && tip(aiOpen ? 'Close Kynetropo Agent (Alt J)' : 'Kynetropo Agent (Alt J)',
            <button type="button" onClick={onToggleAi} aria-label="Kynetropo Agent" aria-pressed={aiOpen} className={cn(iconBtn, aiOpen && 'bg-primary/10 text-primary')}>
              <Sparkles className="h-5 w-5" />
            </button>)}
          <div className="hidden h-6 w-px shrink-0 bg-border md:block" />
          <Popover open={account} onOpenChange={setAccount}>
            <PopoverTrigger asChild>
              <button type="button" aria-label={`Account — signed in as ${me?.name ?? ''}`} className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand-ink text-xs font-semibold uppercase text-brand-ink-foreground transition-opacity hover:opacity-90">{initials}</button>
            </PopoverTrigger>
            <PopoverContent align="end" className="w-64 p-0">
              <div className="border-b p-3">
                <p className="truncate text-sm font-medium">{me?.name || 'Signed in'}</p>
                {me?.login && <p className="mt-0.5 truncate text-xs text-muted-foreground">{me.login}</p>}
                {me?.role && <span className="mt-2 inline-block rounded-full bg-primary/10 px-2 py-0.5 text-xs font-medium capitalize text-primary">{me.role.replace('_', ' ')}</span>}
              </div>
              <button type="button" onClick={() => { setAccount(false); setPwOpen(true) }} className="flex w-full items-center gap-2 border-b px-3 py-2.5 text-sm transition-colors hover:bg-muted">
                <KeyRound className="h-4 w-4 text-muted-foreground" /> Change password
              </button>
              <button type="button" onClick={() => { setAccount(false); logout() }} className="flex w-full items-center gap-2 px-3 py-2.5 text-sm text-destructive transition-colors hover:bg-destructive/10">
                <LogOut className="h-4 w-4" /> Sign out
              </button>
            </PopoverContent>
          </Popover>
          {pwOpen && <ChangePassword onClose={() => setPwOpen(false)} />}
        </div>
      </div>
    </header>
  )
}

export function AppShell() {
  return <CorrectionFlowProvider><ShellContents /></CorrectionFlowProvider>
}

function ShellContents() {
  const { me, seesMoney } = useAuth()
  const fieldSales = me?.role === 'sales'
  const nav = useNavigate()
  const loc = useLocation()
  // ?ai=1 (the installed app's "Ask Kynetropo Agent" shortcut) always opens the panel.
  const [agent, setAgent] = useState<'idle' | 'open' | 'closed'>(() => {
    const open = new URLSearchParams(window.location.search).has('ai') || (localStorage.getItem('amman_ai_open') !== '0' && window.innerWidth >= 1280)
    return open ? 'open' : 'idle'
  })
  const aiOpen = agent === 'open'
  const [aiFull, setAiFull] = useState(false)
  const [question, setQuestion] = useState<{ text: string } | null>(null)
  const [needs, setNeeds] = useState<number | null>(null)
  const [notes, setNotes] = useState<any[]>([])
  const mainRef = useRef<HTMLElement>(null)

  // The enterprise look (styles/enterprise.css) is for the signed-in ERP only; the sign-in page keeps its own.
  useEffect(() => { document.documentElement.dataset.ui = 'enterprise'; return () => { delete document.documentElement.dataset.ui } }, [])
  // <main> is the one scroller: a new page opens at its top.
  useLayoutEffect(() => { if (mainRef.current) mainRef.current.scrollTop = 0 }, [loc.pathname])
  useEffect(() => { if (!fieldSales) localStorage.setItem('amman_ai_open', aiOpen ? '1' : '0') }, [aiOpen, fieldSales])
  useEffect(() => {
    if (seesMoney) api<any>('/exceptions').then((r) => setNeeds(r.count)).catch(() => {})
    api<any[]>('/notifications').then(setNotes).catch(() => {})
  }, [seesMoney, loc.pathname])
  useEffect(() => {
    if (fieldSales) return
    const h = (e: KeyboardEvent) => {
      if (e.altKey && e.key.toLowerCase() === 'j') { e.preventDefault(); setAgent((state) => state === 'open' ? 'closed' : 'open'); return }
      const t = e.target as HTMLElement
      if (t && ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName)) return
      if (KEYS[e.key] && (seesMoney || e.key === 'F9' || e.key === 'F4')) { e.preventDefault(); nav(KEYS[e.key]) }
    }
    const ask = (e: Event) => {
      setAgent('open')
      const text = (e as CustomEvent<{ text?: string }>).detail?.text
      if (text) setQuestion({ text })
    }
    window.addEventListener('keydown', h); window.addEventListener('amman-ai', ask)
    return () => { window.removeEventListener('keydown', h); window.removeEventListener('amman-ai', ask) }
  }, [nav, fieldSales, seesMoney])

  return (
    // 5.25rem collapsed rail so each module keeps a readable label under its glyph; <main> is the only scroller.
    <SidebarProvider style={{ '--sidebar-width-icon': '5.25rem' } as CSSProperties} className="h-svh overflow-hidden">
      <div className="flex h-full w-full overflow-hidden">
        <AppSidebar needs={needs} />
        <div className="flex min-w-0 flex-1 flex-col">
          <TopNavbar notes={notes} aiOpen={!fieldSales && aiOpen} onToggleAi={() => setAgent((state) => state === 'open' ? 'closed' : 'open')} />
          <main ref={mainRef} className={cn('flex-1 overflow-auto p-4 md:p-6', !fieldSales && !aiOpen && 'pb-24 md:pb-24')}><Suspense fallback={<PageLoader />}><Outlet /></Suspense></main>
        </div>
        {!fieldSales && !aiOpen && <AskBar onOpen={() => setAgent('open')} onAsk={askAI} />}
        <UpdateBar path={loc.pathname} />
        {!fieldSales && agent !== 'idle' && (
          <Suspense fallback={aiOpen && (
            <aside className="hidden w-[420px] shrink-0 border-l bg-background md:block">
              <SectionLoader label="Opening Kynetropo Agent" />
            </aside>
          )}>
            <AgentPanel open={aiOpen} question={question} full={aiFull}
              onClose={() => { setAgent('closed'); setAiFull(false) }} onToggleFull={() => setAiFull((f) => !f)} />
          </Suspense>
        )}
      </div>
    </SidebarProvider>
  )
}
