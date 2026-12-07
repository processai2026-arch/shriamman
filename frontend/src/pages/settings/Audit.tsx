import { Waypoints } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { dateTime, words } from '@/lib/format'
import { Page, PageHeader, ErrorBox } from '@/components/page'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { StackedCell } from '@/components/shared/StackedCell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { useClientList } from '@/hooks/useClientList'

export default function Audit() {
  const q = useApi<any[]>('/audit')
  const rows = q.data ?? []
  const list = useClientList(rows, {
    loading: q.loading && !q.data,
    search: (a) => [a.user_name, a.action, a.entity, a.note],
    filters: { via: (a, v) => a.via === v },
    sort: { at: (a) => a.at, who: (a) => a.user_name ?? '' },
    defaultSort: 'at', defaultDir: 'desc', reload: q.reload,
  })
  const vias = [...new Set(rows.map((a) => a.via as string))].sort()
  const columns: Column<any>[] = [
    { key: 'at', label: 'When', sortKey: 'at', className: 'whitespace-nowrap', render: (a) => dateTime(a.at) },
    { key: 'who', label: 'Who', sortKey: 'who', render: (a) => <StackedCell primary={a.user_name ?? 'System'} secondary={a.via} /> },
    { key: 'action', label: 'Action', className: 'capitalize', render: (a) => words(a.action) },
    { key: 'record', label: 'Record', render: (a) => `${words(a.entity)}${a.entity_id ? ` #${a.entity_id}` : ''}` },
    { key: 'note', label: 'Note', className: 'text-muted-foreground', render: (a) => a.note || '—' },
  ]
  return (
    <Page>
      <PageHeader back="/settings" title="Audit log" sub="Who did what, and whether it came from a screen, Kynetropo Agent or an automatic check." />
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <ListShell list={list} columns={columns} itemLabel="entries" searchPlaceholder="Search person, action or note"
          filters={<FilterSelect icon={Waypoints} value={list.filters.via ?? ''} onChange={(v) => list.setFilter('via', v)} allLabel="Any source" options={vias.map((v) => ({ value: v, label: v.charAt(0).toUpperCase() + v.slice(1) }))} />}
          empty="Nothing logged yet" />
      )}
    </Page>
  )
}
