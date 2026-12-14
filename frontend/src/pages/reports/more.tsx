import { Link, useNavigate } from 'react-router-dom'
import { FileSpreadsheet } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { date, dateTime, inr, num } from '@/lib/format'
import { ErrorBox, Section, Stat, Table, td, tdNum, Pill } from '@/components/page'
import { Button } from '@/components/ui/button'
import { cn } from '@/lib/utils'
import { saveCsv } from './views'
import { SectionLoader } from '@/components/ui/loader'

/*
 * Reports from the module lists and the posted cost and profit figures.
 */

const xl = (onClick: () => void, disabled: boolean) => <Button size="sm" variant="outline" onClick={onClick} disabled={disabled}><FileSpreadsheet className="h-4 w-4" />Excel</Button>
const sum = (rows: any[], k: string) => rows.reduce((s, r) => s + Number(r[k] ?? 0), 0)

const comparisonPeriods = ['current', 'previous', 'last_year'] as const
type MonthPeriod = typeof comparisonPeriods[number]
type ReviewTotals = Record<MonthPeriod, { amount: number; kg: number }>
type ReviewRow = ReviewTotals & { item: string; party: string }
type Margin = { item: string; sales: number; cost: number; margin: number; percent: number }
type Review = {
  months: Record<MonthPeriod, string>; totals: { purchases: ReviewTotals; sales: ReviewTotals }
  purchases: ReviewRow[]; sales: ReviewRow[]
  buying_rates: { item: string; rates: Record<number, number | null> }[]
  best_margin: Margin | null; worst_margin: Margin | null; margins: Margin[]; notes: string[]
}

export function MonthlyReview({ month }: { month: string }) {
  const q = useApi<Review>(`/reports/monthly-review?month=${month}`)
  if (q.error) return <ErrorBox>{q.error}</ErrorBox>
  if (!q.data) return <SectionLoader label="Loading monthly review" />
  const review = q.data
  const monthName = (value: string) => new Date(`${value}-01T00:00:00`).toLocaleDateString('en-IN', { month: 'short', year: 'numeric' })
  const cells = (row: ReviewTotals) => comparisonPeriods.map((key) => (
    <td key={key} className={tdNum}>{inr(row[key].amount, 2)}
      {row[key].kg > 0 && <div className="text-xs text-muted-foreground">{num(row[key].kg, 3)} kg</div>}
    </td>
  ))
  return (
    <>
      <Section title="What changed">
        <ul className="list-disc space-y-1 pl-5 text-sm">{review.notes.map((note) => <li key={note}>{note}</li>)}</ul>
      </Section>
      {(['purchases', 'sales'] as const).map((kind) => {
        const title = kind === 'purchases' ? 'Purchases' : 'Sales'
        const periods = comparisonPeriods.map((key) => monthName(review.months[key]))
        const rows = review[kind]
        return (
          <Section key={kind} title={`${title} by item and party`} flush
            actions={xl(() => saveCsv(`monthly-${kind}-${month}.csv`, ['Item', 'Party', ...periods.flatMap((period) => [`${period} value`, `${period} kg`])],
              rows.map((r) => [r.item, r.party, ...comparisonPeriods.flatMap((key) => [r[key].amount, r[key].kg])])), !rows.length)}>
            <Table head={['Item', 'Party', ...periods]} empty={!rows.length}>
              {rows.map((row) => <tr key={JSON.stringify([row.item, row.party])}><td className={td}>{row.item}</td><td className={td}>{row.party}</td>{cells(row)}</tr>)}
              {!!rows.length && <tr className="font-semibold"><td className={td} colSpan={2}>Total</td>{cells(review.totals[kind])}</tr>}
            </Table>
          </Section>
        )
      })}
      <Section title="Average buying rate per kg" flush>
        <Table head={['Item', '30 days', '60 days', '90 days']} empty={!review.buying_rates.length}>
          {review.buying_rates.map((row) => (
            <tr key={row.item}><td className={td}>{row.item}</td>
              {[30, 60, 90].map((days) => <td key={days} className={tdNum}>{inr(row.rates[days], 2)}</td>)}</tr>
          ))}
        </Table>
      </Section>
      <Section title="Gross margin by item" flush>
        <Table head={['Item', 'Taxable sales', 'Cost of stock sold', 'Gross margin', 'Gross margin %']} empty={!review.margins.length}>
          {review.margins.map((row) => <tr key={row.item}>
            <td className={td}>{row.item}
              {review.margins.length > 1 && row.item === review.best_margin?.item && <div className="text-xs text-muted-foreground">Highest margin</div>}
              {review.margins.length > 1 && row.item === review.worst_margin?.item && <div className="text-xs text-muted-foreground">Lowest margin</div>}
            </td>
            <td className={tdNum}>{inr(row.sales, 2)}</td><td className={tdNum}>{inr(row.cost, 2)}</td>
            <td className={tdNum}>{inr(row.margin, 2)}</td><td className={tdNum}>{num(row.percent, 2)}%</td>
          </tr>)}
        </Table>
      </Section>
    </>
  )
}

