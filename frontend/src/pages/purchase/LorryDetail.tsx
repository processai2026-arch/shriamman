import { Gavel, History } from 'lucide-react'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'
import { MaterialPlan } from '@/components/purchase/MaterialPlan'
import { useEffect, useRef, useState } from 'react'
import { useParams, Link } from 'react-router-dom'
import { toast } from 'sonner'
import { FileText, Upload, RefreshCw, BookCheck, Truck, User, ReceiptText, Package, ShieldCheck, Sparkles, Scale, TrendingDown, IndianRupee, AlertTriangle, ClipboardCheck, ShieldAlert, Video } from 'lucide-react'
import { api, fileUrl } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { date, dateTime, inr, issue, kg, num, words } from '@/lib/format'
import { Stat, Section, Pill, Loadable, Choice, ErrorBox } from '@/components/page'
import { askAI } from '@/lib/askAI'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { DetailStats } from '@/components/shared/DetailStats'
import { DetailFieldGrid, InlineField } from '@/components/shared/DetailFieldGrid'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { CheckRow } from '@/components/agent/Cards'
import { ActivityLoader } from '@/components/agent/ActivityLoader'
import { ClaimActions } from '@/components/ClaimActions'
import { Textarea } from '@/components/ui/textarea'
import { LorryEvidencePanel } from './LorryEvidencePanel'
import { LorryYardControlsPanel } from './LorryYardControlsPanel'
import { LorryQcPanel } from './LorryQcPanel'
import { ReportIncidentDialog } from './LorryIncidents'
import { DOCUMENT_FILES, DocumentUploadDialog, uploadDocument } from '@/components/DocumentUploadDialog'

const QUALITY_REASONS = [
  { value: 'moisture', label: 'Moisture' }, { value: 'mesh_size', label: 'Mesh / size' },
  { value: 'damaged', label: 'Damaged or rain-hit' }, { value: 'foreign_matter', label: 'Foreign matter' },
  { value: 'outturn', label: 'Outturn below promise' }, { value: 'inferior_quality', label: 'Inferior quality' }, { value: 'other', label: 'Other' },
]

