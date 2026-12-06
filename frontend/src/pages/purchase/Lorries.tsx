import { User } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { dateTime, num } from '@/lib/format'
import { Page, PageHeader, Pill, ErrorBox } from '@/components/page'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { ListTabs } from '@/components/shared/ListTabs'
import { StackedCell } from '@/components/shared/StackedCell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { useClientList } from '@/hooks/useClientList'

const TABS = [['', 'All'], ['needs_you', 'Needs you'], ['reading', 'Reading'], ['arriving', 'Arriving'], ['accepted', 'Accepted'], ['posted', 'Posted']] as const

export default function Lorries() {
  const q = useApi<any[]>('/purchase/lorries')
  const rows = q.data ?? []
  const list = useClientList(rows, {
    loading: q.loading && !q.data,
    search: (l) => [l.vehicle_no, l.ref_no, l.party, l.bill_no],
    filters: { status: (l, v) => l.status === v, party: (l, v) => l.party === v },
    tabKeys: ['status'],
    sort: { lorry: (l) => l.vehicle_no, party: (l) => l.party, origin: (l) => Number(l.origin_net_kg), theni: (l) => Number(l.theni_net_kg), short: (l) => Number(l.shortage_kg), came: (l) => l.created_at },
    defaultSort: 'came', defaultDir: 'desc',
    reload: q.reload,
  })
  const parties = [...new Set(rows.map((r) => r.party as string))].sort()
  const count = (s: string) => list.beforeTabs.filter((r) => !s || r.status === s).length

  const columns: Column<any>[] = [
    { key: 'lorry', label: 'Lorry', sortKey: 'lorry', render: (l) => <StackedCell primary={l.vehicle_no} secondary={`Ref ${l.ref_no} · Load ${l.load_no}`} /> },
    { key: 'party', label: 'Party', sortKey: 'party', render: (l) => <StackedCell primary={l.party} secondary={l.bill_no ? `Bill ${l.bill_no}` : undefined} /> },
    { key: 'bags', label: 'Bags', align: 'right', render: (l) => l.bags ?? '—' },
    { key: 'origin', label: 'Origin kg', sortKey: 'origin', align: 'right', render: (l) => num(l.origin_net_kg) },
    { key: 'theni', label: 'Theni kg', sortKey: 'theni', align: 'right', render: (l) => num(l.theni_net_kg) },
    { key: 'short', label: 'Short', sortKey: 'short', align: 'right', render: (l) => (Number(l.shortage_kg) ? <span className="font-medium text-warning">{num(l.shortage_kg)}</span> : '—') },
    { key: 'docs', label: 'Docs', align: 'right', render: (l) => <>{l.docs}{l.mismatches > 0 && <span className="ml-1 text-xs font-medium text-destructive">· {l.mismatches} ✗</span>}</> },
    { key: 'status', label: 'Status', render: (l) => <Pill s={l.status} /> },
    { key: 'came', label: 'Came', sortKey: 'came', className: 'whitespace-nowrap text-muted-foreground', render: (l) => dateTime(l.created_at) },
  ]

  return (
    <Page>
      <PageHeader title="Lorries & documents" sub="Forward a lorry's bill, weighbridge slips, LR, RC, 194C declaration and GPS photo. Kynetropo Agent reads them and runs every check."
        ask="Show recent lorries and which ones need me" />
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <div>
          <ListTabs ariaLabel="Lorry status" value={list.filters.status ?? ''} onValueChange={(v) => list.setFilter('status', v)}
            tabs={TABS.map(([v, l]) => ({ value: v, label: l, count: q.data ? count(v) : undefined }))} />
          <ListShell list={list} columns={columns} itemLabel="lorries" searchPlaceholder="Search lorry number, Ref, party or bill"
            filters={<FilterSelect icon={User} value={list.filters.party ?? ''} onChange={(v) => list.setFilter('party', v)} allLabel="All parties" options={parties.map((p) => ({ value: p, label: p }))} />}
            rowHref={(l) => `/purchase/lorries/${l.id}`} empty="No lorries yet" />
        </div>
      )}
    </Page>
  )
}
