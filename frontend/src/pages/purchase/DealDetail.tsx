import { Link, useParams } from 'react-router-dom'
import { useState } from 'react'
import { toast } from 'sonner'
import { ListChecks, FileText, History } from 'lucide-react'
import { Check, AlertTriangle, CircleDashed, Minus, ShoppingCart, Package, HandCoins, MapPin, User, Sparkles, Scale, Truck, ReceiptText, TrendingDown } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { date, dateTime, inr, kg, num, words } from '@/lib/format'
import { Choice, Stat, Section, Pill, Table, td, tdNum, Loadable, ErrorBox } from '@/components/page'
import { Button } from '@/components/ui/button'
import { askAI } from '@/lib/askAI'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { DetailStats } from '@/components/shared/DetailStats'
import { cn } from '@/lib/utils'
import { api, fileUrl } from '@/lib/api'
import { BusyLabel, SectionLoader } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'
import { DeliverySchedule } from '@/components/purchase/DeliverySchedule'
import { PurchaseVerification } from '@/components/purchase/PurchaseVerification'

const PAY: Record<string, string> = { advance: 'Advance', against_lr: 'Against LR', cad: 'Cash against documents', credit: 'Credit' }
const CL_ICON: Record<string, JSX.Element> = {
  ok: <Check className="h-3.5 w-3.5 text-success" />, issue: <AlertTriangle className="h-3.5 w-3.5 text-destructive" />, pending: <CircleDashed className="h-3.5 w-3.5 text-muted-foreground" />, na: <Minus className="h-3.5 w-3.5 text-muted-foreground" />,
}
const TERMS = [{ value: 'ok', label: 'OK' }, { value: 'issue', label: 'Issue' }, { value: 'na', label: 'Not needed' }]

type DeductionLine = {
  id: number | string; label: string; basis: string; amount: number | string; applied: boolean
  editable: boolean; waiver_note: string | null; voucher_id: number | null
}
type Chart = {
  status: 'draft' | 'approved'; stale: boolean; lines: DeductionLine[]
  totals: { billed: number; deductions: number; tds: number; paid: number; balance_to_pay: number }
}

