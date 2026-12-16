import { useState, type ComponentType } from 'react'
import { Link } from 'react-router-dom'
import {
  Check, X, AlertTriangle, FileText, ArrowUpRight, CircleDashed, Info, Sparkles, ChevronDown, SkipForward,
  Mic, ShieldCheck, Truck, BellRing, Table2, Boxes, ShoppingCart, ListChecks, Factory,
} from 'lucide-react'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'
import { cn } from '@/lib/utils'
import { ViewCard } from './ViewCard'
import { QuestionInputVariety } from './QuestionInputs'
import { YieldBreakdownEditor } from '@/components/stock/YieldBreakdownEditor'
import { inr, issue, kg, num, words } from '@/lib/format'

export type WorkflowStep = {
  key: string
  label: string
  required: boolean
  status: 'done' | 'current' | 'pending' | 'skipped'
  value?: string | null
}

export type Card = { type: string; [k: string]: any }
export type CardActions = {
  /** Decide a confirmation card. */
  execute: (token: string, edits?: Record<string, unknown>) => Promise<void>
  /** Decide an exception straight from a needs-you or lorry card. */
  decide: (exceptionId: number, decision: 'yes' | 'no' | 'alter', amount?: number) => Promise<void>
  /** Send a follow-up message on the user's behalf (e.g. "Post lorry …"). */
  ask: (text: string) => void
  answer?: (text: string, questionStep?: string) => void
  busy?: boolean
}

const shell = 'rounded-2xl border border-border/85 bg-card text-card-foreground shadow-sm ring-1 ring-black/[0.02] overflow-hidden ai-stage-enter'
const head = 'flex items-center justify-between gap-2 border-b border-border/70 bg-muted/35 px-3.5 py-2.5 text-[13px] font-semibold'

