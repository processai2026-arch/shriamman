import { useMemo, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { Plus, Trash2 } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { drCr, inr } from '@/lib/format'
import { Page, PageHeader, Section } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { cn } from '@/lib/utils'
import { DealPaymentFields, dealPaymentBody, emptyDealPayment } from '@/components/DealPaymentFields'

type VType = 'Payment' | 'Receipt' | 'Contra' | 'Journal'
const TYPES: { t: VType; hint: string }[] = [
  { t: 'Payment', hint: 'Money out of cash or bank' }, { t: 'Receipt', hint: 'Money into cash or bank' },
  { t: 'Contra', hint: 'Cash to bank, bank to cash' }, { t: 'Journal', hint: 'Adjustments, TDS, provisions' },
]
const CASH = ['Bank Accounts', 'Bank OD A/c', 'Cash-in-Hand']
type Line = { ledger: string; dr: string; cr: string; ref: string }
type Outstanding = { parties: { ledger_id: number; bills: { bill: string; pending: number }[] }[] }
const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const blank = (): Line => ({ ledger: '', dr: '', cr: '', ref: '' })
const n = (s: string) => Number(s.replace(/,/g, '')) || 0

export default function VoucherEntry() {
  const [params] = useSearchParams()
  const nav = useNavigate()
  const ledgers = useApi<any[]>('/masters/ledgers')
  const [type, setType] = useState<VType>((params.get('type') as VType) || 'Payment')
  const [date, setDate] = useState(iso(new Date()))
  const [lines, setLines] = useState<Line[]>([blank(), blank()])
  const [narration, setNarration] = useState('')
  const [vehicle, setVehicle] = useState('')
  const [lr, setLr] = useState('')
  const [dealPayment, setDealPayment] = useState(emptyDealPayment)
  const [busy, setBusy] = useState(false)
  const [saved, setSaved] = useState<{ id: number; no: string; type: string } | null>(null)

  const byName = useMemo(() => new Map((ledgers.data ?? []).map((l) => [l.name, l])), [ledgers.data])
  const options = (ledgers.data ?? []).filter((l) => type !== 'Contra' || CASH.includes(l.group_name))
  const hasFreight = lines.some((l) => byName.has(l.ledger) && /freight/i.test(l.ledger))
  const dr = lines.reduce((s, l) => s + n(l.dr), 0)
  const cr = lines.reduce((s, l) => s + n(l.cr), 0)
  const diff = Math.round((dr - cr) * 100) / 100
  const supplier = lines.map((l) => byName.get(l.ledger)).find((l) => l?.group_name === 'Sundry Creditors')
  const transfer = type === 'Payment' || type === 'Receipt'
  const payables = useApi<Outstanding>(transfer ? '/reports/outstandings/payables' : null)
  const receivables = useApi<Outstanding>(transfer ? '/reports/outstandings/receivables' : null)
  const supplierKey = transfer && supplier ? `${supplier.id}:${type}` : ''
  const supplierAmount = lines.filter((l) => l.ledger === supplier?.name).reduce((sum, l) => sum + n(l.dr) - n(l.cr), 0)
  const set = (i: number, patch: Partial<Line>) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)))

  // Tally fills the balancing amount on the next line: do the same when a ledger is chosen on an empty line.
  const pickLedger = (i: number, name: string) => {
    const l = lines[i]
    const patch: Partial<Line> = { ledger: name, ref: name === l.ledger ? l.ref : '' }
    if (byName.has(name) && !n(l.dr) && !n(l.cr) && diff !== 0) { if (diff > 0) patch.cr = String(diff); else patch.dr = String(-diff) }
    set(i, patch)
  }

  const save = async () => {
    const bad = lines.find((l) => (n(l.dr) || n(l.cr)) && !byName.has(l.ledger))
    if (bad) { toast.error(`Choose a ledger from the list: "${bad.ledger || 'empty'}"`); return }
    setBusy(true)
    try {
      const r = await api<{ voucher_id: number; voucher_no: string }>('/vouchers', { body: {
        type, date, narration: narration || null,
        ...(hasFreight ? { freight: { vehicle_no: vehicle.trim(), lr_no: lr.trim() } } : {}),
        ...dealPaymentBody(dealPayment, supplierKey),
        lines: lines.filter((l) => byName.has(l.ledger) && (n(l.dr) || n(l.cr))).map((l) => ({ ledger_id: byName.get(l.ledger).id, dr: n(l.dr), cr: n(l.cr), ref_no: l.ref || null })),
      } })
      setSaved({ id: r.voucher_id, no: r.voucher_no, type })
      toast.success(`${type} ${r.voucher_no} saved`)
      setLines([blank(), blank()]); setNarration(''); setVehicle(''); setLr(''); setDealPayment(emptyDealPayment)
      ledgers.reload()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }

  return (
    <Page className="max-w-5xl">
      <PageHeader title="Voucher entry" back="/vouchers" sub="Payment, Receipt, Contra and Journal, as in Tally. Debit and credit must match before you save." />
      <div className="flex flex-wrap gap-2">
        {TYPES.map(({ t, hint }) => (
          <button key={t} onClick={() => { setType(t); setSaved(null); setDealPayment(emptyDealPayment) }} title={hint}
            className={cn('rounded-lg border px-4 py-2 text-left text-sm transition', type === t ? 'border-primary bg-primary/10 text-primary' : 'hover:bg-muted')}>
            <div className="font-medium">{t}</div><div className="text-xs text-muted-foreground">{hint}</div>
          </button>
        ))}
      </div>
      {saved && (
        <div className="flex flex-wrap items-center gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
          {saved.type} No. {saved.no} saved.
          <Link to={`/vouchers/${saved.id}/print`} className="font-medium underline">Print</Link>
          <button className="font-medium underline" onClick={() => nav('/vouchers')}>Day Book</button>
        </div>
      )}
      <Section title={`${type} voucher`} actions={<div className="flex items-center gap-2 text-sm"><Label htmlFor="vdate">Date</Label><Input id="vdate" type="date" className="h-9 w-40" value={date} onChange={(e) => setDate(e.target.value)} /></div>}>
        <datalist id="voucher-ledgers">{options.map((l) => <option key={l.id} value={l.name}>{l.group_name} · {drCr(l.balance)}</option>)}</datalist>
        <div className="space-y-2">
          <div className="hidden grid-cols-[minmax(0,1fr)_140px_140px_140px_36px] gap-2 px-1 text-xs text-muted-foreground md:grid">
            <span>Particulars (ledger)</span><span className="text-right">Debit</span><span className="text-right">Credit</span><span>Bill ref (optional)</span><span />
          </div>
          {lines.map((l, i) => {
            const led = byName.get(l.ledger)
            const outstanding = led?.group_name === 'Sundry Creditors' ? payables.data : receivables.data
            const bills = outstanding?.parties.find((p) => p.ledger_id === Number(led?.id))?.bills.filter((b) => b.pending > 0) ?? []
            return (
              <div key={i} className="grid grid-cols-2 gap-2 rounded-lg border p-2 md:grid-cols-[minmax(0,1fr)_140px_140px_140px_36px] md:border-0 md:p-0">
                <div className="col-span-2 md:col-span-1">
                  <Input list="voucher-ledgers" placeholder="Type to search a ledger" value={l.ledger} onChange={(e) => pickLedger(i, e.target.value)} aria-label="Ledger" />
                  {led && <div className="mt-0.5 px-1 text-[11px] text-muted-foreground">{led.group_name} · Cur bal {drCr(led.balance)}</div>}
                </div>
                <Input inputMode="decimal" className="text-right" placeholder="Dr" value={l.dr} onChange={(e) => set(i, { dr: e.target.value, cr: e.target.value ? '' : l.cr })} aria-label="Debit" />
                <Input inputMode="decimal" className="text-right" placeholder="Cr" value={l.cr} onChange={(e) => set(i, { cr: e.target.value, dr: e.target.value ? '' : l.dr })} aria-label="Credit" />
                <div>
                  <Input placeholder="Agst bill no." list={bills.length ? `voucher-bills-${i}` : undefined} value={l.ref} onChange={(e) => set(i, { ref: e.target.value })} aria-label="Bill reference" />
                  {bills.length > 0 && <datalist id={`voucher-bills-${i}`}>{bills.map((b) => <option key={b.bill} value={b.bill}>{inr(b.pending, 2)} pending</option>)}</datalist>}
                </div>
                <Button variant="ghost" size="icon" className="h-10 w-9" disabled={lines.length <= 2} onClick={() => setLines((ls) => ls.filter((_, j) => j !== i))} aria-label="Remove line"><Trash2 className="h-4 w-4" /></Button>
              </div>
            )
          })}
          <Button variant="outline" size="sm" onClick={() => setLines((ls) => [...ls, blank()])}><Plus className="h-4 w-4" />Add line</Button>
          <div className="grid grid-cols-2 gap-2 border-t pt-3 text-sm font-medium md:grid-cols-[minmax(0,1fr)_140px_140px_140px_36px]">
            <span className="hidden md:block">Total</span>
            <span className="text-right tabular-nums">{inr(dr, 2)}</span>
            <span className="text-right tabular-nums">{inr(cr, 2)}</span>
            <span className={cn('col-span-2 md:col-span-2', diff === 0 ? 'text-emerald-700' : 'text-amber-700')}>{diff === 0 ? (dr ? 'Balanced' : '') : `Difference ${inr(Math.abs(diff), 2)} ${diff > 0 ? 'Dr' : 'Cr'}`}</span>
          </div>
        </div>
        {hasFreight && <div className="mt-4 grid gap-3 sm:grid-cols-2">
          <div className="space-y-1.5"><Label htmlFor="freight-vehicle">Lorry number</Label><Input id="freight-vehicle" required value={vehicle} onChange={(e) => setVehicle(e.target.value)} /></div>
          <div className="space-y-1.5"><Label htmlFor="freight-lr">LR number</Label><Input id="freight-lr" required value={lr} onChange={(e) => setLr(e.target.value)} /></div>
        </div>}
        {transfer && supplier && <div className="mt-4">
          <DealPaymentFields key={supplierKey} ledger={supplier.id} type={type} amount={Math.abs(supplierAmount)} value={dealPayment} onChange={setDealPayment} />
        </div>}
        <div className="mt-4 space-y-1.5"><Label htmlFor="narr">Narration</Label><Input id="narr" value={narration} onChange={(e) => setNarration(e.target.value)} placeholder="Being… / RTGS UTR / cheque no." /></div>
        <div className="mt-4 flex justify-end gap-2">
          <Button variant="outline" onClick={() => { setLines([blank(), blank()]); setNarration(''); setVehicle(''); setLr(''); setDealPayment(emptyDealPayment) }}>Clear</Button>
          <Button onClick={save} disabled={busy || diff !== 0 || !dr || (hasFreight && (!vehicle.trim() || !lr.trim()))}><BusyLabel busy={busy}>Save {type}</BusyLabel></Button>
        </div>
      </Section>
    </Page>
  )
}
