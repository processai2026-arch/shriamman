import { useEffect, useMemo, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { toast } from 'sonner'
import { Upload, Check, X, RefreshCw } from 'lucide-react'
import { api, ApiError, fileUrl } from '@/lib/api'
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
  status: 'unmatched' | 'suggested' | 'matched' | 'ignored'; suggestion: Suggestion | string | null
  voucher_id: number | null; voucher_no: string | null; voucher_type: string | null; voucher_party: string | null
}
type Suggestion = { ledger_id?: number; name?: string; kind?: 'payment' | 'receipt'; po_id?: number; ref_no?: number; payment_kind?: 'advance' | 'final' }
const sug = (l: Line): Suggestion => (typeof l.suggestion === 'string' ? JSON.parse(l.suggestion) : l.suggestion) ?? {}
const scanColumns = [
  ['date', 'Date'], ['description', 'Description'], ['ref', 'Reference or cheque'],
  ['debit', 'Debit'], ['credit', 'Credit'], ['balance', 'Balance'],
] as const
type ScanRow = { page: number } & Record<(typeof scanColumns)[number][0], string>
type Scan = { id: number; status: string; fields: { rows: ScanRow[] } | null; error: string | null }
type RowCheck = { issues: Record<number, string[]>; transactions: number }
type ImportResult = { lines: number; matched: number; suggested: number; skipped_duplicates: number }
type Bills = { parties: { ledger_id: number; bills: { bill: string; pending: number }[] }[] }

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

function ScanPreview({ scan, bank, onImport, onClose }: {
  scan: Scan; bank: number; onImport: (result: ImportResult) => void; onClose: () => void
}) {
  const [rows, setRows] = useState(scan.fields?.rows ?? [])
  const [checked, setChecked] = useState<{ rows: ScanRow[]; result: RowCheck } | null>(null)
  const [checkError, setCheckError] = useState('')
  const [busy, setBusy] = useState(false)
  const current = checked?.rows === rows ? checked.result : null
  const hasIssues = !!current && Object.keys(current.issues).length > 0
  useEffect(() => {
    let active = true
    setCheckError('')
    const timer = window.setTimeout(() => {
      api<RowCheck>('/bank/check-rows', { body: { rows } })
        .then((result) => { if (active) setChecked({ rows, result }) })
        .catch((e: Error) => { if (active) setCheckError(e.message) })
    }, 250)
    return () => { active = false; window.clearTimeout(timer) }
  }, [rows])

  const save = async () => {
    setBusy(true)
    try {
      onImport(await api<ImportResult>('/bank/import', { body: { bank_ledger_id: bank, document_id: scan.id, rows } }))
      onClose()
    } catch (e) {
      if (e instanceof ApiError && e.extra) setChecked({ rows, result: e.extra as RowCheck })
      toast.error(e instanceof Error ? e.message : 'The import failed. Try again.')
    } finally {
      setBusy(false)
    }
  }
  return (
    <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose() }}>
      <DialogContent className="max-w-6xl">
        <DialogHeader><DialogTitle>Review scanned statement</DialogTitle></DialogHeader>
        <p className="text-sm text-muted-foreground">Fix highlighted rows and remove any extra rows before importing.{' '}
          <a href={fileUrl(scan.id)} target="_blank" rel="noreferrer" className="font-medium text-primary hover:underline">Open the statement</a>
        </p>
        <div className="max-h-[60vh] overflow-auto rounded-md border">
          <Table head={['Page', ...scanColumns.map(([, label]) => label), 'Check', '']} empty={!rows.length}>
            {rows.map((row, index) => {
              const issues = current?.issues[index]
              return <tr key={index} className={cn(issues && 'bg-amber-50 dark:bg-amber-950/30')}>
                <td className={td}>{row.page}</td>
                {scanColumns.map(([key, label]) => (
                  <td key={key} className={td}>
                    <Input className={cn('h-8 min-w-24', key === 'description' && 'min-w-48')}
                      aria-label={`${label}, row ${index + 1}`} value={row[key]} disabled={busy}
                      onChange={(e) => setRows((old) => old.map((entry, i) => i === index ? { ...entry, [key]: e.target.value } : entry))} />
                  </td>
                ))}
                <td className={cn(td, 'min-w-36 text-xs')}>{issues?.join(' ')}</td>
                <td className={td}><Button size="icon" variant="ghost" disabled={busy} aria-label={`Remove row ${index + 1}`}
                  onClick={() => setRows((old) => old.filter((_, i) => i !== index))}><X className="h-4 w-4" /></Button></td>
              </tr>
            })}
          </Table>
        </div>
        <p className={cn('text-sm', (hasIssues || checkError) ? 'text-destructive' : 'text-muted-foreground')} role="status">
          {checkError || (!current ? 'Checking running balances…' : hasIssues ? 'Check the highlighted amounts, dates and balances.'
            : current.transactions ? `${current.transactions} transactions ready to import. The balance check uses the first printed balance as its starting point.`
              : 'No transactions to import.')}
        </p>
        <DialogFooter>
          <Button variant="outline" disabled={busy} onClick={onClose}>Cancel</Button>
          <Button disabled={busy || !current?.transactions || hasIssues} onClick={save}><BusyLabel busy={busy}>Import these lines</BusyLabel></Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

