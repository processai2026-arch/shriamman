import { useRef, useState } from 'react'
import { toast } from 'sonner'
import { Download, Upload, FileSpreadsheet, FileCode2 } from 'lucide-react'
import { api, ApiError, download } from '@/lib/api'
import { useAuth } from '@/contexts/Auth'
import { drCr } from '@/lib/format'
import { Page, PageHeader, Section, Pill, Table, td, tdNum } from '@/components/page'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'
import { cn } from '@/lib/utils'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const fyStart = () => { const n = new Date(); return iso(new Date(n.getMonth() >= 3 ? n.getFullYear() : n.getFullYear() - 1, 3, 1)) }

const IMPORTS = {
  ledgers: ['Ledgers', 'Use Excel or CSV with Name, Under (group), GSTIN, PAN and Opening Balance. Add Dr or Cr for the opening balance. You can also upload Tally masters XML.'],
  items: ['Stock items', 'Use Excel or CSV with Name and Unit. The item name can include the pack size, for example 50kgs Faq Orid.'],
  'opening-bills': ['Opening bills', 'Use Excel or CSV with Party, Bill No, Bill Date, Due Date, Amount and Dr/Cr. Use the full ledger name. Include all opening bills for each party in the file.'],
  'opening-stock': ['Opening stock', 'Use Excel or CSV with Item, Godown, Bags, Kg and Value. Import posts one Opening Stock voucher. You can replace it until stock moves.'],
} as const
type Kind = keyof typeof IMPORTS
type Preview = {
  applied: boolean; summary: Record<string, number>; rows: { row: number | null; action: string; name: string; note: string }[]
  differences?: { party: string; ledger: number; bills: number; difference: number }[]
  difference_token?: string; books_from?: string; voucher_id?: number
}

/** Excel / CSV to rows of {header: value}, in the browser. Tally XML goes to the server as text. */
async function readFile(f: File, kind: Kind): Promise<{ rows?: Record<string, unknown>[]; xml?: string }> {
  if (/\.xml$/i.test(f.name)) return { xml: await f.text() }
  const XLSX = await import('xlsx')
  const wb = XLSX.read(await f.arrayBuffer(), { type: 'array', raw: /\.csv$/i.test(f.name) })
  const ws = wb.Sheets[wb.SheetNames[0]]
  // Tally's Excel exports often have a title block above the header: start at the first row that has a "name"-like column.
  const grid = XLSX.utils.sheet_to_json<unknown[]>(ws, { header: 1, blankrows: false })
  const formatted = kind === 'opening-bills' ? XLSX.utils.sheet_to_json<string[]>(ws, { header: 1, blankrows: false, raw: false }) : []
  const headerAt = Math.max(0, grid.findIndex((r) => r.some((c) => /^(name|ledger|ledger name|particulars|party|party name|item|item name|stock item)$/i.test(String(c ?? '').trim()))))
  const head = (grid[headerAt] ?? []).map((c) => String(c ?? '').trim())
  return { rows: grid.slice(headerAt + 1).map((r, row) => Object.fromEntries(head.map((h, i) => [
    h, kind === 'opening-bills' && /^bill (no|number)$|^bill_no$/i.test(h) ? formatted[headerAt + row + 1]?.[i] ?? '' : r[i] ?? '',
  ]))).filter((o) => Object.values(o).some((v) => String(v).trim() !== '')) }
}

