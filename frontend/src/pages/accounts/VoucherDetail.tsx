import { Link, useNavigate, useParams } from 'react-router-dom'
import { toast } from 'sonner'
import { useState } from 'react'
import {
  FileText, Printer, Ban, Sparkles, CalendarDays, User, Truck, Waypoints, IndianRupee, Scale, Package, BookOpen, Boxes, History, ShoppingCart, Mail,
} from 'lucide-react'
import { api, ApiError } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, inr, num, words } from '@/lib/format'
import { Stat, Section, Table, td, tdNum, Loadable, Pill } from '@/components/page'
import { askAI } from '@/components/layout/AppShell'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { DetailStats } from '@/components/shared/DetailStats'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'
import { cn } from '@/lib/utils'

/** Where a voucher's Back goes: the list it belongs to. */
function listOf(v: any): { to: string; label: string } {
  if (v.base_type === 'Sales') return { to: '/sales', label: 'Sales invoices' }
  if (v.base_type === 'Purchase') return { to: '/purchase/bills', label: 'Purchase bills' }
  if (v.base_type === 'Receipt') return { to: '/sales/receipts', label: 'Receipts' }
  if (v.base_type === 'Payment') return v.party ? { to: '/purchase/payments', label: 'Supplier payments' } : { to: '/accounts/expenses', label: 'Expenses' }
  return { to: '/vouchers', label: 'Day Book' }
}

/**
 * One voucher (invoice, purchase bill, payment, receipt, journal, stock journal) as a record page:
 * the entries Dr / Cr as in Tally, the items billed, the stock it moved, and who did what.
 * A voucher is never edited: it is cancelled (entries and stock reversed) and entered again.
 */
