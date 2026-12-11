import { useState } from 'react'
import { Section, ErrorBox } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { BusyLabel } from '@/components/ui/loader'
import { api, fileUrl } from '@/lib/api'
import { words } from '@/lib/format'

type EvidenceStatus = 'missing' | 'optional' | 'review' | 'verified' | 'mismatch' | 'waived' | 'on_file'
type EvidenceItem = {
  kind: string
  label: string
  status: EvidenceStatus
  document_id: number | null
  issues: string[]
  can_waive: boolean
  waiver: { actor: string; reason: string | null } | null
  review_keys: string[]
  verified_fields: Record<string, unknown> | null
}
type EvidenceFile = {
  id: number
  original_name: string
  doc_type: string
  status: string
  mime: string
  upload_category: string | null
  fields: Record<string, unknown> | null
}
export type LorryEvidence = {
  stage: 'draft' | 'review' | 'verified' | 'posted' | 'rejected'
  counts: { received: number; verified: number; waived: number; remaining: number }
  quality_recorded: boolean
  items: EvidenceItem[]
}

const STATUS: Record<EvidenceStatus, string> = {
  missing: 'Missing', optional: 'Optional', review: 'Review or re-upload', verified: 'Verified',
  mismatch: 'Difference found', waived: 'Waived', on_file: 'On file',
}
const STAGE: Record<LorryEvidence['stage'], string> = {
  draft: 'Draft arrival', review: 'Owner review', verified: 'Verified arrival', posted: 'Posted', rejected: 'Rejected',
}
const FILE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']
const FIELD_LABELS: Record<string, string> = {
  at: 'Date and time (YYYY-MM-DD HH:MM)', signed_on: 'Signed on (YYYY-MM-DD)',
  date: 'Date (YYYY-MM-DD)', bill_date: 'Invoice date (YYYY-MM-DD)', regn_date: 'Registration date (YYYY-MM-DD)',
  fy: 'Financial year (YYYY-YY)', vehicles: 'Vehicle numbers (comma separated)',
  qty_unit: 'Quantity unit (kg, qtl or mt)', rate_unit: 'Rate unit (kg, qtl or mt)',
  weight_ton: 'Weight (tonnes)', po_ref: 'Purchase Ref', plate: 'Plate in photo',
  reported_weight: 'Reported weight (if printed)', weight_unit: 'Reported weight unit', weight_basis: 'Reported weight basis',
  hsn: 'HSN', lr_no: 'LR number', seller_gstin: 'Supplier GSTIN',
}
const WEIGHT_OPTIONS: Record<string, Record<string, string>> = {
  weight_unit: { kg: 'kg', tonne: 'Tonnes', qtl: 'Quintals (qtl)' },
  weight_basis: {
    origin_net: 'Origin net', origin_gross: 'Origin gross', origin_tare: 'Origin tare',
    receiving_net: 'Receiving net', receiving_gross: 'Receiving gross', receiving_tare: 'Receiving tare',
    not_printed: 'No weight printed',
  },
}

function eligibleFile(file: EvidenceFile, kind: string) {
  if (file.status === 'reading' || !FILE_TYPES.includes(file.mime)) return false
  if (file.upload_category === 'rc') return kind === 'rc'
  return file.doc_type === kind || ['unknown', 'other'].includes(file.doc_type)
}

interface PanelProps {
  id: number
  evidence: LorryEvidence | null
  documents: EvidenceFile[]
  editable: boolean
  qualityClaimAvailable: boolean
  openDocument: (document: EvidenceFile) => void
  raiseQuality: () => void
  reload: () => void | Promise<void>
}

