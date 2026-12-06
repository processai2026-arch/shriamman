import { Link, useParams } from 'react-router-dom'
import { Check, AlertTriangle, CircleDashed, Minus } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { date, dateTime, inr, kg, num, words } from '@/lib/format'
import { Page, PageHeader, Stat, Section, Pill, Table, td, tdNum, Loadable } from '@/components/page'
import { cn } from '@/lib/utils'

const PAY: Record<string, string> = { advance: 'Advance', against_lr: 'Against LR', cad: 'Cash against documents', credit: 'Credit' }
const CL_ICON: Record<string, JSX.Element> = {
  ok: <Check className="h-3.5 w-3.5 text-success" />, issue: <AlertTriangle className="h-3.5 w-3.5 text-destructive" />, pending: <CircleDashed className="h-3.5 w-3.5 text-muted-foreground" />, na: <Minus className="h-3.5 w-3.5 text-muted-foreground" />,
}

export default function DealDetail() {
  const { id } = useParams()
  const { seesMoney } = useAuth()
  const q = useApi<any>(`/purchase/deals/${id}`)
  const cl = useApi<any>(seesMoney ? `/purchase/deals/${id}/clearance` : null)
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const po = q.data
      const pct = Number(po.qty_kg) > 0 ? Math.min(100, (Number(po.received_kg) / Number(po.qty_kg)) * 100) : 0
      return (
        <Page>
          <PageHeader back="/purchase/deals" title={<span className="flex items-center gap-2">Ref {po.ref_no} · {po.party} <Pill s={po.status} /></span>}
            sub={`${po.item} · ${date(po.order_date)} · ${PAY[po.payment_terms] ?? po.payment_terms} · ${po.delivery_place === 'spot' ? `Spot${po.spot_location ? ' - ' + po.spot_location : ''}` : 'Theni delivery'}${po.broker ? ' · Broker ' + po.broker : ''}`}
            ask={`Ref ${po.ref_no} full status and clearance kanakku`} />
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <Stat label="Ordered" value={kg(po.qty_kg)} hint={seesMoney ? `₹${Number(po.rate_per_kg).toFixed(2)} / kg${po.rate_unit !== 'kg' ? ` (₹${po.rate_input}/${po.rate_unit})` : ''}` : undefined} />
            <Stat label="Received at Theni" value={kg(po.received_kg)} hint={`${po.loads} loads · ${num(pct, 1)}% of the deal`} />
            <Stat label="Billed weight" value={kg(po.billed_kg)} hint="Billing is on origin net weight" />
            <Stat label="Shortage" value={kg(po.short_kg)} tone={Number(po.short_kg) > 0 ? 'warn' : undefined} hint="Origin minus Theni weighbridge" />
          </div>
          <div className="h-2 overflow-hidden rounded-full bg-muted"><div className="h-full rounded-full bg-primary transition-all" style={{ width: `${pct}%` }} /></div>

          <div className="grid gap-5 lg:grid-cols-5">
            <div className="space-y-5 lg:col-span-3">
              <Section title="Loads" flush>
                <Table head={['Load', 'Lorry', 'Bill', 'Bags', 'Origin kg', 'Theni kg', 'Short', ...(seesMoney ? ['Amount'] : []), 'Status']} empty={!po.loads_list.length}>
                  {po.loads_list.map((l: any) => (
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
              </Section>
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
                    {!cl.data.matches_ledger && <p className="pt-1 text-xs text-muted-foreground">Includes loads not yet posted to books. The party ledger shows only posted vouchers.</p>}
                  </dl>
                </Section>
              )}
            </div>
            <div className="space-y-5 lg:col-span-2">
              <Section title="Permanent checklist" flush>
                <ol className="divide-y">
                  {po.checklist.map((c: any, i: number) => (
                    <li key={c.key} className="flex items-start gap-2.5 px-4 py-2 text-sm">
                      <span className="mt-0.5 w-4 shrink-0 text-right text-xs tabular-nums text-muted-foreground">{i + 1}</span>
                      <span className="min-w-0 flex-1"><span className="font-medium">{c.label}</span>{c.value && <span className="block text-xs text-muted-foreground">{c.value}</span>}</span>
                      <span className="mt-0.5">{CL_ICON[c.status] ?? CL_ICON.pending}</span>
                    </li>
                  ))}
                </ol>
              </Section>
              {po.revisions.length > 0 && (
                <Section title="Changes" flush>
                  <ul className="divide-y text-sm">{po.revisions.map((r: any) => <li key={r.id} className="px-4 py-2"><div>{r.reason ?? 'Changed'}</div><div className="text-xs text-muted-foreground">{dateTime(r.created_at)}</div></li>)}</ul>
                </Section>
              )}
              {po.note && <Section title="Note"><p className="whitespace-pre-wrap text-sm">{po.note}</p><p className="mt-1 text-xs text-muted-foreground">Source: {words(po.source)}</p></Section>}
            </div>
          </div>
        </Page>
      )
    }}</Loadable>
  )
}
