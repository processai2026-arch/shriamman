import { Link, useParams } from 'react-router-dom'
import { useState } from 'react'
import { toast } from 'sonner'
import { ListChecks, FileText, History } from 'lucide-react'
import { Check, AlertTriangle, CircleDashed, Minus, ShoppingCart, Package, HandCoins, MapPin, User, Sparkles, Scale, Truck, ReceiptText, TrendingDown } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { date, dateTime, inr, kg, num, words } from '@/lib/format'
import { Choice, Stat, Section, Pill, Table, td, tdNum, Loadable, ErrorBox } from '@/components/page'
import { Button } from '@/components/ui/button'
import { askAI } from '@/components/layout/AppShell'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { DetailStats } from '@/components/shared/DetailStats'
import { cn } from '@/lib/utils'
import { api, fileUrl } from '@/lib/api'
import { BusyLabel, SectionLoader } from '@/components/ui/loader'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'

const PAY: Record<string, string> = { advance: 'Advance', against_lr: 'Against LR', cad: 'Cash against documents', credit: 'Credit' }
const CL_ICON: Record<string, JSX.Element> = {
  ok: <Check className="h-3.5 w-3.5 text-success" />, issue: <AlertTriangle className="h-3.5 w-3.5 text-destructive" />, pending: <CircleDashed className="h-3.5 w-3.5 text-muted-foreground" />, na: <Minus className="h-3.5 w-3.5 text-muted-foreground" />,
}
const TERMS = [{ value: 'ok', label: 'OK' }, { value: 'issue', label: 'Issue' }, { value: 'na', label: 'Not needed' }]