function SettlementTab({ id, canBuild, onChange }: { id: number; canBuild: boolean; onChange: () => void }) {
  const { isOwner } = useAuth()
  const path = `/purchase/deals/${id}/settlement`
  const q = useApi<{ chart: Chart | null }>(path)
  const chart = q.data?.chart
  const [busy, setBusy] = useState(false)
  const [edit, setEdit] = useState<{ line: DeductionLine; decision: 'apply' | 'waive' } | null>(null)
  const [confirm, setConfirm] = useState<'approve' | 'cancel' | null>(null)
  const [amount, setAmount] = useState('')
  const [note, setNote] = useState('')
  const openLine = (line: DeductionLine, decision: 'apply' | 'waive') => {
    setAmount(String(line.amount)); setNote(decision === 'waive' ? line.waiver_note ?? '' : ''); setEdit({ line, decision })
  }
  const save = async (action: string, body?: unknown, method = 'POST') => {
    setBusy(true)
    try {
      const result = await api<{ chart?: Chart }>(`${path}/${action}`, { method, body })
      if (result.chart) q.setData({ chart: result.chart })
      else q.setData({ chart: null })
      if (action === 'approve' || action === 'cancel') onChange()
      setEdit(null); setConfirm(null); toast.success(action === 'approve' ? 'Settlement approved' : action === 'cancel' ? 'Settlement approval cancelled' : 'Settlement saved')
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => <>
      <Section title={<>Settlement {chart && <Pill s={chart.status} />}</>} actions={isOwner && canBuild && <>
        {chart?.status === 'approved' ? <Button size="sm" variant="outline" onClick={() => { setNote(''); setConfirm('cancel') }}>Cancel approval</Button>
          : <>
            <Button size="sm" variant="outline" disabled={busy} onClick={() => save('build')}>{chart ? 'Refresh from books' : 'Build settlement'}</Button>
            {chart && <Button size="sm" disabled={busy || chart.totals.billed <= 0} onClick={() => setConfirm('approve')}>Approve settlement</Button>}
          </>}
      </>}>
        {!chart ? <p className="text-sm text-muted-foreground">{canBuild && isOwner ? 'Build a settlement to review the posted bills, deductions and payments.' : 'There is no settlement chart for this deal.'}</p> : <>
          {chart.stale && <p className="mb-3 text-sm text-destructive">The books changed after approval. Cancel the approval and review a fresh settlement before making a final payment.</p>}
          <Table head={['Line', 'Basis', 'Amount', 'Decision']} empty={!chart.lines.length}>
            {chart.lines.map((line) => (
              <tr key={line.id} className="border-t">
                <td className={td}>{line.label}{line.voucher_id && <Link to={`/vouchers/${line.voucher_id}`} className="block text-xs text-primary hover:underline">View voucher</Link>}</td>
                <td className={td}>{line.basis}{line.waiver_note && <p className="text-xs text-muted-foreground">{line.waiver_note}</p>}</td>
                <td className={tdNum}>{inr(line.amount, 2)}</td>
                <td className={td}>
                  {line.editable && <div className="flex flex-wrap items-center gap-1">
                    <span className="mr-1 text-xs">{line.applied ? 'Applied' : 'Waived'}</span>
                    {isOwner && chart.status === 'draft' && <>
                      <Button size="sm" variant="outline" onClick={() => openLine(line, 'apply')}>Apply</Button>
                      <Button size="sm" variant="outline" onClick={() => openLine(line, 'waive')}>Waive</Button>
                    </>}
                  </div>}
                </td>
              </tr>
            ))}
          </Table>
          <dl className="ml-auto mt-4 max-w-sm space-y-1.5 text-sm">
            {([
              ['Bill value', chart.totals.billed], ['Applied deductions', -chart.totals.deductions],
              ['TDS deducted', -chart.totals.tds], ['Net paid', -chart.totals.paid], ['Balance to pay', chart.totals.balance_to_pay],
            ] as const).map(([label, value], i) => <div key={label} className={cn('flex justify-between gap-4', i === 4 && 'border-t pt-2 font-semibold')}>
              <dt>{label}</dt><dd className="tabular-nums">{inr(value, 2)}</dd>
            </div>)}
          </dl>
        </>}
      </Section>
      <Dialog open={!!edit || !!confirm} onOpenChange={(open) => { if (!open && !busy) { setEdit(null); setConfirm(null) } }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{edit ? `${edit.decision === 'apply' ? 'Apply' : 'Waive'} ${edit.line.label.toLowerCase()}` : confirm === 'approve' ? 'Approve settlement' : 'Cancel settlement approval'}</DialogTitle>
            {confirm && <DialogDescription>{confirm === 'approve' ? 'This books the remaining deductions and locks the chart.' : 'This reverses the vouchers posted during approval. You can then build a new draft.'}</DialogDescription>}
          </DialogHeader>
          {edit?.decision === 'apply' && <label className="space-y-1.5 text-sm"><span>Amount (₹)</span><Input type="number" min="0" step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} /></label>}
          {(edit?.decision === 'waive' || confirm === 'cancel') && <label className="space-y-1.5 text-sm">
            <span>Reason</span><Textarea value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} />
          </label>}
          <DialogFooter>
            <Button variant="outline" disabled={busy} onClick={() => { setEdit(null); setConfirm(null) }}>Back</Button>
            <Button disabled={busy || ((edit?.decision === 'waive' || confirm === 'cancel') && !note.trim())
              || (edit?.decision === 'apply' && (!amount || !Number.isFinite(Number(amount)) || Number(amount) < 0))}
              onClick={() => edit ? save(`lines/${edit.line.id}`, { decision: edit.decision, amount: Number(amount), note }, 'PUT') : confirm && save(confirm, confirm === 'cancel' ? { reason: note } : undefined)}>
              <BusyLabel busy={busy}>{edit ? 'Save line' : confirm === 'approve' ? 'Approve' : 'Reverse approval'}</BusyLabel>
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>}</Loadable>
  )
}