const profitFields = [
  ['sales', 'Taxable sales'], ['cogs', 'Cost of goods sold'], ['gross_margin', 'Gross margin'],
  ['direct_freight', 'Direct freight'], ['indirect_expenses', 'Indirect expenses'],
  ['cash_discount_income', 'Cash cutting'], ['claim_recoveries', 'Claim recoveries'],
  ['operating_margin', 'Operating margin'],
] as const
type DailyRow = { day: string; scope_note?: string } & Record<(typeof profitFields)[number][0], string>

export function DailyProfit({ from, to }: { from: string; to: string }) {
  const q = useApi<DailyRow[]>(`/reports/daily-profit?from=${from}&to=${to}`)
  const rows = q.data ?? []
  const scopeNote = rows[0]?.scope_note
  const labels = ['Day', ...profitFields.map(([, label]) => label)]
  if (q.error) return <ErrorBox>{q.error}</ErrorBox>
  return (
    <Section title="Daily profit" flush actions={xl(() => saveCsv('daily-profit.csv', labels,
      rows.map((r) => [r.day, ...profitFields.map(([key]) => Number(r[key]))])), !rows.length)}>
      <Table head={labels} empty={!q.loading && !rows.length}>
        {rows.map((r) => <tr key={r.day}>
          <td className={cn(td, 'whitespace-nowrap')}>{date(r.day)}</td>
          {profitFields.map(([key]) => <td key={key} className={cn(tdNum, key === 'operating_margin' && 'font-semibold')}>{inr(r[key], 2)}</td>)}
        </tr>)}
        {rows.length > 0 && <tr className="border-t-2 font-semibold"><td className={td}>Total</td>
          {profitFields.map(([key]) => <td key={key} className={tdNum}>{inr(sum(rows, key), 2)}</td>)}
        </tr>}
      </Table>
      {scopeNote && <p className="border-t px-4 py-2.5 text-xs text-muted-foreground">{scopeNote}</p>}
    </Section>
  )
}

type BatchCost = {
  id: number; batch_no: string; ended_at: string; lots: string; raw_cost: string; expense_value: string
  dal_kg: string; cost_per_kg_dal: string | null; yield_pct: string; expected_dal_pct: string | null
}

export function UnitCostByBatch({ from, to }: { from: string; to: string }) {
  const q = useApi<BatchCost[]>(`/reports/unit-cost-by-batch?from=${from}&to=${to}`)
  const rows = q.data ?? []
  const labels = ['Batch', 'Finished', 'Lots', 'Raw cost', 'Production expenses', 'Dal kg', 'Dal cost / kg', 'Dal yield %', 'Expected %']
  if (q.error) return <ErrorBox>{q.error}</ErrorBox>
  return (
    <Section title="Unit cost by batch" flush actions={xl(() => saveCsv('unit-cost-by-batch.csv', labels,
      rows.map((r) => [r.batch_no, r.ended_at, r.lots, Number(r.raw_cost), Number(r.expense_value), Number(r.dal_kg),
        r.cost_per_kg_dal == null ? null : Number(r.cost_per_kg_dal), Number(r.yield_pct), r.expected_dal_pct == null ? null : Number(r.expected_dal_pct)])), !rows.length)}>
      <Table head={labels} empty={!q.loading && !rows.length}>
        {rows.map((r) => <tr key={r.id}>
          <td className={cn(td, 'whitespace-nowrap')}><Link className="font-medium text-primary hover:underline" to={`/milling/${r.id}`}>{r.batch_no}</Link></td>
          <td className={cn(td, 'whitespace-nowrap')}>{date(r.ended_at)}</td><td className={td}>{r.lots}</td>
          <td className={tdNum}>{inr(r.raw_cost, 2)}</td><td className={tdNum}>{inr(r.expense_value, 2)}</td>
          <td className={tdNum}>{num(r.dal_kg, 3)}</td><td className={cn(tdNum, 'font-semibold')}>{inr(r.cost_per_kg_dal, 2)}</td>
          <td className={tdNum}>{num(r.yield_pct, 2)}%</td><td className={tdNum}>{r.expected_dal_pct == null ? '—' : `${num(r.expected_dal_pct, 2)}%`}</td>
        </tr>)}
      </Table>
    </Section>
  )
}

