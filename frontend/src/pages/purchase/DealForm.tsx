import { useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { inr } from '@/lib/format'
import { ShoppingCart, Wheat, HandCoins } from 'lucide-react'
import { Choice, Field, ErrorBox } from '@/components/page'
import { useAuth } from '@/contexts/Auth'
import { RecordFormPage, FormSectionCard } from '@/components/shared/RecordFormPage'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { BusyLabel, SectionLoader } from '@/components/ui/loader'
import { DeliveryScheduleBuilder, type DeliveryPlanInput } from '@/components/purchase/DeliverySchedule'

const PER = { kg: 1, qtl: 100, mt: 1000 } as Record<string, number>

export default function DealForm() {
  const { id } = useParams()
  const { seesMoney } = useAuth()
  const draft = useApi<Record<string, any>>(id && seesMoney ? `/purchase/deals/${id}` : null)
  if (!seesMoney) return <ErrorBox>Ask the accounts team to edit purchase deals.</ErrorBox>
  if (!id) return <DealEditor />
  if (draft.error) return <ErrorBox>{draft.error}</ErrorBox>
  if (!draft.data || String(draft.data.id) !== id) return <SectionLoader label="Loading draft deal" />
  if (draft.data.status !== 'draft' || !draft.data.capture_document_id) return <ErrorBox>Choose a captured draft deal to edit.</ErrorBox>
  return <DealEditor key={id} draft={draft.data} />
}

function DealEditor({ draft }: { draft?: Record<string, any> }) {
  const nav = useNavigate()
  const parties = useApi<any[]>('/masters/ledgers')
  const items = useApi<any[]>('/masters/items')
  const [f, setF] = useState<Record<string, any>>(draft
    ? Object.fromEntries(['party_ledger_id', 'broker_ledger_id', 'item_id', 'order_date', 'qty_kg', 'rate_input', 'rate_unit', 'payment_terms',
      'credit_days', 'delivery_place', 'spot_location', 'delivery_from', 'delivery_to', 'cd_percent', 'note'].map((key) => [key, draft[key] ?? '']))
    : { rate_unit: 'kg', delivery_place: 'theni', payment_terms: 'advance', cd_percent: '0', order_date: new Date().toISOString().slice(0, 10) })
  const [busy, setBusy] = useState(false)
  const [deliveryPlans, setDeliveryPlans] = useState<DeliveryPlanInput[]>([])
  const [err, setErr] = useState<string | null>(null)
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => setF((p) => ({ ...p, [k]: e.target.value }))
  const perKg = f.rate_input ? Number(f.rate_input) / PER[f.rate_unit] : 0
  const value = perKg * Number(f.qty_kg || 0)
  const brokers = (parties.data ?? []).filter((p) => p.is_broker)
  const sellers = (parties.data ?? []).filter((p) => !p.is_broker && p.group_name === 'Sundry Creditors')
  const save = async (e: React.FormEvent) => {
    e.preventDefault(); setBusy(true); setErr(null)
    try {
      const body = { ...f, party_ledger_id: Number(f.party_ledger_id), item_id: Number(f.item_id), broker_ledger_id: f.broker_ledger_id ? Number(f.broker_ledger_id) : null,
        qty_kg: Number(f.qty_kg), rate_input: Number(f.rate_input),
        cd_percent: f.payment_terms === 'credit' ? 0 : draft && f.cd_percent === '' ? null : Number(f.cd_percent || 0),
        cash_discount_mode: f.payment_terms === 'credit' || !Number(f.cd_percent) ? 'off' : 'payment',
        delivery_plans: deliveryPlans, source: 'form' }
      const po = await api<any>(draft ? `/purchase/deals/${draft.id}` : '/purchase/deals', { method: draft ? 'PUT' : 'POST', body })
      toast.success(`Saved - Ref ${po.ref_no}`)
      nav(`/purchase/deals/${po.id}${draft ? '?tab=checklist' : ''}`)
    } catch (x: any) { setErr(x.message) } finally { setBusy(false) }
  }
  const setV = (k: string) => (v: string) => setF((p) => ({ ...p, [k]: v }))
  return (
    <RecordFormPage icon={ShoppingCart} title={draft ? `Edit draft Ref ${draft.ref_no}` : 'New purchase deal'} backLabel="Purchase deals"
      onBack={() => nav(draft ? `/purchase/deals/${draft.id}?tab=checklist` : '/purchase/deals')}
      description={draft ? undefined : 'You can also start a deal from a call recording on the Purchase deals page.'}>
      <form onSubmit={save} className="space-y-5">
        <FormSectionCard icon={Wheat} title="Deal" description="Who we buy from, what, how much and at what rate.">
          <div className="grid gap-4 md:grid-cols-2">
            <Field label="Party (Sundry Creditor)" required className="md:col-span-2">
              <Choice value={f.party_ledger_id ?? ''} onChange={setV('party_ledger_id')} placeholder="Choose party…" options={sellers.map((p) => ({ value: p.id, label: p.name }))} />
            </Field>
            <Field label="Commodity" required>
              <Choice value={f.item_id ?? ''} onChange={setV('item_id')} placeholder="Choose item…" options={(items.data ?? []).filter((i) => i.kind === 'raw').map((i) => ({ value: i.id, label: i.name }))} />
            </Field>
            <Field label="Deal date"><Input type="date" required value={f.order_date} onChange={set('order_date')} /></Field>
            <Field label="Quantity (kg)" required hint={f.qty_kg ? `${(Number(f.qty_kg) / 1000).toLocaleString('en-IN')} t · ${Math.round(Number(f.qty_kg) / 50).toLocaleString('en-IN')} bags of 50 kg` : undefined}>
              <Input inputMode="decimal" value={f.qty_kg ?? ''} onChange={set('qty_kg')} placeholder="120000" required />
            </Field>
            <Field label="Rate" required hint={perKg > 0 ? `= ₹${perKg.toFixed(4)} / kg · deal value ${inr(value)}` : undefined}>
              <div className="flex gap-2"><Input inputMode="decimal" value={f.rate_input ?? ''} onChange={set('rate_input')} required />
                <Choice className="w-32" value={f.rate_unit} onChange={setV('rate_unit')} options={[{ value: 'kg', label: '₹ / kg' }, { value: 'qtl', label: '₹ / Qtl' }, { value: 'mt', label: '₹ / MT' }]} /></div>
            </Field>
          </div>
        </FormSectionCard>
        <FormSectionCard icon={HandCoins} tone="green" title="Terms" description="Payment, delivery, cash cutting and broker.">
          <div className="grid gap-4 md:grid-cols-3">
            <Field label="Payment">
              <Choice value={f.payment_terms} onChange={setV('payment_terms')} options={[{ value: 'advance', label: 'Advance' }, { value: 'against_lr', label: 'Against LR' }, { value: 'cad', label: 'Cash against documents' }, { value: 'credit', label: 'Credit' }]} />
            </Field>
            {f.payment_terms === 'credit' && <Field label="Credit days"><Input inputMode="numeric" value={f.credit_days ?? ''} onChange={set('credit_days')} /></Field>}
            <Field label="Delivery">
              <Choice value={f.delivery_place} onChange={setV('delivery_place')} options={[{ value: 'theni', label: 'Theni delivery (supplier pays freight)' }, { value: 'spot', label: 'Spot (we pay freight)' }]} />
            </Field>
            {f.delivery_place === 'spot' && <Field label="Spot location"><Input value={f.spot_location ?? ''} onChange={set('spot_location')} placeholder="Chennai camp" /></Field>}
            <Field label="Deliver from"><Input type="date" value={f.delivery_from ?? ''} onChange={set('delivery_from')} /></Field>
            <Field label="Deliver by"><Input type="date" value={f.delivery_to ?? ''} onChange={set('delivery_to')} /></Field>
            {f.payment_terms !== 'credit' && <Field label="Cash cutting %" hint="For confirmed immediate payments only">
              <Input inputMode="decimal" value={f.cd_percent} onChange={set('cd_percent')} placeholder="3" />
            </Field>}
            <Field label="Broker">
              <Choice value={f.broker_ledger_id ?? ''} onChange={setV('broker_ledger_id')} placeholder="No broker" options={brokers.map((p) => ({ value: p.id, label: p.name }))} />
            </Field>
            <Field label="Note" className="md:col-span-3"><Textarea rows={2} value={f.note ?? ''} onChange={set('note')} /></Field>
          </div>
        </FormSectionCard>
        <FormSectionCard icon={ShoppingCart} title="Expected lorries">
          <DeliveryScheduleBuilder value={deliveryPlans} onChange={setDeliveryPlans} disabled={busy} />
        </FormSectionCard>
        {err && <p className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}
        <div data-form-actions="" className="flex justify-end gap-2"><Button type="button" variant="outline" onClick={() => nav(-1)}>Cancel</Button><Button type="submit" disabled={busy || !f.party_ledger_id || !f.item_id}><BusyLabel busy={busy}>{draft ? 'Save draft' : 'Save deal'}</BusyLabel></Button></div>
      </form>
    </RecordFormPage>
  )
}