type Credit = {
  id: number; reason: string; status: string; target_kg: string | null; adjusted_rate_per_kg: string | null
  profit_credit_inr: string; remaining_credit_inr: string; applied_load_id: number | null
}

function RateCredits({ id, rate, credits, canAdd, reload }: {
  id: number; rate: number; credits: Credit[]; canAdd: boolean; reload: () => Promise<void>
}) {
  const [edit, setEdit] = useState<'add' | number | null>(null)
  const [kind, setKind] = useState('resale_profit_credit')
  const [resold, setResold] = useState('')
  const [resale, setResale] = useState('')
  const [amount, setAmount] = useState('')
  const [target, setTarget] = useState('')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const resaleCredit = kind === 'resale_profit_credit'
  const credit = resaleCredit ? Number(resold) * (Number(resale) - rate) : Number(amount)
  const adjusted = Number(target) > 0 ? rate - credit / Number(target) : null
  const start = (next: typeof edit) => {
    setEdit(next)
    setReason('')
    setResold('')
    setResale('')
    setAmount('')
    setTarget('')
  }
  const submit = async () => {
    if (busy) return
    setBusy(true)
    try {
      if (edit === 'add') {
        await api(`/purchase/deals/${id}/adjustments`, { body: {
          kind, reason, target_kg: target || null,
          ...(resaleCredit ? { resold_kg: resold, resale_rate: resale } : { profit_credit_inr: amount }),
        } })
      } else {
        await api(`/purchase/adjustments/${edit}/cancel`, { body: { reason } })
      }
      await reload()
      toast.success(edit === 'add' ? 'Credit adjustment approved' : 'Unused credit cancelled')
      start(null)
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Could not save this credit adjustment.')
    } finally { setBusy(false) }
  }
  return <Section title="Rate & Resale Credit Adjustments" actions={canAdd && edit === null &&
    <Button size="sm" variant="outline" onClick={() => start('add')}>Add Credit Adjustment</Button>}>
    <p className="text-sm text-muted-foreground">A matching lower bill rate uses this credit when the lorry posts. The agreed order rate stays unchanged.</p>
    {credits.length > 0 && <ul className="mt-2 divide-y text-sm">
      {credits.map((c) => <li key={c.id} className="flex flex-wrap items-center justify-between gap-2 py-3">
        <div className="space-y-1">
          <p className="font-medium">#{c.id} · {inr(c.profit_credit_inr, 2)} · {c.reason}</p>
          <p className="text-xs text-muted-foreground">
            {c.adjusted_rate_per_kg && <>{inr(c.adjusted_rate_per_kg, 4)}/kg · </>}
            {c.target_kg && <>{kg(c.target_kg)} target · </>}
            {c.status !== 'cancelled' && <>{inr(c.remaining_credit_inr, 2)} remaining </>}
            {c.applied_load_id && <Link className="text-primary hover:underline" to={`/purchase/lorries/${c.applied_load_id}`}>View lorry</Link>}
          </p>
        </div>
        <div className="flex items-center gap-2">
          <Pill s={c.status} label={words(c.status)} />
          {edit === null && ['active', 'partially_applied'].includes(c.status) &&
            <Button size="sm" variant="outline" onClick={() => start(c.id)}>Cancel unused credit</Button>}
        </div>
      </li>)}
    </ul>}
    {edit !== null && <form className="mt-4 space-y-3 rounded-lg border bg-muted/20 p-3 text-sm"
      onSubmit={(e) => { e.preventDefault(); void submit() }}>
      {edit === 'add' ? <>
        <div className="grid gap-3 sm:grid-cols-2">
          <div className="space-y-1"><span>Credit type</span>
            <Choice value={kind} onChange={setKind} options={[
              { value: 'resale_profit_credit', label: 'Resale profit' }, { value: 'rate_credit', label: 'Rate credit' },
              { value: 'quality_offset', label: 'Quality offset' }, { value: 'other', label: 'Other' },
            ]} />
          </div>
          {resaleCredit ? <>
            <label>Resold quantity (kg)<Input required type="number" min="0.001" step="0.001" value={resold} onChange={(e) => setResold(e.target.value)} /></label>
            <label>Resale rate (₹/kg)<Input required type="number" min="0.0001" step="0.0001" value={resale} onChange={(e) => setResale(e.target.value)} /></label>
          </> : <label>Agreed credit (₹)<Input required type="number" min="0.01" step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} /></label>}
          <label>Target quantity (kg, optional)<Input type="number" min="0.001" step="0.001" value={target} onChange={(e) => setTarget(e.target.value)} /></label>
        </div>
        {credit > 0 && <p className="font-medium" role="status">Credit {inr(credit, 2)}
          {adjusted !== null && <> · Adjusted rate {inr(adjusted, 4)}/kg</>}</p>}
      </> : <p className="font-medium">Cancel the remaining credit on adjustment #{edit}</p>}
      <label className="block">Reason<Input required maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} /></label>
      <div className="flex justify-end gap-2">
        <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => start(null)}>Back</Button>
        <Button type="submit" size="sm" disabled={busy || !reason.trim() || (edit === 'add' && (credit <= 0 || (adjusted !== null && adjusted <= 0)))}>
          <BusyLabel busy={busy}>{edit === 'add' ? 'Approve credit' : 'Confirm cancellation'}</BusyLabel>
        </Button>
      </div>
    </form>}
  </Section>
}

