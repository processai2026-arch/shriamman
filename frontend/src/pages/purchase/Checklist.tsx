import { useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useApi } from '@/lib/useApi'
import { date, inr, kg, words } from '@/lib/format'
import { HBarList } from '@/components/charts'

const TASK_KINDS: Record<string, string> = {
  arrival: 'Arrivals expected', quality: 'Quality checks', claim: 'Supplier claims', planning: 'Material plans',
  evidence: 'Lorry documents', payment: 'Balances to pay', overpayment: 'Overpayments', freight: 'Freight to recover',
  discount: 'Cash cutting', terms: 'Order terms',
}
import { Loadable, Page, PageHeader, Pill, Section, Stat, Table, td, tdNum } from '@/components/page'
import { Input } from '@/components/ui/input'
import { Button } from '@/components/ui/button'
import { StockInvestigation, type StockExceptionKey } from '@/components/purchase/StockInvestigation'

type Task = { ref_no: number; kind: string; detail: string; link: string; due: boolean }
type Deal = {
  id: number; ref_no: number; party: string; item: string; ordered_kg: number; received_kg: number
  pending_loads: number; arrivals_today: number; paid_today: number; balance_payable: number
  verification: 'verified' | 'unverified'
  billed: number; paid: number; tds: number; cash_discount: number; cash_discount_expected: number
  cash_discount_status: 'pending' | 'booked' | 'waived'
  freight_recovered: number; freight_pending: number; debit_notes: number
}
type Checklist = { date: string; deals: Deal[]; tasks: Task[] }

export default function PurchaseChecklist() {
  const q = useApi<Checklist>('/purchase/checklist')
  return <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
    const deals = q.data?.deals ?? []
    const tasks = q.data?.tasks ?? []
    const due = tasks.filter((task) => task.due)
    const pending = deals.reduce((sum, deal) => sum + Math.max(0, deal.balance_payable), 0)
    return <Page>
      <PageHeader title="Purchase checklist" sub={q.data ? date(q.data.date) : undefined} ask="What needs my attention on purchases today?" />
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat label="Tasks due" value={due.length} tone={due.length ? 'warn' : 'good'} />
        <Stat label="Arrivals today" value={deals.reduce((sum, deal) => sum + deal.arrivals_today, 0)} />
        <Stat label="Lorries to verify" value={deals.reduce((sum, deal) => sum + deal.pending_loads, 0)} />
        <Stat label="Supplier balances to pay" value={inr(pending, 2)} />
      </div>
      <div className="grid gap-3 2xl:grid-cols-2">
        <Section title="Pending work by type">
          <HBarList empty="Nothing is pending" data={Object.entries(tasks.reduce<Record<string, number>>((count, task) => ({ ...count, [task.kind]: (count[task.kind] ?? 0) + 1 }), {}))
            .sort((a, b) => b[1] - a[1]).map(([kind, n]) => ({ key: kind, label: TASK_KINDS[kind] ?? words(kind), value: n }))} />
        </Section>
        <Section title="Balance to pay by purchase">
          <HBarList empty="No supplier balances to pay" format={(n) => inr(n, 0)} data={deals.filter((deal) => deal.balance_payable > 0)
            .sort((a, b) => b.balance_payable - a.balance_payable).slice(0, 8)
            .map((deal) => ({ key: String(deal.id), label: `Ref ${deal.ref_no} · ${deal.party}`, value: deal.balance_payable, to: `/purchase/deals/${deal.id}?tab=verification` }))} />
        </Section>
      </div>
      <Section title="Tasks and reminders" flush>
        <Table head={['Purchase', 'Action', 'When']} empty={!tasks.length}>
          {[...due, ...tasks.filter((task) => !task.due)].map((task, i) => <tr key={`${task.ref_no}-${task.kind}-${i}`}>
            <td className={td}>Ref {task.ref_no}</td>
            <td className={td}><Link to={task.link} className="text-primary hover:underline">{task.detail}</Link></td>
            <td className={td}>{task.due ? 'Due' : 'Upcoming'}</td>
          </tr>)}
        </Table>
      </Section>
      <Section title="Purchase activity and ledger clearance" flush>
        <Table head={['Ref / supplier', 'Received / ordered', 'Today', 'Billed', 'Paid', 'TDS', 'Freight recovered', 'Cash cutting', 'Debit notes', 'Balance to pay']} empty={!deals.length}>
          {deals.map((deal) => <tr key={deal.id}>
            <td className={td}><Link to={`/purchase/deals/${deal.id}?tab=verification`} className="font-medium text-primary hover:underline">Ref {deal.ref_no} · {deal.party}</Link>
              <div className="mt-0.5 flex items-center gap-2">{deal.item}
                <Pill s={deal.verification === 'verified' ? 'complete' : 'pending'} label={deal.verification === 'verified' ? 'Verified' : 'Unverified'} />
              </div></td>
            <td className={td}><div className="whitespace-nowrap">{kg(deal.received_kg)} / {kg(deal.ordered_kg)}</div>
              <progress className="h-2 w-full accent-primary" aria-label={`Received for Ref ${deal.ref_no}`} max={Math.max(1, deal.ordered_kg)} value={Math.min(deal.ordered_kg, deal.received_kg)} />
            </td>
            <td className={td}>{deal.arrivals_today} lorry{deal.arrivals_today === 1 ? '' : 's'} · {inr(deal.paid_today, 2)} paid</td>
            <td className={tdNum}>{inr(deal.billed, 2)}</td>
            <td className={tdNum}>{inr(deal.paid, 2)}</td>
            <td className={tdNum}>{inr(deal.tds, 2)}</td>
            <td className={tdNum}>{inr(deal.freight_recovered, 2)}{deal.freight_pending > 0 && <div className="text-xs">{inr(deal.freight_pending, 2)} to claim</div>}</td>
            <td className={tdNum}>{inr(deal.cash_discount, 2)}{deal.cash_discount_status === 'waived' && deal.cash_discount_expected > 0 &&
              <div className="text-xs">Waived</div>}{deal.cash_discount_status === 'pending' && deal.cash_discount_expected > deal.cash_discount &&
              <div className="text-xs">{inr(deal.cash_discount_expected, 2)} under deal terms</div>}</td>
            <td className={tdNum}>{inr(deal.debit_notes, 2)}</td>
            <td className={tdNum}>{inr(deal.balance_payable, 2)}</td>
          </tr>)}
        </Table>
      </Section>
      <PurchaseInsights />
    </Page>
  }}</Loadable>
}

