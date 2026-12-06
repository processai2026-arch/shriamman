import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Check, X, AlertTriangle, FileText, ArrowUpRight, CircleDashed, Pencil, Info } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'
import { cn } from '@/lib/utils'
import { inr, issue, kg, num, words } from '@/lib/format'
import { api } from '@/lib/api'

export type Card = { type: string; [k: string]: any }
export type CardActions = {
  /** Run a confirm token (po_form / confirm cards). */
  execute: (token: string, edits?: Record<string, unknown>) => Promise<void>
  /** Decide an exception straight from a needs-you or lorry card. */
  decide: (exceptionId: number, decision: 'yes' | 'no' | 'alter', amount?: number) => Promise<void>
  /** Send a follow-up message on the user's behalf (e.g. "Post lorry …"). */
  ask: (text: string) => void
}

const shell = 'rounded-xl border bg-card text-card-foreground shadow-sm overflow-hidden ai-fade-in'
const head = 'flex items-center justify-between gap-2 border-b bg-muted/40 px-3 py-2 text-[13px] font-semibold'

function OpenLink({ to, label = 'Open' }: { to?: string; label?: string }) {
  if (!to) return null
  return <Link to={to} className="inline-flex items-center gap-0.5 text-xs font-medium text-primary hover:underline">{label}<ArrowUpRight className="h-3 w-3" /></Link>
}

const RESULT_STYLE: Record<string, { icon: JSX.Element; cls: string }> = {
  match: { icon: <Check className="h-3.5 w-3.5" />, cls: 'text-success bg-success/10' },
  warn: { icon: <AlertTriangle className="h-3.5 w-3.5" />, cls: 'text-warning bg-warning/10' },
  mismatch: { icon: <X className="h-3.5 w-3.5" />, cls: 'text-destructive bg-destructive/10' },
  missing: { icon: <CircleDashed className="h-3.5 w-3.5" />, cls: 'text-muted-foreground bg-muted' },
}
const CHECK_LABEL: Record<string, string> = {
  lorry_number: 'Lorry number', declaration: '194C declaration', commodity: 'Commodity', bill_vs_proforma: 'Bill vs proforma',
  travel_time: 'Travel time', gps_photo: 'GPS unloading photo', theni_weight: 'Theni weight', rate: 'Rate',
}

export function CheckRow({ c }: { c: { check_key: string; result: string; found: string } }) {
  const s = RESULT_STYLE[c.result] ?? RESULT_STYLE.missing
  return (
    <li className="flex items-start gap-2 py-1.5">
      <span className={cn('mt-0.5 grid h-5 w-5 shrink-0 place-items-center rounded-full', s.cls)}>{s.icon}</span>
      <span className="min-w-0 text-[13px] leading-snug"><span className="font-medium">{CHECK_LABEL[c.check_key] ?? words(c.check_key)}</span>
        <span className="text-muted-foreground"> · {c.found}</span></span>
    </li>
  )
}

export function DecideButtons({ id, amount, act }: { id: number; amount?: number | null; act: CardActions }) {
  const [busy, setBusy] = useState<string | null>(null)
  const [alter, setAlter] = useState(false)
  const [val, setVal] = useState(amount ? String(Math.round(amount / 2)) : '')
  const [done, setDone] = useState<string | null>(null)
  const run = async (d: 'yes' | 'no' | 'alter') => {
    setBusy(d)
    try { await act.decide(id, d, d === 'alter' ? Number(val) : undefined); setDone(d) } finally { setBusy(null) }
  }
  if (done) return <span className="text-xs font-medium text-success">Saved: {done === 'yes' ? 'Recover' : done === 'no' ? 'Let go' : 'Altered'}</span>
  if (alter) return (
    <span className="flex items-center gap-1">
      <input value={val} onChange={(e) => setVal(e.target.value.replace(/[^\d.]/g, ''))} className="h-7 w-24 rounded-md border bg-field px-2 text-xs" placeholder="₹ amount" autoFocus />
      <Button size="sm" className="h-7 px-2 text-xs" disabled={!val || !!busy} onClick={() => run('alter')}><BusyLabel busy={busy === 'alter'}>Save</BusyLabel></Button>
      <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => setAlter(false)}>Back</Button>
    </span>
  )
  return (
    <span className="flex shrink-0 items-center gap-1">
      <Button size="sm" className="h-7 px-2 text-xs" disabled={!!busy} onClick={() => run('yes')} title="Recover from the supplier"><BusyLabel busy={busy === 'yes'}>Yes</BusyLabel></Button>
      <Button size="sm" variant="outline" className="h-7 px-2 text-xs" disabled={!!busy} onClick={() => run('no')} title="Let it go"><BusyLabel busy={busy === 'no'}>No</BusyLabel></Button>
      <Button size="sm" variant="outline" className="h-7 px-2 text-xs" disabled={!!busy} onClick={() => setAlter(true)} title="Change the amount">Alter</Button>
    </span>
  )
}

