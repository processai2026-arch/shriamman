import { useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { date, inr, issue } from '@/lib/format'
import { Page, PageHeader, Section, Pill, Loadable } from '@/components/page'
import { ClaimActions } from '@/components/ClaimActions'

function DisputeRow({ dispute, canManage, onDone }: { dispute: any; canManage: boolean; onDone: () => void }) {
  const [open, setOpen] = useState(false)
  const [amount, setAmount] = useState(String(dispute.pending_inr ?? dispute.amount_inr ?? ''))
  const [method, setMethod] = useState<'receipt' | 'next_bill_offset'>('receipt')
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)

  const settle = async () => {
    setBusy(true)
    try {
      await api(`/purchase/disputes/${dispute.id}/settle`, {
        body: {
          amount_inr: Number(amount),
          expected_pending_inr: Number(dispute.pending_inr),
          method,
          settlement_note: note.trim() || undefined,
        },
      })
      toast.success(`Dispute #${dispute.id} updated.`)
      setOpen(false)
      onDone()
    } catch (e: any) {
      toast.error(e?.message || 'Could not update dispute.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <li className="space-y-2 px-4 py-3">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="space-y-0.5">
          <p className="text-xs font-semibold text-muted-foreground">
            Agreed dispute #{dispute.id} · {dispute.supplier}{dispute.ref_no ? ` · Ref ${dispute.ref_no}` : ''}
          </p>
          <p className="text-sm">{dispute.reason}</p>
          {dispute.summary && <p className="text-xs text-muted-foreground">{dispute.summary}</p>}
          {dispute.last_reminded_at && (
            <p className="text-xs text-muted-foreground">Last 24h follow-up: {date(dispute.last_reminded_at)}</p>
          )}
        </div>
        <div className="flex items-center gap-2">
          <div className="text-right">
            <p className="text-sm font-semibold tabular-nums">{inr(dispute.pending_inr, 2)}</p>
            {Number(dispute.net_receivable) > Number(dispute.pending_inr) && (
              <p className="text-xs text-amber-700 dark:text-amber-400 tabular-nums">
                Total receivable: {inr(dispute.net_receivable, 2)}
              </p>
            )}
          </div>
          {canManage && (
            <button
              type="button"
              onClick={() => setOpen((v) => !v)}
              className="rounded-md border px-2.5 py-1 text-xs font-medium hover:bg-muted"
            >
              {open ? 'Close' : 'Mark received / settle'}
            </button>
          )}
        </div>
      </div>
      {open && canManage && (
        <div className="flex flex-wrap items-end gap-2 rounded-md border bg-muted/30 p-3">
          <label className="space-y-1 text-xs">
            <span className="block text-muted-foreground">Amount (₹)</span>
            <input
              type="number"
              step="0.01"
              min="0.01"
              max={dispute.pending_inr}
              value={amount}
              onChange={(e) => setAmount(e.target.value)}
              className="w-32 rounded-md border bg-background px-2 py-1 text-sm tabular-nums"
            />
          </label>
          <label className="space-y-1 text-xs">
            <span className="block text-muted-foreground">Settlement method</span>
            <select
              value={method}
              onChange={(e) => setMethod(e.target.value as 'receipt' | 'next_bill_offset')}
              className="rounded-md border bg-background px-2 py-1 text-sm"
            >
              <option value="receipt">Received from supplier</option>
              <option value="next_bill_offset">Adjusted on next bill</option>
            </select>
          </label>
          <label className="min-w-[180px] flex-1 space-y-1 text-xs">
            <span className="block text-muted-foreground">Note (optional)</span>
            <input
              type="text"
              value={note}
              onChange={(e) => setNote(e.target.value)}
              placeholder="Receipt reference or bill adjustment note"
              className="w-full rounded-md border bg-background px-2 py-1 text-sm"
            />
          </label>
          <button
            type="button"
            disabled={busy || !Number(amount)}
            onClick={settle}
            className="rounded-md bg-primary px-3 py-1.5 text-xs font-medium text-primary-foreground disabled:opacity-50"
          >
            {busy ? 'Saving…' : 'Confirm settlement'}
          </button>
        </div>
      )}
    </li>
  )
}

function NeedsYouList({ items, onDone, focus }: { items: any[]; onDone: () => void; focus: number }) {
  const { seesMoney } = useAuth()
  if (!items.length) return <p className="px-4 py-6 text-center text-sm text-muted-foreground">Nothing waiting for a decision.</p>
  const list = focus ? [...items].sort((a, b) => Number(b.exception_id === focus) - Number(a.exception_id === focus)) : items
  return (
    <ul className="divide-y">
      {list.map((it, i) => (
        <li key={it.exception_id ?? `q${i}`} className="space-y-2 px-4 py-3">
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div>
              <p className="text-xs font-semibold text-muted-foreground">{issue(it.kind)}{it.ref_no ? ` · Ref ${it.ref_no}` : ''}</p>
              <p className="text-sm">
                {it.text}{' '}
                {it.kind === 'lorry_incident' && (
                  <Link to="/purchase/incidents" className="text-xs text-primary hover:underline">Open Problem Box</Link>
                )}
                {it.kind === 'batta_recommendation' && (
                  <Link to="/reports/staff-kpi" className="text-xs text-primary hover:underline">Review in Staff KPI</Link>
                )}
                {it.kind !== 'lorry_incident' && it.kind !== 'batta_recommendation' && it.link && (
                  <Link to={it.link} className="text-xs text-primary hover:underline">Open</Link>
                )}
                {it.kind !== 'lorry_incident' && it.kind !== 'batta_recommendation' && !it.link && it.load_id && (
                  <Link to={`/purchase/lorries/${it.load_id}?tab=decisions`} className="text-xs text-primary hover:underline">Open lorry</Link>
                )}
              </p>
              {it.follow_up_on && <p className="text-sm">Follow up on {date(it.follow_up_on)}{it.follow_up_note && ` · ${it.follow_up_note}`}</p>}
            </div>
            <div className="flex items-center gap-2">
              {Number(it.amount) > 0 && <span className="text-sm font-semibold tabular-nums">{inr(it.amount, 2)}</span>}
              {['yes', 'no', 'alter'].includes(it.status) && <Pill s={it.status} label={it.status === 'yes' ? 'Recover' : it.status === 'no' ? 'Let go' : 'Altered'} />}
            </div>
          </div>
          {seesMoney && it.exception_id ? <ClaimActions id={it.exception_id} status={it.status ?? 'open'} amount={it.amount}
            canLetter={!!it.load_id} initialHistory={it.exception_id === focus} followUp={it.follow_up_on} followUpNote={it.follow_up_note} onChange={onDone} /> : null}
        </li>
      ))}
    </ul>
  )
}

export default function NeedsYou() {
  const [params] = useSearchParams()
  const focus = Number(params.get('claim'))
  const { me, seesMoney, isOwner } = useAuth()
  const canManage = isOwner || me?.role === 'manager'
  const q = useApi<any>('/exceptions')
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const bankPending: any[] = seesMoney ? (q.data.bank_allocations_pending ?? []) : []
      const disputes: any[] = seesMoney ? (q.data.supplier_disputes ?? []) : []
      return (
        <Page>
          <PageHeader title="Needs you" sub="Yes = recover from the supplier · No = let it go · Alter = change the amount (for example split 50/50)" ask="Explain what needs me today and what you suggest" />
          {bankPending.length > 0 && (
            <Section title="Unallocated supplier bank payments" flush>
              <ul className="divide-y">
                {bankPending.map((line) => (
                  <li key={line.bank_line_id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                    <div className="space-y-0.5">
                      <p className="text-xs font-semibold text-muted-foreground">
                        {line.supplier} · {date(line.line_date)} · Bank line #{line.bank_line_id}
                      </p>
                      <p className="text-sm">{line.prompt}</p>
                      {!!line.candidate_pos?.length && (
                        <p className="text-xs text-muted-foreground">
                          Open orders: {line.candidate_pos.map((po: any) => `Ref ${po.ref_no} (${Number(po.qty_kg) / 1000} t)`).join(', ')}
                        </p>
                      )}
                    </div>
                    <div className="flex items-center gap-3">
                      <span className="text-sm font-semibold tabular-nums">{inr(line.amount, 2)}</span>
                      <Link
                        to={line.link || '/bank'}
                        className="rounded-md bg-primary px-3 py-1.5 text-xs font-medium text-primary-foreground hover:opacity-90"
                      >
                        Assign to PO
                      </Link>
                    </div>
                  </li>
                ))}
              </ul>
            </Section>
          )}
          {disputes.length > 0 && (
            <Section title="Supplier receivable disputes (24h follow-up)" flush>
              <ul className="divide-y">
                {disputes.map((d) => (
                  <DisputeRow key={d.id} dispute={d} canManage={canManage} onDone={q.reload} />
                ))}
              </ul>
            </Section>
          )}
          {q.data.waiting?.some((it: any) => it.exception_id === focus) && <Section title="Waiting for supplier" flush>
            <NeedsYouList items={q.data.waiting} onDone={q.reload} focus={focus} />
          </Section>}
          <Section title="To decide" flush><NeedsYouList items={q.data.items} onDone={q.reload} focus={focus} /></Section>
          {q.data.waiting?.length > 0 && !q.data.waiting.some((it: any) => it.exception_id === focus) && <Section title="Waiting for supplier" flush>
            <NeedsYouList items={q.data.waiting} onDone={q.reload} focus={focus} />
          </Section>}
          {q.data.decided?.length > 0 && <Section title="Decided" flush>
            <NeedsYouList items={q.data.decided} onDone={q.reload} focus={focus} />
          </Section>}
          {q.data.accepted_silently_7d > 0 && <p className="text-xs text-muted-foreground">{q.data.accepted_silently_7d} lorries passed every check this week and were accepted without asking you.</p>}
        </Page>
      )
    }}</Loadable>
  )
}