function QualityClaimDialog({ id, onClose, onSaved }: { id: number; onClose: () => void; onSaved: () => void }) {
  const { isOwner } = useAuth()
  const q = useApi<{ report: Record<string, string> | null; supplier_email?: string | null }>(`/purchase/lorries/${id}/material-report`)
  const r = q.data?.report
  const supplierEmail = q.data?.supplier_email ?? null
  const [reason, setReason] = useState('')
  const [note, setNote] = useState('')
  const [basis, setBasis] = useState('amount')
  const [amount, setAmount] = useState('')
  const [weight, setWeight] = useState('')
  const [rate, setRate] = useState('')
  const [busy, setBusy] = useState(false)
  const [emailReport, setEmailReport] = useState(false)
  const claim = basis === 'weight' ? Number(weight) * Number(rate) : Number(amount)
  const priced = basis === 'weight' || amount !== ''
  const save = async () => {
    setBusy(true)
    try {
      await api(`/purchase/lorries/${id}/quality-review`, { body: { outcome: 'claim', reason, note, basis, amount, kg: weight, rate, send_supplier_email: emailReport, ...(emailReport && supplierEmail ? { expected_supplier_email: supplierEmail } : {}) } })
      toast.success(emailReport ? 'Quality claim raised and report queued for email' : 'Quality claim raised')
      onSaved(); onClose()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose() }}>
      <DialogContent className="max-w-lg">
        <DialogHeader><DialogTitle>Raise quality claim</DialogTitle></DialogHeader>
        <div className="max-h-[65vh] space-y-3 overflow-y-auto">
          {q.error && <p className="text-xs text-destructive">{q.error}</p>}
          {r && <div className="rounded-lg border bg-muted/20 p-3 text-sm">
            <p className="mb-1 font-medium">Material Report · {date(r.check_date)}</p>
            <dl className="grid grid-cols-2 gap-x-4 gap-y-1">
              {([
                ['Origin weight', 'origin_kg', ' kg'], ['Theni weight', 'theni_kg', ' kg'], ['Moisture', 'moisture_pct', '%'],
                ['6-mesh', 'mesh6_g', ' g/kg'], [`${r.mesh_size_alt ?? 4}-mesh`, 'mesh4_g', ' g/kg'],
                ['Outturn from', 'outturn_min', '%'], ['Outturn to', 'outturn_max', '%'],
                ['Quality notes', 'quality_notes', ''], ['Black gram flour', 'flour_note', ''],
              ]).filter(([, key]) => r[key] != null).map(([label, key, unit]) => <div key={key}><dt className="text-xs text-muted-foreground">{label}</dt><dd>{r[key]}{unit}</dd></div>)}
            </dl>
          </div>}
          <div className="space-y-1.5"><Label>Reason</Label><Choice value={reason} onChange={setReason} placeholder="Choose a reason…" options={QUALITY_REASONS} /></div>
          <label className="block space-y-1.5 text-sm"><span>What did you find?</span><Textarea value={note} onChange={(e) => setNote(e.target.value)} maxLength={3000} /></label>
          <div className="space-y-1.5"><Label>Claim basis</Label><Choice value={basis} onChange={setBasis}
            options={[{ value: 'amount', label: 'Fixed amount (₹)' }, { value: 'weight', label: 'Weight × rate' }]} /></div>
          {basis === 'amount' ? <label className="block space-y-1.5 text-sm"><span>Estimated claim amount (₹, optional)</span>
            <Input type="number" min="0.01" step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} /></label> : <>
            <div className="grid grid-cols-2 gap-3">
              <label className="space-y-1.5 text-sm"><span>Weight (kg)</span><Input type="number" min="0.001" step="0.001" value={weight} onChange={(e) => setWeight(e.target.value)} /></label>
              <label className="space-y-1.5 text-sm"><span>Rate (₹ / kg)</span><Input type="number" min="0.0001" step="0.0001" value={rate} onChange={(e) => setRate(e.target.value)} /></label>
            </div>
            <p className="text-sm">Claim amount {inr(claim, 2)}</p>
          </>}
          {isOwner && <label className="flex items-start gap-2 text-sm"><input type="checkbox" checked={emailReport}
            onChange={(e) => setEmailReport(e.target.checked)} />Approve emailing the generated report to the supplier{supplierEmail ? ` (${supplierEmail})` : ''}</label>}
        </div>
        <DialogFooter>
          <Button variant="outline" disabled={busy} onClick={onClose}>Cancel</Button>
          <Button onClick={save} disabled={busy || !reason || !note.trim() || (priced && (claim < 0.01 || !Number.isFinite(claim))) || (basis === 'weight' && (Number(weight) <= 0 || Number(rate) <= 0))}>
            <BusyLabel busy={busy}>{emailReport ? 'Raise claim and send report' : 'Raise claim'}</BusyLabel>
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/** A document's picture, or an icon when it is a PDF or the file cannot be shown. */
function Thumb({ d }: { d: any }) {
  const [bad, setBad] = useState(false)
  if (d.mime?.startsWith('video/')) return <Video className="h-8 w-8 text-primary" />
  if (!d.mime?.startsWith('image/') || bad) return <FileText className="h-8 w-8 text-muted-foreground" />
  return <img src={fileUrl(d.id)} alt={words(d.doc_type)} className="h-full w-full object-cover transition-transform group-hover:scale-105" loading="lazy" onError={() => setBad(true)} />
}