function LorryCard({ c, act }: { c: Card; act: CardActions }) {
  const l = c.load ?? {}
  const docs: any[] = l.documents ?? []
  const checks: any[] = l.checks ?? []
  const ex: any[] = l.exceptions ?? []
  const ok = checks.filter((x) => x.result === 'match').length
  return (
    <div className={shell}>
      <div className={head}>
        <span>Lorry {l.vehicle_no} · Ref {l.ref_no} · Load {l.load_no}</span>
        <OpenLink to={`/purchase/lorries/${l.id}`} />
      </div>
      <div className="space-y-2 px-3 py-2">
        <div className="text-xs text-muted-foreground">{l.party} · {docs.length} documents read · {ok} of {checks.length} checks passed</div>
        <div className="flex flex-wrap gap-1">
          {docs.map((d) => <span key={d.id} className="inline-flex items-center gap-1 rounded-md border bg-muted/40 px-1.5 py-0.5 text-[11px]"><FileText className="h-3 w-3" />{words(d.type)}</span>)}
        </div>
        <ul className="divide-y">{checks.map((x) => <CheckRow key={x.check_key} c={x} />)}</ul>
        {ex.length > 0 && (
          <div className="space-y-1.5 rounded-lg border border-warning/40 bg-warning/5 p-2">
            <div className="text-xs font-semibold">Needs you</div>
            {ex.map((e) => (
              <div key={e.id} className="flex flex-wrap items-center justify-between gap-2 text-[13px]">
                <span>{issue(e.kind)}{e.amount ? ` · ${inr(e.amount, 0)}` : ''}</span>
                <DecideButtons id={e.id} amount={e.amount ? Number(e.amount) : null} act={act} />
              </div>
            ))}
          </div>
        )}
        {l.status !== 'posted' && (
          <div className="flex justify-end pt-1">
            <Button size="sm" variant="outline" className="h-8 text-xs" onClick={() => act.ask(`Post lorry ${l.vehicle_no} (load id ${l.id}) to books`)}>Post to books…</Button>
          </div>
        )}
      </div>
    </div>
  )
}

function NeedsYouCard({ c, act }: { c: Card; act: CardActions }) {
  const items: any[] = c.items ?? []
  return (
    <div className={shell}>
      <div className={head}><span>Needs you · {items.length}</span><OpenLink to="/needs-you" label="All" /></div>
      <ul className="divide-y">
        {items.length === 0 && <li className="px-3 py-3 text-[13px] text-muted-foreground">Nothing waiting. All checks passed.</li>}
        {items.slice(0, 8).map((it, i) => (
          <li key={it.exception_id ?? `x${i}`} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-[13px]">
            <span className="min-w-0 flex-1">{it.text}{it.ref_no ? <span className="text-muted-foreground"> · Ref {it.ref_no}</span> : null}</span>
            {it.exception_id ? <DecideButtons id={it.exception_id} amount={it.amount} act={act} /> : null}
          </li>
        ))}
      </ul>
      {c.accepted_silently > 0 && <div className="border-t px-3 py-1.5 text-[11px] text-muted-foreground">{c.accepted_silently} lorries passed every check and were accepted without asking you this week.</div>}
    </div>
  )
}

function TableCard({ c }: { c: Card }) {
  const rows: any[][] = c.rows ?? []
  const cols: string[] = c.columns ?? []
  return (
    <div className={shell}>
      <div className={head}><span>{c.title}</span><OpenLink to={c.link} /></div>
      <div className="overflow-x-auto">
        <table className="w-full text-[13px]">
          {cols.some(Boolean) && <thead><tr className="text-left text-[11px] uppercase tracking-wide text-muted-foreground">{cols.map((h, i) => <th key={i} className="px-3 py-1.5 font-medium">{h}</th>)}</tr></thead>}
          <tbody className="divide-y">
            {rows.length === 0 && <tr><td className="px-3 py-3 text-muted-foreground" colSpan={cols.length || 1}>Nothing to show.</td></tr>}
            {rows.map((r, i) => <tr key={i}>{r.map((v, j) => <td key={j} className={cn('px-3 py-1.5', j > 0 && 'tabular-nums')}>{v ?? '-'}</td>)}</tr>)}
          </tbody>
        </table>
      </div>
    </div>
  )
}

