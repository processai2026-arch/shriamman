import { useState } from 'react'
import { useLocation, useNavigate, useParams } from 'react-router-dom'
import { toast } from 'sonner'
import { IndianRupee, BookUser, FolderTree, BadgeIndianRupee, Phone, MapPin, Sparkles, BookOpen, ArrowDownLeft, ArrowUpRight, Scale, ScrollText, ReceiptText, ShoppingCart, IdCard, History } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, drCr, inr, num } from '@/lib/format'
import { Stat, Section, Table, td, tdNum, Loadable, Choice, Pill } from '@/components/page'
import { DetailFieldGrid } from '@/components/shared/DetailFieldGrid'
import { InlineField } from '@/components/shared/InlineField'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'
import { fyStart, iso } from '@/pages/reports/views'
import { askAI } from '@/components/layout/AppShell'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { DetailStats } from '@/components/shared/DetailStats'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'
import { DealPaymentFields, dealPaymentBody, emptyDealPayment } from '@/components/DealPaymentFields'

export default function Statement() {
  const { id } = useParams()
  const q = useApi<any>(`/ledgers/${id}/statement`)
  const { pathname } = useLocation()
  const nav = useNavigate()
  // Opened from Suppliers or Customers, Back goes there; from Ledgers, to Ledgers.
  const back = pathname.startsWith('/purchase/suppliers') ? { to: '/purchase/suppliers', label: 'Suppliers' }
    : pathname.startsWith('/sales/customers') ? { to: '/sales/customers', label: 'Customers' } : { to: '/ledgers', label: 'Ledgers' }
  const group = q.data?.ledger.group_name as string | undefined
  const creditor = group === 'Sundry Creditors', debtor = group === 'Sundry Debtors'
  const bills = useApi<any>(creditor ? '/reports/outstandings/payables' : debtor ? '/reports/outstandings/receivables' : null)
  const deals = useApi<any[]>(creditor ? '/purchase/deals' : null)
  const invoices = useApi<any[]>(debtor ? `/sales/invoices?from=${fyStart()}&to=${iso(new Date())}` : null)
  const [tab, setTab] = useTab('statement', ['statement', 'bills', 'deals', 'invoices', 'details', 'activity'] as const)
  const banks = useApi<any[]>('/masters/ledgers?group=Bank%20Accounts')
  const [pay, setPay] = useState(false)
  const [dealPayment, setDealPayment] = useState(emptyDealPayment)
  const [f, setF] = useState<Record<string, string>>({ date: new Date().toISOString().slice(0, 10) })
  const [busy, setBusy] = useState(false)
  const submit = async () => {
    setBusy(true)
    try {
      await api('/vouchers/payment', { body: { party_ledger_id: Number(id), bank_ledger_id: Number(f.bank), amount: Number(f.amount),
        date: f.date, agst_ref: f.agst_ref || null, narration: f.narration || null, ...dealPaymentBody(dealPayment, `${id}:Payment`) } })
      toast.success('Payment saved'); setPay(false); setF({ date: f.date }); setDealPayment(emptyDealPayment); q.reload()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const s = q.data
      const party = (bills.data?.parties ?? []).find((p: any) => p.ledger_id === s.ledger.id)
      const myDeals = (deals.data ?? []).filter((d) => d.party === s.ledger.name)
      const myInvoices = (invoices.data ?? []).filter((r) => r.party === s.ledger.name)
      return (
        <RecordDetailPage>
          <RecordProfileHeader backTo={back.to} backLabel={back.label} crumb={s.ledger.name} icon={BookUser}
            eyebrow={s.ledger.group_name} title={s.ledger.name}
            subtitle={s.ledger.gstin ? <span>GSTIN {s.ledger.gstin}</span> : undefined}
            facts={[
              { icon: FolderTree, label: 'Group', value: s.ledger.group_name },
              { icon: BadgeIndianRupee, label: 'GSTIN', value: s.ledger.gstin ?? '' },
              { icon: Phone, label: 'Phone', value: s.ledger.phone ?? '', href: s.ledger.phone ? `tel:${s.ledger.phone}` : undefined },
              { icon: MapPin, label: 'State', value: s.ledger.state_name ?? '' },
            ]}
            actions={<>
              <Button variant="outline" onClick={() => askAI(`${s.ledger.name} ledger balance and pending bills`)}><Sparkles className="h-4 w-4 text-primary" />Ask AI</Button>
              <Button onClick={() => setPay(true)}><IndianRupee className="h-4 w-4" />Payment <kbd className="ml-1 rounded bg-white/20 px-1 text-[10px]">F5</kbd></Button>
            </>} />
          <DetailStats>
            <Stat label="Opening" value={drCr(s.opening)} icon={BookOpen} />
            <Stat label="Debits" value={inr(s.rows.reduce((t: number, r: any) => t + Math.max(0, Number(r.amount)), 0), 2)} icon={ArrowDownLeft} />
            <Stat label="Credits" value={inr(s.rows.reduce((t: number, r: any) => t + Math.max(0, -Number(r.amount)), 0), 2)} icon={ArrowUpRight} />
            <Stat label="Closing" value={drCr(s.closing)} icon={Scale} tone={Number(s.closing) < 0 ? 'warn' : 'good'} hint={Number(s.closing) < 0 ? 'We owe them' : Number(s.closing) > 0 ? 'They owe us' : 'Settled'} />
          </DetailStats>
          <RecordTabs value={tab} onChange={setTab} tabs={[
            { value: 'statement', label: 'Statement', icon: ScrollText, count: s.rows.length },
            { value: 'bills', label: 'Outstanding bills', icon: ReceiptText, count: party?.bills.length, hidden: !creditor && !debtor },
            { value: 'deals', label: 'Deals', icon: ShoppingCart, count: myDeals.length, hidden: !creditor },
            { value: 'invoices', label: 'Invoices', icon: ReceiptText, count: myInvoices.length, hidden: !debtor },
            { value: 'details', label: 'Details', icon: IdCard },
            { value: 'activity', label: 'Activity', icon: History },
          ]}>
            {tab === 'statement' && <>
          <Section title="Statement" flush>
            <Table head={['Date', 'Type', 'No', 'Narration', 'Bill ref', 'Debit', 'Credit', 'Balance']} empty={!s.rows.length}>
              {s.rows.map((r: any, i: number) => (
                <tr key={i} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/vouchers/${r.voucher_id}`)}>
                  <td className={cn(td, 'whitespace-nowrap')}>{date(r.voucher_date)}</td><td className={td}>{r.type}</td><td className={td}>{r.voucher_no}</td>
                  <td className={cn(td, 'max-w-xs truncate text-muted-foreground')}>{r.narration}</td><td className={td}>{r.bill_ref_no ?? ''}</td>
                  <td className={tdNum}>{Number(r.amount) > 0 ? inr(r.amount, 2) : ''}</td><td className={tdNum}>{Number(r.amount) < 0 ? inr(-r.amount, 2) : ''}</td>
                  <td className={tdNum}>{drCr(r.running)}</td>
                </tr>
              ))}
            </Table>
          </Section>
            </>}
            {tab === 'bills' && (
              <Section title={creditor ? 'Bills we have to pay' : 'Bills the buyer has to pay'} flush>
                <Table head={['Bill', 'Bill date', 'Due', 'Pending', 'Overdue']} empty={!bills.loading && !party?.bills.length && !party?.on_account}>
                  {party?.bills.map((b: any) => (
                    <tr key={b.bill} className="hover:bg-muted/40"><td className={cn(td, 'font-medium')}>{b.bill}</td><td className={td}>{b.bill_date ? date(b.bill_date) : 'Advance'}</td>
                      <td className={td}>{b.due_date ? date(b.due_date) : '—'}</td><td className={cn(tdNum, b.pending < 0 && 'text-emerald-700')}>{inr(b.pending, 2)}</td>
                      <td className={cn(tdNum, b.overdue_days ? 'text-red-700' : '')}>{b.overdue_days ? `${b.overdue_days} days` : '—'}</td></tr>
                  ))}
                  {party?.on_account ? <tr className="text-muted-foreground"><td className={cn(td, 'italic')}>On account</td><td className={td} /><td className={td} /><td className={tdNum}>{inr(party.on_account, 2)}</td><td className={td} /></tr> : null}
                </Table>
              </Section>
            )}
            {tab === 'deals' && (
              <Section title="Purchase deals with this supplier" flush>
                <Table head={['Ref', 'Date', 'Item', 'Ordered', 'Received', 'Status']} empty={!deals.loading && !myDeals.length}>
                  {myDeals.map((d: any) => (
                    <tr key={d.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/purchase/deals/${d.id}`)}><td className={cn(td, 'font-semibold')}>{d.ref_no}</td>
                      <td className={cn(td, 'whitespace-nowrap')}>{date(d.order_date)}</td><td className={td}>{d.item}</td><td className={tdNum}>{num(Number(d.qty_kg) / 1000, 2)} t</td>
                      <td className={tdNum}>{num(Number(d.received_kg) / 1000, 2)} t</td><td className={td}><Pill s={d.status} /></td></tr>
                  ))}
                </Table>
              </Section>
            )}
            {tab === 'invoices' && (
              <Section title="Sales invoices this year" flush>
                <Table head={['Date', 'Invoice', 'Kg', 'Total', 'Due', 'Status']} empty={!invoices.loading && !myInvoices.length}>
                  {myInvoices.map((r: any) => (
                    <tr key={r.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/vouchers/${r.id}`)}><td className={cn(td, 'whitespace-nowrap')}>{date(r.voucher_date)}</td>
                      <td className={cn(td, 'font-semibold')}>{r.voucher_no}</td><td className={tdNum}>{num(r.kg)}</td><td className={tdNum}>{inr(r.total, 2)}</td>
                      <td className={cn(td, 'whitespace-nowrap')}>{date(r.due_date)}</td><td className={td}><Pill s={r.status} /></td></tr>
                  ))}
                </Table>
              </Section>
            )}
            {tab === 'details' && (
              <Section title="Ledger details">
                <DetailFieldGrid cols={3}>
                  {([['Ledger name', s.ledger.name], ['Under (group)', s.ledger.group_name], ['Place', s.ledger.place], ['Party name', s.ledger.party_name], ['GSTIN', s.ledger.gstin], ['PAN', s.ledger.pan],
                    ['Phone', s.ledger.phone], ['Email', s.ledger.email], ['State', s.ledger.state_name], ['Address', s.ledger.address], ['Opening balance', drCr(s.ledger.opening_balance)], ['Broker', s.ledger.is_broker ? 'Yes' : 'No']] as [string, any][])
                    .map(([k, v]) => <InlineField key={k} label={k} value={v ?? ''} />)}
                </DetailFieldGrid>
              </Section>
            )}
            {tab === 'activity' && <ActivityTab entity="ledger" id={s.ledger.id} />}
          </RecordTabs>
          <Dialog open={pay} onOpenChange={setPay}>
            <DialogContent className="max-w-md">
              <DialogHeader><DialogTitle>Payment to {s.ledger.name}</DialogTitle></DialogHeader>
              <div className="max-h-[60vh] space-y-3 overflow-y-auto">
                <div className="space-y-1.5"><Label>From bank</Label>
                  <Choice value={f.bank ?? ''} onChange={(v) => setF({ ...f, bank: v })} placeholder="Choose bank…" options={(banks.data ?? []).map((b) => ({ value: b.id, label: b.name }))} /></div>
                <div className="grid grid-cols-2 gap-3">
                  <div className="space-y-1.5"><Label>Amount (₹)</Label><Input inputMode="decimal" value={f.amount ?? ''} onChange={(e) => setF({ ...f, amount: e.target.value })} /></div>
                  <div className="space-y-1.5"><Label>Date</Label><Input type="date" value={f.date} onChange={(e) => setF({ ...f, date: e.target.value })} /></div>
                </div>
                {creditor && <DealPaymentFields ledger={Number(id)} type="Payment" amount={Number(f.amount)} value={dealPayment} onChange={setDealPayment} />}
                <div className="space-y-1.5"><Label>Agst Ref (bill no, optional)</Label><Input value={f.agst_ref ?? ''} onChange={(e) => setF({ ...f, agst_ref: e.target.value })} placeholder="Bill number" /></div>
                <div className="space-y-1.5"><Label>Narration</Label><Input value={f.narration ?? ''} onChange={(e) => setF({ ...f, narration: e.target.value })} placeholder="RTGS UTR…" /></div>
                {f.amount && <p className="text-xs text-muted-foreground">{inr(Number(f.amount), 2)} Dr {s.ledger.name} · Cr bank</p>}
              </div>
              <DialogFooter><Button variant="outline" onClick={() => setPay(false)}>Cancel</Button><Button disabled={busy || !f.bank || !f.amount} onClick={submit}><BusyLabel busy={busy}>Save payment</BusyLabel></Button></DialogFooter>
            </DialogContent>
          </Dialog>
        </RecordDetailPage>
      )
    }}</Loadable>
  )
}
