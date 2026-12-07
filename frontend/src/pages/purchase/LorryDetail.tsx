import { Gavel, History } from 'lucide-react'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'
import { useRef, useState } from 'react'
import { useParams, Link } from 'react-router-dom'
import { toast } from 'sonner'
import { FileText, Upload, RefreshCw, BookCheck, Truck, User, ReceiptText, Package, ShieldCheck, Sparkles, Scale, TrendingDown, IndianRupee } from 'lucide-react'
import { api, fileUrl } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { dateTime, inr, issue, kg, num, words } from '@/lib/format'
import { Stat, Section, Pill, Loadable } from '@/components/page'
import { askAI } from '@/components/layout/AppShell'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { DetailStats } from '@/components/shared/DetailStats'
import { DetailFieldGrid, InlineField } from '@/components/shared/DetailFieldGrid'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { CheckRow, DecideButtons } from '@/components/agent/Cards'
import { ActivityLoader } from '@/components/agent/ActivityLoader'

/** A document's picture, or an icon when it is a PDF or the file cannot be shown. */
function Thumb({ d }: { d: any }) {
  const [bad, setBad] = useState(false)
  if (!d.mime?.startsWith('image/') || bad) return <FileText className="h-8 w-8 text-muted-foreground" />
  return <img src={fileUrl(d.id)} alt={words(d.doc_type)} className="h-full w-full object-cover transition-transform group-hover:scale-105" loading="lazy" onError={() => setBad(true)} />
}

export default function LorryDetail() {
  const { id } = useParams()
  const { seesMoney } = useAuth()
  const q = useApi<any>(`/purchase/lorries/${id}`)
  const [tab, setTab] = useTab('documents', ['documents', 'checks', 'decisions', 'details', 'activity'] as const)
  const [busy, setBusy] = useState<string | null>(null)
  const [doc, setDoc] = useState<any | null>(null)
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
  const act = {
    execute: async () => {}, ask: () => {},
    decide: async (eid: number, decision: 'yes' | 'no' | 'alter', amount?: number) => {
      try { await api(`/exceptions/${eid}/decide`, { body: { decision, alter: decision === 'alter' ? { amount } : null } }); toast.success('Saved'); setTimeout(() => q.reload(), 800) }
      catch (e: any) { toast.error(e.message); throw e }
    },
  }

  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const l = q.data
      const open = l.exceptions.filter((e: any) => e.status === 'open')
      const passed = l.checks.filter((c: any) => c.result === 'match').length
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
              <Button variant="outline" onClick={() => run('check', () => api(`/purchase/lorries/${id}/check`, { method: 'POST' }), 'Checked again')} disabled={!!busy}><BusyLabel busy={busy === 'check'}><RefreshCw className="h-4 w-4" />Check again</BusyLabel></Button>
              {seesMoney && l.status !== 'posted' && <Button onClick={() => run('post', () => api(`/purchase/lorries/${id}/post`, { method: 'POST' }), 'Posted to books')} disabled={!!busy}><BusyLabel busy={busy === 'post'}><BookCheck className="h-4 w-4" />Post to books</BusyLabel></Button>}
            </>} />
          {busy === 'upload' && <ActivityLoader kind="reading" />}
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
            {tab === 'decisions' && <>
              {seesMoney && open.length > 0 && (
                <Section title="Needs you" flush>
                  <ul className="divide-y">
                    {open.map((e: any) => (
                      <li key={e.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                        <span><span className="font-medium">{issue(e.kind)}</span>{e.amount ? <span className="text-muted-foreground"> · {inr(e.amount)}</span> : null}</span>
                        <DecideButtons id={e.id} amount={e.amount ? Number(e.amount) : null} act={act} />
                      </li>
                    ))}
                  </ul>
                </Section>
              )}
              {l.exceptions.some((e: any) => e.status !== 'open') && (
                <Section title="Decided" flush>
                  <ul className="divide-y text-sm">{l.exceptions.filter((e: any) => e.status !== 'open').map((e: any) => <li key={e.id} className="flex justify-between px-4 py-2"><span>{issue(e.kind)}</span><span className="flex items-center gap-2">{e.amount ? inr(e.amount) : ''}<Pill s={e.status} /></span></li>)}</ul>
                </Section>
              )}
              {l.exceptions.length === 0 && <Section title="Decisions"><p className="text-sm text-muted-foreground">Every check passed: nothing needed your decision.</p></Section>}
            </>}
            {tab === 'details' && <>
              <Section title="Lorry details">
                <DetailFieldGrid cols={3}>
                  {[['Bill no', l.bill_no], ['Proforma', l.proforma_no], ['LR no', l.lr_no], ['Bags', l.bags], ['Freight', seesMoney ? inr(l.freight_amount) : '-'], ['Delivery', l.delivery_place === 'spot' ? 'Spot - our freight' : 'Theni delivery'], ['Bag count from', words(l.bag_count_source)], ['Accepted by', l.accepted_by ?? '-'], ['Bill rate', seesMoney && l.bill_rate_per_kg ? `₹${l.bill_rate_per_kg}/kg` : '-']].map(([k, v]) => (
                    <InlineField key={k as string} label={k as string} value={(v ?? '') as string} />
                  ))}
                </DetailFieldGrid>
              </Section>
            </>}
            {tab === 'activity' && <ActivityTab entity="load" id={l.id} />}
          </RecordTabs>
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
