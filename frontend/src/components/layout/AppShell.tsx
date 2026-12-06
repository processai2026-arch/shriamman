import { Suspense, useEffect, useState } from 'react'
import { NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom'
import {
  LayoutDashboard, BellRing, ShoppingCart, Truck, BookOpen, Users, Boxes, Factory, Bot, Wallet, SlidersHorizontal, ScrollText,
  Sparkles, LogOut, Menu, Search, Bell, ArrowLeftRight, ReceiptIndianRupee,
  Landmark, BarChart3, Mail, KeyRound,
} from 'lucide-react'
import { ChangePassword } from './ChangePassword'
import { useAuth } from '@/contexts/Auth'
import { api } from '@/lib/api'
import { ago } from '@/lib/format'
import { cn } from '@/lib/utils'
import { AgentPanel } from '@/components/agent/AgentPanel'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { PageLoader } from '@/components/ui/loader'

type Item = { to: string; label: string; icon: any; money?: boolean; owner?: boolean; badge?: 'needs' }
const NAV: { group: string; items: Item[] }[] = [
  { group: '', items: [
    { to: '/', label: 'Dashboard', icon: LayoutDashboard },
    { to: '/needs-you', label: 'Needs you', icon: BellRing, money: true, badge: 'needs' },
  ] },
  { group: 'Purchase', items: [
    { to: '/purchase/deals', label: 'Deals', icon: ShoppingCart },
    { to: '/purchase/lorries', label: 'Lorries & documents', icon: Truck },
  ] },
  { group: 'Sales', items: [
    { to: '/sales', label: 'Invoices & dues', icon: ReceiptIndianRupee, money: true },
  ] },
  { group: 'Accounts', items: [
    { to: '/vouchers', label: 'Day Book', icon: BookOpen, money: true },
    { to: '/ledgers', label: 'Ledgers', icon: Users, money: true },
    { to: '/bank', label: 'Bank reconciliation', icon: Landmark, money: true },
    { to: '/reports', label: 'Reports', icon: BarChart3, money: true },
  ] },
  { group: 'Stock & milling', items: [
    { to: '/stock', label: 'Stock summary', icon: Boxes },
    { to: '/milling', label: 'Milling', icon: Factory },
  ] },
  { group: 'Settings', items: [
    { to: '/settings/ai', label: 'AI models & routing', icon: Bot, owner: true },
    { to: '/settings/wallet', label: 'AI wallet', icon: Wallet, owner: true },
    { to: '/settings/rules', label: 'Rules & tolerances', icon: SlidersHorizontal, money: true },
    { to: '/settings/email', label: 'Email', icon: Mail, owner: true },
    { to: '/settings/import-export', label: 'Import / Export', icon: ArrowLeftRight, money: true },
    { to: '/settings/audit', label: 'Audit log', icon: ScrollText, owner: true },
  ] },
]

/** Tally-style keys: F9 purchase deals, F8 sales invoice, F5 ledgers (payments), F4 lorries, F10 Day Book, Alt+J Kynetropo Agent. */
const KEYS: Record<string, string> = { F9: '/purchase/deals', F8: '/sales/new', F5: '/ledgers', F4: '/purchase/lorries', F10: '/vouchers' }

export function AppShell() {
  const { me, logout, seesMoney, isOwner } = useAuth()
  const nav = useNavigate()
  const loc = useLocation()
  // ?ai=1 (the installed app's "Ask Kynetropo Agent" shortcut) always opens the panel.
  const [aiOpen, setAiOpen] = useState(() => new URLSearchParams(window.location.search).has('ai') || (localStorage.getItem('amman_ai_open') !== '0' && window.innerWidth >= 1100))
  const [aiFull, setAiFull] = useState(false)
  const [mobileNav, setMobileNav] = useState(false)
  const [pwOpen, setPwOpen] = useState(false)
  const [needs, setNeeds] = useState<number | null>(null)
  const [notes, setNotes] = useState<any[]>([])

  useEffect(() => { localStorage.setItem('amman_ai_open', aiOpen ? '1' : '0') }, [aiOpen])
  useEffect(() => { setMobileNav(false) }, [loc.pathname])
  useEffect(() => {
    if (seesMoney) api<any>('/exceptions').then((r) => setNeeds(r.count)).catch(() => {})
    api<any[]>('/notifications').then(setNotes).catch(() => {})
  }, [seesMoney, loc.pathname])
  useEffect(() => {
    const h = (e: KeyboardEvent) => {
      if (e.altKey && e.key.toLowerCase() === 'j') { e.preventDefault(); setAiOpen((o) => !o); return }
      const t = e.target as HTMLElement
      if (t && ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName)) return
      if (KEYS[e.key]) { e.preventDefault(); nav(KEYS[e.key]) }
    }
    const ask = (e: Event) => { setAiOpen(true); const text = (e as CustomEvent).detail?.text; if (text) setTimeout(() => window.dispatchEvent(new CustomEvent('amman-ai-send', { detail: { text } })), 60) }
    window.addEventListener('keydown', h); window.addEventListener('amman-ai', ask)
    return () => { window.removeEventListener('keydown', h); window.removeEventListener('amman-ai', ask) }
  }, [nav])

  const unread = notes.filter((n) => !n.read_at).length
  const sidebar = (
    <nav className="flex h-full flex-col bg-sidebar text-sidebar-foreground">
      <div className="flex h-14 shrink-0 items-center gap-2.5 border-b border-sidebar-border px-4">
        <span className="grid h-8 w-8 place-items-center rounded-lg bg-sidebar-primary text-sm font-bold text-white">A</span>
        <div className="min-w-0 leading-tight"><div className="truncate text-sm font-semibold">Shri Amman Dhall Mill</div><div className="text-[11px] text-sidebar-muted">Theni · FY 2026-27</div></div>
      </div>
      <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-2.5 py-3">
        {NAV.map((g) => {
          const items = g.items.filter((i) => (!i.money || seesMoney) && (!i.owner || isOwner))
          if (!items.length) return null
          return (
            <div key={g.group || 'main'}>
              {g.group && <div className="px-2.5 pb-1 text-[11px] font-semibold uppercase tracking-wide text-sidebar-muted">{g.group}</div>}
              <div className="space-y-0.5">
                {items.map((i) => (
                  <NavLink key={i.to} to={i.to} end={i.to === '/'}
                    className={({ isActive }) => cn('flex items-center gap-2.5 rounded-nav px-2.5 py-2 text-[13px] font-medium transition-colors',
                      isActive ? 'bg-sidebar-primary text-sidebar-primary-foreground shadow-sm' : 'hover:bg-sidebar-accent hover:text-sidebar-accent-foreground')}>
                    <i.icon className="h-4 w-4 shrink-0" /><span className="flex-1 truncate">{i.label}</span>
                    {i.badge === 'needs' && needs ? <span className="rounded-full bg-destructive px-1.5 text-[10px] font-semibold leading-4 text-white">{needs}</span> : null}
                  </NavLink>
                ))}
              </div>
            </div>
          )
        })}
      </div>
      <div className="shrink-0 border-t border-sidebar-border p-2.5">
        <div className="flex items-center gap-2 rounded-nav px-2 py-1.5">
          <span className="grid h-8 w-8 place-items-center rounded-full bg-brand-ink text-xs font-semibold text-brand-ink-foreground">{me?.name?.[0] ?? '?'}</span>
          <div className="min-w-0 flex-1 leading-tight"><div className="truncate text-[13px] font-medium">{me?.name}</div><div className="text-[11px] capitalize text-sidebar-muted">{me?.role?.replace('_', ' ')}</div></div>
          <button onClick={() => setPwOpen(true)} title="Change password" className="rounded-md p-1.5 text-sidebar-muted hover:bg-sidebar-accent hover:text-sidebar-accent-foreground"><KeyRound className="h-4 w-4" /></button>
          <button onClick={logout} title="Sign out" className="rounded-md p-1.5 text-sidebar-muted hover:bg-sidebar-accent hover:text-sidebar-accent-foreground"><LogOut className="h-4 w-4" /></button>
          {pwOpen && <ChangePassword onClose={() => setPwOpen(false)} />}
        </div>
      </div>
    </nav>
  )

  return (
    <div className="flex h-svh overflow-hidden bg-muted/30" data-ui="enterprise">
      <aside className="hidden w-60 shrink-0 border-r border-sidebar-border lg:block">{sidebar}</aside>
      {mobileNav && <div className="fixed inset-0 z-40 bg-black/30 lg:hidden" onClick={() => setMobileNav(false)}><aside className="h-full w-64" onClick={(e) => e.stopPropagation()}>{sidebar}</aside></div>}
      <div className="flex min-w-0 flex-1 flex-col overflow-hidden">
        <header className="flex h-14 shrink-0 items-center gap-2 border-b bg-background px-3 sm:px-5">
          <button className="rounded-md p-1.5 hover:bg-muted lg:hidden" onClick={() => setMobileNav(true)} title="Menu"><Menu className="h-5 w-5" /></button>
          <button onClick={() => window.dispatchEvent(new CustomEvent('amman-ai'))}
            className="flex h-9 min-w-0 max-w-md flex-1 items-center gap-2 rounded-lg border bg-field px-3 text-left text-sm text-muted-foreground hover:border-primary/40">
            <Search className="h-4 w-4 shrink-0" /><span className="truncate"><span className="sm:hidden">Ask Kynetropo Agent…</span><span className="hidden sm:inline">Ask or find anything… a lorry number, Ref, party</span></span>
            <kbd className="ml-auto hidden rounded border bg-background px-1.5 text-[10px] sm:inline">Alt J</kbd>
          </button>
          <div className="hidden flex-1 sm:block" />
          <Popover>
            <PopoverTrigger asChild>
              <button className="relative rounded-lg p-2 text-muted-foreground hover:bg-muted" title="Notifications"><Bell className="h-[18px] w-[18px]" />
                {unread > 0 && <span className="absolute right-1 top-1 h-2 w-2 rounded-full bg-destructive" />}</button>
            </PopoverTrigger>
            <PopoverContent align="end" className="w-80 p-0">
              <div className="border-b px-3 py-2 text-sm font-semibold">Notifications</div>
              <ul className="max-h-80 divide-y overflow-y-auto">
                {notes.length === 0 && <li className="px-3 py-4 text-sm text-muted-foreground">Nothing new.</li>}
                {notes.map((n) => <li key={n.id} className="px-3 py-2"><div className="text-[13px] font-medium">{n.title}</div>{n.body && <div className="text-xs text-muted-foreground">{n.body}</div>}<div className="text-[11px] text-muted-foreground">{ago(n.created_at)}</div></li>)}
              </ul>
            </PopoverContent>
          </Popover>
          <button onClick={() => setAiOpen((o) => !o)} className={cn('inline-flex h-9 items-center gap-1.5 rounded-lg px-3 text-sm font-medium', aiOpen ? 'bg-secondary text-secondary-foreground' : 'bg-primary text-primary-foreground')}>
            <Sparkles className="h-4 w-4" /><span className="hidden sm:inline">Kynetropo Agent</span>
          </button>
        </header>
        <div className="flex min-h-0 flex-1">
          <main className="min-w-0 flex-1 overflow-y-auto"><Suspense fallback={<PageLoader />}><Outlet /></Suspense></main>
          {!aiOpen && (
            <button onClick={() => setAiOpen(true)} className="fixed bottom-5 right-5 z-30 grid h-14 w-14 place-items-center rounded-full bg-gradient-to-br from-sky to-sky-dark text-white shadow-lg sm:hidden" title="Kynetropo Agent">
              <Sparkles className="h-6 w-6" />
            </button>
          )}
          <AgentPanel open={aiOpen} onClose={() => { setAiOpen(false); setAiFull(false) }} full={aiFull} onToggleFull={() => setAiFull((f) => !f)} />
        </div>
      </div>
    </div>
  )
}

/** Opens Kynetropo Agent with a question already sent. */
export const askAI = (text: string) => window.dispatchEvent(new CustomEvent('amman-ai', { detail: { text } }))