/** Open deals: ordered, received, still to come, and what is billed. */
export function DealBalance() {
  const q = useApi<any[]>('/purchase/deals')
  const nav = useNavigate()
  const rows = (q.data ?? []).filter((r) => r.status !== 'cancelled')
  const pending = (r: any) => Math.max(0, Number(r.qty_kg) - Number(r.received_kg))
  return (
    <>
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Deals" value={String(rows.length)} />
        <Stat label="Ordered" value={`${num(sum(rows, 'qty_kg') / 1000, 1)} t`} />
        <Stat label="Received" value={`${num(sum(rows, 'received_kg') / 1000, 1)} t`} tone="good" />
        <Stat label="Still to come" value={`${num(rows.reduce((s, r) => s + pending(r), 0) / 1000, 1)} t`} tone="warn" />
      </div>
      <Section title="Deal balance" flush actions={xl(() => saveCsv('deal-balance.csv', ['Ref', 'Date', 'Party', 'Item', 'Ordered kg', 'Received kg', 'Pending kg', 'Short kg', 'Billed', 'Status'],
        rows.map((r) => [r.ref_no, r.order_date, r.party, r.item, Number(r.qty_kg), Number(r.received_kg), pending(r), Number(r.short_kg), Number(r.billed_amount), r.status])), !rows.length)}>
        <Table head={['Ref', 'Date', 'Party', 'Item', 'Ordered', 'Received', 'Pending', 'Short', 'Billed', 'Status']} empty={!q.loading && !rows.length}>
          {rows.map((r) => (
            <tr key={r.id} className="cursor-pointer hover:bg-muted/30" onClick={() => nav(`/purchase/deals/${r.id}`)}>
              <td className={cn(td, 'font-semibold')}>{r.ref_no}</td><td className={cn(td, 'whitespace-nowrap')}>{date(r.order_date)}</td><td className={td}>{r.party}</td><td className={td}>{r.item}</td>
              <td className={tdNum}>{num(r.qty_kg)}</td><td className={tdNum}>{num(r.received_kg)}</td><td className={cn(tdNum, pending(r) > 0 && 'font-medium text-warning')}>{num(pending(r))}</td>
              <td className={tdNum}>{Number(r.short_kg) ? num(r.short_kg) : '—'}</td><td className={tdNum}>{inr(r.billed_amount)}</td><td className={td}><Pill s={r.status} /></td>
            </tr>
          ))}
        </Table>
      </Section>
    </>
  )
}

/** Every lorry's origin and Theni weight, and the shortage. */
export function LorryShortage() {
  const q = useApi<any[]>('/purchase/lorries')
  const rows = (q.data ?? []).filter((l) => Number(l.theni_net_kg) > 0)
  const short = sum(rows, 'shortage_kg')
  return (
    <>
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Lorries weighed" value={String(rows.length)} />
        <Stat label="Origin weight" value={`${num(sum(rows, 'origin_net_kg'))} kg`} />
        <Stat label="Theni weight" value={`${num(sum(rows, 'theni_net_kg'))} kg`} />
        <Stat label="Total shortage" value={`${num(short)} kg`} tone={short > 0 ? 'warn' : 'good'} hint={rows.length ? `${num((short / Math.max(1, sum(rows, 'origin_net_kg'))) * 100, 2)}% of origin` : undefined} />
      </div>
      <Section title="Lorry shortage" flush actions={xl(() => saveCsv('lorry-shortage.csv', ['Lorry', 'Ref', 'Party', 'Bags', 'Origin kg', 'Theni kg', 'Short kg', 'Status'],
        rows.map((l) => [l.vehicle_no, l.ref_no, l.party, l.bags, Number(l.origin_net_kg), Number(l.theni_net_kg), Number(l.shortage_kg), l.status])), !rows.length)}>
        <Table head={['Lorry', 'Ref', 'Party', 'Bags', 'Origin kg', 'Theni kg', 'Short kg', 'Short %', 'Status']} empty={!q.loading && !rows.length}>
          {rows.map((l) => (
            <tr key={l.id} className="hover:bg-muted/30">
              <td className={cn(td, 'font-medium')}>{l.vehicle_no}</td><td className={td}>{l.ref_no} · L{l.load_no}</td><td className={td}>{l.party}</td><td className={tdNum}>{l.bags ?? '—'}</td>
              <td className={tdNum}>{num(l.origin_net_kg)}</td><td className={tdNum}>{num(l.theni_net_kg)}</td>
              <td className={cn(tdNum, Number(l.shortage_kg) > 0 && 'font-medium text-warning')}>{num(l.shortage_kg)}</td>
              <td className={tdNum}>{num((Number(l.shortage_kg) / Math.max(1, Number(l.origin_net_kg))) * 100, 2)}%</td><td className={td}><Pill s={l.status} /></td>
            </tr>
          ))}
        </Table>
      </Section>
    </>
  )
}