function PostLine({ line, onClose, onSaved }: { line: Line; onClose: () => void; onSaved: () => void }) {
  const s = sug(line)
  const ledgers = useApi<any[]>('/masters/ledgers')
  const [ledger, setLedger] = useState<string>(s.ledger_id ? String(s.ledger_id) : '')
  const [ref, setRef] = useState('')
  const [dealPayment, setDealPayment] = useState(() => s.ledger_id && s.po_id && s.payment_kind
    ? { key: `${s.ledger_id}:Payment`, deal: String(s.po_id), kind: s.payment_kind, reason: '' } : emptyDealPayment)
  const [busy, setBusy] = useState(false)
  const isIn = Number(line.credit) > 0
  const amount = isIn ? Number(line.credit) : Number(line.debit)
  const options = (ledgers.data ?? []).filter((l) => !['Bank Accounts', 'Bank OD A/c'].includes(l.group_name))
  const party = options.find((l) => String(l.id) === ledger)
  const supplier = party?.group_name === 'Sundry Creditors' ? party : undefined
  const dues = useApi<Bills>(supplier ? '/reports/outstandings/payables' : party?.group_name === 'Sundry Debtors' ? '/reports/outstandings/receivables' : null)
  const bills = dues.data?.parties.find((p) => String(p.ledger_id) === ledger)?.bills.filter((bill) => bill.pending > 0) ?? []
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
            {s.name && <p className="text-xs text-muted-foreground">Suggested {s.name}{s.ref_no ? `, Ref ${s.ref_no}` : ''}. Check before posting.</p>}
          </div>
          {supplier && <DealPaymentFields key={supplierKey} ledger={supplier.id} type={type} amount={amount} value={dealPayment} onChange={setDealPayment} />}
          <div className="space-y-1.5"><Label>Against bill (optional)</Label>
            <Input list="bank-bills" value={ref} onChange={(e) => setRef(e.target.value)} placeholder="Bill number" />
            <datalist id="bank-bills">{bills.map((b) => <option key={b.bill} value={b.bill}>{inr(b.pending)} pending</option>)}</datalist>
          </div>
        </div>
        <DialogFooter><Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button onClick={save} disabled={busy || !party}><BusyLabel busy={busy}>Post {isIn ? 'Receipt' : 'Payment'}</BusyLabel></Button></DialogFooter>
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
  const [confirming, setConfirming] = useState<number | null>(null)
  const [scan, setScan] = useState<{ document: Scan; bank: number } | null>(null)
  const fileRef = useRef<HTMLInputElement>(null)

  const all = lines.data ?? []
  const shown = useMemo(() => all.filter((l) => filter === 'all' || (filter === 'matched' ? l.status === 'matched' : ['unmatched', 'suggested'].includes(l.status))), [all, filter])
  const count = (st: string[]) => all.filter((l) => st.includes(l.status)).length

  const imported = (r: ImportResult) => {
    toast.success(`${r.lines} lines imported · ${r.matched} matched to vouchers · ${r.suggested} with a suggested party${r.skipped_duplicates ? ` · ${r.skipped_duplicates} already imported` : ''}`)
    lines.reload()
  }

  const upload = async (f: File | undefined) => {
    if (!f || !bankId) return
    setBusy(true)
    try {
      if (/\.(pdf|jpe?g|png|webp)$/i.test(f.name)) {
        const form = new FormData()
        form.append('file', f)
        const document = await api<Scan>('/bank/scan', { form })
        if (document.status !== 'read' || !document.fields?.rows.length) throw new Error(document.error ?? 'Could not read the statement. Try a clearer copy.')
        setScan({ document, bank: Number(bankId) })
      } else {
        const rows = await readStatement(f)
        imported(await api<ImportResult>('/bank/import', { body: { bank_ledger_id: Number(bankId), rows } }))
      }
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
  const confirmPayment = async (line: Line, suggestion: Suggestion) => {
    setConfirming(line.id)
    try {
      await api(`/bank/lines/${line.id}/post`, { body: { ledger_id: suggestion.ledger_id, po_id: suggestion.po_id,
        payment_kind: suggestion.payment_kind, confirm_suggestion: true } })
      toast.success('Payment posted')
      lines.reload()
    } catch (e) {
      toast.error(e instanceof Error ? e.message : 'Review the bank line before posting.')
    } finally {
      setConfirming(null)
    }
  }

  return (
    <Page>
      <PageHeader title="Bank reconciliation" sub="Upload an Excel or CSV statement, PDF or photo. Review scanned lines before import and confirm suggested payments before posting."
        ask="Which bank lines are still not matched?"
        actions={<>
          <Choice className="w-56" value={bankId} onChange={(next) => { if (!busy) setBank(next) }} placeholder="Choose bank…" options={(banks.data ?? []).map((b) => ({ value: b.id, label: b.name }))} />
          <Button size="sm" variant="outline" disabled={busy || !bankId} onClick={rematch} title="Match open lines to vouchers entered since the upload"><RefreshCw className="h-4 w-4" />Match again</Button>
          <input ref={fileRef} type="file" accept=".xlsx,.xls,.csv,.pdf,.jpg,.jpeg,.png,.webp" className="hidden" onChange={(e) => upload(e.target.files?.[0])} />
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
            const suggestedPayment = s.kind === 'payment' && !!s.po_id && !!s.payment_kind
            return (
              <tr key={l.id} className="hover:bg-muted/30">
                <td className={cn(td, 'whitespace-nowrap')}>{date(l.line_date)}</td>
                <td className={cn(td, 'max-w-[320px]')}><div className="truncate" title={l.description}>{l.description}</div>{l.ref_no && <div className="text-xs text-muted-foreground">{l.ref_no}</div>}</td>
                <td className={tdNum}>{Number(l.debit) ? inr(l.debit, 2) : ''}</td>
                <td className={tdNum}>{Number(l.credit) ? inr(l.credit, 2) : ''}</td>
                <td className={td}><Pill s={l.status} /></td>
                <td className={cn(td, 'text-xs')}>
                  {l.status === 'matched' && l.voucher_id ? <Link className="text-primary hover:underline" to={`/vouchers/${l.voucher_id}/print`}>{l.voucher_type} {l.voucher_no}{l.voucher_party ? ` · ${l.voucher_party}` : ''}</Link>
                    : s.name ? <span>{s.kind === 'receipt' ? 'Receipt from' : 'Payment to'} {s.name}{s.ref_no ? ` · Ref ${s.ref_no}` : ''}
                      {suggestedPayment && <span className="block text-muted-foreground">{s.payment_kind === 'final' ? 'Final payment' : 'Advance'}</span>}
                    </span> : <span className="text-muted-foreground">{l.status === 'ignored' ? 'Not for the books' : 'No party found'}</span>}
                </td>
                <td className={cn(td, 'whitespace-nowrap text-right')}>
                  {['unmatched', 'suggested'].includes(l.status) && <>
                    {suggestedPayment && <Button size="sm" className="mr-1 h-7" disabled={confirming !== null} onClick={() => confirmPayment(l, s)}>
                      <BusyLabel busy={confirming === l.id}><Check className="h-3.5 w-3.5" />Confirm payment</BusyLabel>
                    </Button>}
                    <Button size="sm" variant="outline" className="h-7" disabled={confirming === l.id} onClick={() => setPost(l)}>{suggestedPayment ? 'Review' : 'Post'}</Button>
                    <Button size="sm" variant="ghost" className="ml-1 h-7 px-2" title="Ignore (not for the books)" disabled={confirming === l.id} onClick={() => ignore(l)}><X className="h-3.5 w-3.5" /></Button>
                  </>}
                </td>
              </tr>
            )
          })}
        </Table>
      </Section>
      {post && <PostLine line={post} onClose={() => setPost(null)} onSaved={lines.reload} />}
      {scan && <ScanPreview scan={scan.document} bank={scan.bank} onImport={imported} onClose={() => setScan(null)} />}
    </Page>
  )
}
