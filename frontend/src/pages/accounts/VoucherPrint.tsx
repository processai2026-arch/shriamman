import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useParams } from 'react-router-dom'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { date, inr, inWords, num } from '@/lib/format'
import { PageLoader } from '@/components/ui/loader'

const TITLE: Record<string, string> = { 'Debit Note': 'DEBIT NOTE', 'Credit Note': 'CREDIT NOTE', Payment: 'PAYMENT VOUCHER', Receipt: 'RECEIPT VOUCHER', Journal: 'JOURNAL VOUCHER', Purchase: 'PURCHASE VOUCHER', Sales: 'TAX INVOICE' }

const EMAILABLE = ['Debit Note', 'Credit Note', 'Sales', 'Payment', 'Receipt']

/** Send this voucher to the party by email (queued; sent at once when the mail server is set up). */
function EmailBox({ v }: { v: any }) {
  const [open, setOpen] = useState(false)
  const [to, setTo] = useState<string>(v.party_email ?? '')
  const [state, setState] = useState<{ busy?: boolean; msg?: string; bad?: boolean }>({})
  if (!EMAILABLE.includes(v.base_type) || v.status !== 'active') return null
  const send = async () => {
    setState({ busy: true })
    try {
      const r = await api<{ sent: boolean; configured: boolean; to: string }>(`/vouchers/${v.id}/email`, { body: { to } })
      setState({ msg: r.sent ? `Sent to ${r.to}` : r.configured ? `Queued for ${r.to}; it will be retried shortly` : `Queued for ${r.to}. Email is not set up on the server yet, so it goes out once it is.` })
    } catch (e: any) { setState({ msg: e.message, bad: true }) }
  }
  if (!open) return <button onClick={() => setOpen(true)} className="rounded-md border bg-white px-4 py-2 text-sm font-medium">Email</button>
  return (
    <div className="flex flex-wrap items-center gap-2">
      <input type="email" autoFocus value={to} onChange={(e) => setTo(e.target.value)} placeholder="party@email.com" aria-label="Email address"
        className="h-9 w-64 rounded-md border bg-white px-2 text-sm" onKeyDown={(e) => e.key === 'Enter' && to && send()} />
      <button onClick={send} disabled={!to || state.busy} className="rounded-md bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-50">{state.busy ? 'Sending…' : 'Send'}</button>
      {state.msg && <span className={state.bad ? 'text-sm text-red-700' : 'text-sm text-emerald-700'}>{state.msg}</span>}
    </div>
  )
}

/** A voucher laid out like Tally's print, for paper or "Save as PDF". Debit Notes go to the supplier this way. */
export default function VoucherPrint() {
  const { id } = useParams()
  const { me } = useAuth()
  const q = useApi<any>(`/vouchers/${id}`)
  useEffect(() => { if (q.data) document.title = `${q.data.type} ${q.data.voucher_no} - ${q.data.party ?? ''}` }, [q.data])
  if (q.error) return <p className="p-8 text-destructive">{q.error}</p>
  if (!q.data) return <PageLoader fullScreen />
  const v = q.data
  const c = me?.company as any
  const debit = v.entries.filter((e: any) => Number(e.amount) > 0)
  const credit = v.entries.filter((e: any) => Number(e.amount) < 0)
  const total = debit.reduce((s: number, e: any) => s + Number(e.amount), 0)
  const isNote = v.base_type === 'Debit Note' || v.type === 'Debit Note'
  return (
    <div className="min-h-svh overflow-auto bg-muted/40 py-6 print:bg-white print:py-0" style={{ height: '100svh' }}>
      <div className="mx-auto mb-3 flex max-w-[800px] justify-end gap-2 print:hidden">
        <EmailBox v={v} />
        <button onClick={() => window.print()} className="rounded-md bg-primary px-4 py-2 text-sm font-medium text-white">Print / Save as PDF</button>
      </div>
      <div className="mx-auto max-w-[800px] border bg-white p-10 text-[13px] text-black shadow-sm print:border-0 print:p-0 print:shadow-none">
        <div className="border-b-2 border-black pb-3 text-center">
          <div className="text-xl font-bold uppercase tracking-wide">{c?.name}</div>
          {c?.address && <div className="whitespace-pre-line">{c.address}</div>}
          <div>{c?.gstin ? `GSTIN ${c.gstin}` : ''}{c?.state_name ? ` · ${c.state_name}${c.state_code ? ` (${c.state_code})` : ''}` : ''}{c?.phone ? ` · ${c.phone}` : ''}</div>
        </div>
        <div className="my-3 text-center text-base font-bold tracking-widest">{TITLE[v.base_type] ?? TITLE[v.type] ?? v.type.toUpperCase()}</div>
        <div className="mb-4 flex justify-between gap-6">
          <div>
            {v.party && <><div className="text-[11px] uppercase text-neutral-500">{isNote ? 'To' : 'Party'}</div><div className="font-semibold">{v.party}</div>
              {v.party_address && <div className="whitespace-pre-line">{v.party_address}</div>}
              {v.party_gstin && <div>GSTIN {v.party_gstin}</div>}</>}
          </div>
          <div className="text-right">
            <div>No. <b>{v.voucher_no}</b></div>
            <div>Date <b>{date(v.voucher_date)}</b></div>
            {v.ref_no && <div>Our Ref <b>{v.ref_no}</b></div>}
            {v.supplier_inv_no && <div>Supplier bill <b>{v.supplier_inv_no}</b></div>}
            {v.vehicle_no && <div>Lorry <b>{v.vehicle_no}</b></div>}
            {v.due_date && <div>Due <b>{date(v.due_date)}</b></div>}
          </div>
        </div>
        {isNote && <p className="mb-3">We have debited your account as detailed below.</p>}
        {v.lines?.length > 0 ? <InvoiceLines v={v} /> : (
        <table className="w-full border-collapse">
          <thead><tr className="border-y border-black text-left"><th className="py-1.5">Particulars</th><th className="w-24">Bill ref</th><th className="w-32 text-right">Debit (₹)</th><th className="w-32 text-right">Credit (₹)</th></tr></thead>
          <tbody>
            {[...debit, ...credit].map((e: any) => (
              <tr key={e.id} className="align-top">
                <td className="py-1.5">{e.ledger}</td>
                <td>{e.bill_ref_kind ? `${e.bill_ref_kind === 'agst' ? 'Agst' : e.bill_ref_kind === 'new' ? 'New' : ''} ${e.bill_ref_no ?? ''}` : ''}</td>
                <td className="text-right tabular-nums">{Number(e.amount) > 0 ? num(e.amount, 2) : ''}</td>
                <td className="text-right tabular-nums">{Number(e.amount) < 0 ? num(-e.amount, 2) : ''}</td>
              </tr>
            ))}
            {v.moves?.length > 0 && v.moves.map((m: any) => (
              <tr key={`m${m.id}`} className="text-neutral-600"><td className="py-1 pl-4" colSpan={4}>{m.item} · {m.godown} · {m.direction > 0 ? 'in' : 'out'} {num(m.bags, 2)} bags / {num(m.kg)} kg</td></tr>
            ))}
          </tbody>
          <tfoot><tr className="border-y border-black font-semibold"><td className="py-1.5">Total</td><td /><td className="text-right tabular-nums">{num(total, 2)}</td><td className="text-right tabular-nums">{num(total, 2)}</td></tr></tfoot>
        </table>)}
        <p className="mt-3"><span className="text-neutral-500">Amount in words: </span><b>{inWords(total)}</b></p>
        {v.narration && <p className="mt-2"><span className="text-neutral-500">Narration: </span>{v.narration}</p>}
        <div className="mt-16 flex justify-between">
          <div className="text-neutral-500">{v.via === 'agent' ? 'Prepared with Kynetropo Agent, confirmed by the owner' : ''}</div>
          <div className="text-center"><div className="mb-10">For {c?.name}</div><div className="border-t border-black px-6 pt-1">Authorised Signatory</div></div>
        </div>
        <p className="mt-6 text-center text-[11px] text-neutral-500">{inr(total, 2)} · {v.type} {v.voucher_no}</p>
      </div>
    </div>
  )
}

