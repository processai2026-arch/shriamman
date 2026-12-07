import { Warehouse, Boxes, IndianRupee } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { inr, num } from '@/lib/format'
import { Page, PageHeader, ErrorBox, Stat } from '@/components/page'
import { useAuth } from '@/contexts/Auth'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { useClientList } from '@/hooks/useClientList'

/** Godowns (Tally godowns) with what each holds right now. */
export default function Godowns() {
  const g = useApi<any[]>('/masters/godowns')
  const s = useApi<any>('/stock')
  const { seesMoney } = useAuth()
  const lines: any[] = s.data?.rows ?? []
  const rows = (g.data ?? []).map((d) => {
    const here = lines.filter((r) => r.godown === d.name)
    return { ...d, items: new Set(here.map((r) => r.name)).size, bags: here.reduce((t, r) => t + Number(r.bags), 0), kg: here.reduce((t, r) => t + Number(r.kg), 0),
      value: here.reduce((t, r) => t + Number(r.value ?? 0), 0), stages: [...new Set(here.map((r) => r.state))].join(', ') }
  })
  const list = useClientList(rows, {
    loading: (g.loading && !g.data) || (s.loading && !s.data),
    search: (d) => [d.name],
    sort: { name: (d) => d.name, kg: (d) => d.kg },
    defaultSort: 'name', reload: () => { g.reload(); s.reload() },
  })
  const columns: Column<any>[] = [
    { key: 'name', label: 'Godown', sortKey: 'name', render: (d) => <span className="font-medium">{d.name}</span> },
    { key: 'stages', label: 'Holds', className: 'capitalize text-muted-foreground', render: (d) => d.stages || 'Empty' },
    { key: 'items', label: 'Items', align: 'right', render: (d) => d.items },
    { key: 'bags', label: 'Bags', align: 'right', render: (d) => num(d.bags, 1) },
    { key: 'kg', label: 'Kg', sortKey: 'kg', align: 'right', render: (d) => <span className="font-medium">{num(d.kg)}</span> },
    ...(seesMoney ? [{ key: 'value', label: 'Value', align: 'right', render: (d: any) => inr(d.value) } as Column<any>] : []),
  ]
  return (
    <Page>
      <PageHeader title="Godowns" sub="Where stock sits: raw urad store, milling floor, finished goods store. Names match the Tally godowns." ask="Which godown has the most stock and is anything sitting too long?" />
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
        <Stat label="Godowns" value={g.data ? String(rows.length) : undefined} icon={Warehouse} />
        <Stat label="Stock held" value={s.data ? `${num(rows.reduce((t, d) => t + d.kg, 0) / 1000, 2)} t` : undefined} icon={Boxes} />
        {seesMoney && <Stat label="Value" value={s.data ? inr(rows.reduce((t, d) => t + d.value, 0)) : undefined} icon={IndianRupee} />}
      </div>
      {g.error || s.error ? <ErrorBox>{g.error ?? s.error}</ErrorBox> : (
        <ListShell list={list} columns={columns} itemLabel="godowns" searchPlaceholder="Search godown" rowHref={() => '/stock'} empty="No godowns" />
      )}
    </Page>
  )
}
