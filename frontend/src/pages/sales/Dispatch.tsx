import { ClipboardList, ReceiptIndianRupee, Truck } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useAuth } from '@/contexts/Auth'
import { ErrorBox, Page, PageHeader, Pill } from '@/components/page'
import { RecordTabs, useTab } from '@/components/record'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import { useClientList } from '@/hooks/useClientList'
import { useApi } from '@/lib/useApi'
import { date, num } from '@/lib/format'
import { OrderList } from './Orders'
import { dispatchStatus, orderRef, type Dispatch } from './orderData'

const columns: Column<Dispatch>[] = [
  { key: 'date', label: 'Loaded on', sortKey: 'date', render: (r) => date(r.dispatch_date) },
  { key: 'order', label: 'Order no.', render: orderRef },
  { key: 'customer', label: 'Customer', sortKey: 'customer', render: (r) => r.customer },
  { key: 'vehicle', label: 'Lorry', render: (r) => r.vehicle_no },
  { key: 'bags', label: 'Bags', align: 'right', render: (r) => num(r.bags, 3) },
  { key: 'kg', label: 'Kg', align: 'right', render: (r) => num(r.kg, 3) },
  { key: 'status', label: 'Status', render: (r) => <Pill s={r.status} label={dispatchStatus[r.status]} /> },
]

function DispatchList() {
  const { seesMoney } = useAuth()
  const q = useApi<Dispatch[]>('/sales/dispatches')
  const list = useClientList(q.data ?? [], {
    loading: q.loading && !q.data, search: (r) => [orderRef(r), r.customer, r.vehicle_no, dispatchStatus[r.status]],
    filters: { status: (r, v) => r.status === v },
    sort: { date: (r) => r.dispatch_date, customer: (r) => r.customer }, defaultSort: 'date', defaultDir: 'desc', reload: q.reload,
  })
  return q.error ? <ErrorBox>{q.error}</ErrorBox> : (
    <ListShell list={list} columns={columns} itemLabel="dispatches" searchPlaceholder="Search order, customer or lorry"
      filters={<FilterSelect value={list.filters.status ?? ''} onChange={(v) => list.setFilter('status', v)}
        allLabel="All statuses" options={Object.entries(dispatchStatus).map(([value, label]) => ({ value, label }))} />}
      rowHref={(r) => '/sales/orders/' + r.order_id + '?tab=dispatches#dispatch-' + r.id}
      rowActions={seesMoney ? (r) => r.status === 'loaded' && (
        <DropdownMenuItem asChild><Link to={'/sales/new?dispatch=' + r.id}><ReceiptIndianRupee className="mr-2 h-4 w-4" />Raise GST invoice</Link></DropdownMenuItem>
      ) : undefined} empty="No dispatches recorded" />
  )
}

export default function DispatchPage() {
  const { me, isOwner } = useAuth()
  const [tab, setTab] = useTab(isOwner || me?.role === 'store' ? 'queue' : 'dispatches', ['queue', 'dispatches'] as const)
  return (
    <Page>
      <PageHeader title="Dispatch" />
      <RecordTabs value={tab} onChange={setTab} tabs={[
        { value: 'queue', label: 'Ready to load', icon: ClipboardList }, { value: 'dispatches', label: 'Dispatches', icon: Truck },
      ]}>
        {tab === 'queue' ? <OrderList queue /> : <DispatchList />}
      </RecordTabs>
    </Page>
  )
}
