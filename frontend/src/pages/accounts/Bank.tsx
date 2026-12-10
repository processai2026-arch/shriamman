import { useMemo, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { toast } from 'sonner'
import { Upload, Check, X, RefreshCw } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, inr } from '@/lib/format'
import { Page, PageHeader, Section, Stat, Pill, Table, td, tdNum, Choice } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'
import { DealPaymentFields, dealPaymentBody, emptyDealPayment } from '@/components/DealPaymentFields'

type Line = {
  id: number; line_date: string; description: string; ref_no: string | null; debit: string; credit: string; balance: string | null
  status: 'unmatched' | 'suggested' | 'matched' | 'ignored'; suggestion: { ledger_id?: number; name?: string; kind: 'payment' | 'receipt' } | string | null
  voucher_id: number | null; voucher_no: string | null; voucher_type: string | null; voucher_party: string | null
}
const sug = (l: Line) => (typeof l.suggestion === 'string' ? JSON.parse(l.suggestion) : l.suggestion) ?? {}

/** Bank statement (Excel / CSV) to rows. Banks put a title block above the table: start at the row that has a date column. */
async function readStatement(f: File): Promise<Record<string, unknown>[]> {
  const XLSX = await import('xlsx')
  // CSV stays text (no US month-first guessing of 05/12/2026); real Excel date cells come back as dates.
  const wb = XLSX.read(await f.arrayBuffer(), { type: 'array', cellDates: true, raw: /\.csv$/i.test(f.name) })
  const ws = wb.Sheets[wb.SheetNames[0]]
  const day = (d: Date) => { const n = new Date(d.getTime() + 6 * 3600e3); return `${n.getFullYear()}-${String(n.getMonth() + 1).padStart(2, '0')}-${String(n.getDate()).padStart(2, '0')}` }
  const grid = (XLSX.utils.sheet_to_json<unknown[]>(ws, { header: 1, blankrows: false, raw: true }) as unknown[][]).map((r) => r.map((c) => (c instanceof Date ? day(c) : c)))
  const headerAt = grid.findIndex((r) => r.some((c) => /^(txn |tran |transaction |value |posting )?date$/i.test(String(c ?? '').trim())))
  if (headerAt < 0) throw new Error('Could not find a Date column in this file.')
  const head = (grid[headerAt] ?? []).map((c) => String(c ?? '').trim())
  return grid.slice(headerAt + 1).map((r) => Object.fromEntries(head.map((h, i) => [h, r[i] ?? ''])))
}