/** Each milling batch's outputs against the standard yield. */
export function MillingYield() {
  const q = useApi<any[]>('/stock/milling')
  const std = useApi<any[]>('/yield-standards')
  const done = (q.data ?? []).filter((b) => b.status === 'done')
  const outs = (b: any): any[] => (typeof b.outputs === 'string' ? JSON.parse(b.outputs) : b.outputs ?? [])
  const kinds = (std.data ?? []).map((s) => s.output_kind as string)
  const pct = (b: any, k: string) => { const o = outs(b).find((x) => x.output_kind === k); return o ? (Number(o.kg) / Number(b.input_kg)) * 100 : null }
  const input = sum(done, 'input_kg')
  const dal = done.reduce((s, b) => s + Number(outs(b).find((x) => x.output_kind === 'dal')?.kg ?? 0), 0)
  const stdDal = Number((std.data ?? []).find((s) => s.output_kind === 'dal')?.pct ?? 0)
  return (
    <>
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Batches finished" value={String(done.length)} />
        <Stat label="Raw milled" value={`${num(input)} kg`} />
        <Stat label="Dal out" value={`${num(dal)} kg`} tone="good" />
        <Stat label="Dal yield" value={input ? `${num((dal / input) * 100, 1)}%` : '—'} hint={stdDal ? `Standard ${stdDal}%` : undefined} tone={input && (dal / input) * 100 < stdDal ? 'warn' : 'good'} />
      </div>
      <Section title="Milling yield by batch" flush actions={xl(() => saveCsv('milling-yield.csv', ['Batch', 'Raw item', 'Input kg', 'Ended', ...kinds.map((k) => `${k} %`)],
        done.map((b) => [b.batch_no, b.item, Number(b.input_kg), b.ended_at, ...kinds.map((k) => pct(b, k))])), !done.length)}>
        <Table head={['Batch', 'Raw item', 'Input kg', 'Ended', ...(std.data ?? []).map((s) => `${s.label} %`)]} empty={!q.loading && !done.length}>
          {done.map((b) => (
            <tr key={b.id} className="hover:bg-muted/30">
              <td className={cn(td, 'font-medium')}>{b.batch_no}</td><td className={td}>{b.item}</td><td className={tdNum}>{num(b.input_kg)}</td><td className={cn(td, 'whitespace-nowrap')}>{dateTime(b.ended_at)}</td>
              {(std.data ?? []).map((s) => {
                const p = pct(b, s.output_kind)
                const off = p !== null && Math.abs(p - Number(s.pct)) > Number(s.tolerance_pct)
                return <td key={s.output_kind} className={cn(tdNum, off && 'font-semibold text-warning')}>{p === null ? '—' : num(p, 1)}</td>
              })}
            </tr>
          ))}
          {std.data && <tr className="border-t-2 text-muted-foreground"><td className={td} colSpan={4}>Standard (± tolerance)</td>{std.data.map((s) => <td key={s.output_kind} className={tdNum}>{Number(s.pct)} ± {Number(s.tolerance_pct)}</td>)}</tr>}
        </Table>
      </Section>
    </>
  )
}

/** Stock on hand by item and godown, with value at cost. */
export function StockSummaryReport() {
  const q = useApi<any>('/stock')
  const rows: any[] = q.data?.rows ?? []
  return (
    <Section title="Stock summary" flush actions={xl(() => saveCsv('stock-summary.csv', ['Item', 'Stage', 'Godown', 'Bags', 'Kg', 'Value'], rows.map((r) => [r.name, r.state, r.godown, Number(r.bags), Number(r.kg), r.value == null ? null : Number(r.value)])), !rows.length)}>
      <Table head={['Item', 'Stage', 'Godown', 'Bags', 'Kg', 'Value']} empty={!q.loading && !rows.length}>
        {rows.map((r, i) => (
          <tr key={i} className="hover:bg-muted/30"><td className={cn(td, 'font-medium')}>{r.name}</td><td className={cn(td, 'capitalize')}>{r.state}</td><td className={td}>{r.godown}</td>
            <td className={tdNum}>{num(r.bags, 1)}</td><td className={tdNum}>{num(r.kg)}</td><td className={tdNum}>{r.value == null ? '—' : inr(r.value)}</td></tr>
        ))}
        {rows.length > 0 && <tr className="border-t-2 font-semibold"><td className={td} colSpan={4}>Total</td><td className={tdNum}>{num(sum(rows, 'kg'))}</td><td className={tdNum}>{q.data?.totals?.value != null ? inr(q.data.totals.value) : '—'}</td></tr>}
      </Table>
    </Section>
  )
}

