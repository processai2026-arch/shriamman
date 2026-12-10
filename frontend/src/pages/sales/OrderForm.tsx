import { useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { ClipboardList, Package, Plus, Trash2, User } from 'lucide-react'
import { toast } from 'sonner'
import { Choice, ErrorBox, Field, Loadable } from '@/components/page'
import { RecordFormPage, FormSectionCard } from '@/components/shared/RecordFormPage'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { BusyLabel } from '@/components/ui/loader'
import { useAuth } from '@/contexts/Auth'
import { useApi } from '@/lib/useApi'
import { api } from '@/lib/api'
import { num } from '@/lib/format'
import { creditWarnings, today, type Customer, type OrderDetail, type SaleStock } from './orderData'

type Line = { item_id: string; bags: string; kg: string; rate_per_kg: string; note: string }
const blankLine = (): Line => ({ item_id: '', bags: '', kg: '', rate_per_kg: '', note: '' })

function DraftForm({ order }: { order?: OrderDetail }) {
  const nav = useNavigate()
  const customers = useApi<Customer[]>('/sales/customers')
  const stock = useApi<SaleStock[]>('/sales/stock')
  const [customer, setCustomer] = useState(order ? String(order.customer_ledger_id) : '')
  const [orderDate, setOrderDate] = useState(order?.order_date ?? today())
  const [deliveryDate, setDeliveryDate] = useState(order?.delivery_date ?? '')
  const [place, setPlace] = useState(order?.delivery_place ?? '')
  const [note, setNote] = useState(order?.note ?? '')
  const [lines, setLines] = useState<Line[]>(order?.lines.map((l) => ({ item_id: String(l.item_id), bags: String(l.bags),
    kg: String(l.kg), rate_per_kg: l.rate_per_kg ?? '', note: l.note ?? '' })) ?? [blankLine()])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const back = order ? '/sales/orders/' + order.id : '/sales/orders'
  const warnings = (customers.data ?? []).find((c) => String(c.id) === customer)
  const setLine = (index: number, key: keyof Line, value: string) => setLines((rows) => rows.map((l, i) => {
    if (i !== index) return l
    const next = { ...l, [key]: value }
    const pack = Number(stock.data?.find((item) => String(item.id) === next.item_id)?.pack_kg ?? 0)
    if (key === 'item_id') { next.bags = ''; next.kg = '' }
    if (key === 'bags' && pack > 0) next.kg = value ? String(Number((Number(value) * pack).toFixed(3))) : ''
    return next
  }))
  const save = async () => {
    setBusy(true)
    setError('')
    try {
      const result = await api<{ id: number }>(order ? back : '/sales/orders', {
        method: order ? 'PUT' : 'POST',
        body: { customer_ledger_id: customer, order_date: orderDate, delivery_date: deliveryDate, delivery_place: place,
          note, lines },
      })
      toast.success('Draft order saved')
      nav('/sales/orders/' + result.id)
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }
  const complete = !!customer && !!orderDate && !!lines.length && lines.every((l) => l.item_id && l.rate_per_kg !== '' && (Number(l.bags) > 0 || Number(l.kg) > 0))
  return (
    <RecordFormPage icon={ClipboardList} title={order ? 'Edit sales order' : 'New sales order'} backLabel="Orders" onBack={() => nav(back)}>
      <form className="space-y-5" onSubmit={(e) => { e.preventDefault(); if (complete && !busy) void save() }}>
        <FormSectionCard icon={User} title="Customer and delivery">
          {customers.error && <ErrorBox>{customers.error}</ErrorBox>}
          <div className="grid gap-4 md:grid-cols-3">
            <Field label="Customer" htmlFor="order-customer" required className="md:col-span-3">
              <Choice id="order-customer" value={customer} onChange={(v) => {
                setCustomer(v)
                setPlace(customers.data?.find((c) => String(c.id) === v)?.place ?? '')
              }} options={(customers.data ?? []).map((c) => ({ value: c.id, label: c.name, hint: creditWarnings(c) || null }))}
                placeholder="Choose customer" />
              {warnings && creditWarnings(warnings) && <p className="mt-1 text-sm font-medium text-amber-700">{creditWarnings(warnings)}</p>}
            </Field>
            <Field label="Order date" htmlFor="order-date" required><Input id="order-date" type="date" required value={orderDate} onChange={(e) => setOrderDate(e.target.value)} /></Field>
            <Field label="Delivery date" htmlFor="order-delivery"><Input id="order-delivery" type="date" min={orderDate} value={deliveryDate} onChange={(e) => setDeliveryDate(e.target.value)} /></Field>
            <Field label="Delivery place" htmlFor="order-place"><Input id="order-place" value={place} maxLength={200} onChange={(e) => setPlace(e.target.value)} /></Field>
            <Field label="Order note" htmlFor="order-note" className="md:col-span-3"><Textarea id="order-note" value={note} maxLength={1000} onChange={(e) => setNote(e.target.value)} /></Field>
          </div>
        </FormSectionCard>
        <FormSectionCard icon={Package} title="Items" action={<Button type="button" variant="outline" onClick={() => setLines([...lines, blankLine()])}
          disabled={lines.length >= 200}><Plus className="h-4 w-4" />Add item</Button>}>
          {stock.error && <ErrorBox>{stock.error}</ErrorBox>}
          <div className="space-y-4">
            {lines.map((l, i) => {
              const packed = Number(stock.data?.find((item) => String(item.id) === l.item_id)?.pack_kg) > 0
              return (
                <div key={i} className="grid items-end gap-3 border-b pb-4 sm:grid-cols-2 lg:grid-cols-12">
                  <Field label="Item" htmlFor={'order-item-' + i} className="lg:col-span-5" required>
                    <Choice id={'order-item-' + i} value={l.item_id} onChange={(v) => setLine(i, 'item_id', v)}
                      options={(stock.data ?? []).map((item) => ({ value: item.id, label: item.name,
                        meta: Number(item.pack_kg) ? num(item.bags, 3) + ' bags available' : num(item.kg, 3) + ' kg available' }))} placeholder="Choose item" />
                  </Field>
                  <Field label="Bags" htmlFor={'order-bags-' + i} className="lg:col-span-2"><Input id={'order-bags-' + i} type="number"
                    min="0" step="0.001" disabled={!packed} value={l.bags} onChange={(e) => setLine(i, 'bags', e.target.value)} /></Field>
                  <Field label="Kg" htmlFor={'order-kg-' + i} className="lg:col-span-2"><Input id={'order-kg-' + i} type="number"
                    min="0" step="0.001" value={l.kg} onChange={(e) => setLine(i, 'kg', e.target.value)} /></Field>
                  <Field label="Rate per kg (₹)" htmlFor={'order-rate-' + i} className="lg:col-span-2" required><Input id={'order-rate-' + i}
                    type="number" min="0" step="0.0001" required value={l.rate_per_kg} onChange={(e) => setLine(i, 'rate_per_kg', e.target.value)} /></Field>
                  <Button type="button" variant="ghost" size="icon" aria-label="Remove item" disabled={lines.length < 2}
                    onClick={() => setLines(lines.filter((_, j) => j !== i))}><Trash2 className="h-4 w-4" /></Button>
                  <Field label="Item note" htmlFor={'order-line-note-' + i} className="lg:col-span-11"><Input id={'order-line-note-' + i}
                    value={l.note} maxLength={500} onChange={(e) => setLine(i, 'note', e.target.value)} /></Field>
                </div>
              )
            })}
          </div>
        </FormSectionCard>
        {error && <ErrorBox>{error}</ErrorBox>}
        <div data-form-actions="" className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={() => nav(back)}>Cancel</Button>
          <Button type="submit" disabled={busy || !complete || !!customers.error || !!stock.error}><BusyLabel busy={busy}>Save draft</BusyLabel></Button>
        </div>
      </form>
    </RecordFormPage>
  )
}

export default function OrderForm() {
  const { id } = useParams()
  const { me } = useAuth()
  const order = useApi<OrderDetail>(id ? '/sales/orders/' + id : null)
  if (!id) return <DraftForm key="new" />
  return <Loadable loading={order.loading || (!order.error && String(order.data?.id) !== id)} error={order.error}>{() => (
    order.data?.status === 'draft' && Number(order.data.taken_by) === me?.id
      ? <DraftForm key={id} order={order.data} />
      : <ErrorBox>Only the person who took the order can edit it while it is a draft.</ErrorBox>
  )}</Loadable>
}
