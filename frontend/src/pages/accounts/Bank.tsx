import { useEffect, useMemo, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { Upload, X, RefreshCw } from 'lucide-react'
import { api, ApiError, fileUrl } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, inr } from '@/lib/format'
import { Page, PageHeader, Section, Stat, Pill, Table, td, tdNum, Choice } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'
import { BankLineReview, bankCategoryLabel, bankSuggestion, showTally, type Tally, type Line } from './BankLineReview'

const scanColumns = [
  ['date', 'Date'], ['description', 'Description'], ['ref', 'Reference or cheque'],
  ['debit', 'Debit'], ['credit', 'Credit'], ['balance', 'Balance'],
] as const
type ScanRow = { page: number } & Record<(typeof scanColumns)[number][0], string>
type Scan = { id: number | null; status: string; fields: { rows: ScanRow[] } | null; error: string | null }
type RowCheck = { issues: Record<number, string[]>; transactions: number; categories?: Record<number, string> }
type MatchResult = { matched: number; suggested: number; tallies?: Tally[] }
type ImportResult = MatchResult & { lines: number; skipped_duplicates: number }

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

function ScanPreview({ scan, bank, sourceName, onImport, onClose }: {
  scan: Scan; bank: number; sourceName: string; onImport: (result: ImportResult) => void; onClose: () => void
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
      api<RowCheck>('/bank/check-rows', { body: { rows, spreadsheet: scan.id === null } })
        .then((result) => { if (active) setChecked({ rows, result }) })
        .catch((e: Error) => { if (active) setCheckError(e.message) })
    }, 250)
    return () => { active = false; window.clearTimeout(timer) }
  }, [rows, scan.id])

  const save = async () => {
    setBusy(true)
    try {
      onImport(await api<ImportResult>('/bank/import', { body: { bank_ledger_id: bank, document_id: scan.id, source_name: sourceName, review_only: true, rows } }))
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
        <DialogHeader><DialogTitle>Review bank statement</DialogTitle></DialogHeader>
        <p className="text-sm text-muted-foreground">Check the transaction rows before importing. You can review voucher matches and allocations after import.{' '}
          {scan.id !== null && <a href={fileUrl(scan.id)} target="_blank" rel="noreferrer" className="font-medium text-primary hover:underline">Open the statement</a>}
        </p>
        <div className="max-h-[60vh] overflow-auto rounded-md border">
          <Table head={['Row', ...scanColumns.map(([, label]) => label), 'Suggested category / check', '']} empty={!rows.length}>
            {rows.map((row, index) => {
              const issues = current?.issues[index]
              return <tr key={index} className={cn(issues && 'bg-amber-50 dark:bg-amber-950/30')}>
                <td className={td}>{index + 1}</td>
                {scanColumns.map(([key, label]) => (
                  <td key={key} className={td}>
                    <Input className={cn('h-8 min-w-24', key === 'description' && 'min-w-48')}
                      aria-label={`${label}, row ${index + 1}`} value={row[key]} disabled={busy}
                      onChange={(e) => setRows((old) => old.map((entry, i) => i === index ? { ...entry, [key]: e.target.value } : entry))} />
                  </td>
                ))}
                <td className={cn(td, 'min-w-36 text-xs')}>{bankCategoryLabel(current?.categories?.[index])}{issues?.length ? <div>{issues.join(' ')}</div> : null}</td>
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

export default function Bank() {
  const banks = useApi<any[]>('/masters/ledgers?group=Bank%20Accounts')
  const [params, setParams] = useSearchParams()
  const [bank, setBank] = useState(params.get('bank') ?? '')
  const bankId = bank || (banks.data?.[0] ? String(banks.data[0].id) : '')
  const lines = useApi<Line[]>(bankId ? `/bank/lines?bank_ledger_id=${bankId}` : null)
  const [filter, setFilter] = useState<'open' | 'all' | 'matched'>('open')
  const [busy, setBusy] = useState(false)
  const [review, setReview] = useState<Line | null>(null)
  const [scan, setScan] = useState<{ document: Scan; bank: number; sourceName: string } | null>(null)
  const fileRef = useRef<HTMLInputElement>(null)

  useEffect(() => {
    const lineId = Number(params.get('line'))
    if (!lineId || !lines.data || lines.loading) return
    const line = lines.data.find((row) => row.id === lineId)
    if (line && ['unmatched', 'suggested'].includes(line.status)) setReview(line)
    else toast.info('This payment is no longer awaiting allocation.')
    setParams({}, { replace: true })
  }, [params, setParams, lines.data, lines.loading])

  const all = lines.data ?? []
  const shown = useMemo(() => all.filter((l) => filter === 'all' || (filter === 'matched' ? l.status === 'matched' : ['unmatched', 'suggested'].includes(l.status))), [all, filter])
  const count = (st: string[]) => all.filter((l) => st.includes(l.status)).length

  const imported = (r: ImportResult) => {
    toast.success(`${r.lines} lines imported · ${r.matched} matched · ${r.suggested} with suggestions${r.skipped_duplicates ? ` · ${r.skipped_duplicates} already imported` : ''}`)
    r.tallies?.forEach(showTally)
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
        setScan({ document, bank: Number(bankId), sourceName: f.name })
      } else {
        const rows = await readStatement(f)
        const preview = await api<{ rows: ScanRow[] }>('/bank/check-rows', { body: { rows, preview: true } })
        if (!preview.rows.length) throw new Error('No transaction rows found in this statement.')
        setScan({ document: { id: null, status: 'read', fields: preview, error: null }, bank: Number(bankId), sourceName: f.name })
      }
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false); if (fileRef.current) fileRef.current.value = '' }
  }
  const rematch = async () => {
    setBusy(true)
    try {
      const r = await api<MatchResult>('/bank/rematch', { body: { bank_ledger_id: Number(bankId), review_only: true } })
      r.tallies?.forEach(showTally)
      toast.success(r.matched ? `${r.matched} matched · ${r.suggested} suggestions to review` : r.suggested ? `${r.suggested} lines have suggestions to review` : 'No voucher or counterparty suggestions found.')
      lines.reload()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  const ignore = async (l: Line) => {
    try { await api(`/bank/lines/${l.id}/ignore`, { method: 'POST' }); lines.reload() } catch (e: any) { toast.error(e.message) }
  }
  return (
    <Page>
      <PageHeader title="Bank reconciliation" sub="Review Excel, CSV, PDF or photo statements before import. Exact supplier transfers can match posted vouchers automatically. Review other lines before posting."
        ask="Which bank lines are still not matched?"
        actions={<>
          <Choice className="w-56" value={bankId} onChange={(next) => { if (!busy) setBank(next) }} placeholder="Choose bank…" options={(banks.data ?? []).map((b) => ({ value: b.id, label: b.name }))} />
          <Button size="sm" variant="outline" disabled={busy || !bankId} onClick={rematch} title="Refresh suggestions from vouchers entered since the upload"><RefreshCw className="h-4 w-4" />Refresh suggestions</Button>
          <input ref={fileRef} type="file" accept=".xlsx,.xls,.csv,.pdf,.jpg,.jpeg,.png,.webp" className="hidden" onChange={(e) => upload(e.target.files?.[0])} />
          <Button size="sm" disabled={busy || !bankId} onClick={() => fileRef.current?.click()}><BusyLabel busy={busy}><Upload className="h-4 w-4" />Upload statement</BusyLabel></Button>
        </>} />
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat label="To review" value={count(['unmatched', 'suggested'])} tone={count(['unmatched', 'suggested']) ? 'warn' : 'good'} />
        <Stat label="With suggestions" value={count(['suggested'])} />
        <Stat label="Matched" value={count(['matched'])} tone="good" />
        <Stat label="Ignored" value={count(['ignored'])} />
      </div>
      <Section title="Statement lines" flush actions={
        <div className="flex rounded-md border p-0.5 text-xs">
          {(['open', 'matched', 'all'] as const).map((k) => (
            <button key={k} onClick={() => setFilter(k)} className={cn('rounded px-2.5 py-1 capitalize', filter === k ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground')}>{k === 'open' ? 'To review' : k}</button>
          ))}
        </div>}>
        <Table head={['Date', 'Narration', 'Withdrawal', 'Deposit', 'Status', 'Voucher / suggestion', '']} empty={!lines.loading && shown.length === 0}>
          {shown.map((l) => {
            const s = bankSuggestion(l)
            const suggestedPayment = s.kind === 'payment' && !!s.po_id && !!s.payment_kind
            return (
              <tr key={l.id} className="hover:bg-muted/30">
                <td className={cn(td, 'whitespace-nowrap')}>{date(l.line_date)}</td>
                <td className={cn(td, 'max-w-[320px]')}><div className="truncate" title={l.description}>{l.description}</div>{l.ref_no && <div className="text-xs text-muted-foreground">{l.ref_no}</div>}</td>
                <td className={tdNum}>{Number(l.debit) ? inr(l.debit, 2) : ''}</td>
                <td className={tdNum}>{Number(l.credit) ? inr(l.credit, 2) : ''}</td>
                <td className={td}><Pill s={l.status} /></td>
                <td className={cn(td, 'text-xs')}>
                  {l.status === 'matched' && l.voucher_id ? <>
                    <Link className="text-primary hover:underline" to={`/vouchers/${l.voucher_id}/print`}>{l.voucher_type} {l.voucher_no}{l.voucher_party ? ` · ${l.voucher_party}` : ''}</Link>
                    {l.tranche_kg && <div>{Number(l.tranche_kg).toLocaleString('en-IN')} kg tranche</div>}
                    {l.allocation_note && <div className="text-muted-foreground">{l.allocation_note}</div>}
                    {l.voucher_status === 'cancelled' && <div className="text-destructive">Voucher cancelled · check with accounts</div>}
                  </> : s.voucher ? <span>{s.voucher.voucher_type} {s.voucher.voucher_no}{s.voucher.party ? ` · ${s.voucher.party}` : ''}</span>
                    : s.name ? <span>{s.kind === 'receipt' ? 'Receipt from' : 'Payment to'} {s.name}{s.ref_no ? ` · Ref ${s.ref_no}` : ''}
                      {!s.ref_no && !!s.candidate_pos?.length && <span className="block text-muted-foreground">
                        {s.candidate_pos.map((po) => `Ref ${po.ref_no} · ${Number(po.qty_kg) / 1000} t`).join(' / ')}
                      </span>}
                      {suggestedPayment && <span className="block text-muted-foreground">{s.payment_kind === 'final' ? 'Final payment' : 'Advance'}</span>}
                    </span> : <span className="text-muted-foreground">{l.status === 'ignored' ? 'Ignored' : 'Awaiting allocation'}</span>}
                  {(l.category || s.category) && <div className="text-muted-foreground">{bankCategoryLabel(l.category) || `Suggested category · ${bankCategoryLabel(s.category)}`}</div>}
                  {l.review_ref_no && <Link className="block text-primary hover:underline" to={`/purchase/deals/${l.review_po_id}`}>Purchase Ref {l.review_ref_no}</Link>}
                  {l.review_ledger && l.review_ledger !== l.voucher_party && <div className="text-muted-foreground">{l.review_ledger}</div>}
                  {l.document_id ? <a className="block text-primary hover:underline" href={fileUrl(l.document_id)} target="_blank" rel="noreferrer">{l.source_name || 'Scanned statement'}</a>
                    : l.source_name && <div className="text-muted-foreground">{l.source_name}</div>}
                  {['unmatched', 'suggested'].includes(l.status) && l.review_record && <div className="text-muted-foreground">Investigation saved</div>}
                </td>
                <td className={cn(td, 'whitespace-nowrap text-right')}>
                  {['unmatched', 'suggested'].includes(l.status) && <>
                    <Button size="sm" variant="outline" className="h-7" onClick={() => setReview(l)}>Review</Button>
                    <Button size="sm" variant="ghost" className="ml-1 h-7 px-2" aria-label="Ignore line" title="Ignore line" onClick={() => ignore(l)}><X className="h-3.5 w-3.5" /></Button>
                  </>}
                </td>
              </tr>
            )
          })}
        </Table>
      </Section>
      {review && <BankLineReview key={review.id} line={review} onClose={() => setReview(null)} onSaved={lines.reload} />}
      {scan && <ScanPreview scan={scan.document} bank={scan.bank} sourceName={scan.sourceName} onImport={imported} onClose={() => setScan(null)} />}
    </Page>
  )
}
