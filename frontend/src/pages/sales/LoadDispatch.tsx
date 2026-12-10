import { useState } from 'react'
import { toast } from 'sonner'
import { Choice, ErrorBox, Field, Table, td, tdNum } from '@/components/page'
import { Button } from '@/components/ui/button'
import { DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { BusyLabel } from '@/components/ui/loader'
import { api } from '@/lib/api'
import { num } from '@/lib/format'
import { useApi } from '@/lib/useApi'
import { orderRef, today, type OrderDetail, type SaleStock } from './orderData'

export default function LoadDispatch({ order, onSaved }: { order: OrderDetail; onSaved: () => void }) {
  const stock = useApi<SaleStock[]>('/sales/stock')
  const [date, setDate] = useState(() => today() < order.order_date ? order.order_date : today())
  const [vehicle, setVehicle] = useState('')
  const [phone, setPhone] = useState('')
  const [source, setSource] = useState('manual')
  const [quantities, setQuantities] = useState<Record<number, string>>({})
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const lines = order.lines.map((line) => {
    const packed = Number(line.bags) > 0
    const ordered = packed ? Number(line.bags) : Number(line.kg)
    const loaded = packed ? Number(line.loaded_bags) : Number(line.loaded_kg)
    return { ...line, packed, remaining: Number((ordered - loaded).toFixed(3)) }
  }).filter((line) => line.remaining > 0)
  const entered = lines.filter((line) => Number(quantities[line.id]) > 0)
  const save = async () => {
    setBusy(true)
    setError('')
    try {
      await api('/sales/orders/' + order.id + '/dispatches', { body: { dispatch_date: date, vehicle_no: vehicle, driver_phone: phone,
        bag_count_source: source, lines: entered.map((l) => ({ order_line_id: l.id, [l.packed ? 'bags' : 'kg']: quantities[l.id] })) } })
      toast.success('Dispatch recorded')
      onSaved()
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }
  return (
    <DialogContent className="max-h-[90vh] max-w-3xl overflow-y-auto">
      <DialogHeader><DialogTitle>Record load for order {orderRef(order)}</DialogTitle></DialogHeader>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); if (!busy && entered.length) void save() }}>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Dispatch date" required htmlFor="load-date"><Input id="load-date" type="date" required min={order.order_date}
            value={date} onChange={(e) => setDate(e.target.value)} /></Field>
          <Field label="Lorry number" required htmlFor="load-vehicle"><Input id="load-vehicle" required maxLength={20}
            value={vehicle} onChange={(e) => setVehicle(e.target.value.toUpperCase())} /></Field>
          <Field label="Driver phone" htmlFor="load-phone"><Input id="load-phone" type="tel" maxLength={30} value={phone} onChange={(e) => setPhone(e.target.value)} /></Field>
          <Field label="Bag count source" htmlFor="load-source"><Choice id="load-source" value={source} onChange={setSource}
            options={[{ value: 'manual', label: 'Manual' }, { value: 'cctv', label: 'CCTV' }]} /></Field>
        </div>
        {stock.error && <ErrorBox>{stock.error}</ErrorBox>}
        <Table head={['Item', 'Left on order', 'In FG store', 'Loaded']} empty={!lines.length}>
          {lines.map((line) => {
            const item = stock.data?.find((r) => Number(r.id) === Number(line.item_id))
            const available = item ? Number(line.packed ? item.bags : item.kg) : null
            const unit = line.packed ? 'bags' : 'kg'
            return <tr key={line.id}>
              <td className={td}>{line.item}</td>
              <td className={tdNum}>{num(line.remaining, 3)} {unit}</td>
              <td className={tdNum}>{available === null ? '—' : num(available, 3) + ' ' + unit}</td>
              <td className={td}><Input aria-label={line.item + ' loaded, ' + unit} className="min-w-24" type="number" min="0"
                max={available === null ? line.remaining : Math.min(line.remaining, available)} step="0.001" value={quantities[line.id] ?? ''}
                onChange={(e) => setQuantities({ ...quantities, [line.id]: e.target.value })} /></td>
            </tr>
          })}
        </Table>
        {error && <ErrorBox>{error}</ErrorBox>}
        <DialogFooter><Button type="submit" disabled={busy || !vehicle.trim() || !entered.length}><BusyLabel busy={busy}>Record load</BusyLabel></Button></DialogFooter>
      </form>
    </DialogContent>
  )
}
