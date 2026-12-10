import { Gavel, History } from 'lucide-react'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'
import { useRef, useState } from 'react'
import { useParams, Link } from 'react-router-dom'
import { toast } from 'sonner'
import { FileText, Upload, RefreshCw, BookCheck, Truck, User, ReceiptText, Package, ShieldCheck, Sparkles, Scale, TrendingDown, IndianRupee } from 'lucide-react'
import { api, fileUrl } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { date, dateTime, inr, issue, kg, num, words } from '@/lib/format'
import { Stat, Section, Pill, Loadable, Choice } from '@/components/page'
import { askAI } from '@/components/layout/AppShell'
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

const QUALITY_REASONS = [
  { value: 'moisture', label: 'Moisture' }, { value: 'mesh_size', label: 'Mesh / size' },
  { value: 'damaged', label: 'Damaged or rain-hit' }, { value: 'foreign_matter', label: 'Foreign matter' },
  { value: 'outturn', label: 'Outturn below promise' }, { value: 'other', label: 'Other' },
]

function QualityClaimDialog({ id, onClose, onSaved }: { id: number; onClose: () => void; onSaved: () => void }) {
  const q = useApi<{ report: Record<string, string> | null }>(`/purchase/lorries/${id}/material-report`)
  const r = q.data?.report
  const [reason, setReason] = useState('')
  const [note, setNote] = useState('')
  const [basis, setBasis] = useState('amount')
  const [amount, setAmount] = useState('')
  const [weight, setWeight] = useState('')
  const [rate, setRate] = useState('')
  const [busy, setBusy] = useState(false)
  const claim = basis === 'weight' ? Number(weight) * Number(rate) : Number(amount)
  const save = async () => {
    setBusy(true)
    try {
      await api(`/purchase/lorries/${id}/quality-claim`, { body: { reason, note, basis, amount, kg: weight, rate } })
      toast.success('Quality claim raised'); onSaved(); onClose()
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
          {basis === 'amount' ? <label className="block space-y-1.5 text-sm"><span>Claim amount (₹)</span>
            <Input type="number" min="0.01" step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} /></label> : <>
            <div className="grid grid-cols-2 gap-3">
              <label className="space-y-1.5 text-sm"><span>Weight (kg)</span><Input type="number" min="0.001" step="0.001" value={weight} onChange={(e) => setWeight(e.target.value)} /></label>
              <label className="space-y-1.5 text-sm"><span>Rate (₹ / kg)</span><Input type="number" min="0.0001" step="0.0001" value={rate} onChange={(e) => setRate(e.target.value)} /></label>
            </div>
            <p className="text-sm">Claim amount {inr(claim, 2)}</p>
          </>}
        </div>
        <DialogFooter>
          <Button variant="outline" disabled={busy} onClick={onClose}>Cancel</Button>
          <Button onClick={save} disabled={busy || !reason || !note.trim() || claim < 0.01 || !Number.isFinite(claim) || (basis === 'weight' && (Number(weight) <= 0 || Number(rate) <= 0))}>
            <BusyLabel busy={busy}>Raise claim</BusyLabel>
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/** A document's picture, or an icon when it is a PDF or the file cannot be shown. */
function Thumb({ d }: { d: any }) {
  const [bad, setBad] = useState(false)
  if (!d.mime?.startsWith('image/') || bad) return <FileText className="h-8 w-8 text-muted-foreground" />
  return <img src={fileUrl(d.id)} alt={words(d.doc_type)} className="h-full w-full object-cover transition-transform group-hover:scale-105" loading="lazy" onError={() => setBad(true)} />
}

export default function LorryDetail() {
  const { id } = useParams()
  const { seesMoney, isOwner } = useAuth()
  const q = useApi<any>(`/purchase/lorries/${id}`)
  const [tab, setTab] = useTab('documents', ['documents', 'checks', 'decisions', 'details', 'activity'] as const)
  const [busy, setBusy] = useState<string | null>(null)
  const [doc, setDoc] = useState<any | null>(null)
  const [postingAction, setPostingAction] = useState<'approve' | 'cancel-posting' | null>(null)
  const [reason, setReason] = useState('')
  const [quality, setQuality] = useState(false)
  const fileRef = useRef<HTMLInputElement>(null)

  const run = async (k: string, fn: () => Promise<unknown>, ok: string) => {
    setBusy(k)
    try { await fn(); toast.success(ok); await q.reload() } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  const upload = (files: FileList | null) => {
    if (!files?.length) return
    void run('upload', async () => {
      for (const f of Array.from(files)) {
        const fd = new FormData(); fd.append('file', f); fd.append('load_id', String(id)); fd.append('source', 'upload')
        const d = await api<any>('/documents', { form: fd })
        if (d.status !== 'read') await api(`/documents/${d.id}/read`, { method: 'POST' })
      }
    }, 'Documents read and checked')
  }
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const l = q.data
      const open = l.exceptions.filter((e: any) => e.status === 'open')
      const passed = l.checks.filter((c: any) => c.result === 'match' || (c.check_key === 'theni_weight' && c.result === 'warn')).length
      const blockers: string[] = [...new Set<string>([...(l.posting_blocks ?? []), ...(l.check_failures ?? []), ...(l.posting_error ? [l.posting_error] : [])])]
      const review = () => { setReason(''); setPostingAction('approve') }
      const cancel = () => { setReason(''); setPostingAction('cancel-posting') }
      return (
        <RecordDetailPage>
          <RecordProfileHeader backTo="/purchase/lorries" backLabel="Lorries" crumb={l.vehicle_no} icon={Truck}
            eyebrow={`Load ${l.load_no} · Ref ${l.ref_no}`} status={<Pill s={l.status} />} title={l.vehicle_no}
            subtitle={<><Link className="text-primary hover:underline" to={`/purchase/deals/${l.po_id}`}>Ref {l.ref_no}</Link><span>· {l.party}</span></>}
            facts={[
              { icon: User, label: 'Party', value: l.party },
              { icon: ReceiptText, label: 'Bill number', value: l.bill_no ?? '' },
              { icon: Package, label: 'Bags', value: l.bags ?? '' },
              { icon: ShieldCheck, label: 'Checks passed', value: `${passed} of ${l.checks.length}` },
            ]}
            actions={<>
              <input ref={fileRef} type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf" className="hidden" onChange={(e) => { upload(e.target.files); e.target.value = '' }} />
              <Button variant="outline" onClick={() => askAI(`Lorry ${l.vehicle_no} check pannu, what is wrong?`)}><Sparkles className="h-4 w-4 text-primary" />Ask AI</Button>
              <Button variant="outline" onClick={() => fileRef.current?.click()} disabled={!!busy}><Upload className="h-4 w-4" />Add documents</Button>
              {l.status !== 'posted' && l.status !== 'rejected' && <Button variant="outline" onClick={() => run('check', () => api(`/purchase/lorries/${id}/check`, { method: 'POST' }), 'Checked again')} disabled={!!busy}><BusyLabel busy={busy === 'check'}><RefreshCw className="h-4 w-4" />Check again</BusyLabel></Button>}
              {seesMoney && l.status !== 'rejected' && <Button variant="outline" onClick={() => setQuality(true)}>Raise quality claim</Button>}
              {l.can_post && <Button onClick={() => run('post', () => api(`/purchase/lorries/${id}/post`, { method: 'POST' }), 'Posted to books')} disabled={!!busy}><BusyLabel busy={busy === 'post'}><BookCheck className="h-4 w-4" />Post to books</BusyLabel></Button>}
              {l.can_approve && <Button onClick={review} disabled={!!busy}>Approve and post</Button>}
              {isOwner && l.status === 'posted' && <Button variant="outline" className="text-destructive" onClick={cancel} disabled={!!busy}>Cancel posting</Button>}
            </>} />
          {busy === 'upload' && <ActivityLoader kind="reading" />}
          {seesMoney && l.status !== 'posted' && l.status !== 'rejected' && !l.can_post && (
            <Section title={l.can_approve ? 'For owner review' : 'Before posting'}>
              <ul className="list-disc space-y-1 pl-5 text-sm">
                {blockers.map((why) => <li key={why}>{why}</li>)}
                {['arriving', 'reading'].includes(l.status) && <li>Run the lorry checks.</li>}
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
            { value: 'checks', label: 'Cross-checks', icon: ShieldCheck, count: l.checks.length },
            { value: 'decisions', label: 'Decisions', icon: Gavel, count: l.exceptions.length, hidden: !seesMoney },
            { value: 'details', label: 'Details', icon: ReceiptText },
            { value: 'activity', label: 'Activity', icon: History, hidden: !seesMoney },
          ]}>
            {tab === 'documents' && <>
              <Section title={`Documents · ${l.documents.length}`}>
                {l.documents.length === 0 ? <p className="text-sm text-muted-foreground">No documents yet. Add the bill, both weighbridge slips, LR, RC, 194C declaration and the GPS unloading photo.</p> : (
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
              <Section title="Lorry details">
                <DetailFieldGrid cols={3}>
                  {[['Bill no', l.bill_no], ['Proforma', l.proforma_no], ['LR no', l.lr_no], ['Bags', l.bags], ['Delivery', l.delivery_place === 'spot' ? 'Spot' : 'Theni delivery'], ['Bag count from', words(l.bag_count_source)], ['Accepted by', l.accepted_by ?? '-'],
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
          {quality && seesMoney && <QualityClaimDialog id={l.id} onClose={() => setQuality(false)} onSaved={() => { setTab('decisions'); void q.reload() }} />}
          <Dialog open={!!doc} onOpenChange={(o) => !o && setDoc(null)}>
            <DialogContent className="max-w-3xl">
              <DialogHeader><DialogTitle className="capitalize">{doc && words(doc.doc_type)}</DialogTitle></DialogHeader>
              {doc && (
                <div className="grid gap-4 sm:grid-cols-2">
                  <a href={fileUrl(doc.id)} target="_blank" rel="noreferrer" className="block overflow-hidden rounded-lg border bg-muted">
                    {doc.mime?.startsWith('image/') ? <img src={fileUrl(doc.id)} alt="" className="max-h-[60vh] w-full object-contain" /> : <div className="grid h-48 place-items-center text-sm text-primary">Open PDF</div>}
                  </a>
                  <dl className="space-y-1.5 text-sm">
                    <div className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">What Kynetropo Agent read</div>
                    {Object.entries(doc.fields ?? {}).map(([k, v]) => (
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