function LorryFigures({ lorry, seesMoney, onClose, onSaved }: {
  lorry: any; seesMoney: boolean; onClose: () => void; onSaved: () => void
}) {
  const fields = [
    { key: 'bill_no', label: 'Bill number' }, { key: 'bill_date', label: 'Bill date (YYYY-MM-DD)' },
    { key: 'lr_no', label: 'LR number' }, { key: 'proforma_no', label: 'Proforma number' },
    { key: 'bags', label: 'Bags', step: '1' }, { key: 'origin_net_kg', label: 'Origin net weight (kg)', step: '0.001' },
    { key: 'theni_net_kg', label: 'Theni net weight (kg)', step: '0.001' },
    ...(seesMoney ? [
      { key: 'bill_rate_per_kg', label: 'Bill rate per kg', step: '0.0001' },
      { key: 'bill_amount', label: 'Bill amount', step: '0.01' },
      { key: 'freight_amount', label: 'Freight', step: '0.01' },
    ] : []),
  ]
  if (lorry.evidence) fields.push(
    { key: 'origin_at', label: 'Origin time (YYYY-MM-DD HH:MM)' },
    { key: 'theni_at', label: 'Theni time (YYYY-MM-DD HH:MM)' },
  )
  const [values, setValues] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const submit = async (event: React.FormEvent) => {
    event.preventDefault()
    setBusy(true); setError('')
    try {
      await api(`/purchase/lorries/${lorry.id}`, { method: 'PUT', body: values })
      toast.success('Lorry figures saved')
      onSaved()
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }
  return <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose() }}>
    <DialogContent>
      <DialogHeader><DialogTitle>Enter lorry figures</DialogTitle></DialogHeader>
      <form onSubmit={submit} className="space-y-4">
        <div className="grid gap-3 sm:grid-cols-2">{fields.map(({ key, label, step }) =>
          <label key={key} className="space-y-1 text-sm">
            <span>{label}</span>
            <Input type={step ? 'number' : 'text'} min={step ? 0 : undefined} step={step} value={values[key] ?? lorry[key] ?? ''}
              disabled={busy} onChange={(e) => setValues((current) => ({ ...current, [key]: e.target.value }))} />
          </label>)}</div>
        {error && <ErrorBox>{error}</ErrorBox>}
        <DialogFooter>
          <Button type="button" variant="outline" onClick={onClose} disabled={busy}>Cancel</Button>
          <Button type="submit" disabled={busy || !Object.values(values).some((value) => value.trim())}><BusyLabel busy={busy}>Save figures</BusyLabel></Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}