export default function DealDetail() {
  const { id } = useParams()
  const { seesMoney, isOwner, me } = useAuth()
  const q = useApi<any>(`/purchase/deals/${id}`)
  const cl = useApi<any>(seesMoney ? `/purchase/deals/${id}/clearance` : null)
  const docsQ = useApi<any[]>('/documents')
  const [tab, setTab] = useTab('loads', ['loads', 'verification', 'delivery', 'clearance', 'settlement', 'checklist', 'documents', 'activity'] as const)
  const [saving, setSaving] = useState(false)
  const setTerms = async (key?: string, status?: string) => {
    setSaving(true)
    try {
      const path = `/purchase/deals/${id}/checklist`
      if (key) await api(`${path}/${key}`, { method: 'PUT', body: { status } })
      else await api(`${path}/confirm`, { method: 'POST' })
      await q.reload()
      toast.success(key ? 'Checklist updated' : 'Pending terms confirmed')
    } catch (e: any) { toast.error(e.message) } finally { setSaving(false) }
  }
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const po = q.data
      const docs = (docsQ.data ?? []).filter((d) => d.ref_no === po.ref_no)
      const pct = Number(po.qty_kg) > 0 ? Math.min(100, (Number(po.received_kg) / Number(po.qty_kg)) * 100) : 0
      const loads = [
        { title: 'Posted lorries', rows: po.loads_list.filter((l: any) => l.status === 'posted') },
        { title: 'Not yet in the books', rows: po.loads_list.filter((l: any) => !['posted', 'rejected'].includes(l.status)) },
        { title: 'Rejected lorries', rows: po.loads_list.filter((l: any) => l.status === 'rejected') },
      ]
      return (
        <RecordDetailPage>
          <RecordProfileHeader backTo="/purchase/deals" backLabel="Purchase deals" crumb={`Ref ${po.ref_no}`} icon={ShoppingCart}
            eyebrow={`Ref ${po.ref_no} · ${date(po.order_date)}`} status={<Pill s={po.status} />} title={po.party}
            subtitle={<span>{po.item}{po.broker ? ` · Broker ${po.broker}` : ''}</span>}
            facts={[
              { icon: Package, label: 'Commodity', value: po.item },
              { icon: HandCoins, label: 'Payment terms', value: PAY[po.payment_terms] ?? po.payment_terms },
              { icon: MapPin, label: 'Delivery', value: po.delivery_place === 'spot' ? `Spot${po.spot_location ? ' - ' + po.spot_location : ''}` : po.delivery_place === 'theni' ? 'Theni delivery' : '' },
              { icon: User, label: 'Broker', value: po.broker ?? '' },
            ]}
            actions={<>
              {seesMoney && po.status === 'draft' && po.capture_document_id && <Button asChild><Link to={`/purchase/deals/${po.id}/edit`}>Edit draft</Link></Button>}
              <Button variant="outline" onClick={() => askAI(`Ref ${po.ref_no} full status and clearance kanakku`)}><Sparkles className="h-4 w-4 text-primary" />Ask AI</Button>
            </>} />
          <DetailStats>
            <Stat label="Ordered" value={kg(po.qty_kg)} icon={Scale} hint={seesMoney ? `₹${Number(po.rate_per_kg).toFixed(2)} / kg${po.rate_unit !== 'kg' ? ` (₹${po.rate_input}/${po.rate_unit})` : ''}` : undefined} />
            <Stat label="Received at Theni" value={kg(po.received_kg)} icon={Truck} tone="good" hint={`${po.loads} posted · ${num(pct, 1)}% of the deal`} />
            <Stat label="Billed weight" value={kg(po.billed_kg)} icon={ReceiptText} hint="Billing is on origin net weight" />
            <Stat label="Shortage" value={kg(po.short_kg)} icon={TrendingDown} tone={Number(po.short_kg) > 0 ? 'warn' : undefined} hint="Origin minus Theni weighbridge" />
          </DetailStats>
          <div className="h-2 overflow-hidden rounded-full bg-muted"><div className="h-full rounded-full bg-primary transition-all" style={{ width: `${pct}%` }} /></div>

          <RecordTabs value={tab} onChange={setTab} tabs={[
            { value: 'loads', label: 'Loads', icon: Truck, count: po.loads_list.length },
            { value: 'verification', label: 'Verification', icon: ListChecks, hidden: !seesMoney },
            { value: 'delivery', label: 'Delivery schedule', icon: Truck, hidden: !seesMoney },
            { value: 'clearance', label: 'Clearance', icon: HandCoins, hidden: !seesMoney },
            { value: 'settlement', label: 'Settlement', icon: ReceiptText, hidden: !seesMoney },
            { value: 'checklist', label: 'Checklist', icon: ListChecks, count: po.checklist.length },
            { value: 'documents', label: 'Documents', icon: FileText, count: docs.length },
            { value: 'activity', label: 'Activity', icon: History, hidden: !seesMoney },
          ]}>
            {tab === 'loads' && <>
              {loads.filter((g, index) => index === 0 || g.rows.length).map(({ title, rows }) => <Section key={title} title={title} flush>
                <Table head={['Load', 'Lorry', 'Bill', 'Bags', 'Origin kg', 'Theni kg', 'Short', ...(seesMoney ? ['Amount'] : []), 'Status']} empty={!rows.length}>
                  {rows.map((l: any) => (
                    <tr key={l.id} className="hover:bg-muted/40">
                      <td className={td}>{l.load_no}</td>
                      <td className={cn(td, 'font-medium')}><Link className="hover:underline" to={`/purchase/lorries/${l.id}`}>{l.vehicle_no}</Link></td>
                      <td className={td}>{l.bill_no ?? '-'}<div className="text-xs text-muted-foreground">{date(l.bill_date)}</div></td>
                      <td className={tdNum}>{l.bags ?? '-'}</td>
                      <td className={tdNum}>{num(l.origin_net_kg)}</td>
                      <td className={tdNum}>{num(l.theni_net_kg)}</td>
                      <td className={tdNum}>{Number(l.shortage_kg) ? num(l.shortage_kg) : '-'}</td>
                      {seesMoney && <td className={tdNum}>{inr(l.bill_amount)}</td>}
                      <td className={td}><Pill s={l.status} /></td>
                    </tr>
                  ))}
                </Table>
              </Section>)}
              {(isOwner || me?.role === 'manager') && po.adjustments &&
                <RateCredits key={po.id} id={po.id} rate={Number(po.rate_per_kg)} credits={po.adjustments}
                  canAdd={['open', 'complete'].includes(po.status)} reload={q.reload} />}
              {po.note && <Section title="Note"><p className="whitespace-pre-wrap text-sm">{po.note}</p><p className="mt-1 text-xs text-muted-foreground">Source: {words(po.source)}</p></Section>}
            </>}
            {tab === 'clearance' && <>
              {seesMoney && cl.data && (
                <Section title="Clearance (Tally Agst Ref)">
                  <dl className="space-y-1.5 text-sm">
                    <div className="flex justify-between"><dt className="text-muted-foreground">Billed ({num(cl.data.po.billed_kg)} kg)</dt><dd className="tabular-nums">{inr(cl.data.billed)}</dd></div>
                    <div className="flex justify-between"><dt className="text-muted-foreground">TDS 194Q</dt><dd className="tabular-nums">− {inr(cl.data.tds)}</dd></div>
                    {cl.data.payments.map((p: any, i: number) => (
                      <div key={i} className="flex justify-between pl-3 text-xs"><dt className="text-muted-foreground">{date(p.date)} · {p.base_type === 'Receipt' ? 'Supplier refund' : p.payment_kind === 'advance' ? 'Advance' : 'Payment'} {p.voucher_no}{p.narration && ` · ${p.narration}`}</dt><dd className="tabular-nums">{inr(-Number(p.amount), 2)}</dd></div>
                    ))}
                    <div className="flex justify-between"><dt className="text-muted-foreground">Net paid</dt><dd className="tabular-nums">{inr(-cl.data.paid, 2)}</dd></div>
                    {Number(cl.data.freight_recovered) !== 0 && <div className="flex justify-between"><dt className="text-muted-foreground">Freight recovered</dt><dd className="tabular-nums">{inr(-cl.data.freight_recovered, 2)}</dd></div>}
                    {Number(cl.data.debit_notes) !== 0 && <div className="flex justify-between"><dt className="text-muted-foreground">Claim recoveries</dt><dd className="tabular-nums">{inr(-cl.data.debit_notes, 2)}</dd></div>}
                    {(cl.data.cash_discount_expected > 0 || cl.data.cash_discount) ? <div className="flex justify-between">
                      <dt className="text-muted-foreground">Cash cutting{cl.data.cash_discount_status === 'pending' && ' (not yet approved)'}</dt>
                      <dd className="tabular-nums">{cl.data.cash_discount_status === 'waived' ? 'Waived' : inr(-(cl.data.cash_discount_status === 'booked' ? cl.data.cash_discount : cl.data.cash_discount_expected), 2)}</dd>
                    </div> : null}
                    <div className="flex justify-between border-t pt-2 text-base font-semibold"><dt>Balance payable</dt><dd className="tabular-nums">{inr(cl.data.balance_payable)}</dd></div>
                    {!cl.data.matches_ledger && <p className="pt-1 text-xs text-muted-foreground">Party Ledger balance across all deals is {inr(cl.data.ledger_balance)}.</p>}
                  </dl>
                </Section>
              )}
              {seesMoney && Number(cl.data?.pending_loads) > 0 && <Section title="Not yet in the books">
                <p className="text-sm">{cl.data.pending_loads} pending {cl.data.pending_loads === 1 ? 'lorry' : 'lorries'} · {kg(cl.data.pending_kg)} · {inr(cl.data.pending_amount)}</p>
              </Section>}
              {seesMoney && cl.error && <ErrorBox>{cl.error}</ErrorBox>}
              {seesMoney && cl.loading && !cl.data && <SectionLoader label="Working out the clearance" />}
            </>}
            {tab === 'settlement' && seesMoney && <SettlementTab key={po.id} id={po.id} canBuild={['open', 'complete'].includes(po.status)} onChange={cl.reload} />}
            {tab === 'verification' && seesMoney && <PurchaseVerification key={po.id} dealId={po.id} />}
            {tab === 'delivery' && seesMoney && <DeliverySchedule key={po.id} dealId={po.id} onChange={q.reload} />}
            {tab === 'checklist' && <>
              {seesMoney && po.status === 'draft' && po.capture_document_id && <p className="text-sm text-muted-foreground">
                Fill in the missing terms using Edit draft, then confirm the checklist to open the deal for posting.
              </p>}
              <Section title="Deal terms" flush actions={seesMoney && <Button size="sm" onClick={() => void setTerms()}
                disabled={saving || !po.checklist.some((c: any) => c.status === 'pending')}><BusyLabel busy={saving}>Confirm all terms</BusyLabel></Button>}>
                <ol className="divide-y">
                  {po.checklist.map((c: any) => (
                    <li key={c.key} className="flex flex-wrap items-center gap-3 px-4 py-2 text-sm">
                      <span className="min-w-0 flex-1"><span className="font-medium">{c.label}</span>{c.value && <span className="block text-xs text-muted-foreground">{c.value}</span>}</span>
                      {seesMoney ? <Choice className="w-36" value={c.status === 'pending' ? '' : c.status} options={TERMS}
                        ariaLabel={c.label} placeholder={c.status === 'pending' ? 'Pending' : undefined} disabled={saving} onChange={(value) => { if (value) void setTerms(c.key, value) }} />
                        : <span className="flex items-center gap-1.5">{CL_ICON[c.status] ?? CL_ICON.pending}{TERMS.find((t) => t.value === c.status)?.label ?? 'Pending'}</span>}
                    </li>
                  ))}
                </ol>
              </Section>
            </>}
            {tab === 'documents' && (
              <Section title="Documents" flush>
                <Table head={['Document', 'Lorry', 'Status', 'Source', 'Received']} empty={!docsQ.loading && !docs.length}>
                  {docs.map((d: any) => (
                    <tr key={d.id} className="hover:bg-muted/40">
                      <td className={td}><a href={fileUrl(d.id)} target="_blank" rel="noreferrer" className="font-medium capitalize text-primary hover:underline">{words(d.doc_type)}</a><div className="text-xs text-muted-foreground">{d.original_name}</div>
                        {seesMoney && (d.doc_type === 'purchase_register' || d.upload_category === 'purchase_register') &&
                          <Link className="text-primary hover:underline" to={`/purchase/deals/capture/register?document=${d.id}`}>Review register</Link>}</td>
                      <td className={td}>{d.load_id ? <Link className="hover:underline" to={`/purchase/lorries/${d.load_id}`}>{d.vehicle_no}</Link> : '—'}</td>
                      <td className={td}><Pill s={d.status} /></td><td className={cn(td, 'capitalize')}>{words(d.source)}</td><td className={cn(td, 'whitespace-nowrap')}>{dateTime(d.created_at)}</td>
                    </tr>
                  ))}
                </Table>
              </Section>
            )}
            {tab === 'activity' && seesMoney && <ActivityTab entity="purchase_order" id={po.id}
              extra={po.revisions.map((r: any) => ({ at: r.created_at, title: `Changed${r.reason ? ` · ${r.reason}` : ''}` }))} />}
          </RecordTabs>
        </RecordDetailPage>
      )
    }}</Loadable>
  )
}
