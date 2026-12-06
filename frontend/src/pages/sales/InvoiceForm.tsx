import { useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { Plus, Trash2 } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { inr, num } from '@/lib/format'
import { Page, PageHeader, Section } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'

type Line = { item_id: string; bags: string; kg: string; rate: string }
const sel = 'flex h-10 w-full rounded-md border border-input bg-field px-3 text-sm focus:outline-none focus:ring-2 focus:ring-ring'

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
    <Page className="max-w-5xl">
      <PageHeader title="New GST sales invoice" back="/sales" sub={p ? (intra ? 'Within Tamil Nadu: CGST + SGST' : 'Other state: IGST') : 'Choose the buyer'} />
      <Section title="Buyer">
        <div className="grid gap-4 sm:grid-cols-3">
          <div className="space-y-1.5 sm:col-span-3"><Label>Party (Sundry Debtor)</Label>
            <select className={sel} value={party} onChange={(e) => setParty(e.target.value)}><option value="">Choose buyer…</option>{(ledgers.data ?? []).map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}</select></div>
          <div className="space-y-1.5"><Label>Invoice date</Label><Input type="date" value={d} onChange={(e) => setD(e.target.value)} /></div>
          <div className="space-y-1.5"><Label>Lorry number</Label><Input value={vehicle} onChange={(e) => setVehicle(e.target.value.toUpperCase())} placeholder="TN60AB1234" /></div>
          <div className="space-y-1.5"><Label>Narration</Label><Input value={narration} onChange={(e) => setNarration(e.target.value)} /></div>
        </div>
      </Section>
      <Section title="Items" actions={<Button size="sm" variant="outline" className="h-8" onClick={() => setLines((ls) => [...ls, { item_id: '', bags: '', kg: '', rate: '' }])}><Plus className="h-3.5 w-3.5" />Add item</Button>}>
        <div className="space-y-3">
          {lines.map((l, i) => {
            const it = byId(l.item_id)
            return (
              <div key={i} className="grid items-end gap-2 sm:grid-cols-12">
                <div className="space-y-1 sm:col-span-5"><Label className="text-xs">Item (FG store stock)</Label>
                  <select className={sel} value={l.item_id} onChange={(e) => set(i, 'item_id', e.target.value)}><option value="">Choose…</option>
                    {items.map((r: any) => <option key={r.id} value={r.id}>{r.name} · {num(r.kg)} kg</option>)}</select></div>
                <div className="space-y-1 sm:col-span-2"><Label className="text-xs">Bags</Label><Input inputMode="decimal" value={l.bags} onChange={(e) => set(i, 'bags', e.target.value)} /></div>
                <div className="space-y-1 sm:col-span-2"><Label className="text-xs">Kg</Label><Input inputMode="decimal" value={l.kg} onChange={(e) => set(i, 'kg', e.target.value)} /></div>
                <div className="space-y-1 sm:col-span-2"><Label className="text-xs">Rate ₹ / kg</Label><Input inputMode="decimal" value={l.rate} onChange={(e) => set(i, 'rate', e.target.value)} /></div>
                <div className="flex items-center justify-between gap-2 sm:col-span-1 sm:justify-end">
                  <span className="text-xs tabular-nums text-muted-foreground sm:hidden">{inr(Number(l.kg || 0) * Number(l.rate || 0))}</span>
                  <button className="rounded p-2 text-muted-foreground hover:bg-muted" onClick={() => setLines((ls) => ls.filter((_, j) => j !== i))} title="Remove"><Trash2 className="h-4 w-4" /></button>
                </div>
                {it && Number(l.kg) > Number(it.kg) && <p className="text-xs text-destructive sm:col-span-12">Only {num(it.kg)} kg in stock</p>}
              </div>
            )
          })}
          <div className="flex justify-end border-t pt-3 text-sm"><span className="text-muted-foreground">Taxable value</span><span className="ml-4 w-36 text-right font-semibold tabular-nums">{inr(taxable, 2)}</span></div>
          <p className="text-right text-xs text-muted-foreground">GST is added from each item's rate (50 kg bags of pulses are usually 0 %). The total is rounded to the rupee.</p>
        </div>
      </Section>
      {err && <p className="rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{err}</p>}
      <div className="flex justify-end gap-2"><Button variant="outline" onClick={() => nav('/sales')}>Cancel</Button><Button onClick={save} disabled={busy || !party || !lines.some((l) => l.item_id && Number(l.kg) > 0 && l.rate !== '')}><BusyLabel busy={busy}>Save & print</BusyLabel></Button></div>
    </Page>
  )
}
