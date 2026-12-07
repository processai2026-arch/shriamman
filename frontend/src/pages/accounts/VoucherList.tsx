import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Plus, Printer, Waypoints, IndianRupee, Hash, Users } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { date, inr } from '@/lib/format'
import { Page, PageHeader, Pill, ErrorBox, DateRange, Stat } from '@/components/page'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { useClientList } from '@/hooks/useClientList'
import { Button } from '@/components/ui/button'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import { fyStart, iso } from '@/pages/reports/views'

/*
 * One kind of voucher on its own list: purchase bills, supplier payments, buyer receipts or expenses.
 * Same Day Book data, narrowed to the voucher's Tally base type and whether it carries a party.
 */

type Kind = 'purchase-bills' | 'supplier-payments' | 'receipts' | 'expenses'
const KINDS: Record<Kind, { base: string; party: 'with' | 'without' | 'any'; title: string; sub: string; ask: string; item: string; newHref?: string; newLabel?: string; partyLabel: string }> = {
  'purchase-bills': { base: 'Purchase', party: 'any', title: 'Purchase bills', item: 'bills', partyLabel: 'Supplier',
    sub: 'Every supplier bill posted from a lorry. A posted bill changes only through a Debit Note or by cancelling it.',
    ask: 'Which purchase bills this month had shortage or rate difference?' },
  'supplier-payments': { base: 'Payment', party: 'with', title: 'Supplier payments', item: 'payments', partyLabel: 'Supplier',
    sub: 'Advances and settlements paid to suppliers (RTGS, NEFT, cheque), with the deal they were paid against.',
    ask: 'How much have we paid each supplier this month?', newHref: '/vouchers/new?type=Payment', newLabel: 'New payment' },
  receipts: { base: 'Receipt', party: 'with', title: 'Receipts', item: 'receipts', partyLabel: 'Buyer',
    sub: 'Money received from buyers, matched against their invoices.',
    ask: 'Which buyers paid this week and who is still pending?', newHref: '/vouchers/new?type=Receipt', newLabel: 'New receipt' },
  expenses: { base: 'Payment', party: 'without', title: 'Expenses', item: 'expenses', partyLabel: 'Paid to',
    sub: 'Running costs: electricity, labour, diesel, hamali, bank charges. These feed the cost per kg of dal.',
    ask: 'What did we spend on running the mill this month, and how does it compare to last month?', newHref: '/vouchers/new?type=Payment', newLabel: 'New expense' },
}

export default function VoucherList({ kind }: { kind: Kind }) {
  const k = KINDS[kind]
  const [[from, to], setRange] = useState<[string, string]>([fyStart(), iso(new Date())])
  const q = useApi<any[]>(`/vouchers?from=${from}&to=${to}`)
  const rows = (q.data ?? []).filter((v) => v.base_type === k.base && (k.party === 'any' || (k.party === 'with' ? !!v.party : !v.party)))
  const list = useClientList(rows, {
    loading: q.loading && !q.data,
    search: (r) => [r.voucher_no, r.party, r.narration],
    filters: { status: (r, v) => r.status === v, via: (r, v) => r.via === v },
    sort: { date: (r) => r.voucher_date, no: (r) => Number(r.voucher_no) || r.voucher_no, party: (r) => r.party ?? '', amount: (r) => Number(r.amount ?? 0) },
    defaultSort: 'date', defaultDir: 'desc', reload: q.reload,
  })
  const live = rows.filter((r) => r.status !== 'cancelled')
  const total = live.reduce((s, r) => s + Number(r.amount ?? 0), 0)
  const vias = [...new Set(rows.map((r) => r.via as string))].sort()
  const columns: Column<any>[] = [
    { key: 'date', label: 'Date', sortKey: 'date', className: 'whitespace-nowrap', render: (r) => date(r.voucher_date) },
    { key: 'no', label: 'Voucher', sortKey: 'no', render: (r) => <span className="font-semibold">{r.type} {r.voucher_no}</span> },
    ...(k.party !== 'without' ? [{ key: 'party', label: k.partyLabel, sortKey: 'party', render: (r: any) => <span className="font-medium">{r.party ?? '—'}</span> } as Column<any>] : []),
    { key: 'narration', label: 'Narration', className: 'max-w-sm truncate text-muted-foreground', render: (r) => r.narration || '—' },
    { key: 'amount', label: 'Amount', sortKey: 'amount', align: 'right', render: (r) => <span className="font-medium">{r.amount ? inr(r.amount, 2) : '—'}</span> },
    { key: 'via', label: 'Via', className: 'capitalize', render: (r) => r.via },
    { key: 'status', label: 'Status', render: (r) => <Pill s={r.status} /> },
  ]
  return (
    <Page>
      <PageHeader title={k.title} sub={k.sub} ask={k.ask}
        actions={k.newHref && <Button asChild><Link to={k.newHref}><Plus className="h-4 w-4" />{k.newLabel}</Link></Button>} />
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
        <Stat label={`${k.title} in these dates`} value={q.data ? String(live.length) : undefined} icon={Hash} />
        <Stat label="Total" value={q.data ? inr(total) : undefined} icon={IndianRupee} tone={kind === 'receipts' ? 'good' : undefined} />
        {k.party !== 'without' && <Stat label={`${k.partyLabel}s`} value={q.data ? String(new Set(live.map((r) => r.party)).size) : undefined} icon={Users} />}
      </div>
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <ListShell list={list} columns={columns} itemLabel={k.item} searchPlaceholder="Search number, party or narration"
          toolbar={<DateRange from={from} to={to} onChange={(f, t) => setRange([f, t])} />}
          filters={<FilterSelect icon={Waypoints} value={list.filters.via ?? ''} onChange={(v) => list.setFilter('via', v)} allLabel="Any source"
            options={vias.map((v) => ({ value: v, label: v.charAt(0).toUpperCase() + v.slice(1) }))} />}
          onRowClick={(r) => window.open(`/vouchers/${r.id}/print`, '_blank')}
          rowActions={(r) => <DropdownMenuItem onSelect={() => window.open(`/vouchers/${r.id}/print`, '_blank')}><Printer className="h-4 w-4" />Open / print</DropdownMenuItem>}
          rowLabel={(r) => `${r.type} ${r.voucher_no}`} empty={`No ${k.item} in these dates`} />
      )}
    </Page>
  )
}
