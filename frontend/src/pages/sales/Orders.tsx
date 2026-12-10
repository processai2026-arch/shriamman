import { Link } from 'react-router-dom'
import { Boxes, ClipboardList, Plus } from 'lucide-react'
import { useAuth } from '@/contexts/Auth'
import { ErrorBox, Page, PageHeader, Pill } from '@/components/page'
import { RecordTabs, useTab } from '@/components/record'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { Button } from '@/components/ui/button'
import { useClientList } from '@/hooks/useClientList'
import { useApi } from '@/lib/useApi'
import { date, num } from '@/lib/format'
import { awaitingLoad, orderRef, orderStatus, type Order, type SaleStock } from './orderData'

const columns: Column<Order>[] = [
  { key: 'ref', label: 'Order no.', render: orderRef },
  { key: 'date', label: 'Order date', sortKey: 'date', render: (r) => date(r.order_date) },
  { key: 'customer', label: 'Customer', sortKey: 'customer', render: (r) => r.customer },
  { key: 'delivery', label: 'Delivery date', sortKey: 'delivery', render: (r) => date(r.delivery_date) },
  { key: 'place', label: 'Delivery place', render: (r) => r.delivery_place ?? '—' },
  { key: 'status', label: 'Status', render: (r) => <Pill s={r.status} label={orderStatus[r.status]} /> },
]

export function OrderList({ queue = false }: { queue?: boolean }) {
  const q = useApi<Order[]>('/sales/orders')
  const rows = queue ? (q.data ?? []).filter(awaitingLoad) : q.data ?? []
  const list = useClientList(rows, {
    loading: q.loading && !q.data,
    search: (r) => [orderRef(r), r.customer, r.delivery_place, orderStatus[r.status]],
    filters: { status: (r, v) => r.status === v },
    sort: { date: (r) => r.order_date, delivery: (r) => r.delivery_date, customer: (r) => r.customer },
    defaultSort: 'date', defaultDir: 'desc', reload: q.reload,
  })
  return q.error ? <ErrorBox>{q.error}</ErrorBox> : (
    <ListShell list={list} columns={columns} itemLabel="orders" searchPlaceholder="Search order, customer or place"
      filters={queue ? undefined : <FilterSelect value={list.filters.status ?? ''} onChange={(v) => list.setFilter('status', v)}
        allLabel="All statuses" options={Object.entries(orderStatus).map(([value, label]) => ({ value, label }))} />}
      rowHref={(r) => '/sales/orders/' + r.id + (queue ? '?tab=dispatches' : '')}
      empty={queue ? 'No confirmed orders waiting to load' : 'No sales orders'} />
  )
}

const stockColumns: Column<SaleStock>[] = [
  { key: 'item', label: 'Item', sortKey: 'item', render: (r) => r.name },
  { key: 'bags', label: 'Available bags', sortKey: 'bags', align: 'right', render: (r) => num(r.bags, 3) },
  { key: 'kg', label: 'Available kg', sortKey: 'kg', align: 'right', render: (r) => num(r.kg, 3) },
]

function AvailableStock() {
  const q = useApi<SaleStock[]>('/sales/stock')
  const list = useClientList(q.data ?? [], {
    loading: q.loading && !q.data, search: (r) => [r.name],
    sort: { item: (r) => r.name, bags: (r) => Number(r.bags), kg: (r) => Number(r.kg) }, defaultSort: 'item', reload: q.reload,
  })
  return q.error ? <ErrorBox>{q.error}</ErrorBox> : <ListShell list={list} columns={stockColumns} itemLabel="items"
    searchPlaceholder="Search finished goods" empty="No saleable items" />
}

export default function Orders() {
  const { me } = useAuth()
  const [tab, setTab] = useTab('orders', ['orders', 'stock'] as const)
  return (
    <Page>
      <PageHeader title="Sales orders" sub={tab === 'stock' ? 'Available quantities in FG store' : undefined}
        actions={me?.role !== 'store' && <Button asChild><Link to="/sales/orders/new"><Plus className="h-4 w-4" />New order</Link></Button>} />
      <RecordTabs value={tab} onChange={setTab} tabs={[
        { value: 'orders', label: 'Orders', icon: ClipboardList }, { value: 'stock', label: 'Available stock', icon: Boxes },
      ]}>
        {tab === 'orders' ? <OrderList /> : <AvailableStock />}
      </RecordTabs>
    </Page>
  )
}