export default function LorryDetail() {
  const { id } = useParams()
  const { me, seesMoney, isOwner, isQc } = useAuth()
  const q = useApi<any>(`/purchase/lorries/${id}`)
  // When the last document is verified the lorry posts itself (or the owner posts it): offer to record the payment.
  const wasPosted = useRef<boolean | null>(null)
  useEffect(() => {
    const l = q.data
    if (!l) return
    const posted = l.status === 'posted'
    if (wasPosted.current === false && posted && seesMoney) {
      toast.success('All documents are verified and the purchase is booked', {
        description: `Record the payment to ${l.party} for Ref ${l.ref_no} now?`, duration: 20_000,
        action: { label: 'Record payment', onClick: () => askAI(`Record the payment to ${l.party} for Ref ${l.ref_no}`) },
      })
    }
    wasPosted.current = posted
  }, [q.data, seesMoney])
  const [tab, setTab] = useTab(isQc ? 'qc' : 'documents', ['documents', 'yard', 'qc', 'checks', 'decisions', 'plan', 'details', 'activity'] as const)
  const [busy, setBusy] = useState<string | null>(null)
  const [doc, setDoc] = useState<any | null>(null)
  const [postingAction, setPostingAction] = useState<'approve' | 'cancel-posting' | null>(null)
  const [reason, setReason] = useState('')
  const [quality, setQuality] = useState(false)
  const [upload, setUpload] = useState(false)
  const [manual, setManual] = useState(false)
  const [reportIncident, setReportIncident] = useState(false)

  const run = async (k: string, fn: () => Promise<unknown>, ok: string) => {
    setBusy(k)
    try { await fn(); toast.success(ok); await q.reload() } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const l = q.data
      const editable = !['posted', 'rejected'].includes(l.status)
      const canQc = isOwner || ['qc', 'mill', 'manager'].includes(me?.role ?? '')
      const canReport = isOwner || ['qc', 'mill', 'store', 'manager'].includes(me?.role ?? '')
      const passed = l.checks.filter((c: any) => c.result === 'match' || (c.check_key === 'theni_weight' && c.result === 'warn')).length
      const blockers: string[] = [...new Set<string>([...(l.posting_blocks ?? []), ...(l.check_failures ?? []), ...(l.posting_error ? [l.posting_error] : [])])]
      const review = () => { setReason(''); setPostingAction('approve') }
      const cancel = () => { setReason(''); setPostingAction('cancel-posting') }
      return (
        <RecordDetailPage>
          <RecordProfileHeader backTo={isQc ? '/purchase/qc' : '/purchase/lorries'} backLabel={isQc ? 'QC Queue' : 'Lorries'} crumb={l.vehicle_no} icon={Truck}
            eyebrow={`Load ${l.load_no} · Ref ${l.ref_no}${l.yard_controls?.operator?.lorry_sequence_of_day ? ` · #${l.yard_controls.operator.lorry_sequence_of_day} of day` : ''}`} status={<Pill s={l.status} />} title={l.vehicle_no}
            subtitle={<>{isQc ? <span>Ref {l.ref_no}</span> : <Link className="text-primary hover:underline" to={`/purchase/deals/${l.po_id}`}>Ref {l.ref_no}</Link>}<span>· {l.party}</span></>}
            facts={[
              { icon: User, label: 'Party', value: l.party },
              ...(!isQc ? [{ icon: ReceiptText, label: 'Bill number', value: l.bill_no ?? '' }] : []),
              { icon: Package, label: 'Bags', value: l.bags ?? '' },
              { icon: ShieldCheck, label: 'Checks passed', value: `${passed} of ${l.checks.length}` },
            ]}
            actions={<>
              <Button variant="outline" onClick={() => askAI(`Lorry ${l.vehicle_no} check pannu, what is wrong?`)}><Sparkles className="h-4 w-4 text-primary" />Ask AI</Button>
              {canReport && <Button variant="outline" onClick={() => setReportIncident(true)} disabled={!!busy}><AlertTriangle className="h-4 w-4 text-amber-600" />Report Problem</Button>}
              {!isQc && <Button variant="outline" onClick={() => setUpload(true)} disabled={!!busy}><Upload className="h-4 w-4" />Add documents</Button>}
              {!isQc && l.status !== 'posted' && l.status !== 'rejected' && <Button variant="outline" onClick={() => run('check', () => api(`/purchase/lorries/${id}/check`, { method: 'POST' }), 'Checked again')} disabled={!!busy}><BusyLabel busy={busy === 'check'}><RefreshCw className="h-4 w-4" />Check again</BusyLabel></Button>}
              {seesMoney && l.status !== 'rejected' && <Button variant="outline" onClick={() => setQuality(true)}>Raise quality claim</Button>}
              {l.can_post && <Button onClick={() => run('post', () => api(`/purchase/lorries/${id}/post`, { method: 'POST' }), 'Posted to books')} disabled={!!busy}><BusyLabel busy={busy === 'post'}><BookCheck className="h-4 w-4" />Post to books</BusyLabel></Button>}
              {l.can_approve && <Button onClick={review} disabled={!!busy}>Approve and post</Button>}
              {isOwner && l.status === 'posted' && <Button variant="outline" className="text-destructive" onClick={cancel} disabled={!!busy}>Cancel posting</Button>}
            </>} />
          {l.watchlist_alert && (
            <div className="rounded-xl border border-destructive/50 bg-destructive/10 p-4 text-sm text-destructive" role="alert">
              <div className="flex items-center gap-2 font-bold">
                <ShieldAlert className="h-5 w-5" />
                Watchlisted Lorry Arrived: {l.vehicle_no}
              </div>
              <p className="mt-1">{l.watchlist_alert.reason}</p>
            </div>
          )}
          {busy === 'upload' && <ActivityLoader kind="reading" />}
          {seesMoney && l.status !== 'posted' && l.status !== 'rejected' && !l.can_post && (
            <Section title={l.can_approve ? 'For owner review' : 'Before posting'}>
              <ul className="list-disc space-y-1 pl-5 text-sm">
                {blockers.map((why) => <li key={why}>{why}</li>)}
                {!l.evidence && ['arriving', 'reading'].includes(l.status) && <li>Run the lorry checks.</li>}
                {l.can_approve && blockers.length === 0 && <li>This lorry is waiting for your approval.</li>}
                {l.status === 'needs_you' && !isOwner && <li>Ask the owner to review this lorry.</li>}
              </ul>
            </Section>
          )}
          <DetailStats>
            <Stat label="Origin net weight" value={kg(l.origin_net_kg)} icon={Scale} hint={dateTime(l.origin_at)} />
            <Stat label="Theni net weight" value={kg(l.theni_net_kg)} icon={Scale} tone="good" hint={dateTime(l.theni_at)} />
            <Stat label="Shortage" value={kg(l.shortage_kg)} icon={TrendingDown} tone={Number(l.shortage_kg) > 0 ? 'warn' : undefined} hint={`${l.bags ?? '-'} bags`} />
            {seesMoney ? <Stat label="Bill amount" value={inr(l.bill_amount)} icon={IndianRupee} hint={`₹${l.bill_rate_per_kg ?? '-'} / kg billed · ₹${Number(l.po_rate).toFixed(2)} agreed`} />
              : <Stat label="Checks passed" value={`${passed} / ${l.checks.length}`} icon={ShieldCheck} />}
          </DetailStats>
          <RecordTabs value={tab} onChange={setTab} tabs={[
            { value: 'documents', label: 'Documents', icon: FileText, count: l.documents.length },
            { value: 'yard', label: 'Yard & GPS', icon: ShieldAlert, count: l.yard_controls?.gps_completed_count },
            { value: 'qc', label: 'QC Inspection', icon: ClipboardCheck, hidden: !canQc },
            { value: 'checks', label: 'Cross-checks', icon: ShieldCheck, count: l.checks.length },
            { value: 'decisions', label: 'Decisions', icon: Gavel, count: l.exceptions.length, hidden: !seesMoney },
            { value: 'plan', label: 'Material plan', icon: Package, hidden: isQc },
            { value: 'details', label: 'Details', icon: ReceiptText },
            { value: 'activity', label: 'Activity', icon: History, hidden: !seesMoney },
          ]}>
            {tab === 'plan' && !isQc && <MaterialPlan id={l.id} rejected={l.status === 'rejected'} />}
            {tab === 'yard' && (
              <LorryYardControlsPanel
                loadId={l.id}
                yard={l.yard_controls}
                documents={l.documents}
                editable={editable}
                canEditControls={!isQc}
                openDocument={setDoc}
                reload={async () => { await q.reload() }}
              />
            )}
            {tab === 'qc' && canQc && <LorryQcPanel load={l} onSaved={async () => { await q.reload() }} />}
            {tab === 'documents' && <>
              <LorryEvidencePanel key={l.id} id={l.id} evidence={l.evidence} documents={l.documents} editable={editable && !isQc}
                openDocument={setDoc} qualityClaimAvailable={seesMoney} raiseQuality={() => setQuality(true)} reload={async () => { await q.reload() }} />
              <Section title={`Documents · ${l.documents.length}`}>
                {l.documents.length === 0 ? <p className="text-sm text-muted-foreground">No files attached yet.</p> : (
                  <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    {l.documents.map((d: any) => (
                      <button key={d.id} onClick={() => setDoc(d)} className="group overflow-hidden rounded-lg border bg-muted/30 text-left hover:border-primary/50">
                        <div className="grid aspect-[4/3] place-items-center overflow-hidden bg-muted">
                          <Thumb d={d} />
                        </div>
                        <div className="px-2 py-1.5"><div className="truncate text-xs font-medium capitalize">{words(d.doc_type)}</div><div className="text-[11px] text-muted-foreground">{d.status}{d.confidence ? ` · ${Math.round(Number(d.confidence) * 100)}%` : ''}</div></div>
                      </button>
                    ))}
                  </div>
                )}
              </Section>
            </>}
            {tab === 'checks' && <>
              <Section title={`Cross-checks · ${passed} of ${l.checks.length} passed`}>
                <ul className="divide-y">{l.checks.map((c: any) => <CheckRow key={c.check_key} c={c} />)}</ul>
              </Section>
            </>}
            {tab === 'decisions' && seesMoney && <Section title="Decisions and claims" flush>
              {l.exceptions.length ? <ul className="divide-y">
                {l.exceptions.map((e: any) => {
                  const d = typeof e.detail === 'string' ? JSON.parse(e.detail) : e.detail
                  return <li key={e.id} className="space-y-2 px-4 py-3 text-sm">
                    <div className="flex flex-wrap justify-between gap-2">
                      <div><p className="font-medium">{d?.reason_label || issue(e.kind)}</p>{d?.basis && <p className="text-xs text-muted-foreground">{d.basis}</p>}</div>
                      <div className="flex items-center gap-2">{e.amount ? inr(e.amount, 2) : ''}<Pill s={e.status} label={e.status === 'deferred' ? 'Waiting for supplier' : undefined} /></div>
                    </div>
                    {e.status !== 'cleared' && <ClaimActions id={e.id} status={e.status} amount={e.amount} canLetter
                      initialHistory={e.kind === 'quality'} onChange={q.reload} />}
                  </li>
                })}
              </ul> : <p className="px-4 py-4 text-sm text-muted-foreground">No decisions or claims on this lorry.</p>}
            </Section>}
            {tab === 'details' && <>
              <Section title="Lorry details" actions={!isQc && l.status !== 'posted' && l.status !== 'rejected' &&
                <Button variant="outline" size="sm" onClick={() => setManual(true)}>Enter figures</Button>}>
                <DetailFieldGrid cols={3}>
                  {[...(!isQc ? [['Bill no', l.bill_no]] : []), ['Proforma', l.proforma_no], ['LR no', l.lr_no], ['Bags', l.bags], ['Delivery', l.delivery_place === 'spot' ? 'Spot' : 'Theni delivery'], ['Bag count from', words(l.bag_count_source)], ['Accepted by', l.accepted_by ?? '-'],
                    ...(seesMoney ? [['Freight', inr(l.freight_amount)], ['Bill rate', l.bill_rate_per_kg ? `₹${l.bill_rate_per_kg}/kg` : '-']] : []),
                    ...(l.approval_note ? [['Approval reason', l.approval_note]] : [])].map(([k, v]) => (
                    <InlineField key={k as string} label={k as string} value={(v ?? '') as string} />
                  ))}
                </DetailFieldGrid>
              </Section>
            </>}
            {tab === 'activity' && seesMoney && <ActivityTab entity="load" id={l.id} />}
          </RecordTabs>
          <Dialog open={postingAction !== null} onOpenChange={(open) => { if (!open && !busy) setPostingAction(null) }}>
            <DialogContent>
              <DialogHeader><DialogTitle>{postingAction === 'approve' ? 'Approve and post' : 'Cancel posting'}</DialogTitle></DialogHeader>
              {postingAction === 'cancel-posting' && <p className="text-sm text-muted-foreground">This reverses the purchase Voucher, the stock received, the TDS and freight Journals, the freight booking and any Debit Notes for this lorry.</p>}
              <form className="space-y-3" onSubmit={(e) => {
                e.preventDefault()
                if (!postingAction || !reason.trim()) return
                const action = postingAction
                void run(action, async () => {
                  await api(`/purchase/lorries/${id}/${action}`, { body: { reason: reason.trim() } })
                  setPostingAction(null)
                }, action === 'approve' ? 'Approved and posted' : 'Posting cancelled')
              }}>
                <Label htmlFor="posting-reason">Reason</Label>
                <Input id="posting-reason" required maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
                <div className="flex justify-end">
                  <Button type="submit" variant={postingAction === 'cancel-posting' ? 'destructive' : 'default'} disabled={!!busy || !reason.trim()}>
                    <BusyLabel busy={busy === postingAction}>{postingAction === 'approve' ? 'Approve and post' : 'Cancel posting'}</BusyLabel>
                  </Button>
                </div>
              </form>
            </DialogContent>
          </Dialog>
          {reportIncident && <ReportIncidentDialog defaultVehicle={l.vehicle_no} defaultLoadId={l.id} onClose={() => setReportIncident(false)} onSaved={async () => { await q.reload() }} />}
          {quality && seesMoney && <QualityClaimDialog id={l.id} onClose={() => setQuality(false)} onSaved={() => { setTab('decisions'); void q.reload() }} />}
          {manual && <LorryFigures lorry={l} seesMoney={seesMoney} onClose={() => setManual(false)} onSaved={() => { setManual(false); void q.reload() }} />}
          {upload && <DocumentUploadDialog title="Add documents" accept={DOCUMENT_FILES} multiple submitLabel="Upload documents" onClose={() => setUpload(false)}
            onSubmit={async (files) => {
              setBusy('upload')
              let read = 0
              try {
                for (const file of files) {
                  const result = await uploadDocument(file, { load_id: String(l.id), source: 'upload' })
                  if (result.error) toast.error(result.error)
                  if (result.status === 'read') read++
                }
                toast.success(read === files.length ? 'Documents read' : 'Documents uploaded')
              } finally { setBusy(null); await q.reload() }
            }} />}
          <Dialog open={!!doc} onOpenChange={(o) => !o && setDoc(null)}>
            <DialogContent className="max-w-3xl">
              <DialogHeader><DialogTitle className="capitalize">{doc && words(doc.doc_type)}</DialogTitle></DialogHeader>
              {doc && (
                <div className="grid gap-4 sm:grid-cols-2">
                  {doc.mime?.startsWith('video/')
                    ? <video src={fileUrl(doc.id)} controls className="max-h-[60vh] w-full rounded-lg border bg-black" />
                    : (
                      <a href={fileUrl(doc.id)} target="_blank" rel="noreferrer" className="block overflow-hidden rounded-lg border bg-muted">
                        {doc.mime?.startsWith('image/') ? <img src={fileUrl(doc.id)} alt="" className="max-h-[60vh] w-full object-contain" /> : <div className="grid h-48 place-items-center text-sm text-primary">Open PDF</div>}
                      </a>
                    )}
                  <dl className="space-y-1.5 text-sm">
                    {seesMoney && doc.doc_type === 'purchase_register' && <Link to={`/purchase/deals/capture/register?document=${doc.id}`} className="text-primary hover:underline">Review register</Link>}
                    {doc.error && <ErrorBox>{doc.error}</ErrorBox>}
                    <div className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">What Kynetropo Agent read</div>
                    {Object.entries(doc.fields ?? {}).filter(([key]) => !key.startsWith('_')).map(([k, v]) => (
                      <div key={k} className="flex justify-between gap-3 border-b pb-1"><dt className="capitalize text-muted-foreground">{words(k)}</dt><dd className="text-right font-medium">{Array.isArray(v) ? v.join(', ') : typeof v === 'object' && v ? JSON.stringify(v) : typeof v === 'number' ? num(v, v % 1 ? 2 : 0) : String(v)}</dd></div>
                    ))}
                    {!doc.fields && <p className="text-muted-foreground">Not read yet.</p>}
                  </dl>
                </div>
              )}
            </DialogContent>
          </Dialog>
        </RecordDetailPage>
      )
    }}</Loadable>
  )
}
