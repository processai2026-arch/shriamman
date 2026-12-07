import { useMemo } from 'react'
import { Boxes, Factory, PackageCheck, IndianRupee, AlertTriangle, Warehouse } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { inr, num } from '@/lib/format'
import { Page, PageHeader, Stat, ErrorBox } from '@/components/page'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { ListTabs } from '@/components/shared/ListTabs'
import { StackedCell } from '@/components/shared/StackedCell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { useClientList } from '@/hooks/useClientList'

const STATE: Record<string, string> = { raw: 'Raw', wip: 'In milling', finished: 'Finished' }

export default function Stock() {
  const q = useApi<any>('/stock')
  const { seesMoney } = useAuth()
  const s = q.data
  // One line per item, stage and godown: the item id alone repeats, so the row key adds the other two.
  const rows: any[] = useMemo(() => (s?.rows ?? []).map((r: any) => ({ ...r, item_id: r.id, id: `${r.id}-${r.state}-${r.godown}` })), [s])
  const list = useClientList(rows, {
    loading: q.loading && !q.data,
    search: (r) => [r.name, r.brand, r.godown],
    filters: { state: (r, v) => r.state === v, godown: (r, v) => r.godown === v },
    tabKeys: ['state'],
    sort: { name: (r) => r.name, godown: (r) => r.godown, bags: (r) => Number(r.bags), kg: (r) => Number(r.kg), value: (r) => Number(r.value ?? 0) },
    defaultSort: 'name', reload: q.reload,
  })
  const godowns = [...new Set(rows.map((r) => r.godown as string))].sort()
  const columns: Column<any>[] = [
    { key: 'name', label: 'Item', sortKey: 'name', render: (r) => <StackedCell primary={r.name} secondary={r.brand || undefined} /> },
    { key: 'state', label: 'Stage', render: (r) => STATE[r.state] ?? r.state },
    { key: 'godown', label: 'Godown', sortKey: 'godown', render: (r) => r.godown },
    { key: 'bags', label: 'Bags', sortKey: 'bags', align: 'right', render: (r) => num(r.bags, 1) },
    { key: 'kg', label: 'Kg', sortKey: 'kg', align: 'right', render: (r) => <span className="font-medium">{num(r.kg)}</span> },
    ...(seesMoney ? [
      { key: 'value', label: 'Value', sortKey: 'value', align: 'right', render: (r: any) => inr(r.value) },
      { key: 'rate', label: 'Rate / kg', align: 'right', render: (r: any) => (Number(r.kg) > 0 && r.value != null ? `₹${(Number(r.value) / Number(r.kg)).toFixed(2)}` : '—') },
    ] as Column<any>[] : []),
  ]
  return (
    <Page>
      <PageHeader title="Stock summary" sub="Bags and kg by godown. Stock can never go below zero: the books refuse it." ask="Stock evlo irukku? Anything below reorder level?" />
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : <>
        <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
          <Stat label="Raw urad" value={s ? `${num(s.totals.raw / 1000, 2)} t` : undefined} icon={Boxes} />
          <Stat label="In milling" value={s ? `${num(s.totals.wip / 1000, 2)} t` : undefined} icon={Factory} tone="warn" />
          <Stat label="Finished & by-products" value={s ? `${num(s.totals.finished / 1000, 2)} t` : undefined} icon={PackageCheck} tone="good" />
          {seesMoney
            ? <Stat label="Stock value" value={s ? inr(s.totals.value) : undefined} hint="At purchase cost" icon={IndianRupee} />
            : <Stat label="Below reorder" value={s ? String(s.below_reorder) : undefined} icon={AlertTriangle} tone="bad" />}
        </div>
        <div>
          <ListTabs ariaLabel="Stock stage" value={list.filters.state ?? ''} onValueChange={(v) => list.setFilter('state', v)}
            tabs={[{ value: '', label: 'All', count: s ? list.beforeTabs.length : undefined }, ...Object.entries(STATE).map(([v, l]) => ({ value: v, label: l, count: s ? list.beforeTabs.filter((r) => r.state === v).length : undefined }))]} />
          <ListShell list={list} columns={columns} itemLabel="lines" searchPlaceholder="Search item, brand or godown"
            filters={<FilterSelect icon={Warehouse} value={list.filters.godown ?? ''} onChange={(v) => list.setFilter('godown', v)} allLabel="All godowns" options={godowns.map((g) => ({ value: g, label: g }))} />}
            rowHref={(r) => `/inventory/items/${r.item_id}`} empty="No stock" />
        </div>
      </>}
    </Page>
  )
}
