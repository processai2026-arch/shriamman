import { useState } from 'react'
import { Link } from 'react-router-dom'
import { toast } from 'sonner'
import { api, fileUrl } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, inr } from '@/lib/format'
import { Choice } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { DealPaymentFields, dealPaymentBody, emptyDealPayment } from '@/components/DealPaymentFields'

export type Tally = { tallied?: boolean; tallied_message?: string; tallied_scope?: 'order' | 'supplier' | 'bank_line' }
export function showTally(result: Tally) {
  if (!result.tallied) return
  toast.success(result.tallied_scope === 'bank_line' ? 'Payment reconciled' : 'Tallied — ₹0 balance', {
    description: result.tallied_message, duration: 8000, className: 'text-emerald-700 dark:text-emerald-300',
  })
}

const categories = ['Freight', 'TDS', 'Cash discount', 'Advance', 'Petty expense', 'Other']
export function bankCategoryLabel(category?: string | null) {
  return category === 'Cash discount' ? 'Cash cutting' : category
}

type Voucher = {
  id: number; voucher_no: string; voucher_type: string; voucher_date: string; party: string | null
  ref_no: number | null; categories: string[]; evidence: string[]
}
type Candidate = Voucher & {
  ledger_id: number | null; po_id: number | null; amount: number
  counterparties: { id: number; name: string }[]; evidence_missing: boolean; reference_conflict: boolean; document_conflict: boolean
  document: { id: number; name: string | null } | null
}
export type Suggestion = {
  ledger_id?: number; name?: string; kind?: 'payment' | 'receipt'; po_id?: number; ref_no?: number
  candidate_pos?: { po_id: number; ref_no: number; qty_kg: string; party_ledger_id: number }[]
  payment_kind?: 'advance' | 'final'; category?: string; review?: string; evidence?: string[]; voucher?: Voucher
}
export type Line = {
  id: number; line_date: string; description: string; ref_no: string | null; debit: string; credit: string
  status: 'unmatched' | 'suggested' | 'matched' | 'ignored'; suggestion: Suggestion | string | null
  voucher_id: number | null; voucher_no: string | null; voucher_type: string | null; voucher_party: string | null
  voucher_status: string | null; category: string | null; review_po_id: number | null; review_ref_no: number | null
  review_ledger_id: number | null; review_ledger: string | null; source_name: string | null; document_id: number | null
  tranche_kg: string | null; allocation_note: string | null
  review_record: { action: string; note: string | null } | string | null
}
export const bankSuggestion = (line: Line): Suggestion =>
  (typeof line.suggestion === 'string' ? JSON.parse(line.suggestion) : line.suggestion) ?? {}

type Review = {
  review_token: string; suggestion: Suggestion; candidates: Candidate[]
  recommended_voucher_id: number | null; accounting_evidence: Voucher[]
  categories: string[]; deal_refs: number[]; can_post: boolean; posting_message: string | null
  purchase_posting: { category: string; sources: { id: number; voucher_no: string; ref_no: number; available: number }[] } | null
  source: { kind: 'spreadsheet' | 'scan'; name: string | null; document_id: number | null; page: number | null; available: boolean }
}
type Ledger = { id: number; name: string; group_name: string }
type Deal = { id: number; ref_no: number; party: string; item: string; status: string }
type Bills = { parties: { ledger_id: number; bills: { bill: string; pending: number }[] }[] }
type Action = 'match' | 'investigate' | 'post' | 'purchase'

const stringId = (id: number | null | undefined) => id ? String(id) : ''
const voucherLabel = (v: Voucher) => `${v.voucher_type} ${v.voucher_no}`
const noSelection = { value: 'none', label: 'None' }
const optionalSelection = (value: string) => value === 'none' ? '' : value

