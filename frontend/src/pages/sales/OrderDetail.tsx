import { useEffect, useState } from 'react'
import { Link, useLocation, useParams } from 'react-router-dom'
import { CalendarDays, ClipboardList, FileText, History, MapPin, Package, Truck, User } from 'lucide-react'
import { toast } from 'sonner'
import { ErrorBox, Loadable, Pill, Section, Table, td, tdNum } from '@/components/page'
import { ActivityTab, RecordTabs, useTab } from '@/components/record'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { BusyLabel } from '@/components/ui/loader'
import { useAuth } from '@/contexts/Auth'
import { api } from '@/lib/api'
import { date, inr, num } from '@/lib/format'
import { useApi } from '@/lib/useApi'
import LoadDispatch from './LoadDispatch'
import { awaitingLoad, dispatchStatus, orderRef, orderStatus, type OrderDetail as Detail } from './orderData'

type Action = { path: string; title: string; message: string; success: string; destructive?: boolean }

export default function OrderDetail() {
  const { id } = useParams()
  const { hash } = useLocation()
  const { me, seesMoney, isOwner } = useAuth()
  const q = useApi<Detail>('/sales/orders/' + id)
  const [tab, setTab] = useTab('lines', ['lines', 'dispatches', 'invoices', 'activity'] as const)
  const [loadOpen, setLoadOpen] = useState(false)
  const [action, setAction] = useState<Action | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [activityVersion, setActivityVersion] = useState(0)
  const review = isOwner || me?.role === 'manager'
  const store = isOwner || me?.role === 'store'
  const showRates = me?.role !== 'store'
  const changed = () => { void q.reload(); setActivityVersion((v) => v + 1) }
  useEffect(() => {
    if (tab === 'dispatches' && hash.startsWith('#dispatch-') && String(q.data?.id) === id) {
      document.getElementById(hash.slice(1))?.scrollIntoView({ block: 'nearest' })
    }
  }, [tab, hash, id, q.data])
  const prompt = (next: Action) => { setError(''); setAction(next) }
  const act = async () => {
    if (!action) return
    setBusy(true)
    setError('')
    try {
      await api(action.path, { body: {} })
      toast.success(action.success)
      setAction(null)
      changed()
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }
  return <Loadable loading={!q.error && String(q.data?.id) !== id} error={q.error}>{() => {
    const order = q.data!
    const ref = orderRef(order)
    const path = '/sales/orders/' + order.id
    return (
      <RecordDetailPage>
        <RecordProfileHeader backTo="/sales/orders" backLabel="Orders" crumb={ref} icon={ClipboardList}
          eyebrow={'Sales order ' + ref} title={order.customer} status={<Pill s={order.status} label={orderStatus[order.status]} />}
          subtitle={order.note} facts={[
            { label: 'Order date', icon: CalendarDays, value: date(order.order_date) },
            { label: 'Delivery date', icon: CalendarDays, value: date(order.delivery_date) },
            { label: 'Delivery place', icon: MapPin, value: order.delivery_place ?? '—' },
            { label: 'Taken by', icon: User, value: order.taken_by_name },
          ]}
          actions={<>
            {order.status === 'draft' && Number(order.taken_by) === me?.id && <Button asChild variant="outline"><Link to={path + '/edit'}>Edit draft</Link></Button>}
            {review && order.status === 'draft' && <Button onClick={() => prompt({ path: path + '/confirm', title: 'Confirm order',
              message: 'The store can begin loading this order after confirmation.', success: 'Order confirmed' })}>Confirm order</Button>}
            {store && awaitingLoad(order) && <Button onClick={() => setLoadOpen(true)}><Truck className="h-4 w-4" />Record load</Button>}
            {review && (order.status === 'draft' || order.status === 'confirmed') && <Button variant="outline" className="text-destructive"
              onClick={() => prompt({ path: path + '/cancel', title: 'Cancel order', message: 'This order will be marked cancelled.',
                success: 'Order cancelled', destructive: true })}>Cancel order</Button>}
          </>} />
        <RecordTabs value={tab} onChange={setTab} tabs={[
          { value: 'lines', label: 'Lines', icon: Package, count: order.lines.length },
          { value: 'dispatches', label: 'Dispatches', icon: Truck, count: order.dispatches.length },
          { value: 'invoices', label: 'Invoices', icon: FileText, count: order.invoices.length },
          { value: 'activity', label: 'Activity', icon: History },
        ]}>
          {tab === 'lines' && <Section title="Order lines" flush>
            <Table head={['Item', 'Bags', 'Kg', 'Loaded bags', 'Loaded kg', ...(showRates ? ['Rate per kg'] : []), 'Note']}>
              {order.lines.map((l) => <tr key={l.id}>
                <td className={td}>{l.item}</td><td className={tdNum}>{num(l.bags, 3)}</td><td className={tdNum}>{num(l.kg, 3)}</td>
                <td className={tdNum}>{num(l.loaded_bags, 3)}</td><td className={tdNum}>{num(l.loaded_kg, 3)}</td>
                {showRates && <td className={tdNum}>{inr(l.rate_per_kg, 4)}</td>}<td className={td}>{l.note ?? '—'}</td>
              </tr>)}
            </Table>
          </Section>}
          {tab === 'dispatches' && <>
            {!order.dispatches.length && <Section><p className="text-sm text-muted-foreground">No dispatches recorded.</p></Section>}
            {order.dispatches.map((d) => <div key={d.id} id={'dispatch-' + d.id}>
              <Section title={<span className="flex flex-wrap items-center gap-2">{d.vehicle_no} · {date(d.dispatch_date)}
                <Pill s={d.status} label={dispatchStatus[d.status]} /></span>}
                actions={d.status === 'loaded' && <div className="flex flex-wrap gap-2">
                  {seesMoney && <Button asChild size="sm"><Link to={'/sales/new?dispatch=' + d.id}>Raise GST invoice</Link></Button>}
                  {store && <Button size="sm" variant="outline" className="text-destructive" onClick={() => prompt({
                    path: '/sales/dispatches/' + d.id + '/cancel', title: 'Cancel dispatch',
                    message: 'The loaded quantities will return to FG store. The order will show them as ready to load.',
                    success: 'Dispatch cancelled', destructive: true,
                  })}>Cancel dispatch</Button>}
                </div>} flush>
                <p className="px-4 py-3 text-sm text-muted-foreground">Loaded by {d.loaded_by} · {d.bag_count_source === 'cctv' ? 'CCTV count' : 'Manual count'}
                  {d.driver_phone && <> · Driver <a className="text-primary hover:underline" href={'tel:' + d.driver_phone}>{d.driver_phone}</a></>}</p>
                <Table head={['Item', 'Bags loaded', 'Kg loaded']}>
                  {d.lines.map((l) => <tr key={l.id}><td className={td}>{l.item}</td><td className={tdNum}>{num(l.bags, 3)}</td>
                    <td className={tdNum}>{num(l.kg, 3)}</td></tr>)}
                </Table>
              </Section>
            </div>)}
          </>}
          {tab === 'invoices' && <Section title="GST invoices" flush>
            <Table head={['Invoice no.', 'Invoice date', 'Dispatch', 'Status']} empty={!order.invoices.length}>
              {order.invoices.map((v) => {
                const d = order.dispatches.find((row) => row.id === v.dispatch_id)
                return <tr key={v.voucher_no}>
                  <td className={td}>{seesMoney && v.id
                    ? <Link className="font-medium text-primary hover:underline" to={'/vouchers/' + v.id}>{v.voucher_no}</Link> : v.voucher_no}</td>
                  <td className={td}>{date(v.voucher_date)}</td>
                  <td className={td}>{d ? <Link className="text-primary hover:underline" to={path + '?tab=dispatches#dispatch-' + d.id}>{d.vehicle_no} · {date(d.dispatch_date)}</Link> : '—'}</td>
                  <td className={td}><Pill s={v.status} label={v.status === 'active' ? 'Active' : 'Cancelled'} /></td>
                </tr>
              })}
            </Table>
          </Section>}
          {tab === 'activity' && <ActivityTab key={order.id + '/' + activityVersion} entity="sales_order" id={order.id} />}
        </RecordTabs>
        <Dialog open={loadOpen} onOpenChange={setLoadOpen}>
          {loadOpen && <LoadDispatch order={order} onSaved={() => { setLoadOpen(false); setTab('dispatches'); changed() }} />}
        </Dialog>
        <Dialog open={!!action} onOpenChange={(open) => { if (!open && !busy) setAction(null) }}>
          {action && <DialogContent>
            <DialogHeader><DialogTitle>{action.title}</DialogTitle><DialogDescription>{action.message}</DialogDescription></DialogHeader>
            {error && <ErrorBox>{error}</ErrorBox>}
            <DialogFooter>
              <Button variant="outline" disabled={busy} onClick={() => setAction(null)}>Back</Button>
              <Button variant={action.destructive ? 'destructive' : 'default'} disabled={busy} onClick={act}><BusyLabel busy={busy}>{action.title}</BusyLabel></Button>
            </DialogFooter>
          </DialogContent>}
        </Dialog>
      </RecordDetailPage>
    )
  }}</Loadable>
}