function StockCard({ c }: { c: Card }) {
  const rows: any[] = c.rows ?? []
  return (
    <div className={shell}>
      <div className={head}><span>Stock now</span><OpenLink to={c.link ?? '/stock'} /></div>
      <table className="w-full text-[13px]">
        <thead><tr className="text-left text-[11px] uppercase tracking-wide text-muted-foreground"><th className="px-3 py-1.5 font-medium">Item</th><th className="px-3 py-1.5 text-right font-medium">Bags</th><th className="px-3 py-1.5 text-right font-medium">Kg</th></tr></thead>
        <tbody className="divide-y">
          {rows.map((r, i) => (
            <tr key={i}><td className="px-3 py-1.5">{r.item}<span className="ml-1 text-[11px] text-muted-foreground">{r.state}</span></td>
              <td className="px-3 py-1.5 text-right tabular-nums">{num(r.bags, 1)}</td><td className="px-3 py-1.5 text-right tabular-nums">{num(r.kg)}</td></tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

function DealCard({ c }: { c: Card }) {
  const po = c.po ?? {}
  const cl = c.clearance
  return (
    <div className={shell}>
      <div className={head}><span>Ref {po.ref_no} · {po.party}</span><OpenLink to={`/purchase/deals/${po.id}`} /></div>
      <div className="grid grid-cols-3 gap-px bg-border text-center">
        {[['Ordered', kg(po.qty_kg)], ['Received', kg(po.received_kg)], ['Short', kg(po.short_kg)]].map(([k, v]) => (
          <div key={k} className="bg-card px-2 py-2"><div className="text-[11px] text-muted-foreground">{k}</div><div className="text-[13px] font-semibold tabular-nums">{v}</div></div>
        ))}
      </div>
      {cl && (
        <div className="space-y-1 px-3 py-2 text-[13px]">
          {[['Billed', inr(cl.billed)], ['TDS 194Q', '− ' + inr(cl.tds)], ['Paid', '− ' + inr(cl.paid)], ...(cl.freight_recovered ? [['Freight recovered', '− ' + inr(cl.freight_recovered)]] : []), ...(cl.debit_notes ? [['Debit notes', '− ' + inr(cl.debit_notes)]] : [])].map(([k, v]) => (
            <div key={k} className="flex justify-between"><span className="text-muted-foreground">{k}</span><span className="tabular-nums">{v}</span></div>
          ))}
          <div className="flex justify-between border-t pt-1 font-semibold"><span>Balance payable</span><span className="tabular-nums">{inr(cl.balance_payable)}</span></div>
        </div>
      )}
    </div>
  )
}

function ChecklistCard({ c }: { c: Card }) {
  const items: any[] = c.items ?? []
  return (
    <div className={shell}>
      <div className={head}><span>{c.title}</span><OpenLink to={c.link} /></div>
      <ol className="divide-y">
        {items.map((it, i) => (
          <li key={it.key ?? i} className="flex items-start gap-2 px-3 py-1.5 text-[13px]">
            <span className="mt-0.5 w-4 shrink-0 text-right text-[11px] tabular-nums text-muted-foreground">{i + 1}</span>
            <span><span className="font-medium">{it.label}</span>{it.value ? <span className="text-muted-foreground"> · {it.value}</span> : null}</span>
          </li>
        ))}
      </ol>
    </div>
  )
}

const PAY: Record<string, string> = { advance: 'Advance', against_lr: 'Against LR', cad: 'Cash against documents', credit: 'Credit' }

/** "Madurai Sri Murugan Traders" -> "Madurai - Sri Murugan Traders" (Tally's Place - Party). */
function tallyName(s: string) {
  const t = s.trim()
  if (t.includes(' - ')) return t
  const [first, ...rest] = t.split(/\s+/)
  return rest.length ? `${first} - ${rest.join(' ')}` : t
}

function NewParty({ name, onCreated }: { name: string; onCreated: (p: { id: number; name: string }) => void }) {
  const [v, setV] = useState(tallyName(name))
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const create = async () => {
    setBusy(true); setErr(null)
    try {
      const l = await api<any>('/masters/ledgers', { body: { name: v.trim(), group: 'Sundry Creditors' } })
      onCreated({ id: l.id, name: l.name })
    } catch (e: any) { setErr(e.message) } finally { setBusy(false) }
  }
  return (
    <div className="col-span-2 space-y-1 rounded-lg border border-dashed border-primary/40 bg-secondary/40 p-2">
      <div className="text-[11px] text-muted-foreground">New party heard. Create its ledger under Sundry Creditors:</div>
      <div className="flex gap-1">
        <input className="h-8 w-full rounded-md border bg-field px-2 text-[13px]" value={v} onChange={(e) => setV(e.target.value)} />
        <Button size="sm" className="h-8 shrink-0 text-xs" onClick={create} disabled={busy || !v.trim()}><BusyLabel busy={busy}>Create</BusyLabel></Button>
      </div>
      {err && <div className="text-[11px] text-destructive">{err}</div>}
    </div>
  )
}

function PoFormCard({ c, act }: { c: Card; act: CardActions }) {
  const [opts, setOpts] = useState<any>(c.options ?? {})
  const [f, setF] = useState<Record<string, any>>({ rate_unit: 'kg', ...c.fields })
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const set = (k: string, v: any) => setF((p) => ({ ...p, [k]: v }))
  const missing = ['party_ledger_id', 'item_id', 'qty_kg', 'rate_input', 'payment_terms', 'delivery_place'].filter((k) => f[k] === undefined || f[k] === null || f[k] === '')
  const save = async () => {
    setBusy(true); setErr(null)
    try { await act.execute(c.token, f); setDone(true) } catch (e: any) { setErr(e.message) } finally { setBusy(false) }
  }
  const field = 'h-8 w-full rounded-md border bg-field px-2 text-[13px] focus:outline-none focus:ring-2 focus:ring-ring'
  const lab = 'text-[11px] font-medium text-muted-foreground'
  return (
    <div className={shell}>
      <div className={head}><span className="inline-flex items-center gap-1.5"><Pencil className="h-3.5 w-3.5" />Purchase deal · draft{c.source ? ` from ${c.source}` : ''}</span></div>
      <div className="grid grid-cols-2 gap-2 px-3 py-2">
        <label className="col-span-2 space-y-0.5"><span className={lab}>Party</span>
          <select className={field} value={f.party_ledger_id ?? ''} onChange={(e) => set('party_ledger_id', e.target.value ? Number(e.target.value) : null)} disabled={done}>
            <option value="">Choose party…</option>{(opts.parties ?? []).map((p: any) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select></label>
        {c.fields?.new_party && !f.party_ledger_id && !done && (
          <NewParty name={c.fields.new_party} onCreated={(p) => { setOpts((o: any) => ({ ...o, parties: [...(o.parties ?? []), p] })); set('party_ledger_id', p.id) }} />
        )}
        <label className="col-span-2 space-y-0.5"><span className={lab}>Commodity</span>
          <select className={field} value={f.item_id ?? ''} onChange={(e) => set('item_id', e.target.value ? Number(e.target.value) : null)} disabled={done}>
            <option value="">Choose item…</option>{(opts.items ?? []).map((p: any) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select></label>
        <label className="space-y-0.5"><span className={lab}>Quantity (kg)</span><input className={field} inputMode="decimal" value={f.qty_kg ?? ''} onChange={(e) => set('qty_kg', e.target.value)} disabled={done} /></label>
        <label className="space-y-0.5"><span className={lab}>Rate</span>
          <span className="flex gap-1"><input className={field} inputMode="decimal" value={f.rate_input ?? ''} onChange={(e) => set('rate_input', e.target.value)} disabled={done} />
            <select className={cn(field, 'w-20')} value={f.rate_unit} onChange={(e) => set('rate_unit', e.target.value)} disabled={done}><option value="kg">/kg</option><option value="qtl">/Qtl</option><option value="mt">/MT</option></select></span></label>
        <label className="space-y-0.5"><span className={lab}>Payment</span>
          <select className={field} value={f.payment_terms ?? ''} onChange={(e) => set('payment_terms', e.target.value)} disabled={done}>
            <option value="">Choose…</option>{(opts.payment_terms ?? Object.keys(PAY)).map((p: string) => <option key={p} value={p}>{PAY[p] ?? p}</option>)}
          </select></label>
        <label className="space-y-0.5"><span className={lab}>Delivery</span>
          <select className={field} value={f.delivery_place ?? ''} onChange={(e) => set('delivery_place', e.target.value)} disabled={done}>
            <option value="">Choose…</option><option value="theni">Theni delivery</option><option value="spot">Spot (we pay freight)</option>
          </select></label>
        <label className="space-y-0.5"><span className={lab}>Cash discount %</span><input className={field} inputMode="decimal" value={f.cd_percent ?? ''} onChange={(e) => set('cd_percent', e.target.value)} disabled={done} /></label>
        <label className="space-y-0.5"><span className={lab}>Broker</span>
          <select className={field} value={f.broker_ledger_id ?? ''} onChange={(e) => set('broker_ledger_id', e.target.value ? Number(e.target.value) : null)} disabled={done}>
            <option value="">No broker</option>{(opts.brokers ?? []).map((p: any) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select></label>
      </div>
      {err && <div className="mx-3 mb-2 rounded-md bg-destructive/10 px-2 py-1.5 text-xs text-destructive">{err}</div>}
      <div className="flex items-center justify-between gap-2 border-t px-3 py-2">
        <span className="text-[11px] text-muted-foreground">{done ? 'Saved.' : missing.length ? `Still needed: ${missing.length}` : 'Ready to save'}</span>
        {!done && <Button size="sm" className="h-8" disabled={busy || missing.length > 0} onClick={save}><BusyLabel busy={busy}>Save deal</BusyLabel></Button>}
      </div>
    </div>
  )
}

function ConfirmCard({ c, act }: { c: Card; act: CardActions }) {
  const [busy, setBusy] = useState(false)
  const [state, setState] = useState<'open' | 'done' | 'cancelled'>('open')
  const [err, setErr] = useState<string | null>(null)
  const go = async () => {
    setBusy(true); setErr(null)
    try { await act.execute(c.token); setState('done') } catch (e: any) { setErr(e.message) } finally { setBusy(false) }
  }
  return (
    <div className={cn(shell, 'border-primary/40')}>
      <div className={head}><span>{c.title}</span><span className="text-[11px] font-normal text-muted-foreground">Needs your OK</span></div>
      <dl className="space-y-1 px-3 py-2 text-[13px]">
        {(c.lines ?? []).map(([k, v]: [string, string]) => <div key={k} className="flex justify-between gap-3"><dt className="text-muted-foreground">{k}</dt><dd className="tabular-nums">{v}</dd></div>)}
      </dl>
      {err && <div className="mx-3 mb-2 rounded-md bg-destructive/10 px-2 py-1.5 text-xs text-destructive">{err}</div>}
      <div className="flex justify-end gap-2 border-t px-3 py-2">
        {state === 'open' && <>
          <Button size="sm" variant="ghost" className="h-8" onClick={() => setState('cancelled')} disabled={busy}>Cancel</Button>
          <Button size="sm" className="h-8" onClick={go} disabled={busy}><BusyLabel busy={busy}>{c.button ?? 'Confirm'}</BusyLabel></Button>
        </>}
        {state === 'done' && <span className="text-xs font-medium text-success">Done</span>}
        {state === 'cancelled' && <span className="text-xs text-muted-foreground">Cancelled</span>}
      </div>
    </div>
  )
}

function NoticeCard({ c }: { c: Card }) {
  return (
    <div className={cn('flex items-start gap-2 rounded-lg border px-3 py-2 text-[13px] ai-fade-in', c.tone === 'warn' ? 'border-warning/40 bg-warning/5' : 'bg-muted/40')}>
      {c.tone === 'warn' ? <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-warning" /> : <Info className="mt-0.5 h-4 w-4 shrink-0 text-primary" />}
      <span>{c.text}</span>
    </div>
  )
}

export function AgentCard({ card, act }: { card: Card; act: CardActions }) {
  switch (card.type) {
    case 'lorry': return <LorryCard c={card} act={act} />
    case 'needs_you': return <NeedsYouCard c={card} act={act} />
    case 'table': return <TableCard c={card} />
    case 'stock': return <StockCard c={card} />
    case 'deal': return <DealCard c={card} />
    case 'checklist': return <ChecklistCard c={card} />
    case 'po_form': return <PoFormCard c={card} act={act} />
    case 'confirm': return <ConfirmCard c={card} act={act} />
    case 'notice': return <NoticeCard c={card} />
    default: return null
  }
}