function ReviewForm({ line, review, onSaved, onClose, onRefresh }: {
  line: Line; review: Review; onSaved: () => void; onClose: () => void; onRefresh: () => void
}) {
  const s = review.suggestion
  const isReceipt = Number(line.credit) > 0
  const type = isReceipt ? 'Receipt' : 'Payment'
  const amount = Number(isReceipt ? line.credit : line.debit)
  const recommended = review.candidates.find((v) => v.id === review.recommended_voucher_id)
  const investigation = typeof line.review_record === 'string' ? JSON.parse(line.review_record) : line.review_record
  const [action, setAction] = useState<Action>(recommended ? 'match' : 'investigate')
  const [voucherId, setVoucherId] = useState(stringId(recommended?.id))
  const [ledger, setLedger] = useState(stringId(recommended?.ledger_id ?? line.review_ledger_id ?? s.ledger_id))
  const [po, setPo] = useState(stringId(recommended?.po_id ?? line.review_po_id ?? s.po_id))
  const [category, setCategory] = useState(recommended?.categories.length === 1 ? recommended.categories[0] : line.category ?? s.category ?? '')
  const [note, setNote] = useState<string>(investigation?.note ?? '')
  const [tranche, setTranche] = useState('')
  const [allocationNote, setAllocationNote] = useState('')
  const [ref, setRef] = useState('')
  const [dealPayment, setDealPayment] = useState(emptyDealPayment)
  const [sourceIds, setSourceIds] = useState<number[]>([])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const ledgers = useApi<Ledger[]>('/masters/ledgers')
  const deals = useApi<Deal[]>(action === 'post' ? null : '/purchase/deals')
  const voucher = review.candidates.find((v) => String(v.id) === voucherId)
  const ledgerOptions = action === 'match' ? voucher?.counterparties ?? [] : (ledgers.data ?? []).filter((l) =>
    action !== 'post' || !['Bank Accounts', 'Bank OD A/c', 'Cash-in-Hand'].includes(l.group_name))
  const party = ledgers.data?.find((l) => String(l.id) === ledger)
  const guide = review.purchase_posting
  const chosenSources = (guide?.sources ?? []).filter((row) => sourceIds.includes(row.id))
  let remaining = amount
  const allocations = chosenSources.map((row) => {
    const applied = Math.min(Number(row.available), remaining)
    remaining = Math.round((remaining - applied) * 100) / 100
    return { ...row, applied }
  })
  const canPostPurchase = !!guide && !!note.trim() && (guide.sources.length > 0
    ? remaining === 0 && allocations.every((row) => row.applied > 0)
    : !!po && (isReceipt || !!ledger))
  const supplierKey = party?.group_name === 'Sundry Creditors' ? `${ledger}:${type}` : ''
  const postDeal = dealPaymentBody(dealPayment, supplierKey)
  const allocate = !!supplierKey && !isReceipt && !!postDeal.po_id
  const postingRef = postDeal.po_id === s.po_id ? s.ref_no : s.candidate_pos?.find((p) => p.po_id === postDeal.po_id)?.ref_no
  const conflictingRef = (!!review.deal_refs.length && (review.deal_refs.length !== 1 || review.deal_refs[0] !== postingRef))
    || (!!s.po_id && postDeal.po_id !== s.po_id)
  const dues = useApi<Bills>(action === 'post' && party?.group_name === 'Sundry Creditors' ? '/reports/outstandings/payables'
    : action === 'post' && party?.group_name === 'Sundry Debtors' ? '/reports/outstandings/receivables' : null)
  const bills = dues.data?.parties.find((p) => String(p.ledger_id) === ledger)?.bills.filter((bill) => bill.pending > 0) ?? []
  const chooseVoucher = (id: string) => {
    const picked = review.candidates.find((v) => String(v.id) === id)
    setVoucherId(id)
    setLedger(stringId(picked?.ledger_id))
    setPo(stringId(picked?.po_id))
    setCategory(picked?.categories.length === 1 ? picked.categories[0] : '')
    setError('')
  }
  const chooseAction = (next: Action) => {
    setAction(next)
    setError('')
    if (next === 'match') {
      chooseVoucher(voucherId || stringId(recommended?.id))
      return
    }
    setLedger(stringId(line.review_ledger_id ?? s.ledger_id))
    setPo(stringId(line.review_po_id ?? s.po_id))
    setCategory(line.category ?? s.category ?? '')
    setDealPayment(s.ledger_id && s.po_id && s.payment_kind
      ? { key: `${s.ledger_id}:${type}`, deal: String(s.po_id), kind: s.payment_kind, reason: '' } : emptyDealPayment)
  }
  const dealOptions = (deals.data ?? []).filter((d) => d.status !== 'cancelled')
    .map((d) => ({ value: d.id, label: `Ref ${d.ref_no} · ${d.party}`, meta: d.item }))
  if (voucher?.po_id && !dealOptions.some((d) => d.value === voucher.po_id)) {
    dealOptions.unshift({ value: voucher.po_id, label: `Ref ${voucher.ref_no}`, meta: voucher.party ?? '' })
  }
  const noteRequired = action === 'investigate' || action === 'purchase' || (action === 'match' && !!voucher &&
    (voucher.id !== review.recommended_voucher_id || po !== stringId(voucher.po_id)))
  const validTranche = !allocate || !tranche || (Number(tranche) > 0 && Number.isFinite(Number(tranche)))
  const canSave = validTranche && review.source.available && !busy && (!noteRequired || !!note.trim()) &&
    (action === 'investigate' || (action === 'match' ? !!voucher && !voucher.evidence_missing && !voucher.reference_conflict && !voucher.document_conflict
      : action === 'purchase' ? canPostPurchase : review.can_post && !!category && !!party && (!supplierKey || !!postDeal.payment_kind)))

  const save = async () => {
    setBusy(true)
    setError('')
    try {
      let result: Tally
      if (action === 'purchase') {
        result = await api<Tally>(`/bank/lines/${line.id}/post`, { body: {
          review_token: review.review_token, confirm_purchase_post: true, category: guide?.category,
          po_id: guide?.sources.length ? null : Number(po), ledger_id: ledger ? Number(ledger) : null,
          source_voucher_ids: sourceIds, note: note.trim(),
        } })
      } else if (action === 'post') {
        result = await api<Tally>(`/bank/lines/${line.id}/post`, { body: {
          review_token: review.review_token, category, ledger_id: Number(ledger), agst_ref: ref || null,
          ...(allocate ? { tranche_kg: tranche || null, allocation_note: allocationNote.trim() || null } : {}),
          ...postDeal, override_reason: (conflictingRef ? note.trim() : '') || postDeal.override_reason,
          confirm_suggestion: !!s.po_id && postDeal.po_id === s.po_id && postDeal.payment_kind === s.payment_kind && Number(ledger) === s.ledger_id,
        } })
      } else {
        result = await api<Tally>(`/bank/lines/${line.id}/review`, { body: {
          action, review_token: review.review_token, voucher_id: voucher?.id, category: category || null,
          po_id: po ? Number(po) : null, counterparty_ledger_id: ledger ? Number(ledger) : null, note: note.trim() || null,
        } })
      }
      toast.success(action === 'match' ? 'Voucher matched' : action === 'post' || action === 'purchase' ? `${type} posted` : 'Investigation saved')
      showTally(result)
      onSaved()
      onClose()
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not save the bank review.')
    } finally {
      setBusy(false)
    }
  }

  return <>
    <div className="max-h-[65vh] space-y-4 overflow-y-auto pr-1">
      <div className="space-y-1 text-sm">
        <p className="font-medium">{date(line.line_date)} · {isReceipt ? 'Deposit' : 'Withdrawal'} {inr(amount, 2)}</p>
        <p>{line.description}{line.ref_no && <span className="ml-2 text-muted-foreground">{line.ref_no}</span>}</p>
        <p className="text-muted-foreground">
          {review.source.document_id && review.source.available
            ? <a className="text-primary hover:underline" href={fileUrl(review.source.document_id)} target="_blank" rel="noreferrer">
              {review.source.name || 'Open scanned statement'}
            </a> : review.source.name || (review.source.kind === 'scan' ? 'Scanned statement' : 'Imported spreadsheet')}
          {review.source.page && ` · Page ${review.source.page}`}
        </p>
      </div>
      {s.evidence?.length ? <ul className="list-disc space-y-0.5 pl-5 text-sm text-muted-foreground">
        {s.evidence.map((item) => <li key={item}>{item}</li>)}
      </ul> : null}
      {!!review.accounting_evidence.length && <div className="space-y-1 rounded-md border p-3 text-sm">
        <p className="font-medium">Related accounting entries</p>
        {review.accounting_evidence.map((v) => <Link className="block text-primary hover:underline" key={v.id} to={`/vouchers/${v.id}/print`}>
          {voucherLabel(v)} · Ref {v.ref_no} · {v.categories.map(bankCategoryLabel).join(', ')}
        </Link>)}
      </div>}
      <div className="flex flex-wrap gap-2">
        {!!review.candidates.length && <Button size="sm" variant={action === 'match' ? 'default' : 'outline'} disabled={busy}
          onClick={() => chooseAction('match')}>Match existing voucher</Button>}
        {review.can_post && <Button size="sm" variant={action === 'post' ? 'default' : 'outline'} disabled={busy}
          onClick={() => chooseAction('post')}>Enter verified {type.toLowerCase()}</Button>}
        {guide && <Button size="sm" variant={action === 'purchase' ? 'default' : 'outline'} disabled={busy}
          onClick={() => chooseAction('purchase')}>{guide.category === 'Cash discount' ? 'Record cash cutting refund' : `Allocate ${guide.category.toLowerCase()} to purchases`}</Button>}
        <Button size="sm" variant={action === 'investigate' ? 'default' : 'outline'} disabled={busy}
          onClick={() => chooseAction('investigate')}>Keep for investigation</Button>
      </div>
      {action === 'investigate' && <p className="text-sm text-muted-foreground">
        {review.posting_message || 'Check the statement against the purchase deal and enter the verified counterparty and allocation when ready.'}
      </p>}
      {action === 'match' && <div className="space-y-2">
        <Label>Posted voucher</Label>
        <Choice value={voucherId} onChange={chooseVoucher} placeholder="Choose the voucher from the statement evidence…"
          options={review.candidates.map((v) => ({ value: v.id, label: voucherLabel(v), meta: `${date(v.voucher_date)} · ${v.party ?? inr(v.amount, 2)}` }))} />
        {voucher && <div className="space-y-1 rounded-md border p-3 text-sm">
          <Link className="text-primary hover:underline" to={`/vouchers/${voucher.id}/print`}>{voucherLabel(voucher)}</Link>
          <ul className="list-disc pl-5 text-muted-foreground">{voucher.evidence.map((item) => <li key={item}>{item}</li>)}</ul>
          {voucher.document && <a className="text-primary hover:underline" href={fileUrl(voucher.document.id)} target="_blank" rel="noreferrer">
            {voucher.document.name || 'Open supporting payment voucher'}
          </a>}
          {voucher.evidence_missing && <p className="text-destructive">The linked payment document is unavailable. Check the voucher evidence in Accounts.</p>}
        </div>}
      </div>}
      {action === 'purchase' && guide ? (
        guide.sources.length ? <fieldset className="space-y-2 rounded-md border p-3 text-sm">
          <legend className="px-1 font-medium">Posted liabilities for this payment</legend>
          {guide.sources.map((source) => <div key={source.id} className="flex flex-wrap items-center justify-between gap-2">
            <label className="flex items-center gap-2">
              <input type="checkbox" checked={sourceIds.includes(source.id)} disabled={busy} onChange={(e) => {
                setSourceIds((previous) => e.target.checked ? [...previous, source.id] : previous.filter((id) => id !== source.id))
              }} />
              Ref {source.ref_no} · {source.voucher_no} · {inr(source.available, 2)} due
            </label>
            {allocations.find((row) => row.id === source.id)?.applied ? <span>
              Paying {inr(allocations.find((row) => row.id === source.id)!.applied, 2)}
            </span> : null}
          </div>)}
          {remaining > 0 && <p className="text-muted-foreground">{inr(remaining, 2)} to allocate.</p>}
        </fieldset> : <div className="grid gap-3 sm:grid-cols-2">
          <div className="space-y-1.5">
            <Label>Purchase order</Label>
            <Choice value={po} onChange={setPo} placeholder="Choose the purchase order"
              options={dealOptions.filter((deal) => !review.deal_refs.length || review.deal_refs.some((ref) => deal.label.startsWith(`Ref ${ref} ·`)))} />
          </div>
          {!isReceipt && <div className="space-y-1.5">
            <Label>Expense ledger</Label>
            <Choice value={ledger} onChange={setLedger} placeholder="Choose the expense ledger" options={(ledgers.data ?? [])
              .filter((row) => ['Direct Expenses', 'Indirect Expenses'].includes(row.group_name)).map((row) => ({ value: row.id, label: row.name }))} />
          </div>}
        </div>
      ) : <div className="grid gap-3 sm:grid-cols-2">
        <div className="space-y-1.5">
          <Label>Category</Label>
          <Choice value={category} placeholder="Choose a category…" onChange={(value) => setCategory(optionalSelection(value))}
            options={[...(action === 'post' ? [] : [noSelection]), ...(action === 'match'
              ? [...(voucher?.categories ?? []), 'Other'] : action === 'post'
                ? categories.filter((c) => !['TDS', 'Cash discount', 'Freight'].includes(c)) : categories).map((c) => ({ value: c, label: bankCategoryLabel(c) ?? c }))]} />
        </div>
        <div className="space-y-1.5">
          <Label>Counterparty ledger</Label>
          <Choice value={ledger} placeholder="Choose a counterparty ledger…" onChange={(value) => {
            setLedger(optionalSelection(value))
            setRef('')
            setDealPayment(emptyDealPayment)
            setTranche('')
            setAllocationNote('')
          }} options={[...(action === 'post' ? [] : [noSelection]), ...ledgerOptions.map((l) => ({
            value: l.id, label: l.name, meta: 'group_name' in l ? String(l.group_name) : undefined,
          }))]} />
        </div>
      </div>}
      {['match', 'investigate'].includes(action) && <div className="space-y-1.5">
        <Label>Purchase deal</Label>
        <Choice value={po} onChange={(value) => setPo(optionalSelection(value))} placeholder="Choose an existing purchase deal…"
          options={voucher?.po_id && action === 'match' ? dealOptions.filter((d) => d.value === voucher.po_id) : [noSelection, ...dealOptions]} />
      </div>}
      {action === 'post' && <>
        {supplierKey && party && <DealPaymentFields key={supplierKey} ledger={party.id} type={type} amount={amount}
          value={dealPayment} onChange={(next) => {
            setDealPayment(next)
            if (next.deal !== dealPayment.deal) {
              setTranche('')
              setAllocationNote('')
            }
            if (!isReceipt && next.kind && !review.categories.length) setCategory(next.kind === 'advance' ? 'Advance' : 'Other')
          }} />}
        {allocate && <div className="grid gap-3 sm:grid-cols-2">
          <label className="space-y-1 text-sm">Tranche qty (kg)
            <Input type="number" min="0.001" step="0.001" placeholder="Optional" value={tranche} onChange={(e) => setTranche(e.target.value)} />
          </label>
          <label className="space-y-1 text-sm">Allocation note
            <Input maxLength={500} placeholder="Optional delivery details" value={allocationNote} onChange={(e) => setAllocationNote(e.target.value)} />
          </label>
        </div>}
        <div className="space-y-1.5"><Label htmlFor="bank-bill">Against bill (optional)</Label>
          <Input id="bank-bill" list="bank-bills" value={ref} onChange={(e) => setRef(e.target.value)} placeholder="Bill number" />
          <datalist id="bank-bills">{bills.map((b) => <option key={b.bill} value={b.bill}>{inr(b.pending)} pending</option>)}</datalist>
        </div>
      </>}
      {(action !== 'post' || conflictingRef) && <div className="space-y-1.5">
        <Label htmlFor="bank-review-note">{action === 'post' ? 'Owner allocation reason if the deal differs'
          : action === 'purchase' ? 'Payment evidence or approval reference'
            : action === 'investigate' ? 'Investigation note' : noteRequired ? 'Match reason' : 'Review note (optional)'}</Label>
        <Input id="bank-review-note" value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} />
      </div>}
      {(error || !review.source.available) && <p className="text-sm text-destructive" role="alert">{error || review.posting_message}</p>}
    </div>
    <DialogFooter>
      {error && <Button variant="outline" onClick={onRefresh} disabled={busy}>Refresh evidence</Button>}
      <Button variant="outline" onClick={onClose} disabled={busy}>Close</Button>
      <Button onClick={save} disabled={!canSave}><BusyLabel busy={busy}>
        {action === 'match' ? 'Confirm voucher match' : action === 'post' || action === 'purchase' ? `Confirm and post ${type.toLowerCase()}` : 'Save investigation'}
      </BusyLabel></Button>
    </DialogFooter>
  </>
}

export function BankLineReview({ line, onClose, onSaved }: { line: Line; onClose: () => void; onSaved: () => void }) {
  const review = useApi<Review>(`/bank/lines/${line.id}/review`)
  return <Dialog open onOpenChange={(open) => { if (!open) onClose() }}>
    <DialogContent className="max-w-2xl">
      <DialogHeader><DialogTitle>Review statement line</DialogTitle></DialogHeader>
      {review.loading ? <p className="text-sm text-muted-foreground" role="status">Checking posted vouchers and statement evidence…</p>
        : review.error ? <p className="text-sm text-destructive" role="alert">{review.error}</p>
          : review.data && <ReviewForm key={review.data.review_token} line={line} review={review.data}
            onClose={onClose} onSaved={onSaved} onRefresh={review.reload} />}
    </DialogContent>
  </Dialog>
}
