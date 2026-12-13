import { useMemo, useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { Plus, Trash2, ReceiptIndianRupee, User, Package } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { inr, num } from '@/lib/format'
import { Choice, ErrorBox, Field, Loadable, Table, td, tdNum } from '@/components/page'
import { RecordFormPage, FormSectionCard } from '@/components/shared/RecordFormPage'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { BusyLabel } from '@/components/ui/loader'
import { orderRef, today } from './orderData'

type Line = { item_id: string; bags: string; kg: string; rate: string }

export default function InvoiceForm() {
  const [params] = useSearchParams()
  const id = params.get('dispatch')
  return id ? <DispatchInvoice key={id} id={id} /> : <DirectInvoice />
}

type DispatchDraft = {
  order_id: number; order_no: number; financial_year: string; dispatch_date: string; customer: string; vehicle_no: string
  lines: { item: string; bags: string; kg: string; rate_per_kg: string }[]
}

function DispatchInvoice({ id }: { id: string }) {
  const draft = useApi<DispatchDraft>('/sales/dispatches/' + encodeURIComponent(id) + '/invoice')
  return <Loadable loading={draft.loading} error={draft.error}>{() => <DispatchInvoiceForm id={id} draft={draft.data!} />}</Loadable>
}

function DispatchInvoiceForm({ id, draft }: { id: string; draft: DispatchDraft }) {
  const nav = useNavigate()
  const back = '/sales/orders/' + draft.order_id + '?tab=dispatches#dispatch-' + id
  const [day, setDay] = useState(() => today() < draft.dispatch_date ? draft.dispatch_date : today())
  const [narration, setNarration] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const taxable = draft.lines.reduce((sum, l) => sum + Math.round(Number(l.kg) * Number(l.rate_per_kg) * 100) / 100, 0)
  const save = async () => {
    setBusy(true)
    setError('')
    try {
      const result = await api<{ invoice_no: string; voucher_id: number; total: number }>('/sales/invoices', {
        body: { dispatch_id: id, date: day, narration },
      })
      toast.success('Invoice ' + result.invoice_no + ' saved · ' + inr(result.total))
      window.open('/vouchers/' + result.voucher_id + '/print', '_blank')
      nav('/sales/orders/' + draft.order_id + '?tab=invoices')
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }
  return <RecordFormPage icon={ReceiptIndianRupee} title="New GST sales invoice" backLabel="Dispatches" onBack={() => nav(back)}
    description={'Order ' + orderRef(draft) + ' · Lorry ' + draft.vehicle_no}>
    <form className="space-y-5" onSubmit={(e) => { e.preventDefault(); if (day && !busy) void save() }}>
      <FormSectionCard icon={User} title="Invoice details">
        <div className="grid gap-4 md:grid-cols-3">
          <Field label="Customer"><p className="py-2 text-sm font-medium">{draft.customer}</p></Field>
          <Field label="Invoice date" required htmlFor="dispatch-invoice-date"><Input id="dispatch-invoice-date" type="date"
            min={draft.dispatch_date} required value={day} onChange={(e) => setDay(e.target.value)} /></Field>
          <Field label="Narration" htmlFor="dispatch-invoice-note"><Input id="dispatch-invoice-note" value={narration} maxLength={300} onChange={(e) => setNarration(e.target.value)} /></Field>
        </div>
      </FormSectionCard>
      <FormSectionCard icon={Package} title="Loaded items">
        <Table head={['Item', 'Bags', 'Kg', 'Rate per kg']}>
          {draft.lines.map((l, i) => <tr key={i}><td className={td}>{l.item}</td><td className={tdNum}>{num(l.bags, 3)}</td>
            <td className={tdNum}>{num(l.kg, 3)}</td><td className={tdNum}>{inr(l.rate_per_kg, 4)}</td></tr>)}
        </Table>
        <div className="flex justify-end gap-4 pt-3 text-sm"><span className="text-muted-foreground">Taxable value</span><strong>{inr(taxable, 2)}</strong></div>
      </FormSectionCard>
      {error && <ErrorBox>{error}</ErrorBox>}
      <div data-form-actions="" className="flex justify-end gap-2">
        <Button type="button" variant="outline" onClick={() => nav(back)}>Cancel</Button>
        <Button type="submit" disabled={busy || !day || !draft.lines.length || draft.lines.some((l) => !(Number(l.kg) > 0) || !(Number(l.rate_per_kg) > 0))}><BusyLabel busy={busy}>Save &amp; print</BusyLabel></Button>
      </div>
    </form>
  </RecordFormPage>
}

function DirectInvoice() {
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
  const activeLines = lines.filter((l) => l.item_id || l.bags.trim() || l.kg.trim() || l.rate.trim())
  const lineErrors = (l: Line) => {
    const it = byId(l.item_id)
    const kgNum = Number(l.kg)
    const bagsNum = Number(l.bags)
    const rateNum = Number(l.rate)
    const pack = Number(it?.pack_kg ?? 0)
    const itemErr = !l.item_id ? 'Choose an item' : null
    const kgErr = !(kgNum > 0) ? 'Enter positive kg' : it && kgNum > Number(it.kg) ? `Only ${num(it.kg)} kg in stock` : null
    const bagsErr = l.bags.trim() !== '' && (!(bagsNum >= 0) || (pack > 0 && kgNum > 0 && Math.abs(bagsNum * pack - kgNum) > 0.05))
      ? `Bags must match ${pack} kg pack` : null
    const rateErr = l.rate.trim() === '' || !(rateNum > 0) ? 'Rate must be > 0' : null
    return { itemErr, kgErr, bagsErr, rateErr, valid: !itemErr && !kgErr && !bagsErr && !rateErr }
  }
  const allValid = activeLines.length > 0 && activeLines.every((l) => lineErrors(l).valid)
  const taxable = lines.reduce((s, l) => s + Number(l.kg || 0) * Number(l.rate || 0), 0)
  const save = async () => {
    if (!allValid) { setErr('Enter positive quantity and rate greater than zero for every selected line.'); return }
    setBusy(true); setErr(null)
    try {
      const r = await api<any>('/sales/invoices', { body: { party_ledger_id: Number(party), date: d, vehicle_no: vehicle || null, narration: narration || null,
        lines: activeLines.map((l) => ({ item_id: Number(l.item_id), bags: Number(l.bags || 0), kg: Number(l.kg), rate_per_kg: Number(l.rate) })) } })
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
            const touched = !!(l.item_id || l.bags.trim() || l.kg.trim() || l.rate.trim())
            const le = touched ? lineErrors(l) : { itemErr: null, kgErr: null, bagsErr: null, rateErr: null }
            return (
              <div key={i} className="grid items-end gap-3 md:grid-cols-12">
                <Field label="Item (FG store stock)" className="md:col-span-5" error={le.itemErr}>
                  <Choice value={l.item_id} onChange={(v) => set(i, 'item_id', v)} placeholder="Choose…" options={items.map((r: any) => ({ value: r.id, label: r.name, meta: `${num(r.kg)} kg` }))} />
                </Field>
                <Field label="Bags" className="md:col-span-2" error={le.bagsErr}><Input inputMode="decimal" value={l.bags} onChange={(e) => set(i, 'bags', e.target.value)} /></Field>
                <Field label="Kg" className="md:col-span-2" error={le.kgErr}><Input inputMode="decimal" value={l.kg} onChange={(e) => set(i, 'kg', e.target.value)} /></Field>
                <Field label="Rate ₹ / kg" className="md:col-span-2" error={le.rateErr}><Input inputMode="decimal" value={l.rate} onChange={(e) => set(i, 'rate', e.target.value)} /></Field>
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
      <div data-form-actions="" className="flex justify-end gap-2"><Button variant="outline" onClick={() => nav('/sales')}>Cancel</Button><Button onClick={save} disabled={busy || !party || !allValid}><BusyLabel busy={busy}>Save & print</BusyLabel></Button></div>
    </RecordFormPage>
  )
}