/** Tax invoice body: items with HSN, bags, kg, rate, then the tax split from the voucher's own entries. */
function InvoiceLines({ v }: { v: any }) {
  const lines: any[] = v.lines
  const sum = (k: string) => lines.reduce((s, l) => s + Number(l[k]), 0)
  const taxRow = (name: string) => v.entries.find((e: any) => e.ledger === name)
  const round = taxRow('Round Off')
  const total = Number(v.entries.find((e: any) => e.ledger_id === v.party_ledger_id)?.amount ?? 0)
  return (
    <table className="w-full border-collapse">
      <thead><tr className="border-y border-black text-left"><th className="py-1.5">Item</th><th>HSN</th><th className="text-right">Bags</th><th className="text-right">Kg</th><th className="text-right">Rate/kg</th><th className="text-right">GST %</th><th className="text-right">Taxable (₹)</th></tr></thead>
      <tbody>
        {lines.map((l) => (
          <tr key={l.id}><td className="py-1.5">{l.item}</td><td>{l.hsn ?? ''}</td><td className="text-right tabular-nums">{num(l.bags, l.bags % 1 ? 2 : 0)}</td><td className="text-right tabular-nums">{num(l.kg)}</td>
            <td className="text-right tabular-nums">{num(l.rate_per_kg, 2)}</td><td className="text-right tabular-nums">{Number(l.gst_rate)}</td><td className="text-right tabular-nums">{num(l.taxable, 2)}</td></tr>
        ))}
      </tbody>
      <tfoot>
        <tr className="border-t border-black"><td className="py-1" colSpan={2}>Total</td><td className="text-right tabular-nums">{num(sum('bags'), 2)}</td><td className="text-right tabular-nums">{num(sum('kg'))}</td><td colSpan={2} /><td className="text-right tabular-nums">{num(sum('taxable'), 2)}</td></tr>
        {sum('cgst') > 0 && <tr><td colSpan={6} className="text-right">CGST</td><td className="text-right tabular-nums">{num(sum('cgst'), 2)}</td></tr>}
        {sum('sgst') > 0 && <tr><td colSpan={6} className="text-right">SGST</td><td className="text-right tabular-nums">{num(sum('sgst'), 2)}</td></tr>}
        {sum('igst') > 0 && <tr><td colSpan={6} className="text-right">IGST</td><td className="text-right tabular-nums">{num(sum('igst'), 2)}</td></tr>}
        {round && <tr><td colSpan={6} className="text-right">Round off</td><td className="text-right tabular-nums">{num(-Number(round.amount), 2)}</td></tr>}
        <tr className="border-y border-black font-semibold"><td colSpan={6} className="py-1.5 text-right">Invoice total</td><td className="text-right tabular-nums">{num(total, 2)}</td></tr>
      </tfoot>
    </table>
  )
}