export default function DealDetail() {
  const { id } = useParams()
  const { seesMoney } = useAuth()
  const q = useApi<any>(`/purchase/deals/${id}`)
  const cl = useApi<any>(seesMoney ? `/purchase/deals/${id}/clearance` : null)
  const docsQ = useApi<any[]>('/documents')
  const [tab, setTab] = useTab('loads', ['loads', 'clearance', 'checklist', 'documents', 'activity'] as const)
  const [saving, setSaving] = useState(false)
  const setTerms = async (key?: string, status?: string) => {
    setSaving(true)
    try {
      const path = `/purchase/deals/${id}/checklist`
      if (key) await api(`${path}/${key}`, { method: 'PUT', body: { status } })
      else await api(`${path}/confirm`, { method: 'POST' })
      await q.reload()
      toast.success(key ? 'Checklist updated' : 'Pending terms confirmed')
    } catch (e: any) { toast.error(e.message) } finally { setSaving(false) }
  }
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const po = q.data
      const docs = (docsQ.data ?? []).filter((d) => d.ref_no === po.ref_no)
      const pct = Number(po.qty_kg) > 0 ? Math.min(100, (Number(po.received_kg) / Number(po.qty_kg)) * 100) : 0
      const loads = [
        { title: 'Posted lorries', rows: po.loads_list.filter((l: any) => l.status === 'posted') },
        { title: 'Not yet in the books', rows: po.loads_list.filter((l: any) => !['posted', 'rejected'].includes(l.status)) },
        { title: 'Rejected lorries', rows: po.loads_list.filter((l: any) => l.status === 'rejected') },
      ]
      return (
        <RecordDetailPage>
          <RecordProfileHeader backTo="/purchase/deals" backLabel="Purchase deals" crumb={`Ref ${po.ref_no}`} icon={ShoppingCart}
            eyebrow={`Ref ${po.ref_no} · ${date(po.order_date)}`} status={<Pill s={po.status} />} title={po.party}
            subtitle={<span>{po.item}{po.broker ? ` · Broker ${po.broker}` : ''}</span>}
            facts={[
              { icon: Package, label: 'Commodity', value: po.item },
              { icon: HandCoins, label: 'Payment terms', value: PAY[po.payment_terms] ?? po.payment_terms },
              { icon: MapPin, label: 'Delivery', value: po.delivery_place === 'spot' ? `Spot${po.spot_location ? ' - ' + po.spot_location : ''}` : 'Theni delivery' },
              { icon: User, label: 'Broker', value: po.broker ?? '' },
            ]}
            actions={<Button variant="outline" onClick={() => askAI(`Ref ${po.ref_no} full status and clearance kanakku`)}><Sparkles className="h-4 w-4 text-primary" />Ask AI</Button>} />
          <DetailStats>
            <Stat label="Ordered" value={kg(po.qty_kg)} icon={Scale} hint={seesMoney ? `₹${Number(po.rate_per_kg).toFixed(2)} / kg${po.rate_unit !== 'kg' ? ` (₹${po.rate_input}/${po.rate_unit})` : ''}` : undefined} />
            <Stat label="Received at Theni" value={kg(po.received_kg)} icon={Truck} tone="good" hint={`${po.loads} posted · ${num(pct, 1)}% of the deal`} />
            <Stat label="Billed weight" value={kg(po.billed_kg)} icon={ReceiptText} hint="Billing is on origin net weight" />
            <Stat label="Shortage" value={kg(po.short_kg)} icon={TrendingDown} tone={Number(po.short_kg) > 0 ? 'warn' : undefined} hint="Origin minus Theni weighbridge" />
          </DetailStats>
          <div className="h-2 overflow-hidden rounded-full bg-muted"><div className="h-full rounded-full bg-primary transition-all" style={{ width: `${pct}%` }} /></div>

          <RecordTabs value={tab} onChange={setTab} tabs={[
            { value: 'loads', label: 'Loads', icon: Truck, count: po.loads_list.length },
            { value: 'clearance', label: 'Clearance', icon: HandCoins, hidden: !seesMoney },
            { value: 'checklist', label: 'Checklist', icon: ListChecks, count: po.checklist.length },
            { value: 'documents', label: 'Documents', icon: FileText, count: docs.length },
            { value: 'activity', label: 'Activity', icon: History, hidden: !seesMoney },
          ]}>
            {tab === 'loads' && <>
              {loads.filter((g, index) => index === 0 || g.rows.length).map(({ title, rows }) => <Section key={title} title={title} flush>
                <Table head={['Load', 'Lorry', 'Bill', 'Bags', 'Origin kg', 'Theni kg', 'Short', ...(seesMoney ? ['Amount'] : []), 'Status']} empty={!rows.length}>
                  {rows.map((l: any) => (
                    <tr key={l.id} className="hover:bg-muted/40">
                      <td className={td}>{l.load_no}</td>
                      <td className={cn(td, 'font-medium')}><Link className="hover:underline" to={`/purchase/lorries/${l.id}`}>{l.vehicle_no}</Link></td>
                      <td className={td}>{l.bill_no ?? '-'}<div className="text-xs text-muted-foreground">{date(l.bill_date)}</div></td>
                      <td className={tdNum}>{l.bags ?? '-'}</td>
                      <td className={tdNum}>{num(l.origin_net_kg)}</td>
                      <td className={tdNum}>{num(l.theni_net_kg)}</td>
                      <td className={tdNum}>{Number(l.shortage_kg) ? num(l.shortage_kg) : '-'}</td>
                      {seesMoney && <td className={tdNum}>{inr(l.bill_amount)}</td>}
                      <td className={td}><Pill s={l.status} /></td>
                    </tr>
                  ))}
                </Table>
              </Section>)}
              {po.note && <Section title="Note"><p className="whitespace-pre-wrap text-sm">{po.note}</p><p className="mt-1 text-xs text-muted-foreground">Source: {words(po.source)}</p></Section>}
            </>}
            {tab === 'clearance' && <>
              {seesMoney && cl.data && (
                <Section title="Clearance (Tally Agst Ref)">
                  <dl className="space-y-1.5 text-sm">
                    <div className="flex justify-between"><dt className="text-muted-foreground">Billed ({num(cl.data.po.billed_kg)} kg)</dt><dd className="tabular-nums">{inr(cl.data.billed)}</dd></div>
                    <div className="flex justify-between"><dt className="text-muted-foreground">TDS 194Q</dt><dd className="tabular-nums">− {inr(cl.data.tds)}</dd></div>
                    {cl.data.payments.map((p: any, i: number) => (
                      <div key={i} className="flex justify-between pl-3 text-xs"><dt className="text-muted-foreground">{date(p.date)} · {p.narration}</dt><dd className="tabular-nums">− {inr(p.amount)}</dd></div>
                    ))}
                    <div className="flex justify-between"><dt className="text-muted-foreground">Paid</dt><dd className="tabular-nums">− {inr(cl.data.paid)}</dd></div>
                    {Number(cl.data.freight_recovered) > 0 && <div className="flex justify-between"><dt className="text-muted-foreground">Freight recovered</dt><dd className="tabular-nums">− {inr(cl.data.freight_recovered)}</dd></div>}
                    {Number(cl.data.debit_notes) > 0 && <div className="flex justify-between"><dt className="text-muted-foreground">Debit notes (shortage, rate, quality)</dt><dd className="tabular-nums">− {inr(cl.data.debit_notes)}</dd></div>}
                    <div className="flex justify-between border-t pt-2 text-base font-semibold"><dt>Balance payable</dt><dd className="tabular-nums">{inr(cl.data.balance_payable)}</dd></div>
                    {!cl.data.matches_ledger && <p className="pt-1 text-xs text-muted-foreground">Party Ledger balance across all deals is {inr(cl.data.ledger_balance)}.</p>}
                  </dl>
                </Section>
              )}
              {seesMoney && Number(cl.data?.pending_loads) > 0 && <Section title="Not yet in the books">
                <p className="text-sm">{cl.data.pending_loads} pending {cl.data.pending_loads === 1 ? 'lorry' : 'lorries'} · {kg(cl.data.pending_kg)} · {inr(cl.data.pending_amount)}</p>
              </Section>}
              {seesMoney && cl.error && <ErrorBox>{cl.error}</ErrorBox>}
              {seesMoney && cl.loading && !cl.data && <SectionLoader label="Working out the clearance" />}
            </>}
            {tab === 'checklist' && <>
              <Section title="Deal terms" flush actions={seesMoney && <Button size="sm" onClick={() => void setTerms()}
                disabled={saving || !po.checklist.some((c: any) => c.status === 'pending')}><BusyLabel busy={saving}>Confirm all terms</BusyLabel></Button>}>
                <ol className="divide-y">
                  {po.checklist.map((c: any) => (
                    <li key={c.key} className="flex flex-wrap items-center gap-3 px-4 py-2 text-sm">
                      <span className="min-w-0 flex-1"><span className="font-medium">{c.label}</span>{c.value && <span className="block text-xs text-muted-foreground">{c.value}</span>}</span>
                      {seesMoney ? <Choice className="w-36" value={c.status === 'pending' ? '' : c.status} options={TERMS}
                        ariaLabel={c.label} placeholder={c.status === 'pending' ? 'Pending' : undefined} disabled={saving} onChange={(value) => { if (value) void setTerms(c.key, value) }} />
                        : <span className="flex items-center gap-1.5">{CL_ICON[c.status] ?? CL_ICON.pending}{TERMS.find((t) => t.value === c.status)?.label ?? 'Pending'}</span>}
                    </li>
                  ))}
                </ol>
              </Section>
            </>}
            {tab === 'documents' && (
              <Section title="Documents" flush>
                <Table head={['Document', 'Lorry', 'Status', 'Source', 'Received']} empty={!docsQ.loading && !docs.length}>
                  {docs.map((d: any) => (
                    <tr key={d.id} className="hover:bg-muted/40">
                      <td className={td}><a href={fileUrl(d.id)} target="_blank" rel="noreferrer" className="font-medium capitalize text-primary hover:underline">{words(d.doc_type)}</a><div className="text-xs text-muted-foreground">{d.original_name}</div></td>
                      <td className={td}>{d.load_id ? <Link className="hover:underline" to={`/purchase/lorries/${d.load_id}`}>{d.vehicle_no}</Link> : '—'}</td>
                      <td className={td}><Pill s={d.status} /></td><td className={cn(td, 'capitalize')}>{words(d.source)}</td><td className={cn(td, 'whitespace-nowrap')}>{dateTime(d.created_at)}</td>
                    </tr>
                  ))}
                </Table>
              </Section>
            )}
            {tab === 'activity' && seesMoney && <ActivityTab entity="purchase_order" id={po.id}
              extra={po.revisions.map((r: any) => ({ at: r.created_at, title: `Changed${r.reason ? ` · ${r.reason}` : ''}` }))} />}
          </RecordTabs>
        </RecordDetailPage>
      )
    }}</Loadable>
  )
}