function CardHeadTitle({ icon: Icon, children, tone = 'primary' }: {
  icon: ComponentType<{ className?: string }>; children: React.ReactNode; tone?: 'primary' | 'warning' | 'success'
}) {
  return (
    <span className="inline-flex min-w-0 items-center gap-2">
      <span className={cn(
        'grid h-6 w-6 shrink-0 place-items-center rounded-lg',
        tone === 'warning' ? 'bg-warning/15 text-warning' : tone === 'success' ? 'bg-success/15 text-success' : 'bg-primary/10 text-primary',
      )}>
        <Icon className="h-3.5 w-3.5" />
      </span>
      <span className="truncate">{children}</span>
    </span>
  )
}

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
  const allOk = checks.length > 0 && ok === checks.length
  return (
    <div className={shell}>
      <div className={head}>
        <CardHeadTitle icon={Truck}>Lorry {l.vehicle_no} · Ref {l.ref_no} · Load {l.load_no}</CardHeadTitle>
        <span className="flex shrink-0 items-center gap-2">
          {checks.length > 0 && (
            <span className={cn(
              'rounded-full px-2 py-0.5 text-[11px] font-medium tabular-nums',
              allOk ? 'bg-success/15 text-success' : 'bg-muted text-muted-foreground',
            )}>
              {ok}/{checks.length} checks
            </span>
          )}
          <OpenLink to={`/purchase/lorries/${l.id}`} />
        </span>
      </div>
      <div className="space-y-2.5 px-3.5 py-2.5">
        <div className="text-xs text-muted-foreground">{l.party} · {docs.length} documents read · {ok} of {checks.length} checks passed</div>
        {l.po_progress?.summary && (
          <div className="rounded-xl border border-border/60 bg-muted/35 px-3 py-2 text-xs font-medium">{l.po_progress.summary}</div>
        )}
        <div className="flex flex-wrap gap-1.5">
          {docs.map((d) => <span key={d.id} className="inline-flex items-center gap-1 rounded-lg border border-border/70 bg-muted/40 px-2 py-0.5 text-[11px]"><FileText className="h-3 w-3 text-primary/80" />{words(d.type)}</span>)}
        </div>
        <ul className="divide-y divide-border/60">{checks.map((x) => <CheckRow key={x.check_key} c={x} />)}</ul>
        {ex.length > 0 && (
          <div className="space-y-1.5 rounded-xl border border-warning/40 bg-warning/[0.06] p-2.5">
            <div className="text-xs font-semibold">Needs you</div>
            {ex.map((e) => (
              <div key={e.id} className="flex flex-wrap items-center justify-between gap-2 text-[13px]">
                <span>{issue(e.kind)}{e.amount ? ` · ${inr(e.amount, 0)}` : ''}</span>
                <DecideButtons id={e.id} amount={e.amount ? Number(e.amount) : null} act={act} />
              </div>
            ))}
          </div>
        )}
        {l.can_post && (
          <div className="flex justify-end pt-1">
            <Button size="sm" variant="outline" className="h-8 rounded-xl text-xs" onClick={() => act.ask(`Post lorry ${l.vehicle_no} (load id ${l.id}) to books`)}>Post to books…</Button>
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
      <div className={head}>
        <CardHeadTitle icon={AlertTriangle} tone="warning">Needs you · {items.length}</CardHeadTitle>
        <OpenLink to="/needs-you" label="All" />
      </div>
      <ul className="divide-y divide-border/60">
        {items.length === 0 && <li className="px-3.5 py-3 text-[13px] text-muted-foreground">Nothing waiting. All checks passed.</li>}
        {items.slice(0, 8).map((it, i) => (
          <li key={it.exception_id ?? `x${i}`} className="flex flex-wrap items-center justify-between gap-2 px-3.5 py-2.5 text-[13px] transition-colors hover:bg-muted/20">
            <span className="min-w-0 flex-1">{it.text}{it.ref_no ? <span className="text-muted-foreground"> · Ref {it.ref_no}</span> : null}</span>
            {it.exception_id ? <DecideButtons id={it.exception_id} amount={it.amount} act={act} /> : <OpenLink to={it.link} />}
          </li>
        ))}
      </ul>
      {c.accepted_silently > 0 && <div className="border-t border-border/60 bg-muted/20 px-3.5 py-2 text-[11px] text-muted-foreground">{c.accepted_silently} lorries passed every check and were accepted without asking you this week.</div>}
    </div>
  )
}

function BriefingCard({ c, act }: { c: Card; act: CardActions }) {
  const items: any[] = c.items ?? []
  const [expanded, setExpanded] = useState(false)
  const visible = expanded ? items : items.slice(0, 6)
  return (
    <div className={shell}>
      <div className={head}>
        <CardHeadTitle icon={BellRing}>{c.title}</CardHeadTitle>
        <span className="flex shrink-0 items-center gap-2">
          {items.length > 0 && (
            <span className="rounded-full bg-primary/10 px-2 py-0.5 text-[11px] font-semibold tabular-nums text-primary">
              {items.length}
            </span>
          )}
          <OpenLink to={c.link} label="Open" />
        </span>
      </div>
      {items.length === 0 ? (
        <div className="space-y-2.5 px-3.5 py-3 text-[13px]">
          <p className="text-muted-foreground">No pending tasks right now. Pick a quick task or tell me what you need:</p>
          <div className="flex flex-wrap gap-1.5">
            {['Create a purchase order', 'Lorry arrived', 'Show stock now', 'Show party balances'].map((q) => (
              <Button key={q} size="sm" variant="outline" className="h-8 rounded-xl px-3 text-xs font-medium hover:border-primary/50 hover:bg-primary/[0.06] hover:text-primary" disabled={act.busy} onClick={() => act.ask(q)}>{q}</Button>
            ))}
          </div>
        </div>
      ) : (
        <>
          <ol className="divide-y divide-border/60">
            {visible.map((it) => (
              <li key={it.index} className="flex items-start justify-between gap-2.5 px-3.5 py-2.5 text-[13px] transition-colors hover:bg-muted/25">
                <div className="min-w-0 flex-1 space-y-0.5">
                  <div className="flex flex-wrap items-center gap-1.5">
                    <span className="inline-flex h-5 min-w-[20px] items-center justify-center rounded-md bg-primary/10 px-1 text-[11px] font-semibold tabular-nums text-primary">{it.index}</span>
                    <span className="text-[11px] font-medium text-muted-foreground">{it.area}</span>
                  </div>
                  <div className="leading-snug">
                    {it.link ? <Link to={it.link} className="font-medium text-foreground hover:text-primary hover:underline">{it.label}</Link> : <span className="font-medium">{it.label}</span>}
                  </div>
                </div>
                <Button size="sm" variant="outline" className="mt-0.5 h-8 shrink-0 rounded-xl border-primary/35 px-3 text-xs font-medium text-primary hover:bg-primary/[0.08]" disabled={act.busy} onClick={() => act.ask(it.prompt || `Work on ${it.short || it.label}`)}>
                  Start
                </Button>
              </li>
            ))}
          </ol>
          {items.length > 6 && (
            <div className="border-t border-border/60 px-3.5 py-2 text-center">
              <button type="button" onClick={() => setExpanded((v) => !v)} className="text-xs font-medium text-primary hover:underline">
                {expanded ? 'Show fewer' : `Show all ${items.length} pending items`}
              </button>
            </div>
          )}
          <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border/60 bg-muted/25 px-3.5 py-2.5">
            <span className="text-xs text-muted-foreground">Or start something else:</span>
            <div className="flex flex-wrap gap-1.5">
              <Button size="sm" variant="outline" className="h-8 rounded-xl px-2.5 text-xs" disabled={act.busy} onClick={() => act.ask('Create a purchase order')}>
                New PO
              </Button>
              <Button size="sm" variant="secondary" className="h-8 rounded-xl px-2.5 text-xs" disabled={act.busy} onClick={() => act.ask(c.other_task_prompt || 'I want to do another task')}>
                Another task
              </Button>
            </div>
          </div>
        </>
      )}
    </div>
  )
}

function TableCard({ c, act }: { c: Card; act: CardActions }) {
  if (c.briefing) return <BriefingCard c={c} act={act} />
  const rows: any[][] = c.rows ?? []
  const cols: string[] = c.columns ?? []
  return (
    <div className={shell}>
      <div className={head}>
        <CardHeadTitle icon={Table2}>{c.title}</CardHeadTitle>
        <OpenLink to={c.link} />
      </div>
      <div className="overflow-x-auto">
        <table className="w-full text-[13px]">
          {cols.some(Boolean) && (
            <thead>
              <tr className="border-b border-border/60 bg-muted/20 text-left text-[11px] uppercase tracking-wide text-muted-foreground">
                {cols.map((h, i) => <th key={i} className="px-3.5 py-2 font-medium">{h}</th>)}
              </tr>
            </thead>
          )}
          <tbody className="divide-y divide-border/60">
            {rows.length === 0 && <tr><td className="px-3.5 py-3 text-muted-foreground" colSpan={cols.length || 1}>Nothing to show.</td></tr>}
            {rows.map((r, i) => <tr key={i} className="transition-colors hover:bg-muted/20">{r.map((v, j) => <td key={j} className={cn('px-3.5 py-2', j > 0 && 'tabular-nums')}>
              {j === 0 && c.row_links?.[i] ? <Link to={c.row_links[i]} className="font-medium text-primary hover:underline">{v}</Link> : v ?? '-'}
            </td>)}</tr>)}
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
      <div className={head}>
        <CardHeadTitle icon={Boxes}>Stock now</CardHeadTitle>
        <span className="flex shrink-0 items-center gap-2">
          {rows.length > 0 && <span className="rounded-full bg-muted px-2 py-0.5 text-[11px] font-medium tabular-nums text-muted-foreground">{rows.length} items</span>}
          <OpenLink to={c.link ?? '/stock'} />
        </span>
      </div>
      <table className="w-full text-[13px]">
        <thead>
          <tr className="border-b border-border/60 bg-muted/20 text-left text-[11px] uppercase tracking-wide text-muted-foreground">
            <th className="px-3.5 py-2 font-medium">Item</th>
            <th className="px-3.5 py-2 text-right font-medium">Bags</th>
            <th className="px-3.5 py-2 text-right font-medium">Kg</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-border/60">
          {rows.map((r, i) => (
            <tr key={i} className="transition-colors hover:bg-muted/20">
              <td className="px-3.5 py-2 font-medium">{r.item}<span className="ml-1.5 text-[11px] font-normal text-muted-foreground">{r.state}</span></td>
              <td className="px-3.5 py-2 text-right tabular-nums">{num(r.bags, 1)}</td>
              <td className="px-3.5 py-2 text-right font-semibold tabular-nums">{num(r.kg)}</td>
            </tr>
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
      <div className={head}>
        <CardHeadTitle icon={ShoppingCart}>Ref {po.ref_no} · {po.party}</CardHeadTitle>
        <OpenLink to={`/purchase/deals/${po.id}`} />
      </div>
      <div className="grid grid-cols-3 gap-px bg-border/80 text-center">
        {[['Ordered', kg(po.qty_kg)], ['Received', kg(po.received_kg)], ['Short', kg(po.short_kg)]].map(([k, v]) => (
          <div key={k} className="bg-muted/15 px-2 py-2.5"><div className="text-[11px] text-muted-foreground">{k}</div><div className="mt-0.5 text-[13.5px] font-semibold tabular-nums">{v}</div></div>
        ))}
      </div>
      {cl && (
        <div className="space-y-1.5 px-3.5 py-2.5 text-[13px]">
          {[['Billed', inr(cl.billed)], ['TDS 194Q', '− ' + inr(cl.tds)], ['Paid', '− ' + inr(cl.paid)], ...(cl.freight_recovered ? [['Freight recovered', '− ' + inr(cl.freight_recovered)]] : []), ...(cl.debit_notes ? [['Debit notes', '− ' + inr(cl.debit_notes)]] : [])].map(([k, v]) => (
            <div key={k} className="flex justify-between gap-2"><span className="text-muted-foreground">{k}</span><span className="tabular-nums">{v}</span></div>
          ))}
          <div className="flex justify-between rounded-xl border border-primary/20 bg-primary/[0.05] px-2.5 py-2 font-semibold"><span>Balance payable</span><span className="tabular-nums">{inr(cl.balance_payable)}</span></div>
        </div>
      )}
    </div>
  )
}

function ChecklistCard({ c }: { c: Card }) {
  const items: any[] = c.items ?? []
  return (
    <div className={shell}>
      <div className={head}>
        <CardHeadTitle icon={ListChecks}>{c.title}</CardHeadTitle>
        <OpenLink to={c.link} />
      </div>
      <ol className="divide-y divide-border/60">
        {items.map((it, i) => (
          <li key={it.key ?? i} className="flex items-start gap-2.5 px-3.5 py-2 text-[13px]">
            <span className="mt-0.5 inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-md bg-muted text-[11px] font-semibold tabular-nums text-muted-foreground">{i + 1}</span>
            <span><span className="font-medium">{it.label}</span>{it.value ? <span className="text-muted-foreground"> · {it.value}</span> : null}</span>
          </li>
        ))}
      </ol>
    </div>
  )
}

function PurchaseQuestion({ c, act, embedded }: { c: Card; act: CardActions; embedded?: boolean }) {
  const submit = (value: string, rawPrefix?: string) => {
    const text = rawPrefix !== undefined ? `${rawPrefix}${value}` : `${c.reply_label ?? c.field}: ${value}`
    if (act.answer) act.answer(text, c.step_id)
    else act.ask(text)
  }
  const remainingOptional = typeof c.remaining_optional_count === 'number' ? c.remaining_optional_count : undefined
  const showMultiSkip = (remainingOptional ?? 0) >= 2
  const showSkipRest = remainingOptional !== undefined ? remainingOptional >= 2 : c.workflow === 'Purchase order draft'
  return (
    <div className={cn(embedded ? 'space-y-3 p-3.5 text-[13.5px]' : cn(shell, 'space-y-3 p-3.5 text-[13.5px]'))}>
      <div className="space-y-1">
        <p className="text-[14px] font-medium leading-snug text-foreground">{c.text}</p>
        {c.draft_feedback && <p className="text-xs font-medium text-success" role="status">{c.draft_feedback}</p>}
      </div>
      {c.phone_review && (
        <p className="rounded-xl border bg-muted/40 px-3 py-2 text-base font-semibold tabular-nums"
          aria-label="Phone number awaiting confirmation">{c.phone_review}</p>
      )}
      {c.link && <OpenLink to={c.link} label="Open lorry" />}
      <QuestionInputVariety key={`${c.step_id ?? ''}:${c.field ?? ''}:${c.picker ?? ''}:${c.text ?? ''}`} c={c} act={act} submit={submit} />
      {c.skip && (
        <div className="flex flex-wrap items-center gap-1.5 border-t border-border/60 pt-2.5">
          <Button size="sm" variant="ghost" className="h-8 rounded-lg px-2.5 text-xs text-muted-foreground hover:text-foreground" onClick={() => submit('skip')} disabled={act.busy}>
            Skip {c.reply_label ?? c.field}
          </Button>
          {showMultiSkip && (
            <Button
              size="sm"
              variant="outline"
              className="h-8 rounded-lg px-2.5 text-xs font-medium"
              disabled={act.busy}
              onClick={() => (act.answer ? act.answer('skip 2 steps', c.step_id) : act.ask('skip 2 steps'))}
            >
              Skip 2
            </Button>
          )}
          {showSkipRest && (
            <Button size="sm" variant="secondary" className="h-8 rounded-lg px-2.5 text-xs" disabled={act.busy}
              onClick={() => (act.answer ? act.answer('skip all optional', c.step_id) : act.ask('skip all optional'))}>
              <SkipForward className="mr-1 h-3.5 w-3.5" />
              Skip rest &amp; review
            </Button>
          )}
        </div>
      )}
    </div>
  )
}

function ConfirmCard({ c, act, embedded }: { c: Card; act: CardActions; embedded?: boolean }) {
  const [busy, setBusy] = useState(false)
  const [state, setState] = useState<'open' | 'done' | 'cancelled'>('open')
  const [err, setErr] = useState<string | null>(null)
  const go = async (decline = false) => {
    setBusy(true); setErr(null)
    try { await act.execute(c.token, decline ? { decline: true } : undefined); setState(decline ? 'cancelled' : 'done') } catch (e: any) { setErr(e.message) } finally { setBusy(false) }
  }
  const lines: [string, string][] = c.lines ?? []
  return (
    <div className={cn(embedded ? 'overflow-x-hidden bg-card' : cn(shell, 'border-primary/40'))}>
      <div
        aria-hidden
        className={cn(
          'h-1 w-full transition-colors',
          state === 'open'
            ? 'bg-gradient-to-r from-primary via-primary/70 to-emerald-500'
            : state === 'done'
              ? 'bg-success'
              : 'bg-muted-foreground/30',
        )}
      />
      <div className={cn('flex items-center justify-between gap-2 border-b border-border/70 px-3.5 py-2.5 text-[13px] font-semibold', !embedded && 'bg-primary/[0.04]')}>
        <CardHeadTitle icon={state === 'done' ? Check : ShieldCheck} tone={state === 'done' ? 'success' : 'primary'}>
          {c.title}
        </CardHeadTitle>
        <span className={cn(
          'shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-medium',
          state === 'open' ? 'bg-primary/10 text-primary' : state === 'done' ? 'bg-success/15 text-success' : 'bg-muted text-muted-foreground',
        )}>
          {state === 'open' ? 'Awaiting confirmation' : state === 'done' ? 'ERP confirmed' : 'Declined'}
        </span>
      </div>
      <dl className="divide-y divide-border/50 text-[13px]">
        {lines.map(([k, v], index) => {
          // A quantity, rate or weight that was not in the user's own words: check it before confirming.
          const check = (c.check as string[] | undefined)?.includes(k)
          return (
            <div
              key={`${k}-${index}`}
              className={cn(
                'flex items-baseline justify-between gap-3 px-3.5 py-2 transition-colors',
                check
                  ? 'bg-warning/15 ring-1 ring-inset ring-warning/30 hover:bg-warning/20'
                  : cn(index % 2 === 1 ? 'bg-muted/20' : 'bg-card', 'hover:bg-muted/35'),
              )}
            >
              <dt className="text-[12.5px] text-muted-foreground">
                {k}
                {check && <span className="ml-1.5 rounded bg-warning/25 px-1.5 py-0.5 text-[10.5px] font-semibold text-foreground">check this</span>}
              </dt>
              <dd className="text-right text-[13.5px] font-semibold text-foreground [overflow-wrap:anywhere] tabular-nums">{v}</dd>
            </div>
          )
        })}
      </dl>
      {((c.check as string[] | undefined)?.length || c.note || err) ? (
        <div className="space-y-2 px-3.5 py-2.5">
          {(c.check as string[] | undefined)?.length ? <p className="flex items-start gap-1.5 rounded-xl border border-warning/35 bg-warning/10 px-3 py-2 text-xs text-foreground">
            <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0 text-warning" />I could not find the highlighted figure in what you said. Check it before you confirm.</p> : null}
          {c.note && <p className="text-xs text-muted-foreground">{c.note}</p>}
          {err && <div className="rounded-xl bg-destructive/10 px-3 py-2 text-xs text-destructive">{err}</div>}
        </div>
      ) : null}
      <div className="flex items-center justify-end gap-2 border-t border-border/70 bg-muted/20 px-3.5 py-2.5">
        {state === 'open' && <>
          <Button size="sm" variant="outline" className="h-9 rounded-xl px-3.5" onClick={() => c.decline ? void go(true) : setState('cancelled')} disabled={busy || act.busy}>{c.decline ? 'No' : 'Cancel'}</Button>
          <Button size="sm" className="h-9 rounded-xl px-4 font-semibold shadow-sm" onClick={() => void go()} disabled={busy || act.busy}><BusyLabel busy={busy}>{c.button ?? 'Confirm'}</BusyLabel></Button>
        </>}
        {state === 'done' && <span className="inline-flex items-center gap-1 text-xs font-semibold text-success"><Check className="h-3.5 w-3.5" />Confirmed by the ERP</span>}
        {state === 'cancelled' && <span className="text-xs text-muted-foreground">Cancelled</span>}
      </div>
    </div>
  )
}

function WorkflowStepPill({ step: s, compact = false }: { step: WorkflowStep; compact?: boolean }) {
  const pad = compact ? 'px-2 py-0.5 text-[11px]' : 'px-2.5 py-0.5 text-[11.5px]'
  if (s.status === 'done') {
    return (
      <span className={cn('inline-flex max-w-full items-center gap-1 rounded-full border border-emerald-500/30 bg-emerald-500/10 text-foreground', pad)}>
        <Check className={cn('shrink-0 text-emerald-600 dark:text-emerald-400', compact ? 'h-2.5 w-2.5' : 'h-3 w-3')} />
        <span className={compact ? undefined : 'font-medium'}>{s.label}</span>
        {s.value ? (
          <>
            <span className="text-muted-foreground">·</span>
            <span className={cn('truncate', compact ? 'font-medium text-muted-foreground' : 'font-semibold')}>{s.value}</span>
          </>
        ) : null}
      </span>
    )
  }
  if (s.status === 'current') {
    return (
      <span
        aria-current="step"
        className={cn('inline-flex items-center gap-1.5 rounded-full border border-primary/45 bg-primary/10 font-semibold text-primary', pad)}
      >
        <span aria-hidden className="h-1.5 w-1.5 animate-pulse rounded-full bg-primary motion-reduce:animate-none" />
        <span>{s.label}</span>
      </span>
    )
  }
  return (
    <span
      className={cn(
        'inline-flex items-center rounded-full border text-muted-foreground',
        pad,
        s.status === 'skipped'
          ? 'border-transparent bg-muted/65 line-through opacity-75'
          : compact ? 'border-border/60 bg-background/60' : 'border-dashed border-border bg-background/70',
      )}
    >
      <span>{s.label}</span>
    </span>
  )
}

/** The open draft pinned above the message box. onClose sets it aside so the chat can move on; asking resumes it. */
export function WorkflowCard({ card, act, onClose, stage }: { card: Card; act: CardActions; onClose?: () => void; stage?: boolean }) {
  const question = card.type === 'purchase_question'
  const [showAllDraft, setShowAllDraft] = useState(false)
  const draftLines: [string, string][] = Array.isArray(card.draft_lines) ? card.draft_lines : []
  const skipped: string[] = Array.isArray(card.skipped) ? card.skipped : []
  const visibleLines = showAllDraft ? draftLines : draftLines.slice(0, 4)
  const steps: WorkflowStep[] = Array.isArray(card.workflow_steps) ? card.workflow_steps : []
  const hasSteps = question && steps.length > 0
  const requiredSteps = steps.filter((s) => s.required)
  const optionalSteps = steps.filter((s) => !s.required)
  const doneRequiredCount = requiredSteps.filter((s) => s.status === 'done').length
  const remainingRequiredCount = requiredSteps.filter((s) => s.status !== 'done').length
  const requiredPct = requiredSteps.length > 0 ? Math.round((doneRequiredCount / requiredSteps.length) * 100) : 100

  return (
    <section
      aria-label="Current ERP step"
      className={cn(
        'rounded-2xl border border-primary/25 bg-card shadow-md ai-fade-in',
        stage ? 'overflow-x-hidden' : 'max-h-[56dvh] overflow-y-auto overscroll-y-contain ai-scroll',
      )}
    >
      <div className={cn(
        'relative flex flex-wrap items-center justify-between gap-2 border-b border-primary/15 bg-primary/[0.06] px-3.5 py-2.5 backdrop-blur-sm',
        !stage && 'sticky top-0 z-10',
      )}>
        <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-foreground">
          <Sparkles className="h-3.5 w-3.5 text-primary" />
          <span>{card.workflow ?? 'Current ERP step'}</span>
        </span>
        <span className="flex items-center gap-1.5">
          {hasSteps && requiredSteps.length > 0 && (
            <span className="rounded-full border border-border/70 bg-background/90 px-2 py-0.5 text-[11px] font-semibold tabular-nums text-foreground">
              {doneRequiredCount} / {requiredSteps.length} required
            </span>
          )}
          <span className={cn(
            'rounded-full px-2 py-0.5 text-[11px] font-medium',
            act.busy ? 'bg-primary/15 text-primary' : 'border border-border/70 bg-background/80 text-muted-foreground',
          )} role="status">
            {act.busy ? 'Waiting for the ERP…'
              : card.phone_review ? 'Phone needs confirmation' : question ? 'Your turn' : 'Review & confirm'}
          </span>
          {onClose && <button type="button" onClick={onClose} disabled={act.busy} aria-label="Close this step" title="Close: set this draft aside and carry on. Ask to continue it any time."
            className="grid h-7 w-7 place-items-center rounded-lg text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-50"><X className="h-3.5 w-3.5" /></button>}
        </span>
        {hasSteps && requiredSteps.length > 0 && (
          <div aria-hidden className="absolute inset-x-0 bottom-0 h-[3px] overflow-hidden bg-primary/10">
            <div
              className={cn(
                'h-full transition-all duration-500 ease-out motion-reduce:transition-none',
                doneRequiredCount === requiredSteps.length
                  ? 'bg-emerald-500'
                  : 'bg-gradient-to-r from-primary to-emerald-500',
              )}
              style={{ width: `${requiredPct}%` }}
            />
          </div>
        )}
      </div>
      {hasSteps ? (
        <div className="space-y-2 border-b border-border/60 bg-muted/20 px-3.5 py-2.5">
          {requiredSteps.length > 0 && (
            <div className="flex flex-wrap items-center gap-1.5" aria-label="Required steps">
              {requiredSteps.map((s) => <WorkflowStepPill key={s.key} step={s} />)}
            </div>
          )}
          {optionalSteps.length > 0 && (
            <div className="flex flex-wrap items-center gap-1 text-[11px]" aria-label="Optional steps">
              <span className="mr-0.5 font-medium text-muted-foreground">Optional:</span>
              {optionalSteps.map((s) => <WorkflowStepPill key={s.key} step={s} compact />)}
            </div>
          )}
          {remainingRequiredCount >= 2 && (
            <p className="flex items-center gap-1.5 text-[11px] text-muted-foreground">
              <Mic className="h-3 w-3 shrink-0 text-primary/75" />
              <span>Speak one or several details together</span>
            </p>
          )}
        </div>
      ) : question && (draftLines.length > 0 || skipped.length > 0) && (
        <div className="border-b border-border/60 bg-muted/25 px-3.5 py-2">
          <div className="flex flex-wrap items-center gap-1.5">
            {visibleLines.map(([label, value]) => (
              <span key={label} className="inline-flex max-w-full items-center gap-1 rounded-full border border-border/80 bg-background px-2.5 py-0.5 text-[11px]">
                <span className="text-muted-foreground">{label}:</span>
                <span className="truncate font-medium text-foreground">{value}</span>
              </span>
            ))}
            {draftLines.length > 4 && (
              <button
                type="button"
                onClick={() => setShowAllDraft((v) => !v)}
                className="inline-flex items-center gap-0.5 rounded-full px-2 py-0.5 text-[11px] font-medium text-primary hover:bg-primary/10"
              >
                {showAllDraft ? 'Less' : `+${draftLines.length - 4} more`}
                <ChevronDown className={cn('h-3 w-3 transition-transform', showAllDraft && 'rotate-180')} />
              </button>
            )}
            {skipped.length > 0 && (
              <span className="inline-flex items-center rounded-full bg-muted px-2 py-0.5 text-[11px] text-muted-foreground">
                Skipped: {skipped.join(', ')}
              </span>
            )}
          </div>
        </div>
      )}
      <AgentCard key={card.token ?? card.step_id ?? card.text} card={card} act={act} embedded />
    </section>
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

function MillingYieldBoxCard({ c }: { c: Card }) {
  return (
    <div className={shell}>
      <div className={head}>
        <CardHeadTitle icon={Factory}>Yield breakdown · {c.batch_no ?? `Batch #${c.batch_id}`}</CardHeadTitle>
        <OpenLink to={c.batch_id ? `/milling/${c.batch_id}` : '/milling'} label="Open batch" />
      </div>
      <div className="p-3">
        <YieldBreakdownEditor batchId={Number(c.batch_id)} initialProposal={c as any} compact />
      </div>
    </div>
  )
}

export function AgentCard({ card, act, embedded }: { card: Card; act: CardActions; embedded?: boolean }) {
  switch (card.type) {
    case 'lorry': return <LorryCard c={card} act={act} />
    case 'needs_you': return <NeedsYouCard c={card} act={act} />
    case 'table': return <TableCard c={card} act={act} />
    case 'stock': return <StockCard c={card} />
    case 'deal': return <DealCard c={card} />
    case 'checklist': return <ChecklistCard c={card} />
    case 'milling_yield_box': return <MillingYieldBoxCard c={card} />
    case 'po_form': return <NoticeCard c={{ type: 'notice', text: 'Ask to review this purchase again before saving it.' }} />
    case 'purchase_question': return <PurchaseQuestion c={card} act={act} embedded={embedded} />
    case 'confirm': return <ConfirmCard c={card} act={act} embedded={embedded} />
    case 'notice': return <NoticeCard c={card} />
    case 'open_screen': return <OpenedScreen c={card} />
    case 'view': return <ViewCard c={card} />
    default: return null
  }
}

/** The agent moved the window to a screen (open_screen); the link takes the user back there later. */
function OpenedScreen({ c }: { c: Card }) {
  return (
    <div className="inline-flex items-center gap-2 rounded-lg border bg-muted/40 px-3 py-1.5 text-sm">
      <ArrowUpRight className="h-4 w-4 text-primary" />Opened <Link to={c.path} className="font-medium text-primary hover:underline">{c.label}</Link>
    </div>
  )
}