type Season = { item_id: number; item: string; years: number; samples: { month: string; kg: number }[]
  demand_kg: number; finished_kg: number; raw_purchase_kg: number | null; dal_yield_pct: number | null }
type Negative = StockExceptionKey & { voucher_no: string; voucher_date: string; item: string; godown: string; book_kg: number; book_bags: number; resolved_by_voucher: number | null }
type Insights = {
  month: string; season: Season[]; negative_stock: Negative[]; overpayments_through: string
  overpayments: { deal_id: number; ref_no: number; supplier: string; overpaid: number }[]
}

function PurchaseInsights() {
  const [search, setSearch] = useSearchParams()
  const month = search.get('month') ?? ''
  const q = useApi<Insights>(month ? `/purchase/insights?month=${encodeURIComponent(month)}` : '/purchase/insights')
  const [investigation, setInvestigation] = useState<Negative | null>(null)
  return <Loadable loading={q.loading && !q.data} error={q.error}>{() => <>
    <Section title="Seasonal purchase planning" flush actions={<Input type="month" aria-label="Planning month"
      value={month || q.data?.month || ''} onChange={(e) => setSearch(e.target.value ? { month: e.target.value } : {}, { replace: true })} />}>
      <p className="px-4 py-3 text-sm text-muted-foreground">Estimates use recorded sales for the same month in up to three earlier years, current stock and the configured dal yield. Two prior seasons are needed for a purchase estimate.</p>
      {(q.data?.season ?? []).some((row) => Number(row.raw_purchase_kg) > 0) && <div className="border-b px-4 pb-4">
        <div className="mb-2 text-xs font-medium text-muted-foreground">Suggested raw purchase before this season</div>
        <HBarList empty="No purchase is suggested" format={(n) => kg(n)} data={(q.data?.season ?? []).filter((row) => Number(row.raw_purchase_kg) > 0)
          .sort((a, b) => Number(b.raw_purchase_kg) - Number(a.raw_purchase_kg))
          .map((row) => ({ key: String(row.item_id), label: row.item, value: Number(row.raw_purchase_kg), hint: `average demand ${kg(row.demand_kg)}` }))} />
      </div>}
      <Table head={['Item', 'Sales in prior seasons', 'Average demand', 'Finished on hand', 'Estimated raw purchase']} empty={!q.data?.season.length}>
        {q.data?.season.map((row) => <tr key={row.item_id}>
          <td className={td}>{row.item}</td>
          <td className={td}>
            {row.samples.map((sample) => <div key={sample.month} className="grid grid-cols-[8rem_1fr] items-center gap-2 text-xs">
              <span>{sample.month} · {kg(sample.kg)}</span>
              <progress value={sample.kg} max={Math.max(1, ...row.samples.map((s) => Number(s.kg)))} aria-label={`Sales ${sample.month}`} className="h-2 w-full accent-primary" />
            </div>)}
          </td>
          <td className={tdNum}>{kg(row.demand_kg)}</td><td className={tdNum}>{kg(row.finished_kg)}</td>
          <td className={tdNum}>{row.raw_purchase_kg == null ? 'Insufficient basis' : kg(row.raw_purchase_kg)}</td>
        </tr>)}
      </Table>
    </Section>
    <Section title={`Purchase overpayments at ${date(q.data?.overpayments_through)}`} flush>
      <Table head={['Purchase order', 'Supplier', 'Overpaid']} empty={!q.data?.overpayments.length}>
        {q.data?.overpayments.map((row) => <tr key={row.deal_id}>
          <td className={td}><Link to={`/purchase/deals/${row.deal_id}?tab=verification`} className="text-primary hover:underline">Ref {row.ref_no}</Link></td>
          <td className={td}>{row.supplier}</td><td className={tdNum}>{inr(row.overpaid, 2)}</td>
        </tr>)}
      </Table>
    </Section>
    <Section title="Historical stock exceptions in the preceding month" flush>
      <Table head={['Voucher', 'Date', 'Stock item', 'Godown', 'Balance after voucher', 'Review']} empty={!q.data?.negative_stock.length}>
        {q.data?.negative_stock.map((row) => <tr key={`${row.voucher_id}-${row.item}-${row.godown}-${row.state}`}>
          <td className={td}><Link to={`/vouchers/${row.voucher_id}`} className="text-primary hover:underline">{row.voucher_no}</Link></td>
          <td className={td}>{date(row.voucher_date)}</td><td className={td}>{row.item} · {row.state}</td>
          <td className={td}>{row.godown}</td><td className={tdNum}>{kg(row.book_kg)} · {row.book_bags} bags</td>
          <td className={td}><Button size="sm" variant="outline" onClick={() => setInvestigation(row)}>
            {row.resolved_by_voucher ? 'View resolution' : 'Trace movements'}
          </Button></td>
        </tr>)}
      </Table>
    </Section>
    {investigation && <StockInvestigation entry={investigation} close={() => setInvestigation(null)} reload={q.reload} />}
  </>}</Loadable>
}
