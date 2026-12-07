import { useMemo, useState, type ReactNode } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import type { LucideIcon } from 'lucide-react'
import {
  ShoppingCart, ReceiptIndianRupee, Wallet, Banknote, HandCoins, Boxes, Truck, Factory, BarChart3, Users, PieChart, BellRing,
  ArrowUpRight, Plus, CalendarRange, Landmark, FileText, ShieldAlert, FilePen, Scale,
} from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { date, inr, num } from '@/lib/format'
import { Page, PageHeader, Pill, Choice } from '@/components/page'
import { StatCard } from '@/components/shared/StatCard'
import { SectionCard } from '@/components/shared/SectionCard'
import { Columns, HBarList } from '@/components/charts'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { cn } from '@/lib/utils'
import type { Accent } from '@/lib/accents'

/*
 * The dashboard, laid out the Diamond Fencing way: the dates every figure is for, eight headline
 * cards (each opens its page), then charts and short lists that link to the records behind them.
 * Decisions themselves live on Needs you; here it is only a count that takes you there.
 */

const isoDay = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const weekday = (iso: string) => new Date(`${iso}T00:00:00`).toLocaleDateString('en-IN', { weekday: 'short' })
const dayMonth = (iso: string) => `${iso.slice(8, 10)}.${iso.slice(5, 7)}`
const monthName = (ym: string) => new Date(`${ym}-01T00:00:00`).toLocaleDateString('en-IN', { month: 'short', year: '2-digit' })
function daysBetween(from: string, to: string): string[] {
  const out: string[] = []
  const d = new Date(`${from}T00:00:00`), end = new Date(`${to}T00:00:00`)
  while (d <= end && out.length < 400) { out.push(isoDay(d)); d.setDate(d.getDate() + 1) }
  return out
}
/** Short enough to sit above a narrow column: ₹3.2L, ₹41k. */
const shortInr = (n: number) => (n >= 10000000 ? `₹${(n / 10000000).toFixed(1)}Cr` : n >= 100000 ? `₹${(n / 100000).toFixed(1)}L` : n >= 1000 ? `₹${Math.round(n / 1000)}k` : `₹${Math.round(n)}`)
const rupees = (n: number) => `₹${Math.round(n).toLocaleString('en-IN')}`
const tonnes = (kg: number) => `${num(kg / 1000, 1)} t`

type Preset = 'today' | 'week' | 'month' | 'last_month' | 'd30' | 'year' | 'custom'
const PRESETS: { value: Preset; label: string }[] = [
  { value: 'today', label: 'Today' }, { value: 'week', label: 'This week' }, { value: 'month', label: 'This month' },
  { value: 'last_month', label: 'Last month' }, { value: 'd30', label: 'Last 30 days' }, { value: 'year', label: 'This financial year' },
  { value: 'custom', label: 'Custom dates' },
]
const STORE = 'amman_dashboard_range'
function presetRange(p: Preset): [string, string] {
  const t = new Date(), today = isoDay(t)
  const back = (n: number) => { const d = new Date(); d.setDate(d.getDate() - n); return isoDay(d) }
  switch (p) {
    case 'today': return [today, today]
    case 'week': return [back((t.getDay() + 6) % 7), today]
    case 'last_month': return [isoDay(new Date(t.getFullYear(), t.getMonth() - 1, 1)), isoDay(new Date(t.getFullYear(), t.getMonth(), 0))]
    case 'd30': return [back(29), today]
    case 'year': return [isoDay(new Date(t.getMonth() >= 3 ? t.getFullYear() : t.getFullYear() - 1, 3, 1)), today]
    default: return [isoDay(new Date(t.getFullYear(), t.getMonth(), 1)), today]
  }
}
const greeting = () => { const h = new Date().getHours(); return h < 12 ? 'Good morning' : h < 17 ? 'Good afternoon' : 'Good evening' }
const N = (v: unknown) => Number(v) || 0