export default function ImportExport() {
  const { isOwner } = useAuth()
  const [from, setFrom] = useState(fyStart())
  const [to, setTo] = useState(iso(new Date()))
  const [busy, setBusy] = useState<string | null>(null)
  const [kind, setKind] = useState<Kind>('ledgers')
  const [payload, setPayload] = useState<{ rows?: Record<string, unknown>[]; xml?: string } | null>(null)
  const [fileName, setFileName] = useState('')
  const [preview, setPreview] = useState<Preview | null>(null)
  const [confirmed, setConfirmed] = useState(false)
  const fileRef = useRef<HTMLInputElement>(null)

  const dl = async (key: string, path: string, name: string) => {
    setBusy(key)
    try { await download(path, name) } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  const choose = async (f: File | undefined) => {
    if (!f) return
    setBusy('read'); setPreview(null); setConfirmed(false)
    try {
      const p = await readFile(f, kind)
      if (p.xml !== undefined && kind !== 'ledgers') throw new Error('Choose an Excel or CSV file for this import.')
      setPayload(p); setFileName(f.name)
      setPreview(await api<Preview>(`/import/${kind}`, { body: { ...p, apply: false } }))
    } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  const apply = async () => {
    if (!payload) return
    setBusy('apply')
    try {
      const r = await api<Preview>(`/import/${kind}`, { body: { ...payload, apply: true,
        confirm_difference: confirmed, difference_token: preview?.difference_token } })
      setPreview(r)
      toast.success(kind === 'opening-stock' ? 'Opening Stock voucher posted.' : `Imported ${r.summary.create} new and ${r.summary.update} updated rows.`)
    } catch (e) {
      if (e instanceof ApiError && e.extra) setPreview(e.extra as Preview)
      setConfirmed(false)
      toast.error(e instanceof Error ? e.message : 'The import failed. Try again.')
    } finally { setBusy(null) }
  }

  const exportBtn = (key: string, label: string, path: string, name: string, icon: JSX.Element) => (
    <Button variant="outline" size="sm" disabled={!!busy} onClick={() => dl(key, path, name)}><BusyLabel busy={busy === key}>{icon}{label}</BusyLabel></Button>
  )

  return (
    <Page className="max-w-5xl">
      <PageHeader back="/settings" title="Import / Export" sub="Move data to and from Tally or Excel at any time. Names, groups and voucher types stay in Tally terms." />
      <Section title="Export">
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-2 text-sm">
            <span className="text-muted-foreground">Day Book from</span>
            <input type="date" className="h-9 rounded-md border bg-field px-2" value={from} onChange={(e) => setFrom(e.target.value)} />
            <span className="text-muted-foreground">to</span>
            <input type="date" className="h-9 rounded-md border bg-field px-2" value={to} onChange={(e) => setTo(e.target.value)} />
          </div>
          <div className="flex flex-wrap gap-2">
            {exportBtn('vx', 'Day Book · Tally XML', `/export/vouchers.xml?from=${from}&to=${to}`, 'daybook.xml', <FileCode2 className="h-4 w-4" />)}
            {exportBtn('changes', 'Changes since last export', `/export/vouchers.xml?mode=changes&from=${from}&to=${to}`, 'daybook-changes.xml', <FileCode2 className="h-4 w-4" />)}
            {exportBtn('reconcile', 'Voucher reconciliation (CSV)', `/export/voucher-reconciliation.csv?from=${from}&to=${to}`, 'voucher-reconciliation.csv', <FileSpreadsheet className="h-4 w-4" />)}
            {exportBtn('vc', 'Day Book · Excel (CSV)', `/export/vouchers.csv?from=${from}&to=${to}`, 'daybook.csv', <FileSpreadsheet className="h-4 w-4" />)}
            {exportBtn('lx', 'Ledgers · Tally XML', '/export/ledgers.xml', 'ledgers.xml', <FileCode2 className="h-4 w-4" />)}
            {exportBtn('lc', 'Ledgers · Excel (CSV)', '/export/ledgers.csv', 'ledgers.csv', <FileSpreadsheet className="h-4 w-4" />)}
            {exportBtn('sc', 'Stock summary · Excel (CSV)', '/export/stock.csv', 'stock.csv', <Download className="h-4 w-4" />)}
          </div>
          <p className="text-xs text-muted-foreground">In Tally: Gateway of Tally › Import › Masters (ledgers first), then Import › Transactions. Ledgers and items must exist in Tally before vouchers that use them.</p>
          <p className="text-xs text-muted-foreground">The changes file sends new vouchers as Create and sends Cancel for previously exported vouchers that were later cancelled. The Cancel entry carries the same GUID, date, number and voucher type, and asks Tally to cancel that voucher. Tally’s handling of repeated Create entries and cancellation is to be confirmed with the mill's Tally. Keep each exported XML and compare the reconciliation CSV with Tally’s Day Book in the same date range.</p>
        </div>
      </Section>
      <Section title="Import">
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-2">
            {(Object.keys(IMPORTS) as Kind[]).map((k) => (
              <button key={k} disabled={!!busy} onClick={() => { setKind(k); setPreview(null); setPayload(null); setConfirmed(false) }} className={cn('rounded-lg px-3 py-1.5 text-sm text-muted-foreground hover:bg-muted', kind === k && 'bg-secondary font-medium text-secondary-foreground')}>
                {IMPORTS[k][0]}
              </button>
            ))}
            <input ref={fileRef} type="file" className="hidden" accept={kind === 'ledgers' ? '.xlsx,.xls,.csv,.xml' : '.xlsx,.xls,.csv'} onChange={(e) => { void choose(e.target.files?.[0]); e.target.value = '' }} />
            <Button size="sm" className="ml-auto" onClick={() => fileRef.current?.click()} disabled={!!busy}><BusyLabel busy={busy === 'read'}><Upload className="h-4 w-4" />Choose file</BusyLabel></Button>
          </div>
          <p className="text-xs text-muted-foreground">{IMPORTS[kind][1]}</p>
          {preview && (
            <div className="space-y-3">
              <div className="flex flex-wrap items-center gap-2 text-sm">
                <span className="font-medium">{fileName}</span>
                {Object.entries(preview.summary).filter(([, n]) => n > 0).map(([k, n]) => <Pill key={k} s={k === 'create' ? 'ok' : k === 'update' ? 'open' : k === 'error' ? 'mismatch' : 'pending'} label={`${n} ${k}`} />)}
                {!preview.applied && <Button size="sm" className="ml-auto" onClick={apply} disabled={!!busy
                  || preview.summary.create + preview.summary.update === 0
                  || (kind.startsWith('opening-') && preview.summary.error > 0)
                  || (!!preview.differences?.length && (!confirmed || !isOwner))}><BusyLabel busy={busy === 'apply'}>Import {preview.summary.create + preview.summary.update} rows</BusyLabel></Button>}
                {preview.applied && <span className="ml-auto text-sm font-medium text-success">Imported</span>}
              </div>
              {preview.books_from && <p className="text-sm text-muted-foreground">Books start on {preview.books_from}. The Opening Stock voucher uses this date.</p>}
              {!!preview.differences?.length && (
                <div className="space-y-2 rounded-lg border p-3">
                  <p className="text-sm font-medium">Opening balance differences</p>
                  <Table head={['Party', 'Ledger opening', 'Bill total', 'Difference']}>
                    {preview.differences.map((r) => (
                      <tr key={r.party}><td className={td}>{r.party}</td><td className={tdNum}>{drCr(r.ledger)}</td>
                        <td className={tdNum}>{drCr(r.bills)}</td><td className={tdNum}>{drCr(r.difference)}</td></tr>
                    ))}
                  </Table>
                  {!preview.applied && (isOwner
                    ? <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={confirmed} onChange={(e) => setConfirmed(e.target.checked)} />Confirm these differences. The remaining balance will stay On Account.</label>
                    : <p className="text-sm">Fix the file or ask the owner to confirm these differences.</p>)}
                </div>
              )}
              <div className="max-h-96 overflow-y-auto rounded-lg border">
                <Table head={['Row', 'Action', 'Name', 'Note']}>
                  {preview.rows.map((r, i) => (
                    <tr key={i}><td className={td}>{r.row}</td><td className={td}><Pill s={r.action === 'create' ? 'ok' : r.action === 'update' ? 'open' : r.action === 'error' ? 'mismatch' : 'pending'} label={r.action} /></td><td className={td}>{r.name}</td><td className={cn(td, 'text-muted-foreground')}>{r.note}</td></tr>
                  ))}
                </Table>
              </div>
            </div>
          )}
        </div>
      </Section>
    </Page>
  )
}
