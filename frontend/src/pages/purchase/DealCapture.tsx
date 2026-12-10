import { useEffect, useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { FileText, Mic, Square, Upload } from 'lucide-react'
import { toast } from 'sonner'
import { api, fileUrl } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { useAudioRecorder } from '@/hooks/useAudioRecorder'
import { Choice, ErrorBox, Section, Table, td } from '@/components/page'
import { RecordFormPage } from '@/components/shared/RecordFormPage'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { BusyLabel, SectionLoader } from '@/components/ui/loader'
import { AUDIO_FILES, DOCUMENT_FILES, DocumentUploadDialog, uploadDocument, type DocumentReading } from '@/components/DocumentUploadDialog'
import { cn } from '@/lib/utils'

type Value = string | number | null
type Fields = Record<string, Value>
type Option = { value: string | number; label: string }
type Master = { id: number; name: string; pack_kg?: Value }
type Masters = { parties: Master[]; brokers: Master[]; items: Master[] }
type Deal = { id: number; ref_no: number }
type ReviewRow = {
  row: number; fields: Fields; selected: boolean; saved?: Deal; duplicate?: Deal | null
  reading?: Fields & { cancelled?: boolean }
}
type Review = { fields?: Fields; evidence?: Record<string, string>; rows?: ReviewRow[]; saved?: Deal }
type Cell = { key: string; label: string; type?: string; options?: Option[]; evidence?: string }

const choices = (pairs: string[][]): Option[] => pairs.map(([value, label]) => ({ value, label }))
const quantityUnits = choices([['kg', 'Kg'], ['qtl', 'Quintals'], ['ton', 'Tons'], ['box', 'Boxes'], ['bag', 'Bags']])
const rateUnits = choices([['kg', 'Per kg'], ['qtl', 'Per quintal'], ['mt', 'Per ton']])
const paymentTerms = choices([['advance', 'Advance'], ['against_lr', 'Against LR'], ['cad', 'Cash against documents'], ['credit', 'Credit']])
const deliveryPlaces = choices([['theni', 'Theni delivery'], ['spot', 'Spot']])
const values = (masters: Master[]): Option[] => masters.map((m) => ({ value: m.id, label: m.name }))
const numeric = { type: 'number' }
const dealPath = (id: number) => `/purchase/deals/${id}`

function CaptureInput({ cell, value, onChange, name, disabled }: {
  cell: Cell; value?: Value; onChange: (value: string) => void; name?: string; disabled?: boolean
}) {
  const label = name ?? cell.label
  const missing = value === undefined || value === null || value === ''
  const style = cn('min-w-28', missing && 'border-warning bg-warning/10')
  return cell.options
    ? <Choice options={cell.options} value={value ?? ''} onChange={onChange} placeholder="Choose" ariaLabel={label} className={style} disabled={disabled} />
    : <Input aria-label={label} value={value ?? ''} type={cell.type} onChange={(e) => onChange(e.target.value)}
      min={cell.type === 'number' ? 0 : undefined} step={cell.type === 'number' ? 'any' : undefined}
      className={style} disabled={disabled} />
}

function CaptureReview({ kind, doc, review, masters, onSaved }: {
  kind: 'call' | 'register'; doc: DocumentReading; review: Review; masters: Masters; onSaved: (deals: Deal[], open: boolean) => void
}) {
  const [fields, setFields] = useState<Fields>(review.fields ?? {})
  const [rows, setRows] = useState<ReviewRow[]>(review.rows ?? [])
  const [checks, setChecks] = useState<(Deal | null)[] | null>(null)
  const [checking, setChecking] = useState(false)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [duplicateError, setDuplicateError] = useState('')
  const register = kind === 'register'
  const common: Cell[] = [
    { key: 'party_ledger_id', label: 'Supplier Ledger', evidence: 'party', options: values(masters.parties) },
    { key: 'item_id', label: 'Item or grade', evidence: 'commodity', options: values(masters.items) },
    { key: 'qty_input', label: 'Quantity', ...numeric },
    { key: 'qty_unit', label: 'Quantity unit', options: quantityUnits },
    { key: 'rate_input', label: 'Rate', ...numeric },
    { key: 'rate_unit', label: 'Rate unit', options: rateUnits },
    { key: 'broker_ledger_id', label: 'Broker', evidence: 'broker', options: values(masters.brokers) },
  ]
  const callCells: Cell[] = [...common,
    { key: 'delivery_place', label: 'Delivery', options: deliveryPlaces },
    { key: 'spot_location', label: 'Delivery place' },
    { key: 'delivery_from', label: 'Deliver from', type: 'date' },
    { key: 'delivery_to', label: 'Deliver by', type: 'date' },
    { key: 'payment_terms', label: 'Payment terms', options: paymentTerms },
    { key: 'credit_days', label: 'Credit days', ...numeric },
    { key: 'cd_percent', label: 'Cash discount (%)', ...numeric },
  ]
  const registerCells: Cell[] = [
    { key: 'order_date', label: 'Date', type: 'date' },
    { key: 'delivery_time', label: 'Delivery timing' },
    { key: 'payment_time', label: 'Payment timing' },
    ...common,
  ]
  const duplicateInputs = JSON.stringify(rows.map(({ fields: f }) =>
    Object.fromEntries(['party_ledger_id', 'order_date', 'item_id', 'qty_input', 'qty_unit', 'rate_input', 'rate_unit'].map((key) => [key, f[key]]))))

  useEffect(() => {
    if (!register || duplicateInputs === '[]') return
    let current = true
    setDuplicateError('')
    setChecking(true)
    const timer = window.setTimeout(() => {
      api<(Deal | null)[]>('/documents/draft-duplicates', { body: { rows: JSON.parse(duplicateInputs) } })
        .then((result) => { if (current) setChecks(result) })
        .catch((e) => { if (current) setDuplicateError(e.message) })
        .finally(() => { if (current) setChecking(false) })
    }, 350)
    return () => { current = false; window.clearTimeout(timer) }
  }, [duplicateInputs, register])

  const setRow = (index: number, row: ReviewRow) => setRows((all) => all.map((entry, i) => i === index ? row : entry))
  const selected = register ? rows.filter((row) => row.selected) : [{ row: 0, fields }]
  const save = async (open: boolean) => {
    setSaving(true); setError('')
    try {
      const deals = await api<Deal[]>(`/documents/${doc.id}/draft-deals`, { body: { rows: selected.map(({ row, fields }) => ({ row, fields })) } })
      onSaved(deals, open)
    } catch (e) { setError((e as Error).message) }
    finally { setSaving(false) }
  }
  const unitHelp = (f: Fields) => {
    if (f.qty_unit !== 'bag' && f.qty_unit !== 'box') return null
    const weight = f.qty_unit === 'box' ? 25000 : Number(masters.items.find((item) => String(item.id) === String(f.item_id))?.pack_kg ?? 50)
    return <span className="block text-xs text-muted-foreground">{weight.toLocaleString('en-IN')} kg per {f.qty_unit}</span>
  }
  const original = (cell: Cell, reading?: ReviewRow['reading']) => {
    if (!reading) return null
    if (cell.key === 'item_id') return [reading.commodity, reading.grade].filter(Boolean).join(' ')
    const source = cell.evidence ?? ({ rate_input: 'rate', qty_input: 'qty', order_date: 'date' } as Record<string, string>)[cell.key] ?? cell.key
    return reading[source]
  }

  if (review.saved) return <Section title="Draft saved">
    <Button asChild variant="outline"><Link to={dealPath(review.saved.id)}>Open Ref {review.saved.ref_no}</Link></Button>
  </Section>
  return <Section title={register ? 'Review register entries' : 'Review the deal'}>
    {register
      ? <div className="overflow-x-auto">
        <Table head={['Include', ...registerCells.map((cell) => cell.label), 'Review']} empty={!rows.length}>
          {rows.map((row, index) => {
            const duplicate = (checks ?? [])[index] ?? (checks === null ? row.duplicate : null)
            return <tr key={row.row} className="align-top">
              <td className={td}><input type="checkbox" aria-label={`Include row ${index + 1}`} checked={row.selected} disabled={saving || !!row.saved}
                onChange={(event) => setRow(index, { ...row, selected: event.target.checked })} /></td>
              {registerCells.map((cell) => <td key={cell.key} className={td}>
                <CaptureInput cell={cell} value={row.fields[cell.key]} name={`${cell.label}, row ${index + 1}`} disabled={saving || !!row.saved}
                  onChange={(value) => setRow(index, { ...row, fields: { ...row.fields, [cell.key]: value } })} />
                {original(cell, row.reading) && <span className="block text-xs text-muted-foreground">{original(cell, row.reading)}</span>}
                {cell.key === 'qty_unit' && unitHelp(row.fields)}
              </td>)}
              <td className={cn(td, 'min-w-32 space-y-1')}>
                {row.saved && <Link to={dealPath(row.saved.id)} className="block text-primary hover:underline">Saved as Ref {row.saved.ref_no}</Link>}
                {row.reading?.cancelled && <span className="block text-warning">Struck through</span>}
                {!row.saved && duplicate && <Link to={dealPath(duplicate.id)} className="block text-warning hover:underline">Possible duplicate of Ref {duplicate.ref_no}</Link>}
              </td>
            </tr>
          })}
        </Table>
      </div>
      : <Table head={['Field', 'Value', 'Words from the call']}>
        {callCells.map((cell) => <tr key={cell.key}>
          <th scope="row" className={cn(td, 'text-left font-medium')}>{cell.label}</th>
          <td className={td}><CaptureInput cell={cell} value={fields[cell.key]} disabled={saving}
            onChange={(value) => setFields((current) => ({ ...current, [cell.key]: value }))} />{cell.key === 'qty_unit' && unitHelp(fields)}</td>
          <td className={cn(td, 'text-muted-foreground')}>
            {[review.evidence?.[cell.evidence ?? cell.key], cell.key === 'item_id' ? review.evidence?.grade : null]
              .filter((value, i, all) => value && all.indexOf(value) === i).join(' · ') || '—'}
          </td>
        </tr>)}
      </Table>}
    <div className="mt-4 space-y-3">
      {register && !rows.length && <p className="text-sm text-muted-foreground">No register entries were read. Try a clearer photo.</p>}
      {checking && <p role="status" className="text-sm text-muted-foreground">Checking existing deals…</p>}
      {duplicateError && <ErrorBox>{duplicateError}</ErrorBox>}
      {error && <ErrorBox>{error}</ErrorBox>}
      <div className="flex flex-wrap justify-end gap-2">
        <Button variant={register ? 'default' : 'outline'} disabled={saving || checking || !selected.length} onClick={() => void save(false)}>
          <BusyLabel busy={saving}>{register ? 'Create draft deals' : 'Save as draft deal'}</BusyLabel>
        </Button>
        {!register && <Button disabled={saving} onClick={() => void save(true)}><BusyLabel busy={saving}>Save and open</BusyLabel></Button>}
      </div>
    </div>
  </Section>
}

export default function DealCapture() {
  const { kind } = useParams()
  const nav = useNavigate()
  const [query, setQuery] = useSearchParams()
  const { seesMoney } = useAuth()
  const id = query.get('document')
  const call = kind === 'call'
  const docQuery = useApi<DocumentReading>(id && seesMoney ? `/documents/${id}` : null)
  const recent = useApi<DocumentReading[]>(!call && seesMoney ? '/documents?kind=purchase_register' : null)
  const masters = useApi<Masters>(seesMoney ? '/documents/draft-options' : null)
  const [picked, setPicked] = useState<File | null>(null)
  const [upload, setUpload] = useState(false)
  const [busy, setBusy] = useState('')
  const [error, setError] = useState('')
  const [review, setReview] = useState<(Review & { documentId: number }) | null>(null)
  const mic = useAudioRecorder(setPicked)
  const doc = String(docQuery.data?.id) === id ? docQuery.data : undefined
  const registerPages = doc?.children?.filter((child) => child.doc_type === 'purchase_register') ?? []
  const chooseDocument = (document: string | number) => {
    setError(''); setReview(null)
    if (String(document) === id) void docQuery.reload()
    else setQuery(document ? { document: String(document) } : {})
  }

  const run = async (label: string, action: () => Promise<void>) => {
    setBusy(label); setError('')
    try { await action() } catch (e) { setError((e as Error).message) }
    finally { setBusy('') }
  }
  const read = () => void run('read', async () => {
    if (call && picked) {
      const result = await uploadDocument({ file: picked })
      setPicked(null); chooseDocument(result.id)
    } else if (doc) {
      await api(`/documents/${doc.id}/${call ? 'transcribe' : 'read'}`, { body: call ? {} : { category: 'purchase_register' } })
      chooseDocument(doc.id)
    }
  })
  const reviewDoc = () => doc && void run('review', async () => {
    const data = await api<Review>(`/documents/${doc.id}/deal-review`, { method: 'POST' })
    setReview({ ...data, documentId: doc.id })
  })
  const saved = (deals: Deal[], open: boolean) => {
    const deal = deals[0]
    toast.success(deals.length === 1 ? `Draft saved as Ref ${deal.ref_no}` : `${deals.length} draft deals created`)
    nav(open && deal ? dealPath(deal.id) + '?tab=checklist' : '/purchase/deals')
  }
  if (!seesMoney || (!call && kind !== 'register')) return <ErrorBox>Open Purchase deals to start a review.</ErrorBox>
  return <RecordFormPage icon={call ? Mic : FileText} title={call ? 'New deal from a call' : 'Review purchase register'}
    backLabel="Purchase deals" onBack={() => nav('/purchase/deals')}>
    <div className="space-y-5">
      <Section title={call ? 'Call recording' : 'Purchase register'}>
        {call
          ? <div className="flex flex-wrap items-center gap-3">
            <Input type="file" accept={AUDIO_FILES} aria-label="Choose a call recording" className="w-auto max-w-full" disabled={!!busy || mic.recording || mic.starting}
              onChange={(e) => { setPicked(e.target.files?.[0] ?? null); e.target.value = '' }} />
            <Button variant="outline" onClick={() => void mic.toggle()} disabled={!!busy || mic.starting}>
              {mic.recording ? <Square className="h-4 w-4" /> : <Mic className="h-4 w-4" />}{mic.recording ? 'Stop recording' : 'Record call'}
            </Button>
            <Button onClick={read} disabled={!picked || !!busy || mic.recording || mic.starting}><BusyLabel busy={busy === 'read'}>Transcribe</BusyLabel></Button>
            {picked && <span className="break-all text-sm text-muted-foreground">{picked.name}</span>}
            {mic.recording && <span role="status" className="text-sm">Recording {Math.floor(mic.seconds / 60)}:{String(mic.seconds % 60).padStart(2, '0')}{mic.seconds >= 55 * 60 ? ' · Stops at 60 minutes' : ''}</span>}
            <span className="text-sm text-muted-foreground">Up to 100 MB per file or 60 minutes in the browser.</span>
          </div>
          : <div className="flex flex-wrap gap-3">
            <Button onClick={() => setUpload(true)} disabled={!!busy}><Upload className="h-4 w-4" />Upload register photo</Button>
            <Choice className="w-72" ariaLabel="Choose an uploaded register" value={id ?? ''} onChange={chooseDocument}
              options={(recent.data ?? []).map((r) => ({ value: r.id, label: r.original_name + (r.page_no ? ` · Page ${r.page_no}` : '') }))}
              placeholder="Choose an uploaded register" disabled={!!busy} />
            {recent.error && <ErrorBox>{recent.error}</ErrorBox>}
          </div>}
      </Section>
      {upload && <DocumentUploadDialog title="Upload purchase register" accept={DOCUMENT_FILES} preset="purchase_register"
        onClose={() => setUpload(false)} submitLabel="Upload and read" onSubmit={async ([file]) => {
          const result = await uploadDocument(file)
          const pages = result.children?.filter((child) => child.doc_type === 'purchase_register') ?? []
          chooseDocument(pages.length === 1 ? pages[0].id : result.id)
          recent.reload()
        }} />}
      {busy === 'read' && <SectionLoader label={call ? 'Transcribing the recording' : 'Reading the register'} />}
      {docQuery.loading && !doc && <SectionLoader label="Opening document" />}
      {(error || docQuery.error || masters.error) && <ErrorBox>{error || docQuery.error || masters.error}</ErrorBox>}
      {doc && <Section title={call ? 'Transcript' : 'Uploaded register'} actions={<Button asChild variant="outline" size="sm">
        <a href={fileUrl(doc.id)} target="_blank" rel="noreferrer">Open source file</a>
      </Button>}>
        <div className="space-y-3">
          <p className="break-all text-sm text-muted-foreground">{doc.original_name}</p>
          {call && doc.fields?.transcript && <div className="max-h-72 overflow-auto whitespace-pre-wrap rounded-md border p-3 text-sm">{doc.fields.transcript}</div>}
          {registerPages.length > 0 && !call && <div className="flex flex-wrap gap-2">{registerPages.map((page) =>
            <Button variant="outline" key={page.id} onClick={() => chooseDocument(page.id)}>Review page {page.page_no}</Button>)}</div>}
          {doc.error && <ErrorBox>{doc.error}</ErrorBox>}
          {doc.status === 'read' && (call ? !!doc.fields?.transcript : Array.isArray(doc.fields?.rows))
            ? <Button onClick={reviewDoc} disabled={!!busy}><BusyLabel busy={busy === 'review'}>{call ? 'Extract deal terms' : 'Review entries'}</BusyLabel></Button>
            : !registerPages.length && <div className="flex flex-wrap gap-2">
              <Button variant="outline" onClick={read} disabled={!!busy || mic.recording || mic.starting}>{call ? 'Try transcription again' : 'Read as purchase register'}</Button>
              <Button asChild variant="ghost"><Link to="/purchase/deals/new">Enter deal by hand</Link></Button>
            </div>}
        </div>
      </Section>}
      {doc && review?.documentId === doc.id && masters.data && <CaptureReview key={doc.id} kind={call ? 'call' : 'register'} doc={doc} review={review}
        masters={masters.data} onSaved={saved} />}
    </div>
  </RecordFormPage>
}
