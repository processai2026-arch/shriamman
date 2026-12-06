import { useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { Plus, Trash2, ReceiptIndianRupee, User, Package } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { inr, num } from '@/lib/format'
import { Choice, Field } from '@/components/page'
import { RecordFormPage, FormSectionCard } from '@/components/shared/RecordFormPage'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { BusyLabel } from '@/components/ui/loader'

type Line = { item_id: string; bags: string; kg: string; rate: string }

export default function InvoiceForm() {
  const nav = useNavigate()
  const ledgers = useApi<any[]>('/masters/ledgers?group=Sundry%20Debtors')
  const stock = useApi<any>('/stock')
  const me = useApi<any>('/me')
  const [party, setParty] = useState('')
  const [d, setD] = useState(new Date().toISOString().slice(0, 10))
  const [vehicle, setVehicle] = useState('')
  const [narration, setNarration] = useState('')
  const [lines, setLines] = useState<Line[]>([{ item_id: '', bags: '', kg: '', rate: '' }])
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const items = useMemo(() => (stock.data?.rows ?? []).filter((r: any) => r.state === 'finished' && Number(r.kg) > 0), [stock.data])
  const byId = (id: string) => items.find((i: any) => String(i.id) === id)
  const p = (ledgers.data ?? []).find((l) => String(l.id) === party)
  const intra = !p?.gstin || p.gstin.slice(0, 2) === (me.data?.company?.state_code ?? '33')
  const set = (i: number, k: keyof Line, v: string) => setLines((ls) => ls.map((l, j) => {
    if (j !== i) return l
    const n = { ...l, [k]: v }
    const it = byId(n.item_id)
    if (k === 'bags' && it?.pack_kg) n.kg = v ? String(Number(v) * Number(it.pack_kg)) : ''
    return n
  }))
  const taxable = lines.reduce((s, l) => s + Number(l.kg || 0) * Number(l.rate || 0), 0)
  const save = async () => {
    setBusy(true); setErr(null)
    try {
      const r = await api<any>('/sales/invoices', { body: { party_ledger_id: Number(party), date: d, vehicle_no: vehicle || null, narration: narration || null,
        lines: lines.filter((l) => l.item_id).map((l) => ({ item_id: Number(l.item_id), bags: Number(l.bags || 0), kg: Number(l.kg || 0), rate_per_kg: Number(l.rate) })) } })
      toast.success(`Invoice ${r.invoice_no} saved · ${inr(r.total)}`)
      window.open(`/vouchers/${r.voucher_id}/print`, '_blank')
      nav('/sales')
    } catch (e: any) { setErr(e.message) } finally { setBusy(false) }
  }
  return (
    <RecordFormPage icon={ReceiptIndianRupee} title="New GST sales invoice" backLabel="Sales" onBack={() => nav('/sales')}
      description={p ? (intra ? 'Within Tamil Nadu: CGST + SGST' : 'Other state: IGST') : 'Choose the buyer'}>
      <FormSectionCard icon={User} title="Buyer" description="The Sundry Debtor this invoice is made out to.">
        <div className="grid gap-4 md:grid-cols-3">
          <Field label="Party (Sundry Debtor)" required className="md:col-span-3">
            <Choice value={party} onChange={setParty} placeholder="Choose buyer…" options={(ledgers.data ?? []).map((l) => ({ value: l.id, label: l.name, hint: l.gstin ? `GSTIN ${l.gstin}` : null }))} />
          </Field>
          <Field label="Invoice date"><Input type="date" value={d} onChange={(e) => setD(e.target.value)} /></Field>
          <Field label="Lorry number"><Input value={vehicle} onChange={(e) => setVehicle(e.target.value.toUpperCase())} placeholder="TN60AB1234" /></Field>
          <Field label="Narration"><Input value={narration} onChange={(e) => setNarration(e.target.value)} /></Field>
        </div>
      </FormSectionCard>
      <FormSectionCard icon={Package} tone="green" title="Items" description="Finished goods from the FG store. Bags fill the kg from the pack size."
        action={<Button type="button" variant="outline" onClick={() => setLines((ls) => [...ls, { item_id: '', bags: '', kg: '', rate: '' }])}><Plus className="h-4 w-4" />Add item</Button>}>
        <div className="space-y-3">
          {lines.map((l, i) => {
            const it = byId(l.item_id)
            return (
              <div key={i} className="grid items-end gap-3 md:grid-cols-12">
                <Field label="Item (FG store stock)" className="md:col-span-5">
                  <Choice value={l.item_id} onChange={(v) => set(i, 'item_id', v)} placeholder="Choose…" options={items.map((r: any) => ({ value: r.id, label: r.name, meta: `${num(r.kg)} kg` }))} />
                </Field>
                <Field label="Bags" className="md:col-span-2"><Input inputMode="decimal" value={l.bags} onChange={(e) => set(i, 'bags', e.target.value)} /></Field>
                <Field label="Kg" className="md:col-span-2" error={it && Number(l.kg) > Number(it.kg) ? `Only ${num(it.kg)} kg in stock` : null}><Input inputMode="decimal" value={l.kg} onChange={(e) => set(i, 'kg', e.target.value)} /></Field>
                <Field label="Rate ₹ / kg" className="md:col-span-2"><Input inputMode="decimal" value={l.rate} onChange={(e) => set(i, 'rate', e.target.value)} /></Field>
                <div className="flex h-10 items-center justify-between gap-2 md:col-span-1 md:justify-end">
                  <span className="text-xs tabular-nums text-muted-foreground md:hidden">{inr(Number(l.kg || 0) * Number(l.rate || 0))}</span>
                  <Button type="button" size="icon" variant="ghost" className="text-muted-foreground hover:text-destructive" onClick={() => setLines((ls) => ls.filter((_, j) => j !== i))} aria-label="Remove item"><Trash2 className="h-4 w-4" /></Button>
                </div>
              </div>
            )
          })}
          <div className="flex justify-end border-t pt-3 text-sm"><span className="text-muted-foreground">Taxable value</span><span className="ml-4 w-36 text-right font-semibold tabular-nums">{inr(taxable, 2)}</span></div>
          <p className="text-right text-xs text-muted-foreground">GST is added from each item's rate (50 kg bags of pulses are usually 0 %). The total is rounded to the rupee.</p>
        </div>
      </FormSectionCard>
      {err && <p className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}
      <div data-form-actions="" className="flex justify-end gap-2"><Button variant="outline" onClick={() => nav('/sales')}>Cancel</Button><Button onClick={save} disabled={busy || !party || !lines.some((l) => l.item_id && Number(l.kg) > 0 && l.rate !== '')}><BusyLabel busy={busy}>Save & print</BusyLabel></Button></div>
    </RecordFormPage>
  )
}