/** Sales by buyer for the dates chosen. */
export function SalesByParty({ from, to }: { from: string; to: string }) {
  const q = useApi<any[]>(`/sales/invoices?from=${from}&to=${to}`)
  const by = new Map<string, { party: string; bills: number; kg: number; taxable: number; tax: number; total: number }>()
  for (const r of q.data ?? []) {
    const x = by.get(r.party) ?? { party: r.party, bills: 0, kg: 0, taxable: 0, tax: 0, total: 0 }
    x.bills++; x.kg += Number(r.kg ?? 0); x.taxable += Number(r.taxable ?? 0); x.tax += Number(r.tax ?? 0); x.total += Number(r.total ?? 0)
    by.set(r.party, x)
  }
  const rows = [...by.values()].sort((a, b) => b.total - a.total)
  const total = rows.reduce((s, r) => s + r.total, 0)
  return (
    <>
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Buyers" value={String(rows.length)} />
        <Stat label="Invoices" value={String((q.data ?? []).length)} />
        <Stat label="Quantity" value={`${num(rows.reduce((s, r) => s + r.kg, 0) / 1000, 2)} t`} />
        <Stat label="Sales value" value={inr(total)} tone="good" />
      </div>
      <Section title="Sales by buyer" flush actions={xl(() => saveCsv(`sales-by-buyer-${from}-to-${to}.csv`, ['Buyer', 'Invoices', 'Kg', 'Taxable', 'GST', 'Total', 'Share %'],
        rows.map((r) => [r.party, r.bills, r.kg, r.taxable, r.tax, r.total, total ? Math.round((r.total / total) * 1000) / 10 : 0])), !rows.length)}>
        <Table head={['Buyer', 'Invoices', 'Kg', 'Taxable', 'GST', 'Total', 'Share']} empty={!q.loading && !rows.length}>
          {rows.map((r) => (
            <tr key={r.party} className="hover:bg-muted/30"><td className={cn(td, 'font-medium')}>{r.party}</td><td className={tdNum}>{r.bills}</td><td className={tdNum}>{num(r.kg)}</td>
              <td className={tdNum}>{inr(r.taxable, 2)}</td><td className={tdNum}>{inr(r.tax, 2)}</td><td className={cn(tdNum, 'font-medium')}>{inr(r.total, 2)}</td>
              <td className={tdNum}>{total ? `${num((r.total / total) * 100, 1)}%` : '—'}</td></tr>
          ))}
        </Table>
      </Section>
    </>
  )
}

/** Money spent on running the mill (payments with no party), by expense head. */
export function ExpenseSummary({ from, to }: { from: string; to: string }) {
  const q = useApi<any[]>(`/vouchers?from=${from}&to=${to}`)
  const rows = (q.data ?? []).filter((v) => v.base_type === 'Payment' && !v.party && v.status === 'active')
  const total = sum(rows, 'amount')
  return (
    <>
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Expense payments" value={String(rows.length)} />
        <Stat label="Total spent" value={inr(total)} tone="warn" />
      </div>
      <Section title="Expenses" flush actions={xl(() => saveCsv(`expenses-${from}-to-${to}.csv`, ['Date', 'Voucher', 'Narration', 'Amount'], rows.map((v) => [v.voucher_date, `${v.type} ${v.voucher_no}`, v.narration, Number(v.amount)])), !rows.length)}>
        <Table head={['Date', 'Voucher', 'Narration', 'Amount']} empty={!q.loading && !rows.length}>
          {rows.map((v) => (
            <tr key={v.id} className="hover:bg-muted/30"><td className={cn(td, 'whitespace-nowrap')}>{date(v.voucher_date)}</td><td className={td}>{v.type} {v.voucher_no}</td>
              <td className={cn(td, 'text-muted-foreground')}>{v.narration || '—'}</td><td className={tdNum}>{inr(v.amount, 2)}</td></tr>
          ))}
          {rows.length > 0 && <tr className="border-t-2 font-semibold"><td className={td} colSpan={3}>Total</td><td className={tdNum}>{inr(total, 2)}</td></tr>}
        </Table>
      </Section>
    </>
  )
}
