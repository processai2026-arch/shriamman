import { Link } from 'react-router-dom'
import { Sparkles, Truck, ShieldCheck } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { inr, kg, num } from '@/lib/format'
import { Page, PageHeader, Stat, Section, Pill, Loadable } from '@/components/page'
import { askAI } from '@/components/layout/AppShell'
import { NeedsYouList } from './NeedsYou'

export default function Dashboard() {
  const { me, seesMoney } = useAuth()
  const d = useApi<any>('/dashboard')
  const lorries = useApi<any[]>('/purchase/lorries')
  const hour = new Date().getHours()
  const greet = hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening'
  return (
    <Loadable loading={d.loading && !d.data} error={d.error}>{() => {
      const x = d.data
      return (
        <Page>
          <PageHeader title={`${greet}, ${me?.name?.split(' ')[0] ?? ''}`} sub={new Date().toLocaleDateString('en-IN', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })} ask="What needs me today?" />
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <Stat label="Open deals" value={x.open_deals} hint={x.open_deals_parties?.map((p: any) => p.name).join(', ') || 'None open'} />
            <Stat label="Lorries this week" value={x.lorries_week?.n ?? 0} hint={`${num((x.lorries_week?.kg ?? 0) / 1000, 2)} t received`} />
            <Stat label="Checks passed" value={x.checks_passed} hint={`${x.accepted_silently?.loads ?? 0} lorries accepted without asking you`} tone="good" />
            <Stat label="Needs you" value={x.needs_you?.count ?? 0} hint="Shortages, rate and GPS issues" tone={(x.needs_you?.count ?? 0) > 0 ? 'warn' : undefined} />
          </div>
          <div className="grid gap-5 lg:grid-cols-5">
            <div className="space-y-5 lg:col-span-3">
              {seesMoney && (
                <Section title={<span className="inline-flex items-center gap-1.5"><ShieldCheck className="h-4 w-4 text-warning" />Needs you</span>} actions={<Link to="/needs-you" className="text-xs text-primary hover:underline">All</Link>} flush>
                  <NeedsYouList items={x.needs_you?.items ?? []} onDone={d.reload} limit={6} />
                </Section>
              )}
              <Section title={<span className="inline-flex items-center gap-1.5"><Truck className="h-4 w-4 text-primary" />Recent lorries</span>} actions={<Link to="/purchase/lorries" className="text-xs text-primary hover:underline">All</Link>} flush>
                <ul className="divide-y">
                  {(lorries.data ?? []).slice(0, 6).map((l) => (
                    <li key={l.id}><Link to={`/purchase/lorries/${l.id}`} className="flex items-center gap-3 px-4 py-2.5 hover:bg-muted/40">
                      <span className="w-28 font-medium">{l.vehicle_no}</span>
                      <span className="min-w-0 flex-1 truncate text-sm text-muted-foreground">Ref {l.ref_no} · {l.party}</span>
                      <span className="hidden text-sm tabular-nums sm:block">{kg(l.theni_net_kg)}</span>
                      <Pill s={l.status} />
                    </Link></li>
                  ))}
                </ul>
              </Section>
            </div>
            <div className="space-y-5 lg:col-span-2">
              <Section title="Stock">
                <dl className="space-y-2 text-sm">
                  {[['Raw urad', x.stock?.raw], ['In milling', x.stock?.wip], ['Finished dal & by-products', x.stock?.finished]].map(([k, v]) => (
                    <div key={k as string} className="flex justify-between"><dt className="text-muted-foreground">{k}</dt><dd className="tabular-nums">{kg(v)}</dd></div>
                  ))}
                  {seesMoney && x.stock?.value != null && <div className="flex justify-between border-t pt-2 font-medium"><dt>Stock value</dt><dd className="tabular-nums">{inr(x.stock.value)}</dd></div>}
                </dl>
              </Section>
              <Section title={<span className="inline-flex items-center gap-1.5"><Sparkles className="h-4 w-4 text-primary" />Ask Kynetropo Agent</span>}>
                <div className="flex flex-wrap gap-1.5">
                  {['Ref 3777 clearance kanakku sollu', 'TN30BS3659 vandhuduchu', 'Stock evlo irukku?', 'Party balances', 'Dal cost per kg?'].map((t) => (
                    <button key={t} onClick={() => askAI(t)} className="rounded-full border px-3 py-1.5 text-xs hover:border-primary/50 hover:bg-secondary">{t}</button>
                  ))}
                </div>
                {x.wallet && <p className="mt-3 text-xs text-muted-foreground">AI wallet {inr(x.wallet.available_inr)}{x.wallet.low ? ' · low, please top up' : ''}</p>}
              </Section>
            </div>
          </div>
        </Page>
      )
    }}</Loadable>
  )
}