function PostLine({ line, onClose, onSaved }: { line: Line; onClose: () => void; onSaved: () => void }) {
  const s = sug(line)
  const ledgers = useApi<any[]>('/masters/ledgers')
  const dues = useApi<any[]>('/sales/dues')
  const [ledger, setLedger] = useState<string>(s.ledger_id ? String(s.ledger_id) : '')
  const [ref, setRef] = useState('')
  const [dealPayment, setDealPayment] = useState(emptyDealPayment)
  const [busy, setBusy] = useState(false)
  const isIn = Number(line.credit) > 0
  const amount = isIn ? Number(line.credit) : Number(line.debit)
  const bills = (dues.data ?? []).filter((d) => String(d.ledger_id) === ledger)
  const options = (ledgers.data ?? []).filter((l) => !['Bank Accounts', 'Bank OD A/c'].includes(l.group_name))
  const supplier = options.find((l) => String(l.id) === ledger && l.group_name === 'Sundry Creditors')
  const type = isIn ? 'Receipt' : 'Payment'
  const supplierKey = supplier ? `${ledger}:${type}` : ''
  const save = async () => {
    setBusy(true)
    try {
      await api(`/bank/lines/${line.id}/post`, { body: { ledger_id: Number(ledger), agst_ref: ref || null, ...dealPaymentBody(dealPayment, supplierKey) } })
      toast.success(`${isIn ? 'Receipt' : 'Payment'} posted`); onSaved(); onClose()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-w-md">
        <DialogHeader><DialogTitle>Post as {isIn ? 'Receipt' : 'Payment'} · {inr(amount, 2)}</DialogTitle></DialogHeader>
        <p className="text-sm text-muted-foreground">{date(line.line_date)} · {line.description}</p>
        <div className="max-h-[60vh] space-y-3 overflow-y-auto">
          <div className="space-y-1.5"><Label>{isIn ? 'Received from' : 'Paid to'} (ledger)</Label>
            <Choice value={ledger} onChange={(v) => { setLedger(v); setRef(''); setDealPayment(emptyDealPayment) }} placeholder="Choose ledger…" options={options.map((l) => ({ value: l.id, label: l.name, meta: l.group_name }))} />
            {s.name && <p className="text-xs text-muted-foreground">Suggested from the narration: {s.name}</p>}
          </div>
          {supplier && <DealPaymentFields key={supplierKey} ledger={supplier.id} type={type} amount={amount} value={dealPayment} onChange={setDealPayment} />}
          <div className="space-y-1.5"><Label>Against bill (optional)</Label>
            <Input list="bank-bills" value={ref} onChange={(e) => setRef(e.target.value)} placeholder="Bill number" />
            <datalist id="bank-bills">{bills.map((b) => <option key={b.bill} value={b.bill}>{inr(b.pending)} pending</option>)}</datalist>
          </div>
        </div>
        <DialogFooter><Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button onClick={save} disabled={busy || !ledger}><BusyLabel busy={busy}>Post {isIn ? 'Receipt' : 'Payment'}</BusyLabel></Button></DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export default function Bank() {
  const banks = useApi<any[]>('/masters/ledgers?group=Bank%20Accounts')
  const [bank, setBank] = useState<string>('')
  const bankId = bank || (banks.data?.[0] ? String(banks.data[0].id) : '')
  const lines = useApi<Line[]>(bankId ? `/bank/lines?bank_ledger_id=${bankId}` : null)
  const [filter, setFilter] = useState<'open' | 'all' | 'matched'>('open')
  const [busy, setBusy] = useState(false)
  const [post, setPost] = useState<Line | null>(null)
  const fileRef = useRef<HTMLInputElement>(null)

  const all = lines.data ?? []
  const shown = useMemo(() => all.filter((l) => filter === 'all' || (filter === 'matched' ? l.status === 'matched' : ['unmatched', 'suggested'].includes(l.status))), [all, filter])
  const count = (st: string[]) => all.filter((l) => st.includes(l.status)).length

  const upload = async (f: File | undefined) => {
    if (!f || !bankId) return
    setBusy(true)
    try {
      const rows = await readStatement(f)
      const r = await api<any>('/bank/import', { body: { bank_ledger_id: Number(bankId), rows } })
      toast.success(`${r.lines} lines imported · ${r.matched} matched to vouchers · ${r.suggested} with a suggested party${r.skipped_duplicates ? ` · ${r.skipped_duplicates} already imported` : ''}`)
      lines.reload()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false); if (fileRef.current) fileRef.current.value = '' }
  }
  const rematch = async () => {
    setBusy(true)
    try {
      const r = await api<{ matched: number; suggested: number }>('/bank/rematch', { body: { bank_ledger_id: Number(bankId) } })
      toast.success(r.matched ? `${r.matched} more lines matched to vouchers` : 'No new matches. Post the open lines or enter the vouchers first.')
      lines.reload()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  const ignore = async (l: Line) => {
    try { await api(`/bank/lines/${l.id}/ignore`, { method: 'POST' }); lines.reload() } catch (e: any) { toast.error(e.message) }
  }

  return (
    <Page>
      <PageHeader title="Bank reconciliation" sub="Upload the bank statement (Excel or CSV). Lines are matched to vouchers already in the books; post the rest in one click."
        ask="Which bank lines are still not matched?"
        actions={<>
          <Choice className="w-56" value={bankId} onChange={setBank} placeholder="Choose bank…" options={(banks.data ?? []).map((b) => ({ value: b.id, label: b.name }))} />
          <Button size="sm" variant="outline" disabled={busy || !bankId} onClick={rematch} title="Match open lines to vouchers entered since the upload"><RefreshCw className="h-4 w-4" />Match again</Button>
          <input ref={fileRef} type="file" accept=".xlsx,.xls,.csv" className="hidden" onChange={(e) => upload(e.target.files?.[0])} />
          <Button size="sm" disabled={busy || !bankId} onClick={() => fileRef.current?.click()}><BusyLabel busy={busy}><Upload className="h-4 w-4" />Upload statement</BusyLabel></Button>
        </>} />
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat label="To post" value={count(['unmatched', 'suggested'])} tone={count(['unmatched', 'suggested']) ? 'warn' : 'good'} />
        <Stat label="Party suggested" value={count(['suggested'])} />
        <Stat label="Matched" value={count(['matched'])} tone="good" />
        <Stat label="Ignored" value={count(['ignored'])} />
      </div>
      <Section title="Statement lines" flush actions={
        <div className="flex rounded-md border p-0.5 text-xs">
          {(['open', 'matched', 'all'] as const).map((k) => (
            <button key={k} onClick={() => setFilter(k)} className={cn('rounded px-2.5 py-1 capitalize', filter === k ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground')}>{k === 'open' ? 'To post' : k}</button>
          ))}
        </div>}>
        <Table head={['Date', 'Narration', 'Withdrawal', 'Deposit', 'Status', 'Voucher / suggestion', '']} empty={!lines.loading && shown.length === 0}>
          {shown.map((l) => {
            const s = sug(l)
            return (
              <tr key={l.id} className="hover:bg-muted/30">
                <td className={cn(td, 'whitespace-nowrap')}>{date(l.line_date)}</td>
                <td className={cn(td, 'max-w-[320px]')}><div className="truncate" title={l.description}>{l.description}</div>{l.ref_no && <div className="text-xs text-muted-foreground">{l.ref_no}</div>}</td>
                <td className={tdNum}>{Number(l.debit) ? inr(l.debit, 2) : ''}</td>
                <td className={tdNum}>{Number(l.credit) ? inr(l.credit, 2) : ''}</td>
                <td className={td}><Pill s={l.status} /></td>
                <td className={cn(td, 'text-xs')}>
                  {l.status === 'matched' && l.voucher_id ? <Link className="text-primary hover:underline" to={`/vouchers/${l.voucher_id}/print`}>{l.voucher_type} {l.voucher_no}{l.voucher_party ? ` · ${l.voucher_party}` : ''}</Link>
                    : s.name ? <span>{s.kind === 'receipt' ? 'Receipt from' : 'Payment to'} {s.name}</span> : <span className="text-muted-foreground">{l.status === 'ignored' ? 'Not for the books' : 'No party found'}</span>}
                </td>
                <td className={cn(td, 'whitespace-nowrap text-right')}>
                  {['unmatched', 'suggested'].includes(l.status) && <>
                    <Button size="sm" variant="outline" className="h-7" onClick={() => setPost(l)}><Check className="h-3.5 w-3.5" />Post</Button>
                    <Button size="sm" variant="ghost" className="ml-1 h-7 px-2" title="Ignore (not for the books)" onClick={() => ignore(l)}><X className="h-3.5 w-3.5" /></Button>
                  </>}
                </td>
              </tr>
            )
          })}
        </Table>
      </Section>
      {post && <PostLine line={post} onClose={() => setPost(null)} onSaved={lines.reload} />}
    </Page>
  )
}
