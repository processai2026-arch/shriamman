import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Check, X, AlertTriangle, FileText, ArrowUpRight, CircleDashed, Info } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'
import { cn } from '@/lib/utils'
import { ViewCard } from './ViewCard'
import { YieldBreakdownEditor } from '@/components/stock/YieldBreakdownEditor'
import { inr, issue, kg, num, words } from '@/lib/format'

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
        {l.po_progress?.summary && (
          <div className="rounded-md bg-muted/40 px-2.5 py-1.5 text-xs font-medium">{l.po_progress.summary}</div>
        )}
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
        {l.can_post && (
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
            {it.exception_id ? <DecideButtons id={it.exception_id} amount={it.amount} act={act} /> : <OpenLink to={it.link} />}
          </li>
        ))}
      </ul>
      {c.accepted_silently > 0 && <div className="border-t px-3 py-1.5 text-[11px] text-muted-foreground">{c.accepted_silently} lorries passed every check and were accepted without asking you this week.</div>}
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
        <span>{c.title}{items.length > 0 ? ` · ${items.length}` : ''}</span>
        <OpenLink to={c.link} label="Open" />
      </div>
      {items.length === 0 ? (
        <div className="space-y-2.5 px-3 py-3 text-[13px]">
          <p className="text-muted-foreground">No pending tasks right now. Pick a quick task or tell me what you need:</p>
          <div className="flex flex-wrap gap-1.5">
            {['New purchase order', 'Show stock now', 'Show party balances', 'What needs me today?'].map((q) => (
              <Button key={q} size="sm" variant="outline" className="h-7 text-xs" disabled={act.busy} onClick={() => act.ask(q)}>{q}</Button>
            ))}
          </div>
        </div>
      ) : (
        <>
          <ol className="divide-y">
            {visible.map((it) => (
              <li key={it.index} className="flex items-start justify-between gap-2 px-3 py-2 text-[13px]">
                <div className="min-w-0 flex-1 space-y-0.5">
                  <div className="flex flex-wrap items-center gap-1.5">
                    <span className="inline-flex h-4 min-w-[16px] items-center justify-center rounded bg-muted px-1 text-[10px] font-semibold tabular-nums text-muted-foreground">{it.index}</span>
                    <span className="text-[11px] font-medium text-muted-foreground">{it.area}</span>
                  </div>
                  <div className="leading-snug">
                    {it.link ? <Link to={it.link} className="font-medium text-primary hover:underline">{it.label}</Link> : <span>{it.label}</span>}
                  </div>
                </div>
                <Button size="sm" variant="outline" className="mt-0.5 h-7 shrink-0 px-2.5 text-xs" disabled={act.busy} onClick={() => act.ask(it.prompt || `Work on ${it.short || it.label}`)}>
                  Start
                </Button>
              </li>
            ))}
          </ol>
          {items.length > 6 && (
            <div className="border-t px-3 py-1.5 text-center">
              <button type="button" onClick={() => setExpanded((v) => !v)} className="text-xs font-medium text-primary hover:underline">
                {expanded ? 'Show fewer' : `Show all ${items.length} pending items`}
              </button>
            </div>
          )}
          <div className="flex flex-wrap items-center justify-between gap-2 border-t bg-muted/30 px-3 py-2">
            <span className="text-xs text-muted-foreground">Pick a pending task above, or do something else:</span>
            <Button size="sm" variant="secondary" className="h-7 text-xs" disabled={act.busy} onClick={() => act.ask(c.other_task_prompt || 'I want to do another task')}>
              Another task
            </Button>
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
      <div className={head}><span>{c.title}</span><OpenLink to={c.link} /></div>
      <div className="overflow-x-auto">
        <table className="w-full text-[13px]">
          {cols.some(Boolean) && <thead><tr className="text-left text-[11px] uppercase tracking-wide text-muted-foreground">{cols.map((h, i) => <th key={i} className="px-3 py-1.5 font-medium">{h}</th>)}</tr></thead>}
          <tbody className="divide-y">
            {rows.length === 0 && <tr><td className="px-3 py-3 text-muted-foreground" colSpan={cols.length || 1}>Nothing to show.</td></tr>}
            {rows.map((r, i) => <tr key={i}>{r.map((v, j) => <td key={j} className={cn('px-3 py-1.5', j > 0 && 'tabular-nums')}>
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

function PurchaseQuestion({ c, act }: { c: Card; act: CardActions }) {
  const [answer, setAnswer] = useState('')
  const submit = (value: string) => {
    const text = `${c.reply_label ?? c.field}: ${value}`
    if (act.answer) act.answer(text, c.step_id)
    else act.ask(text)
  }
  return (
    <div className={cn(shell, 'space-y-2 px-3 py-2 text-[13px]')}>
      <p>{c.text}</p>
      {c.draft_feedback && <p className="text-xs font-medium text-success" role="status">{c.draft_feedback}</p>}
      {c.phone_review && <p className="rounded-md bg-muted/40 px-2 py-1 text-base font-semibold tabular-nums"
        aria-label="Phone number awaiting confirmation">{c.phone_review}</p>}
      {c.link && <OpenLink to={c.link} label="Open lorry" />}
      <div className="flex flex-wrap gap-1.5">
        {(c.choices ?? []).map((choice: string) => <Button key={choice} size="sm" variant="outline" onClick={() => submit(choice)} disabled={act.busy}>{choice}</Button>)}
        {c.skip && <Button size="sm" variant="outline" onClick={() => submit('skip')} disabled={act.busy}>Skip {c.reply_label ?? c.field}</Button>}
        {c.skip && c.workflow === 'Purchase order draft' && (
          <Button size="sm" variant="secondary" disabled={act.busy}
            onClick={() => (act.answer ? act.answer('skip all optional', c.step_id) : act.ask('skip all optional'))}>
            Skip rest &amp; review
          </Button>
        )}
      </div>
      {c.field && c.field !== 'evidence' && (
        <form className="flex gap-1.5" onSubmit={(e) => { e.preventDefault(); if (answer.trim()) submit(answer.trim()) }}>
          <input className="h-8 min-w-0 flex-1 rounded-md border bg-field px-2" value={answer} onChange={(e) => setAnswer(e.target.value)}
            aria-label={c.phone_review ? 'Corrected phone number' : c.reply_label ?? c.field}
            inputMode={c.field === 'phone' ? 'tel' : undefined} disabled={act.busy} />
          <Button size="sm" variant="outline" type="submit" disabled={!answer.trim() || act.busy}>Send answer</Button>
        </form>
      )}
    </div>
  )
}

function ConfirmCard({ c, act }: { c: Card; act: CardActions }) {
  const [busy, setBusy] = useState(false)
  const [state, setState] = useState<'open' | 'done' | 'cancelled'>('open')
  const [err, setErr] = useState<string | null>(null)
  const go = async (decline = false) => {
    setBusy(true); setErr(null)
    try { await act.execute(c.token, decline ? { decline: true } : undefined); setState(decline ? 'cancelled' : 'done') } catch (e: any) { setErr(e.message) } finally { setBusy(false) }
  }
  return (
    <div className={cn(shell, 'border-primary/40')}>
      <div className={head}><span>{c.title}</span><span className="text-[11px] font-normal text-muted-foreground">
        {state === 'open' ? 'Awaiting confirmation' : state === 'done' ? 'ERP confirmed' : 'Declined'}
      </span></div>
      <dl className="space-y-1 px-3 py-2 text-[13px]">
        {(c.lines ?? []).map(([k, v]: [string, string], index: number) => {
          // A quantity, rate or weight that was not in the user's own words: check it before confirming.
          const check = (c.check as string[] | undefined)?.includes(k)
          return <div key={`${k}-${index}`} className={cn('flex justify-between gap-3', check && '-mx-1 rounded bg-warning/15 px-1')}>
            <dt className="text-muted-foreground">{k}{check && <span className="ml-1 text-[11px] font-semibold text-foreground">· check this</span>}</dt>
            <dd className="text-right [overflow-wrap:anywhere] tabular-nums">{v}</dd></div>
        })}
      </dl>
      {(c.check as string[] | undefined)?.length ? <p className="mx-3 mb-2 flex items-start gap-1.5 text-xs text-muted-foreground">
        <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />I could not find the highlighted figure in what you said. Check it before you confirm.</p> : null}
      {c.note && <p className="mx-3 mb-2 text-xs text-muted-foreground">{c.note}</p>}
      {err && <div className="mx-3 mb-2 rounded-md bg-destructive/10 px-2 py-1.5 text-xs text-destructive">{err}</div>}
      <div className="flex justify-end gap-2 border-t px-3 py-2">
        {state === 'open' && <>
          <Button size="sm" variant="ghost" className="h-8" onClick={() => c.decline ? void go(true) : setState('cancelled')} disabled={busy || act.busy}>{c.decline ? 'No' : 'Cancel'}</Button>
          <Button size="sm" className="h-8" onClick={() => void go()} disabled={busy || act.busy}><BusyLabel busy={busy}>{c.button ?? 'Confirm'}</BusyLabel></Button>
        </>}
        {state === 'done' && <span className="text-xs font-medium text-success">Confirmed by the ERP</span>}
        {state === 'cancelled' && <span className="text-xs text-muted-foreground">Cancelled</span>}
      </div>
    </div>
  )
}

/** The open draft pinned above the message box. onClose sets it aside so the chat can move on; asking resumes it. */
export function WorkflowCard({ card, act, onClose }: { card: Card; act: CardActions; onClose?: () => void }) {
  const question = card.type === 'purchase_question'
  return (
    <section aria-label="Current ERP step" className="max-h-[42vh] overflow-y-auto rounded-xl border bg-background p-2">
      <div className="mb-1.5 flex flex-wrap items-center justify-between gap-1 px-1 text-xs">
        <span className="font-semibold">{card.workflow ?? 'Current ERP step'}</span>
        <span className="flex items-center gap-1.5">
          <span className="text-muted-foreground" role="status">{act.busy ? 'Waiting for the ERP…'
            : card.phone_review ? 'Draft · phone needs confirmation' : question ? 'Draft · needs your answer' : 'Draft · review required'}</span>
          {onClose && <button type="button" onClick={onClose} disabled={act.busy} aria-label="Close this step" title="Close: set this draft aside and carry on. Ask to continue it any time."
            className="rounded p-0.5 text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-50"><X className="h-3.5 w-3.5" /></button>}
        </span>
      </div>
      {question && (card.draft_lines?.length > 0 || card.skipped?.length > 0) && (
        <details className="mb-1.5 rounded-lg border bg-muted/30 p-2 text-xs">
          <summary className="cursor-pointer font-medium">Draft details{card.skipped?.length ? ` · Skipped ${card.skipped.join(', ')}` : ''}</summary>
          <dl className="mt-2 space-y-1">
            {(card.draft_lines ?? []).map(([label, value]: [string, string]) => <div key={label} className="flex justify-between gap-2">
              <dt className="text-muted-foreground">{label}</dt><dd className="text-right [overflow-wrap:anywhere]">{value}</dd>
            </div>)}
          </dl>
        </details>
      )}
      <AgentCard key={card.token ?? card.step_id ?? card.text} card={card} act={act} />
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
        <span>Yield breakdown · {c.batch_no ?? `Batch #${c.batch_id}`}</span>
        <OpenLink to={c.batch_id ? `/milling/${c.batch_id}` : '/milling'} label="Open batch" />
      </div>
      <div className="p-3">
        <YieldBreakdownEditor batchId={Number(c.batch_id)} initialProposal={c as any} compact />
      </div>
    </div>
  )
}

export function AgentCard({ card, act }: { card: Card; act: CardActions }) {
  switch (card.type) {
    case 'lorry': return <LorryCard c={card} act={act} />
    case 'needs_you': return <NeedsYouCard c={card} act={act} />
    case 'table': return <TableCard c={card} act={act} />
    case 'stock': return <StockCard c={card} />
    case 'deal': return <DealCard c={card} />
    case 'checklist': return <ChecklistCard c={card} />
    case 'milling_yield_box': return <MillingYieldBoxCard c={card} />
    case 'po_form': return <NoticeCard c={{ type: 'notice', text: 'Ask to review this purchase again before saving it.' }} />
    case 'purchase_question': return <PurchaseQuestion c={card} act={act} />
    case 'confirm': return <ConfirmCard c={card} act={act} />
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
