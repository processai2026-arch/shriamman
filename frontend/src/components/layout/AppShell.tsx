import { lazy, Suspense, useEffect, useLayoutEffect, useMemo, useRef, useState, type CSSProperties } from 'react'
import { Link, Outlet, useLocation, useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { Sparkles, LogOut, Bell, KeyRound, ChevronDown, Maximize2, Minimize2, Settings, MonitorDown, Headset, Keyboard } from 'lucide-react'
import { TOP, MODULES, KEYS, allowedItem, bestMatch, type Item } from './nav'
import { GlobalSearch } from './GlobalSearch'
import { WorkspaceTabs } from './WorkspaceTabs'
import { ShortcutsDialog } from './ShortcutsDialog'
import { useInstallApp } from '@/lib/installApp'
import { VoiceOrb } from '@/components/agent/VoiceOrb'
import { MillLogo } from './MillLogo'
import { ChangePassword } from './ChangePassword'
import { useAuth } from '@/contexts/Auth'
import { api } from '@/lib/api'
import { askAI } from '@/lib/askAI'
import { setFullErpMode } from '@/lib/mobile'
import { ago } from '@/lib/format'
import { cn } from '@/lib/utils'
import { Popover, PopoverAnchor, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'
import { UpdateBar } from './UpdateBar'
import { AskBar } from './AskBar'
import { CorrectionFlowProvider, useCorrectionFlow } from '@/components/agent/CorrectionFlow'
import { useNewVersionNotice } from '@/lib/useNewVersionNotice'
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
        <MillLogo size={36} />
        <span className="min-w-0 truncate text-base font-bold leading-tight tracking-tight text-sidebar-foreground group-data-[collapsible=icon]:hidden">Shri Amman Dhall Mill</span>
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

function TopNavbar({ notes, aiOpen, onToggleAi, talkPhase, onTalk }: {
  notes: any[]; aiOpen: boolean; onToggleAi: () => void; talkPhase: 'idle' | 'connecting' | 'live'; onTalk: () => void
}) {
  const { me, logout, seesMoney } = useAuth()
  const correction = useCorrectionFlow()
  const { pathname } = useLocation()
  const [full, setFull] = useState(false)
  const [account, setAccount] = useState(false)
  const [pwOpen, setPwOpen] = useState(false)
  const [keysOpen, setKeysOpen] = useState(false)
  const { canInstall, install } = useInstallApp()
  const unread = notes.filter((n) => !n.read_at).length
  const agent = me?.role !== 'sales'
  useEffect(() => {
    const f = () => setFull(!!document.fullscreenElement)
    document.addEventListener('fullscreenchange', f)
    return () => document.removeEventListener('fullscreenchange', f)
  }, [])
  useEffect(() => {
    const h = (e: KeyboardEvent) => { if (e.key === 'F1') { e.preventDefault(); setKeysOpen(true) } }
    window.addEventListener('keydown', h)
    return () => window.removeEventListener('keydown', h)
  }, [])
  const toggleFull = () => { if (!document.fullscreenElement) document.documentElement.requestFullscreen().catch(() => {}); else void document.exitFullscreen() }
  const initials = ((me?.name ?? '').replace(/[^\p{L}\s]/gu, ' ').trim().split(/\s+/).filter(Boolean).map((p) => p[0]).join('').slice(0, 2) || '?').toUpperCase()
  const iconBtn = 'relative grid h-9 w-9 shrink-0 place-items-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground'
  const tip = (label: string, node: React.ReactNode) => (
    <Tooltip><TooltipTrigger asChild>{node}</TooltipTrigger><TooltipContent side="bottom">{label}</TooltipContent></Tooltip>
  )

  return (
    <header className="shrink-0 border-b bg-card shadow-sm">
      <div className="flex h-14 items-center justify-between gap-2 bg-gradient-to-r from-primary/[0.09] via-primary/[0.03] to-transparent px-3 md:px-6">
        <div className="flex shrink-0 items-center gap-2 lg:hidden">
          <SidebarTrigger className="shrink-0" />
        </div>
        <div className="hidden flex-1 justify-center px-2 sm:flex md:px-4">
          <div className="w-full max-w-xl"><GlobalSearch /></div>
        </div>
        <div className="flex shrink-0 items-center gap-0.5 md:gap-1">
          <div className="sm:hidden"><GlobalSearch compact /></div>
          {agent && (
            <Link
              to="/agent"
              onClick={() => setFullErpMode(false)}
              aria-label="Open mobile AI Agent"
              className="inline-flex h-8 shrink-0 items-center gap-1 rounded-full border border-primary/30 bg-primary/10 px-2.5 text-xs font-semibold text-primary transition-colors hover:bg-primary/15 md:hidden"
            >
              <Sparkles className="h-3.5 w-3.5" />
              AI App
            </Link>
          )}
          {agent && tip(talkPhase === 'live' ? 'Live voice is ready' : talkPhase === 'connecting' ? 'Preparing Kynetropo Agent…' : 'Talk to Kynetropo Agent (Alt V)',
            <span className="grid h-9 w-9 place-items-center">
              <VoiceOrb size={30} mood={talkPhase === 'live' ? 'listening' : talkPhase === 'connecting' ? 'connecting' : 'idle'} follow={talkPhase === 'live'} onClick={onTalk}
                label={talkPhase === 'live' ? 'Live voice is ready' : talkPhase === 'connecting' ? 'Preparing Kynetropo Agent…' : 'Talk to Kynetropo Agent'} />
            </span>)}
          {agent && tip(aiOpen ? 'Close Kynetropo Agent (Alt J)' : 'Kynetropo Agent (Alt J)',
            <button type="button" onClick={onToggleAi} aria-label="Kynetropo Agent" aria-pressed={aiOpen} className={cn(iconBtn, aiOpen && 'bg-primary/10 text-primary')}>
              <Sparkles className="h-5 w-5" />
            </button>)}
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
          {tip('Keyboard shortcuts (F1)',
            <button type="button" onClick={() => setKeysOpen(true)} aria-label="Keyboard shortcuts" className={cn(iconBtn, 'hidden sm:grid')}>
              <Keyboard className="h-5 w-5" />
            </button>)}
          {seesMoney && tip('Settings',
            <Link to="/settings" aria-label="Settings" className={cn(iconBtn, 'hidden sm:grid', pathname.startsWith('/settings') && 'bg-primary/10 text-primary')}>
              <Settings className="h-5 w-5" />
            </Link>)}
          {canInstall && tip('Install the app on this device',
            <button type="button" aria-label="Install the app on this device" className={cn(iconBtn, 'hidden sm:grid')}
              onClick={() => void install().then((ok) => { if (ok) toast.success('Installed. Find it in the Start menu.') })}>
              <MonitorDown className="h-5 w-5" />
            </button>)}
          {tip(full ? 'Exit fullscreen' : 'Fullscreen',
            <button type="button" onClick={toggleFull} aria-label={full ? 'Exit fullscreen' : 'Enter fullscreen'} className={cn(iconBtn, 'hidden sm:grid')}>
              {full ? <Minimize2 className="h-5 w-5" /> : <Maximize2 className="h-5 w-5" />}
            </button>)}
          {correction && tip('Report a problem to Kynetropo',
            <button type="button" aria-label="Report a problem to Kynetropo" className={cn(iconBtn, 'hidden sm:grid')}
              onClick={() => correction.report({ source: 'chat', observed: '', screen: pathname, conversation_id: null, diagnostics: {} } as any)}>
              <Headset className="h-5 w-5" />
            </button>)}
          <div className="hidden h-6 w-px shrink-0 bg-border md:block" />
          <Popover open={account} onOpenChange={setAccount}>
            <PopoverTrigger asChild>
              <button type="button" aria-label={`Account, signed in as ${me?.name ?? ''}`} className="ml-1 flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand-ink text-xs font-semibold uppercase text-brand-ink-foreground transition-opacity hover:opacity-90">{initials}</button>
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
          <ShortcutsDialog open={keysOpen} onOpenChange={setKeysOpen} seesMoney={seesMoney} agent={agent} />
        </div>
      </div>
      <WorkspaceTabs />
    </header>
  )
}

export function AppShell() {
  return <CorrectionFlowProvider><ShellContents /></CorrectionFlowProvider>
}

function ShellContents() {
  useNewVersionNotice()
  const { me, seesMoney, isQc } = useAuth()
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
  // Talk works with the panel open or closed: each request starts Live voice once; the panel reports while it runs.
  const [talkRequest, setTalkRequest] = useState(0)
  const [talkPhase, setTalkPhase] = useState<'idle' | 'connecting' | 'live'>('idle')
  const talking = talkPhase !== 'idle'
  const talk = () => {
    if (fieldSales) return
    if (talking) { setAgent('open'); return }
    setAgent((state) => (state === 'idle' ? 'closed' : state))
    setTalkRequest((n) => n + 1)
  }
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
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); window.dispatchEvent(new Event('amman-search')); return }
      if (e.altKey && e.key.toLowerCase() === 'j') { e.preventDefault(); setAgent((state) => state === 'open' ? 'closed' : 'open'); return }
      if (e.altKey && e.key.toLowerCase() === 'v') { e.preventDefault(); talk(); return }
      const t = e.target as HTMLElement
      if (t && ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName)) return
      if (KEYS[e.key] && (seesMoney || (!isQc && e.key === 'F9') || e.key === 'F4')) { e.preventDefault(); nav(KEYS[e.key]) }
    }
    const ask = (e: Event) => {
      setAgent('open')
      const text = (e as CustomEvent<{ text?: string }>).detail?.text
      if (text) setQuestion({ text })
    }
    window.addEventListener('keydown', h); window.addEventListener('amman-ai', ask)
    return () => { window.removeEventListener('keydown', h); window.removeEventListener('amman-ai', ask) }
  }, [nav, fieldSales, isQc, seesMoney, talking]) // eslint-disable-line react-hooks/exhaustive-deps

  return (
    // 5.25rem collapsed rail so each module keeps a readable label under its glyph; <main> is the only scroller.
    <SidebarProvider style={{ '--sidebar-width-icon': '5.25rem' } as CSSProperties} className="h-svh overflow-hidden">
      <div className="flex h-full w-full overflow-hidden">
        <AppSidebar needs={needs} />
        <div className="flex min-w-0 flex-1 flex-col">
          <TopNavbar notes={notes} aiOpen={!fieldSales && aiOpen} onToggleAi={() => setAgent((state) => state === 'open' ? 'closed' : 'open')}
            talkPhase={talkPhase} onTalk={talk} />
          <main ref={mainRef} className={cn('flex-1 overflow-auto p-4 md:p-6', !fieldSales && (!aiOpen || talking) && 'pb-24 md:pb-24')}><Suspense fallback={<PageLoader />}><Outlet /></Suspense></main>
        </div>
        {!fieldSales && !aiOpen && !talking && <AskBar onOpen={() => setAgent('open')} onAsk={askAI} onTalk={talk} />}
        <UpdateBar path={loc.pathname} />
        {!fieldSales && agent !== 'idle' && (
          <Suspense fallback={aiOpen && (
            <aside className="hidden w-[420px] shrink-0 border-l bg-background md:block">
              <SectionLoader label="Opening Kynetropo Agent" />
            </aside>
          )}>
            <AgentPanel open={aiOpen} question={question} full={aiFull} talkRequest={talkRequest} onTalking={setTalkPhase}
              onOpen={() => setAgent('open')} onExitFull={() => setAiFull(false)}
              onClose={() => { setAgent('closed'); setAiFull(false) }} onToggleFull={() => setAiFull((f) => !f)} />
          </Suspense>
        )}
      </div>
    </SidebarProvider>
  )
}