export function LorryEvidencePanel({ id, evidence, documents, editable, qualityClaimAvailable, openDocument, raiseQuality, reload }: PanelProps) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [action, setAction] = useState<{ kind: 'review' | 'waive'; item: EvidenceItem } | null>(null)
  const [reason, setReason] = useState('')
  const [fileId, setFileId] = useState('')
  const [fields, setFields] = useState<Record<string, string | boolean>>({})
  const save = async (body: Record<string, unknown>) => {
    setBusy(true)
    setError('')
    try {
      await api(`/purchase/lorries/${id}/evidence`, { body })
      setAction(null)
      await reload()
    } catch (e) {
      setError((e as Error).message)
    } finally {
      setBusy(false)
    }
  }
  const loadFile = (item: EvidenceItem, value: string) => {
    setFileId(value)
    const file = documents.find((file) => String(file.id) === value)
    const read = String(item.document_id) === value && item.verified_fields ? item.verified_fields : file?.fields
    setFields(Object.fromEntries(item.review_keys.map((key) => {
      const v = read?.[key]
      if (key === 'is_original') return [key, false]
      return [key, Array.isArray(v) ? v.join(', ') : String(v ?? '')]
    })))
  }
  const openAction = (kind: 'review' | 'waive', item: EvidenceItem) => {
    setError('')
    setReason('')
    setAction({ kind, item })
    loadFile(item, item.document_id ? String(item.document_id) : '')
  }
  if (!evidence) {
    return editable && <Section title="Arrival evidence"
      actions={<Button size="sm" variant="outline" disabled={busy} onClick={() => void save({ action: 'start' })}>Start checklist</Button>}>
      <p className="text-sm text-muted-foreground">Track the documents as they arrive.</p>
      {error && <ErrorBox>{error}</ErrorBox>}
    </Section>
  }
  const { items, counts } = evidence
  const files = action?.kind === 'review' ? documents.filter((f) => eligibleFile(f, action.item.kind)) : []
  const selected = files.find((f) => String(f.id) === fileId)
  return <Section title={`Arrival evidence · ${STAGE[evidence.stage]}`}>
    <p className="text-sm text-muted-foreground">
      {counts.received} received · {counts.verified} verified · {counts.waived} waived · {counts.remaining} to resolve
    </p>
    {editable && documents.some((file) => file.doc_type === 'unknown' && file.status === 'failed') &&
      <p className="mt-2 text-sm text-muted-foreground">Some files could not be read. Verify their fields or upload a clearer copy.</p>}
    <ul className="mt-3 divide-y">
      {items.map((item) => {
        const file = documents.find((file) => String(file.id) === String(item.document_id))
        const canReview = editable && item.review_keys.length > 0 && documents.some((f) => eligibleFile(f, item.kind))
        return <li key={item.kind} className="flex flex-wrap items-start justify-between gap-2 py-3 text-sm">
          <div>
            <p className="font-medium">{item.label} <span className="ml-2 font-normal text-muted-foreground">{STATUS[item.status]}</span></p>
            {item.issues.map((issue) => <p key={issue} className="text-muted-foreground">{issue}</p>)}
            {item.waiver && <p className="text-muted-foreground">{item.waiver.actor}{item.waiver.reason ? ` · ${item.waiver.reason}` : ''}</p>}
          </div>
          <div className="flex flex-wrap gap-2">
            {file && <Button size="sm" variant="ghost" onClick={() => openDocument(file)}>View file</Button>}
            {canReview && item.status !== 'waived' && <Button size="sm" variant="outline" disabled={busy} onClick={() => openAction('review', item)}>Verify fields</Button>}
            {editable && item.can_waive && <Button size="sm" variant="outline" disabled={busy} onClick={() => openAction('waive', item)}>Waive</Button>}
          </div>
        </li>
      })}
    </ul>
    {!evidence.quality_recorded && editable && <div className="mt-2 space-y-2 border-t pt-3 text-sm">
      <p>Was there a quality issue on arrival?</p>
      <div className="flex flex-wrap gap-2">
        <Button size="sm" variant="outline" disabled={busy} onClick={() => void save({ action: 'quality_ok' })}>No quality issue found</Button>
        {qualityClaimAvailable && <Button size="sm" variant="outline" onClick={raiseQuality}>Raise quality claim</Button>}
      </div>
    </div>}
    {!action && error && <ErrorBox>{error}</ErrorBox>}
    <Dialog open={!!action} onOpenChange={(open) => { if (!open && !busy) { setAction(null); setError('') } }}>
      <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
        <DialogHeader><DialogTitle>{action?.kind === 'waive' ? 'Waive' : 'Verify'} {action?.item.label}</DialogTitle></DialogHeader>
        {action && <form className="space-y-3" onSubmit={(event) => {
          event.preventDefault()
          const { kind, item } = action
          void save(kind === 'waive' ? { action: kind, kind: item.kind, reason } : { action: kind, kind: item.kind, document_id: Number(fileId), fields })
        }}>
          {action.kind === 'waive' ? <label className="block space-y-1 text-sm">
            <span>Reason</span>
            <Textarea required maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} disabled={busy} />
          </label> : <>
            <label className="block space-y-1 text-sm"><span>Attached file</span>
              <select className="w-full rounded-md border bg-background p-2" required value={fileId} disabled={busy}
                onChange={(e) => loadFile(action.item, e.target.value)}>
                <option value="">Choose a file</option>
                {files.map((file) => <option key={file.id} value={file.id}>{file.original_name || words(file.doc_type)}</option>)}
              </select>
            </label>
            {selected && <a className="text-sm text-primary hover:underline" href={fileUrl(selected.id)} target="_blank" rel="noreferrer">Open attached file</a>}
            {selected && <div className="grid gap-3 sm:grid-cols-2">
              {action.item.review_keys.map((key) => key === 'is_original'
                ? <label key={key} className="flex items-center gap-2 text-sm sm:col-span-2">
                  <input type="checkbox" checked={fields[key] === true} disabled={busy}
                    onChange={(e) => setFields({ ...fields, [key]: e.target.checked })} />
                  I checked the attached file is the original final tax invoice.
                </label>
                : <label key={key} className="space-y-1 text-sm">
                  <span className="capitalize">{FIELD_LABELS[key] ?? words(key)}</span>
                  {WEIGHT_OPTIONS[key] ? <select className="w-full rounded-md border bg-background p-2"
                    value={String(fields[key] ?? '')} disabled={busy || (key === 'weight_unit' && fields.weight_basis === 'not_printed')}
                    onChange={(e) => {
                      const value = e.target.value
                      setFields(value === 'not_printed' ? { ...fields, [key]: value, reported_weight: '', weight_unit: '' }
                        : { ...fields, [key]: value })
                    }}>
                    <option value="">Choose if printed</option>
                    {fields[key] && !(String(fields[key]) in WEIGHT_OPTIONS[key]) &&
                      <option value={String(fields[key])}>Unclear reading</option>}
                    {Object.entries(WEIGHT_OPTIONS[key]).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                  </select> : <Input value={String(fields[key] ?? '')} maxLength={200} inputMode={key === 'reported_weight' ? 'decimal' : undefined}
                    disabled={busy || (key === 'reported_weight' && fields.weight_basis === 'not_printed')}
                    onChange={(e) => setFields({ ...fields, [key]: e.target.value })} />}
                </label>)}
            </div>}
          </>}
          {error && <ErrorBox>{error}</ErrorBox>}
          <DialogFooter>
            <Button type="button" variant="outline" disabled={busy} onClick={() => { setAction(null); setError('') }}>Cancel</Button>
            <Button type="submit" disabled={busy || (action.kind === 'waive' ? !reason.trim() : !selected)}>
              <BusyLabel busy={busy}>{action.kind === 'waive' ? 'Save waiver' : 'Save verified fields'}</BusyLabel>
            </Button>
          </DialogFooter>
        </form>}
      </DialogContent>
    </Dialog>
  </Section>
}
