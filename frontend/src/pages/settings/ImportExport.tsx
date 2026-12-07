import { useRef, useState } from 'react'
import { toast } from 'sonner'
import { Download, Upload, FileSpreadsheet, FileCode2 } from 'lucide-react'
import { api, download } from '@/lib/api'
import { Page, PageHeader, Section, Pill, Table, td } from '@/components/page'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'
import { cn } from '@/lib/utils'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const fyStart = () => { const n = new Date(); return iso(new Date(n.getMonth() >= 3 ? n.getFullYear() : n.getFullYear() - 1, 3, 1)) }

type Kind = 'ledgers' | 'items'
type Preview = { applied: boolean; summary: Record<string, number>; rows: { row: number; action: string; name: string; note: string }[] }

/** Excel / CSV to rows of {header: value}, in the browser. Tally XML goes to the server as text. */
async function readFile(f: File): Promise<{ rows?: Record<string, unknown>[]; xml?: string }> {
  if (/\.xml$/i.test(f.name)) return { xml: await f.text() }
  const XLSX = await import('xlsx')
  const wb = XLSX.read(await f.arrayBuffer(), { type: 'array' })
  const ws = wb.Sheets[wb.SheetNames[0]]
  // Tally's Excel exports often have a title block above the header: start at the first row that has a "name"-like column.
  const grid = XLSX.utils.sheet_to_json<unknown[]>(ws, { header: 1, blankrows: false }) as unknown[][]
  const headerAt = Math.max(0, grid.findIndex((r) => r.some((c) => /^(name|ledger|ledger name|particulars|item|item name|stock item)$/i.test(String(c ?? '').trim()))))
  const head = (grid[headerAt] ?? []).map((c) => String(c ?? '').trim())
  return { rows: grid.slice(headerAt + 1).map((r) => Object.fromEntries(head.map((h, i) => [h, r[i] ?? '']))).filter((o) => Object.values(o).some((v) => String(v).trim() !== '')) }
}

export default function ImportExport() {
  const [from, setFrom] = useState(fyStart())
  const [to, setTo] = useState(iso(new Date()))
  const [busy, setBusy] = useState<string | null>(null)
  const [kind, setKind] = useState<Kind>('ledgers')
  const [payload, setPayload] = useState<{ rows?: Record<string, unknown>[]; xml?: string } | null>(null)
  const [fileName, setFileName] = useState('')
  const [preview, setPreview] = useState<Preview | null>(null)
  const fileRef = useRef<HTMLInputElement>(null)

  const dl = async (key: string, path: string, name: string) => {
    setBusy(key)
    try { await download(path, name) } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  const choose = async (f: File | undefined) => {
    if (!f) return
    setBusy('read'); setPreview(null)
    try {
      const p = await readFile(f)
      if (p.xml && kind !== 'ledgers') throw new Error('Tally XML import is for ledgers. For stock items, use Excel or CSV.')
      setPayload(p); setFileName(f.name)
      setPreview(await api<Preview>(`/import/${kind}`, { body: { ...p, apply: false } }))
    } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  const apply = async () => {
    if (!payload) return
    setBusy('apply')
    try {
      const r = await api<Preview>(`/import/${kind}`, { body: { ...payload, apply: true } })
      setPreview(r); toast.success(`Imported: ${r.summary.create} new, ${r.summary.update} updated`)
    } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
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
            {exportBtn('vc', 'Day Book · Excel (CSV)', `/export/vouchers.csv?from=${from}&to=${to}`, 'daybook.csv', <FileSpreadsheet className="h-4 w-4" />)}
            {exportBtn('lx', 'Ledgers · Tally XML', '/export/ledgers.xml', 'ledgers.xml', <FileCode2 className="h-4 w-4" />)}
            {exportBtn('lc', 'Ledgers · Excel (CSV)', '/export/ledgers.csv', 'ledgers.csv', <FileSpreadsheet className="h-4 w-4" />)}
            {exportBtn('sc', 'Stock summary · Excel (CSV)', '/export/stock.csv', 'stock.csv', <Download className="h-4 w-4" />)}
          </div>
          <p className="text-xs text-muted-foreground">In Tally: Gateway of Tally › Import › Masters (ledgers first), then Import › Transactions. Ledgers and items must exist in Tally before vouchers that use them.</p>
        </div>
      </Section>
      <Section title="Import">
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-2">
            {(['ledgers', 'items'] as Kind[]).map((k) => (
              <button key={k} onClick={() => { setKind(k); setPreview(null); setPayload(null) }} className={cn('rounded-lg px-3 py-1.5 text-sm text-muted-foreground hover:bg-muted', kind === k && 'bg-secondary font-medium text-secondary-foreground')}>
                {k === 'ledgers' ? 'Ledgers' : 'Stock items'}
              </button>
            ))}
            <input ref={fileRef} type="file" className="hidden" accept={kind === 'ledgers' ? '.xlsx,.xls,.csv,.xml' : '.xlsx,.xls,.csv'} onChange={(e) => { void choose(e.target.files?.[0]); e.target.value = '' }} />
            <Button size="sm" className="ml-auto" onClick={() => fileRef.current?.click()} disabled={!!busy}><BusyLabel busy={busy === 'read'}><Upload className="h-4 w-4" />Choose file</BusyLabel></Button>
          </div>
          <p className="text-xs text-muted-foreground">
            {kind === 'ledgers'
              ? 'Excel or CSV with columns like Name, Under (group), GSTIN, PAN, Opening Balance (write Cr for credit). Or a Tally masters XML export. Ledgers that already exist are updated only where something changed.'
              : 'Excel or CSV with Name and Unit. The bag size and kind are read from the Tally item name, for example “50kgs Faq Orid” or “30kgs Orid Dhall (Split)”.'}
          </p>
          {preview && (
            <div className="space-y-3">
              <div className="flex flex-wrap items-center gap-2 text-sm">
                <span className="font-medium">{fileName}</span>
                {Object.entries(preview.summary).filter(([, n]) => n > 0).map(([k, n]) => <Pill key={k} s={k === 'create' ? 'ok' : k === 'update' ? 'open' : k === 'error' ? 'mismatch' : 'pending'} label={`${n} ${k}`} />)}
                {!preview.applied && <Button size="sm" className="ml-auto" onClick={apply} disabled={!!busy || preview.summary.create + preview.summary.update === 0}><BusyLabel busy={busy === 'apply'}>Import {preview.summary.create + preview.summary.update} rows</BusyLabel></Button>}
                {preview.applied && <span className="ml-auto text-sm font-medium text-success">Imported</span>}
              </div>
              <div className="max-h-96 overflow-y-auto rounded-lg border">
                <Table head={['Row', 'Action', 'Name', 'Note']}>
                  {preview.rows.map((r) => (
                    <tr key={r.row}><td className={td}>{r.row}</td><td className={td}><Pill s={r.action === 'create' ? 'ok' : r.action === 'update' ? 'open' : r.action === 'error' ? 'mismatch' : 'pending'} label={r.action} /></td><td className={td}>{r.name}</td><td className={cn(td, 'text-muted-foreground')}>{r.note}</td></tr>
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