export default function Dashboard() {
  const { me, seesMoney } = useAuth()
  const navigate = useNavigate()
  const [preset, setPreset] = useState<Preset>(() => {
    try { const v = localStorage.getItem(STORE) as Preset | null; return v && v !== 'custom' && PRESETS.some((p) => p.value === v) ? v : 'month' } catch { return 'month' }
  })
  const [[from, to], setRange] = useState<[string, string]>(() => presetRange(preset))
  const choose = (p: Preset) => { setPreset(p); if (p !== 'custom') setRange(presetRange(p)); try { localStorage.setItem(STORE, p) } catch { /* private window */ } }
  const q = useApi<any>(`/dashboard?from=${from}&to=${to}`)
  const d = q.data
  const today = isoDay(new Date())
  const label = (PRESETS.find((p) => p.value === preset)?.label ?? '').toLowerCase()
  const rangeLabel = from === to ? date(from) : `${date(from)} – ${date(to)}`

  // A column a day up to about two months; longer ranges a column a month.
  const days = useMemo(() => daysBetween(from, to), [from, to])
  const byMonth = days.length > 62
  const series = (rows: any[] | undefined, link: string) => {
    const m = new Map<string, number>((rows ?? []).map((r) => [String(r.d).slice(0, 10), N(r.total)]))
    if (!byMonth) return days.map((x) => ({ key: x, label: x === today ? 'Today' : days.length <= 14 ? weekday(x) : dayMonth(x), sub: days.length <= 14 ? dayMonth(x) : undefined, value: m.get(x) ?? 0, to: link }))
    return [...new Set(days.map((x) => x.slice(0, 7)))].map((ym) => ({ key: ym, label: monthName(ym), value: days.filter((x) => x.startsWith(ym)).reduce((t, x) => t + (m.get(x) ?? 0), 0), to: link }))
  }
  const open = (to: string, text: string) => <Button asChild variant="outline" size="sm"><Link to={to}>{text} <ArrowUpRight className="h-3.5 w-3.5" /></Link></Button>
  const chart = (rows: any[] | undefined, link: string, fmt: (n: number) => string) => days.length > 1
    ? <Columns height={120} format={fmt} data={series(rows, link)} />
    : <p className="py-6 text-center text-sm text-muted-foreground">Pick more than one day to see the run of days.</p>

  const cards: [string, string, string, LucideIcon, Accent, string][] = !d ? [] : seesMoney ? [
    ['Purchases', rupees(N(d.purchases?.total)), `${N(d.purchases?.n)} bills · ${label}`, ShoppingCart, 'sky', '/purchase/bills'],
    ['Sales', rupees(N(d.sales?.total)), `${N(d.sales?.n)} invoices · ${label}`, ReceiptIndianRupee, 'emerald', '/sales'],
    ['Collected', rupees(N(d.collected?.total)), `${N(d.collected?.n)} receipts · ${label}`, Wallet, 'teal', '/sales/receipts'],
    ['Expenses', rupees(N(d.expenses?.total)), `${N(d.expenses?.n)} payments · ${label}`, Banknote, 'rose', '/accounts/expenses'],
    ['To collect', rupees(N(d.to_collect?.total)), `${N(d.to_collect?.bills)} bills · ${N(d.to_collect?.overdue)} overdue`, HandCoins, 'amber', '/sales/dues'],
    ['To pay suppliers', rupees(N(d.payable)), 'Supplier balances, as of now', Landmark, 'violet', '/reports/payables'],
    ['Stock value', rupees(N(d.stock?.value)), `${tonnes(N(d.stock?.raw) + N(d.stock?.wip) + N(d.stock?.finished))} on hand`, Boxes, 'indigo', '/stock'],
    ['Received at Theni', tonnes(N(d.received?.kg)), `${N(d.received?.n)} lorries · ${num(d.received?.short_kg)} kg short`, Truck, 'orange', '/purchase/lorries'],
  ] : [
    ['Received at Theni', tonnes(N(d.received?.kg)), `${N(d.received?.n)} lorries · ${label}`, Truck, 'orange', '/purchase/lorries'],
    ['Raw urad', tonnes(N(d.stock?.raw)), 'In the raw store, as of now', Boxes, 'sky', '/stock'],
    ['In milling', tonnes(N(d.stock?.wip)), `${N(d.counts?.milling_running)} batches running`, Factory, 'amber', '/milling'],
    ['Finished', tonnes(N(d.stock?.finished)), 'Dal and by-products', Boxes, 'emerald', '/stock'],
  ]

  const attention: { label: string; value: number | null; to: string; icon: LucideIcon }[] = d ? [
    { label: 'Decisions waiting in Needs you', value: d.counts.needs_you, to: '/needs-you', icon: ShieldAlert },
    { label: 'Lorries not yet posted', value: d.counts.lorries_waiting, to: '/purchase/lorries', icon: Truck },
    { label: 'Open purchase deals', value: d.counts.open_deals, to: '/purchase/deals', icon: ShoppingCart },
    { label: 'Draft deals to confirm', value: d.counts.draft_deals, to: '/purchase/deals', icon: FilePen },
    { label: 'Milling batches running', value: d.counts.milling_running, to: '/milling', icon: Factory },
    { label: 'Overdue buyer bills', value: seesMoney ? N(d.to_collect?.overdue) : null, to: '/sales/dues', icon: HandCoins },
    { label: 'Bank lines to reconcile', value: d.counts.bank_unmatched, to: '/bank', icon: Landmark },
  ].filter((a) => a.value !== null) : []

  return (
    <Page>
      <PageHeader title="Dashboard" sub={`${greeting()}${me?.name ? `, ${me.name.split(' ')[0]}` : ''} · Shri Amman Dhall Mill, Theni · ${date(today)}`}
        actions={seesMoney ? <>
          <Button variant="outline" onClick={() => navigate('/purchase/deals/new')}><Plus className="h-4 w-4" />New deal</Button>
          <Button onClick={() => navigate('/sales/new')}><Plus className="h-4 w-4" />New invoice</Button>
        </> : <Button onClick={() => navigate('/milling')}><Factory className="h-4 w-4" />Milling</Button>} />

      {/* The dates the figures below are for. */}
      <div className="flex flex-wrap items-center gap-2 rounded-xl border bg-card px-3 py-2">
        <CalendarRange className="h-4 w-4 text-muted-foreground" aria-hidden />
        <span className="text-sm font-medium">Showing</span>
        <div className="w-52"><Choice ariaLabel="Dates" value={preset} options={PRESETS} onChange={(v) => choose((v || 'month') as Preset)} /></div>
        {preset === 'custom' ? (
          <div className="flex flex-wrap items-center gap-2">
            <Input type="date" className="w-40" value={from} max={to} onChange={(e) => e.target.value && setRange([e.target.value, to])} aria-label="From date" />
            <span className="text-sm text-muted-foreground">to</span>
            <Input type="date" className="w-40" value={to} min={from} max={today} onChange={(e) => e.target.value && setRange([from, e.target.value])} aria-label="To date" />
          </div>
        ) : <span className="text-sm text-muted-foreground">{rangeLabel}</span>}
        <span className="ml-auto hidden text-xs text-muted-foreground md:inline">Balances, stock and counts are as of now</span>
      </div>

      {q.error && <div className="rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm text-destructive">{q.error}</div>}

      {/* Headline figures: each opens the page behind it. */}
      {!d ? <Skeleton className="h-60 rounded-xl" /> : (
        <div className="grid grid-cols-2 gap-4 md:grid-cols-4">
          {cards.map(([title, value, subtitle, Icon, accent, link]) => (
            <Link key={title} to={link} className="block rounded-xl transition-shadow hover:shadow-md">
              <StatCard title={title} value={value} subtitle={subtitle} icon={Icon} accent={accent} />
            </Link>
          ))}
        </div>
      )}

      <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
        {seesMoney && <>
          <Card icon={ShoppingCart} title={`Purchases — ${label}`} subtitle={`Billed ${byMonth ? 'each month' : 'each day'} · ${rangeLabel}`} action={open('/purchase/bills', 'Purchase bills')} loading={!d}>
            <Headline value={inr(d?.purchases?.total)} rest={`on ${N(d?.purchases?.n)} bills`} />
            {chart(d?.purchases_by_day, '/purchase/bills', shortInr)}
          </Card>
          <Card icon={BarChart3} title={`Sales — ${label}`} subtitle={`Invoiced ${byMonth ? 'each month' : 'each day'} · ${rangeLabel}`} action={open('/sales', 'Invoices')} loading={!d}>
            <Headline value={inr(d?.sales?.total)} rest={`on ${N(d?.sales?.n)} invoices · collected ${shortInr(N(d?.collected?.total))}`} />
            {chart(d?.sales_by_day, '/sales', shortInr)}
          </Card>
        </>}
        <Card icon={Truck} title={`Urad received at Theni — ${label}`} subtitle={`Theni weighbridge net · ${rangeLabel}`} action={open('/purchase/lorries', 'Lorries')} loading={!d}>
          <Headline value={tonnes(N(d?.received?.kg))} rest={`from ${N(d?.received?.n)} lorries · ${num(d?.received?.short_kg)} kg short`} />
          {chart(d?.received_by_day, '/purchase/lorries', (n) => tonnes(n))}
        </Card>
        <Card icon={Factory} title={`Milling — ${label}`} subtitle="Batches finished in these dates" action={open('/milling', 'Milling batches')} loading={!d}>
          <Headline value={tonnes(N(d?.milled?.kg))} rest={`milled in ${N(d?.milled?.n)} batches`} />
          <dl className="grid grid-cols-3 gap-3 text-sm">
            <Fig label="Dal out" value={tonnes(N(d?.milled?.dal_kg))} />
            <Fig label="Dal yield" value={N(d?.milled?.kg) ? `${num((N(d?.milled?.dal_kg) / N(d?.milled?.kg)) * 100, 1)}%` : '—'} />
            <Fig label="Running now" value={String(N(d?.counts?.milling_running))} />
          </dl>
        </Card>
        {seesMoney && <>
          <Card icon={Users} title="Top suppliers" subtitle={`By value billed · ${rangeLabel}`} action={open('/purchase/suppliers', 'Suppliers')} loading={!d}>
            <HBarList empty="No purchase bills in these dates" format={rupees}
              data={(d?.top_suppliers ?? []).map((s: any) => ({ key: String(s.id), label: s.name, value: N(s.total), to: `/purchase/suppliers/${s.id}`, hint: `${s.name}: ${rupees(N(s.total))} on ${s.n} bills` }))} />
          </Card>
          <Card icon={Users} title="Top buyers" subtitle={`By value invoiced · ${rangeLabel}`} action={open('/sales/customers', 'Customers')} loading={!d}>
            <HBarList empty="No invoices in these dates" format={rupees}
              data={(d?.top_buyers ?? []).map((s: any) => ({ key: String(s.id), label: s.name, value: N(s.total), to: `/sales/customers/${s.id}`, hint: `${s.name}: ${rupees(N(s.total))} on ${s.n} invoices` }))} />
          </Card>
          <Card icon={HandCoins} title="Who owes the most" subtitle="Buyers with unpaid bills, as of now" action={open('/sales/dues', 'Dues')} loading={!d}>
            <HBarList empty="Nobody owes anything" format={rupees}
              data={(d?.owing ?? []).map((o: any) => ({ key: String(o.id), label: o.name, value: N(o.balance), to: `/sales/customers/${o.id}`, hint: `${o.name}: ${rupees(N(o.balance))} on ${o.bills} bills` }))} />
          </Card>
          <Card icon={PieChart} title="Expenses" subtitle={`By head · ${rangeLabel}`} action={open('/accounts/expenses', 'Expenses')} loading={!d}>
            <HBarList empty="No expenses in these dates" format={rupees}
              data={(d?.expenses_by_head ?? []).map((e: any) => ({ key: e.name, label: e.name, value: N(e.total), to: '/accounts/expenses' }))} />
          </Card>
        </>}
        <Card icon={Scale} title="Stock by item" subtitle="Kg on hand, as of now" action={open('/stock', 'Stock summary')} loading={!d}>
          <HBarList empty="No stock" format={(n) => `${num(n)} kg`}
            data={(d?.stock_by_item ?? []).map((s: any) => ({ key: String(s.id), label: s.name, value: N(s.total), to: `/inventory/items/${s.id}` }))} />
        </Card>
        <Card icon={BellRing} title="Needs attention" subtitle="Counts as of now; open one to act on it" loading={!d}>
          <ul className="space-y-2">
            {attention.map(({ label: l, value, to: link, icon: Icon }) => (
              <li key={l}>
                <Link to={link} className={cn('flex w-full items-center gap-3 rounded-lg px-3 py-2 text-sm transition-colors',
                  N(value) > 0 ? 'bg-amber-50 font-medium text-amber-800 hover:bg-amber-100' : 'bg-muted/40 text-muted-foreground hover:bg-muted')}>
                  <Icon className="h-4 w-4 shrink-0" aria-hidden /><span className="flex-1">{l}</span><span className="font-semibold tabular-nums">{N(value)}</span>
                </Link>
              </li>
            ))}
          </ul>
        </Card>
      </div>

      <div className={cn('grid grid-cols-1 gap-6', seesMoney && 'xl:grid-cols-2')}>
        <SectionCard icon={Truck} title="Recent lorries" subtitle="The latest loads — open one for its papers and checks" bodyPadding="" headerAction={open('/purchase/lorries', 'All lorries')}>
          {!d ? <Skeleton className="h-56" /> : (
            <ul className="divide-y">
              {d.recent_lorries.map((l: any) => (
                <li key={l.id}><Link to={`/purchase/lorries/${l.id}`} className="flex items-center gap-3 px-4 py-3 transition-colors hover:bg-muted/50">
                  <span className="min-w-0 flex-1"><span className="block truncate text-sm font-medium">{l.vehicle_no}</span><span className="block truncate text-xs text-muted-foreground">Ref {l.ref_no} · {l.party}</span></span>
                  <Pill s={l.status} /><span className="w-24 shrink-0 text-right text-sm font-semibold tabular-nums">{l.theni_net_kg ? `${num(l.theni_net_kg)} kg` : '—'}</span>
                </Link></li>
              ))}
            </ul>
          )}
        </SectionCard>
        {seesMoney && (
          <SectionCard icon={FileText} title="Recent invoices" subtitle="The latest sales — open one for its detail" bodyPadding="" headerAction={open('/sales', 'All invoices')}>
            {!d ? <Skeleton className="h-56" /> : (
              <ul className="divide-y">
                {(d.recent_invoices ?? []).map((b: any) => (
                  <li key={b.id}><Link to={`/vouchers/${b.id}`} className="flex items-center gap-3 px-4 py-3 transition-colors hover:bg-muted/50">
                    <span className="min-w-0 flex-1"><span className="block truncate text-sm font-medium">{b.party || '—'}</span><span className="block text-xs text-primary">No {b.voucher_no} <span className="text-muted-foreground">· {date(b.voucher_date)}</span></span></span>
                    <Pill s={b.status} /><span className="w-28 shrink-0 text-right text-sm font-semibold tabular-nums">{inr(b.total)}</span>
                  </Link></li>
                ))}
              </ul>
            )}
          </SectionCard>
        )}
      </div>
    </Page>
  )
}

function Card({ icon, title, subtitle, action, loading, children }: { icon: LucideIcon; title: string; subtitle?: string; action?: ReactNode; loading: boolean; children: ReactNode }) {
  return <SectionCard icon={icon} title={title} subtitle={subtitle} headerAction={action}>{loading ? <Skeleton className="h-44" /> : children}</SectionCard>
}
function Headline({ value, rest }: { value: string; rest: string }) {
  return <p className="mb-3 text-sm text-muted-foreground"><span className="text-2xl font-bold tabular-nums text-foreground">{value}</span> {rest}</p>
}
function Fig({ label, value }: { label: string; value: string }) {
  return <div className="rounded-lg bg-muted/40 px-3 py-2"><dt className="text-xs text-muted-foreground">{label}</dt><dd className="text-base font-semibold tabular-nums">{value}</dd></div>
}
