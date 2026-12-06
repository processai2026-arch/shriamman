import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { inr } from '@/lib/format'
import { Page, PageHeader, Section } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { BusyLabel } from '@/components/ui/loader'

const sel = 'flex h-10 w-full rounded-md border border-input bg-field px-3 text-sm focus:outline-none focus:ring-2 focus:ring-ring'
const PER = { kg: 1, qtl: 100, mt: 1000 } as Record<string, number>

export default function DealForm() {
  const nav = useNavigate()
  const parties = useApi<any[]>('/masters/ledgers')
  const items = useApi<any[]>('/masters/items')
  const [f, setF] = useState<Record<string, any>>({ rate_unit: 'kg', delivery_place: 'theni', payment_terms: 'advance', cd_percent: '0', order_date: new Date().toISOString().slice(0, 10) })
  const [busy, setBusy] = useState(false)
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
        qty_kg: Number(f.qty_kg), rate_input: Number(f.rate_input), cd_percent: Number(f.cd_percent || 0), source: 'form' }
      const po = await api<any>('/purchase/deals', { body })
      toast.success(`Saved - Ref ${po.ref_no}`)
      nav(`/purchase/deals/${po.id}`)
    } catch (x: any) { setErr(x.message) } finally { setBusy(false) }
  }
  return (
    <Page className="max-w-4xl">
      <PageHeader title="New purchase deal" sub="Tip: you can also just tell Kynetropo Agent, e.g. “Mach Impex 120 ton FAQ urad 90.50 spot advance broker SMI”." back="/purchase/deals" />
      <form onSubmit={save} className="space-y-5">
        <Section title="Deal">
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-1.5 sm:col-span-2"><Label>Party (Sundry Creditor)</Label>
              <select className={sel} value={f.party_ledger_id ?? ''} onChange={set('party_ledger_id')} required>
                <option value="">Choose party…</option>{sellers.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </select></div>
            <div className="space-y-1.5"><Label>Commodity</Label>
              <select className={sel} value={f.item_id ?? ''} onChange={set('item_id')} required>
                <option value="">Choose item…</option>{(items.data ?? []).filter((i) => i.kind === 'raw').map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}
              </select></div>
            <div className="space-y-1.5"><Label>Deal date</Label><Input type="date" value={f.order_date} onChange={set('order_date')} /></div>
            <div className="space-y-1.5"><Label>Quantity (kg)</Label><Input inputMode="decimal" value={f.qty_kg ?? ''} onChange={set('qty_kg')} placeholder="120000" required />
              {f.qty_kg && <p className="text-xs text-muted-foreground">{(Number(f.qty_kg) / 1000).toLocaleString('en-IN')} t · {Math.round(Number(f.qty_kg) / 50).toLocaleString('en-IN')} bags of 50 kg</p>}</div>
            <div className="space-y-1.5"><Label>Rate</Label>
              <div className="flex gap-2"><Input inputMode="decimal" value={f.rate_input ?? ''} onChange={set('rate_input')} required />
                <select className={sel + ' w-28'} value={f.rate_unit} onChange={set('rate_unit')}><option value="kg">₹ / kg</option><option value="qtl">₹ / Qtl</option><option value="mt">₹ / MT</option></select></div>
              {perKg > 0 && <p className="text-xs text-muted-foreground">= ₹{perKg.toFixed(4)} / kg · deal value {inr(value)}</p>}</div>
          </div>
        </Section>
        <Section title="Terms">
          <div className="grid gap-4 sm:grid-cols-3">
            <div className="space-y-1.5"><Label>Payment</Label>
              <select className={sel} value={f.payment_terms} onChange={set('payment_terms')}><option value="advance">Advance</option><option value="against_lr">Against LR</option><option value="cad">Cash against documents</option><option value="credit">Credit</option></select></div>
            {f.payment_terms === 'credit' && <div className="space-y-1.5"><Label>Credit days</Label><Input inputMode="numeric" value={f.credit_days ?? ''} onChange={set('credit_days')} /></div>}
            <div className="space-y-1.5"><Label>Delivery</Label>
              <select className={sel} value={f.delivery_place} onChange={set('delivery_place')}><option value="theni">Theni delivery (supplier pays freight)</option><option value="spot">Spot (we pay freight)</option></select></div>
            {f.delivery_place === 'spot' && <div className="space-y-1.5"><Label>Spot location</Label><Input value={f.spot_location ?? ''} onChange={set('spot_location')} placeholder="Chennai camp" /></div>}
            <div className="space-y-1.5"><Label>Cash discount %</Label><Input inputMode="decimal" value={f.cd_percent} onChange={set('cd_percent')} /></div>
            <div className="space-y-1.5"><Label>Broker</Label>
              <select className={sel} value={f.broker_ledger_id ?? ''} onChange={set('broker_ledger_id')}><option value="">No broker</option>{brokers.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></div>
            <div className="space-y-1.5 sm:col-span-3"><Label>Note</Label><Textarea rows={2} value={f.note ?? ''} onChange={set('note')} /></div>
          </div>
        </Section>
        {err && <p className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}
        <div className="flex justify-end gap-2"><Button type="button" variant="outline" onClick={() => nav(-1)}>Cancel</Button><Button type="submit" disabled={busy}><BusyLabel busy={busy}>Save deal</BusyLabel></Button></div>
      </form>
    </Page>
  )
}