export default function VoucherDetail() {
  const { id } = useParams()
  const nav = useNavigate()
  const q = useApi<any>(`/vouchers/${id}`)
  const [tab, setTab] = useTab('entries', ['entries', 'items', 'stock', 'activity'] as const)
  const [busy, setBusy] = useState<string | null>(null)
  const [cancelBlock, setCancelBlock] = useState<{ message: string; link: string } | null>(null)
  const cancel = async () => {
    if (!confirm(q.data?.dispatch_id
      ? 'Cancel this invoice? The dispatch will be ready to invoice again.'
      : 'Cancel this voucher? It stays in the books marked cancelled, and its entries and stock are reversed. This cannot be undone.')) return
    setBusy('cancel')
    setCancelBlock(null)
    try {
      await api(`/vouchers/${id}/cancel`, { method: 'POST', body: {} })
      toast.success('Voucher cancelled')
      q.reload()
    } catch (e: any) {
      const link = e instanceof ApiError ? (e.extra as { link?: string } | undefined)?.link : undefined
      if (link) setCancelBlock({ message: e.message, link })
      else toast.error(e.message)
    } finally { setBusy(null) }
  }
  const email = async () => {
    setBusy('email')
    try { await api(`/vouchers/${id}/email`, { body: {} }); toast.success('Emailed to the party') } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const v = q.data
      const back = listOf(v)
      const paymentKind = !v.po_id ? 'On account' : v.payment_kind === 'final' ? 'Final payment' : v.payment_kind === 'advance' ? 'Advance' : 'Linked to deal'
      const dr = v.entries.filter((e: any) => Number(e.amount) > 0).reduce((s: number, e: any) => s + Number(e.amount), 0)
      const kg = v.lines.length ? v.lines.reduce((s: number, l: any) => s + Number(l.kg), 0) : v.moves.reduce((s: number, m: any) => s + (m.direction > 0 ? Number(m.kg) : 0), 0)
      const tax = v.lines.reduce((s: number, l: any) => s + Number(l.cgst) + Number(l.sgst) + Number(l.igst), 0)
      return (
        <RecordDetailPage>
          <RecordProfileHeader backTo={back.to} backLabel={back.label} crumb={`${v.type} ${v.voucher_no}`} icon={FileText}
            eyebrow={`${v.type} · No ${v.voucher_no}`} status={<Pill s={v.status} />} title={v.party ?? v.type}
            subtitle={v.narration ? <span className="text-muted-foreground">{v.narration}</span> : undefined}
            facts={[
              { icon: CalendarDays, label: 'Date', value: date(v.voucher_date) },
              { icon: User, label: 'Party', value: v.party ?? '' },
              { icon: v.ref_no ? ShoppingCart : Truck, label: v.ref_no ? 'Deal' : 'Lorry', value: v.ref_no ? `Ref ${v.ref_no}` : (v.vehicle_no ?? ''),
                href: v.po_id ? `/purchase/deals/${v.po_id}?tab=clearance` : undefined },
              ...(v.dispatch_order_id ? [{ icon: Truck, label: 'Dispatch', value: 'Open dispatch',
                href: `/sales/orders/${v.dispatch_order_id}?tab=dispatches#dispatch-${v.dispatch_id}` }] : []),
              ...(v.base_type === 'Payment' && v.party ? [{ icon: IndianRupee, label: 'Payment kind', value: paymentKind }] : []),
              { icon: Waypoints, label: 'Entered via', value: words(v.via) },
            ]}
            actions={<>
              <Button variant="outline" onClick={() => askAI(`Explain ${v.type} ${v.voucher_no} dated ${v.voucher_date}${v.party ? ` for ${v.party}` : ''}`)}><Sparkles className="h-4 w-4 text-primary" />Ask AI</Button>
              <Button variant="outline" onClick={() => window.open(`/vouchers/${v.id}/print`, '_blank')}><Printer className="h-4 w-4" />Print</Button>
              {v.base_type === 'Sales' && v.party_email && v.status === 'active' && <Button variant="outline" onClick={email} disabled={!!busy}><BusyLabel busy={busy === 'email'}><Mail className="h-4 w-4" />Email</BusyLabel></Button>}
              {v.status === 'active' && <Button variant="outline" className="text-destructive" onClick={cancel} disabled={!!busy}><BusyLabel busy={busy === 'cancel'}><Ban className="h-4 w-4" />Cancel</BusyLabel></Button>}
            </>} />
          {cancelBlock && <Section title="Cancel linked posting">
            <p className="text-sm">{cancelBlock.message}</p>
            <Link className="mt-2 inline-block text-sm font-medium text-primary hover:underline" to={cancelBlock.link}>Open linked record</Link>
          </Section>}
          <DetailStats>
            <Stat label="Amount" value={inr(dr, 2)} icon={IndianRupee} />
            <Stat label={v.lines.length ? 'Quantity billed' : 'Stock in'} value={kg ? `${num(kg)} kg` : '—'} icon={Scale} />
            <Stat label="GST" value={v.lines.length ? inr(tax, 2) : '—'} icon={BookOpen} />
            <Stat label="Entries" value={String(v.entries.length)} icon={Package} hint={v.status === 'cancelled' ? 'Cancelled: reversed in the books' : 'Debit equals credit'} tone={v.status === 'cancelled' ? 'bad' : undefined} />
          </DetailStats>
          <RecordTabs value={tab} onChange={setTab} tabs={[
            { value: 'entries', label: 'Entries', icon: BookOpen, count: v.entries.length },
            { value: 'items', label: 'Items', icon: Package, count: v.lines.length, hidden: !v.lines.length },
            { value: 'stock', label: 'Stock moved', icon: Boxes, count: v.delivery_note_id ? undefined : v.moves.length, hidden: !v.moves.length && !v.delivery_note_id },
            { value: 'activity', label: 'Activity', icon: History },
          ]}>
            {tab === 'entries' && (
              <Section title="Ledger entries" flush>
                <Table head={['Ledger', 'Bill reference', 'Debit', 'Credit']} empty={!v.entries.length}>
                  {v.entries.map((e: any) => (
                    <tr key={e.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/ledgers/${e.ledger_id}`)}>
                      <td className={cn(td, 'font-medium')}>{e.ledger}</td>
                      <td className={cn(td, 'text-muted-foreground')}>{e.bill_ref_kind ? `${words(e.bill_ref_kind)} ${e.bill_ref_no ?? ''}` : '—'}</td>
                      <td className={tdNum}>{Number(e.amount) > 0 ? inr(e.amount, 2) : ''}</td><td className={tdNum}>{Number(e.amount) < 0 ? inr(-e.amount, 2) : ''}</td>
                    </tr>
                  ))}
                  <tr className="border-t-2 font-semibold"><td className={td} colSpan={2}>Total</td><td className={tdNum}>{inr(dr, 2)}</td><td className={tdNum}>{inr(dr, 2)}</td></tr>
                </Table>
              </Section>
            )}
            {tab === 'items' && (
              <Section title="Items billed" flush>
                <Table head={['Item', 'HSN', 'Bags', 'Kg', 'Rate / kg', 'Taxable', 'GST %', 'GST']}>
                  {v.lines.map((l: any) => (
                    <tr key={l.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/inventory/items/${l.item_id}`)}>
                      <td className={cn(td, 'font-medium')}>{l.item}</td><td className={td}>{l.hsn ?? '—'}</td><td className={tdNum}>{num(l.bags, 1)}</td><td className={tdNum}>{num(l.kg)}</td>
                      <td className={tdNum}>{inr(l.rate_per_kg, 2)}</td><td className={tdNum}>{inr(l.taxable, 2)}</td><td className={tdNum}>{Number(l.gst_rate)}%</td>
                      <td className={tdNum}>{inr(Number(l.cgst) + Number(l.sgst) + Number(l.igst), 2)}</td>
                    </tr>
                  ))}
                </Table>
              </Section>
            )}
            {tab === 'stock' && (
              <Section title="Stock moved" flush>
                {v.delivery_note_id ? <p className="px-4 py-3 text-sm">Stock was issued on the{' '}
                  <Link className="font-medium text-primary hover:underline" to={`/vouchers/${v.delivery_note_id}?tab=stock`}>Delivery Note</Link>.
                </p> : <Table head={['Item', 'Godown', 'Stage', 'In / out', 'Bags', 'Kg', 'Value']}>
                  {v.moves.map((m: any) => (
                    <tr key={m.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/inventory/items/${m.item_id}`)}>
                      <td className={cn(td, 'font-medium')}>{m.item}</td><td className={td}>{m.godown}</td><td className={cn(td, 'capitalize')}>{m.state === 'wip' ? 'In milling' : m.state}</td>
                      <td className={cn(td, m.direction > 0 ? 'text-emerald-700' : 'text-amber-700')}>{m.direction > 0 ? 'In' : 'Out'}</td>
                      <td className={tdNum}>{num(m.bags, 1)}</td><td className={tdNum}>{num(m.kg)}</td><td className={tdNum}>{inr(m.value)}</td>
                    </tr>
                  ))}
                </Table>}
              </Section>
            )}
            {tab === 'activity' && <ActivityTab entity="voucher" id={v.id} />}
          </RecordTabs>
        </RecordDetailPage>
      )
    }}</Loadable>
  )
}
