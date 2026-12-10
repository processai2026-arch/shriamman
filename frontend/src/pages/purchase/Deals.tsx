import { useNavigate } from 'react-router-dom'
import { FileText, Mic, Plus, User } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { date, inr, tonnes } from '@/lib/format'
import { Page, PageHeader, Pill, ErrorBox } from '@/components/page'
import { Button } from '@/components/ui/button'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { ListTabs } from '@/components/shared/ListTabs'
import { StackedCell } from '@/components/shared/StackedCell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { useClientList } from '@/hooks/useClientList'

const TABS = [['', 'All'], ['open', 'Open'], ['complete', 'Complete'], ['settled', 'Settled'], ['draft', 'Draft']] as const

export default function Deals() {
  const q = useApi<any[]>('/purchase/deals')
  const { seesMoney } = useAuth()
  const nav = useNavigate()
  const rows = q.data ?? []
  const list = useClientList(rows, {
    loading: q.loading && !q.data,
    search: (r) => [r.ref_no, r.party, r.broker, r.item],
    filters: { status: (r, v) => r.status === v, party: (r, v) => r.party === v },
    tabKeys: ['status'],
    sort: { ref: (r) => Number(r.ref_no), date: (r) => r.order_date, party: (r) => r.party, qty: (r) => Number(r.qty_kg), received: (r) => Number(r.received_kg), billed: (r) => Number(r.billed_amount) },
    defaultSort: 'date', defaultDir: 'desc',
    reload: q.reload,
  })
  const parties = [...new Set(rows.map((r) => r.party as string))].sort()
  const count = (s: string) => list.beforeTabs.filter((r) => !s || r.status === s).length

  const columns: Column<any>[] = [
    { key: 'ref', label: 'Ref', sortKey: 'ref', render: (r) => <span className="font-semibold">{r.ref_no}</span> },
    { key: 'date', label: 'Date', sortKey: 'date', className: 'whitespace-nowrap', render: (r) => date(r.order_date) },
    { key: 'party', label: 'Party', sortKey: 'party', render: (r) => <StackedCell primary={r.party} secondary={r.broker ? `Broker ${r.broker}` : undefined} /> },
    { key: 'item', label: 'Item', render: (r) => r.item },
    { key: 'qty', label: 'Ordered', sortKey: 'qty', align: 'right', render: (r) => tonnes(r.qty_kg) },
    { key: 'received', label: 'Received', sortKey: 'received', align: 'right', render: (r) => <StackedCell primary={tonnes(r.received_kg)} secondary={`${r.loads} posted`} /> },
    { key: 'pending', label: 'Pending', align: 'right', render: (r) => Number(r.pending_loads) > 0
      ? <StackedCell primary={tonnes(r.pending_kg)} secondary={`${r.pending_loads} ${Number(r.pending_loads) === 1 ? 'lorry' : 'lorries'}`} /> : '—' },
    { key: 'short', label: 'Short', align: 'right', render: (r) => (Number(r.short_kg) > 0 ? `${Number(r.short_kg)} kg` : '—') },
    ...(seesMoney ? [
      { key: 'rate', label: 'Rate / kg', align: 'right', render: (r: any) => <StackedCell primary={`₹${Number(r.rate_per_kg).toFixed(2)}`} secondary={r.rate_unit !== 'kg' ? `₹${r.rate_input}/${r.rate_unit}` : undefined} /> },
      { key: 'billed', label: 'Billed', sortKey: 'billed', align: 'right', render: (r: any) => inr(r.billed_amount) },
    ] as Column<any>[] : []),
    { key: 'issues', label: 'Issues', align: 'right', render: (r) => (r.open_issues > 0 ? <span className="font-semibold text-warning">{r.open_issues}</span> : '—') },
    { key: 'status', label: 'Status', render: (r) => <Pill s={r.status} /> },
  ]

  return (
    <Page>
      <PageHeader title="Purchase deals" sub="Track posted and pending lorries by deal."
        ask="Show open deals and what is pending on each"
        actions={seesMoney && <>
          <Button variant="outline" onClick={() => nav('/purchase/deals/capture/call')}><Mic className="h-4 w-4" />New deal from a call</Button>
          <Button variant="outline" onClick={() => nav('/purchase/deals/capture/register')}><FileText className="h-4 w-4" />Review purchase register</Button>
          <Button onClick={() => nav('/purchase/deals/new')}><Plus className="h-4 w-4" />New deal <kbd className="ml-1 rounded bg-white/20 px-1 text-[10px]">F9</kbd></Button>
        </>} />
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <div>
          <ListTabs ariaLabel="Deal status" value={list.filters.status ?? ''} onValueChange={(v) => list.setFilter('status', v)}
            tabs={TABS.map(([v, l]) => ({ value: v, label: l, count: q.data ? count(v) : undefined }))} />
          <ListShell list={list} columns={columns} itemLabel="deals" searchPlaceholder="Search Ref, party, broker or item"
            filters={<FilterSelect icon={User} value={list.filters.party ?? ''} onChange={(v) => list.setFilter('party', v)} allLabel="All parties" options={parties.map((p) => ({ value: p, label: p }))} />}
            rowHref={(r) => `/purchase/deals/${r.id}`} empty="No deals yet" />
        </div>
      )}
    </Page>
  )
}
