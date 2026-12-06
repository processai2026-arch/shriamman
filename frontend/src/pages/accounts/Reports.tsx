import { Fragment, useState } from 'react'
import { Link } from 'react-router-dom'
import { FileSpreadsheet, Printer } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { date, inr, num } from '@/lib/format'
import { Page, PageHeader, Section, Stat, Table, td, tdNum } from '@/components/page'
import { Button } from '@/components/ui/button'
import { cn } from '@/lib/utils'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const fyOf = (d = new Date()) => { const y = d.getMonth() >= 3 ? d.getFullYear() : d.getFullYear() - 1; return `${y}-${String((y + 1) % 100).padStart(2, '0')}` }
const fyStart = () => `${fyOf().slice(0, 4)}-04-01`

type Tab = 'tb' | 'out' | 'purchase' | 'sales' | 'gst' | 'tds' | 'stock'
const TABS: { k: Tab; label: string }[] = [
  { k: 'tb', label: 'Trial Balance' }, { k: 'out', label: 'Outstandings' }, { k: 'purchase', label: 'Purchase Register' }, { k: 'sales', label: 'Sales Register' },
  { k: 'gst', label: 'GST returns' }, { k: 'tds', label: 'TDS 194Q' }, { k: 'stock', label: 'Stock movement' },
]

/** Plain rows to a CSV file (UTF-8 with BOM so Excel shows ₹ and Tamil names correctly). */
function saveCsv(name: string, head: string[], rows: (string | number | null)[][]) {
  // Text starting with = + - @ would run as a formula in Excel: prefix it with ' (numbers stay numbers).
  const esc = (v: string | number | null) => {
    let s = v === null || v === undefined ? '' : String(v)
    if (typeof v === 'string' && /^[=+\-@\t\r]/.test(s) && isNaN(Number(s))) s = `'${s}`
    return /[",\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s
  }
  const blob = new Blob(['﻿' + [head, ...rows].map((r) => r.map(esc).join(',')).join('\r\n')], { type: 'text/csv;charset=utf-8' })
  const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name; document.body.appendChild(a); a.click(); a.remove()
  setTimeout(() => URL.revokeObjectURL(a.href), 2000)
}

const DateInput = ({ v, set }: { v: string; set: (s: string) => void }) => <input type="date" className="h-9 rounded-md border bg-field px-2 text-sm" value={v} onChange={(e) => set(e.target.value)} />

function TrialBalance({ to }: { to: string }) {
  const r = useApi<any>(`/reports/trial-balance?to=${to}`)
  const d = r.data
  const exportCsv = () => d && saveCsv(`trial-balance-${to}.csv`, ['Group', 'Ledger', 'Debit', 'Credit'],
    d.groups.flatMap((g: any) => [[g.group, '', g.dr, g.cr], ...g.ledgers.map((l: any) => [g.group, l.name, l.dr || '', l.cr || ''])]).concat([['Grand Total', '', d.total_dr, d.total_cr]]))
  return (
    <>
      {d && <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat label="Total Debit" value={inr(d.total_dr)} />
        <Stat label="Total Credit" value={inr(d.total_cr)} />
        <Stat label="Difference" value={inr(d.difference)} tone={d.difference === 0 ? 'good' : 'bad'} hint={d.difference === 0 ? 'Books tally' : 'Check the vouchers'} />
        <Stat label={d.result >= 0 ? 'Profit (with closing stock)' : 'Loss (with closing stock)'} value={inr(Math.abs(d.result))} hint={`Closing stock ${inr(d.closing_stock)}`} tone={d.result >= 0 ? 'good' : 'warn'} />
      </div>}
      <Section title={`Trial Balance as on ${date(to)}`} flush actions={<Button size="sm" variant="outline" onClick={exportCsv} disabled={!d}><FileSpreadsheet className="h-4 w-4" />Excel</Button>}>
        <Table head={['Particulars', 'Debit', 'Credit']} empty={!r.loading && !d?.groups.length}>
          {d?.groups.map((g: any) => (
            <Fragment key={g.group}>
              <tr className="bg-muted/30 font-medium"><td className={td}>{g.group}</td><td className={tdNum}>{g.dr ? inr(g.dr, 2) : ''}</td><td className={tdNum}>{g.cr ? inr(g.cr, 2) : ''}</td></tr>
              {g.ledgers.map((l: any) => (
                <tr key={l.id} className="hover:bg-muted/20">
                  <td className={cn(td, 'pl-8')}><Link to={`/ledgers/${l.id}`} className="hover:text-primary hover:underline">{l.name}</Link>{l.sub_group && <span className="ml-2 text-xs text-muted-foreground">{l.sub_group}</span>}</td>
                  <td className={cn(tdNum, 'text-muted-foreground')}>{l.dr ? inr(l.dr, 2) : ''}</td><td className={cn(tdNum, 'text-muted-foreground')}>{l.cr ? inr(l.cr, 2) : ''}</td>
                </tr>
              ))}
            </Fragment>
          ))}
          {d && <tr className="border-t-2 font-semibold"><td className={td}>Grand Total</td><td className={tdNum}>{inr(d.total_dr, 2)}</td><td className={tdNum}>{inr(d.total_cr, 2)}</td></tr>}
        </Table>
      </Section>
    </>
  )
}

function Outstandings() {
  const [kind, setKind] = useState<'receivables' | 'payables'>('receivables')
  const [open, setOpen] = useState<Record<number, boolean>>({})
  const r = useApi<any>(`/reports/outstandings/${kind}`)
  const d = r.data
  const parties: any[] = d?.parties ?? []
  const exportCsv = () => d && saveCsv(`outstandings-${kind}.csv`, ['Party', 'Bill', 'Bill date', 'Due date', 'Pending', 'Age (days)', 'Overdue (days)'],
    parties.flatMap((p) => [...p.bills.map((b: any) => [p.party, b.bill, b.bill_date, b.due_date, b.pending, b.age_days, b.overdue_days]), ...(p.on_account ? [[p.party, 'On Account', '', '', p.on_account, '', '']] : [])]))
  const word = kind === 'receivables' ? 'to receive' : 'to pay'
  return (
    <>
      <div className="flex rounded-md border p-0.5 text-sm w-fit">
        {(['receivables', 'payables'] as const).map((k) => <button key={k} onClick={() => setKind(k)} className={cn('rounded px-3 py-1.5 capitalize', kind === k ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground')}>{k}</button>)}
      </div>
      {d && <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
        <Stat label={`Net ${word}`} value={inr(d.total)} hint={d.buckets.advances ? `After advances of ${inr(Math.abs(d.buckets.advances))}` : undefined} />
        <Stat label="Bills 0-30 days" value={inr(d.buckets['0-30'])} />
        <Stat label="31-60 days" value={inr(d.buckets['31-60'])} />
        <Stat label="61-90 days" value={inr(d.buckets['61-90'])} tone={d.buckets['61-90'] > 0 ? 'warn' : undefined} />
        <Stat label="Over 90 days" value={inr(d.buckets['90+'])} tone={d.buckets['90+'] > 0 ? 'bad' : undefined} />
      </div>}
      <Section title={kind === 'receivables' ? 'Bills receivable (Sundry Debtors)' : 'Bills payable (Sundry Creditors)'} flush actions={<Button size="sm" variant="outline" onClick={exportCsv} disabled={!parties.length}><FileSpreadsheet className="h-4 w-4" />Excel</Button>}>
        <Table head={['Party / bill', 'Bill date', 'Due', 'Pending', 'Overdue']} empty={!r.loading && !parties.length}>
          {parties.map((p) => (
            <Fragment key={p.ledger_id}>
              <tr className="cursor-pointer bg-muted/30 font-medium hover:bg-muted/50" onClick={() => setOpen((o) => ({ ...o, [p.ledger_id]: !o[p.ledger_id] }))}>
                <td className={td}><Link to={`/ledgers/${p.ledger_id}`} onClick={(e) => e.stopPropagation()} className="hover:text-primary hover:underline">{p.party}</Link>
                  <span className="ml-2 text-xs font-normal text-muted-foreground">{p.bills.length} bill{p.bills.length === 1 ? '' : 's'}{p.on_account ? ' + on account' : ''}</span></td>
                <td className={td} /><td className={td} />
                <td className={cn(tdNum, p.balance < 0 && 'text-emerald-700')}>{inr(p.balance, 2)}</td>
                <td className={cn(tdNum, p.overdue > 0 ? 'text-red-700' : 'text-muted-foreground')}>{p.overdue > 0 ? inr(p.overdue) : '-'}</td>
              </tr>
              {(open[p.ledger_id] ?? parties.length <= 6) && <>
                {p.bills.map((b: any) => (
                  <tr key={b.bill} className="text-muted-foreground">
                    <td className={cn(td, 'pl-8')}>{b.bill}</td><td className={td}>{b.bill_date ? date(b.bill_date) : 'Advance'}</td><td className={td}>{b.due_date ? date(b.due_date) : '-'}</td>
                    <td className={cn(tdNum, b.pending < 0 && 'text-emerald-700')}>{inr(b.pending, 2)}</td>
                    <td className={cn(tdNum, b.overdue_days ? 'text-red-700' : '')}>{b.overdue_days ? `${b.overdue_days} days` : '-'}</td>
                  </tr>
                ))}
                {p.on_account !== 0 && <tr className="text-muted-foreground"><td className={cn(td, 'pl-8 italic')}>On Account</td><td className={td} /><td className={td} /><td className={tdNum}>{inr(p.on_account, 2)}</td><td className={td} /></tr>}
              </>}
            </Fragment>
          ))}
        </Table>
      </Section>
    </>
  )
}

function Register({ kind, from, to }: { kind: 'purchase' | 'sales'; from: string; to: string }) {
  const r = useApi<any[]>(`/reports/register/${kind}?from=${from}&to=${to}`)
  const rows = r.data ?? []
  const sum = (k: string) => rows.reduce((s, x) => s + Number(x[k]), 0)
  const title = kind === 'purchase' ? 'Purchase Register' : 'Sales Register'
  const exportCsv = () => saveCsv(`${kind}-register-${from}-to-${to}.csv`, ['Date', 'Vch Type', 'Vch No', kind === 'purchase' ? 'Supplier Inv No' : 'Vehicle No', 'Party', 'GSTIN', 'Qty (kg)', 'Taxable', 'GST', 'Total'],
    rows.map((x) => [x.voucher_date, x.voucher_type, x.voucher_no, kind === 'purchase' ? x.supplier_inv_no : x.vehicle_no, x.party, x.gstin, Number(x.kg), Number(x.taxable), Number(x.gst), Number(x.total)]))
  return (
    <>
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat label="Bills" value={rows.length} />
        <Stat label="Quantity" value={`${num(sum('kg') / 1000, 2)} t`} />
        <Stat label="Taxable value" value={inr(sum('taxable'))} />
        <Stat label="GST" value={inr(sum('gst'))} />
      </div>
      <Section title={title} flush actions={<Button size="sm" variant="outline" onClick={exportCsv} disabled={!rows.length}><FileSpreadsheet className="h-4 w-4" />Excel</Button>}>
        <Table head={['Date', 'Voucher', kind === 'purchase' ? 'Supplier inv.' : 'Vehicle', 'Party', 'Qty', 'Taxable', 'GST', 'Total']} empty={!r.loading && !rows.length}>
          {rows.map((x) => (
            <tr key={x.id} className="hover:bg-muted/30">
              <td className={cn(td, 'whitespace-nowrap')}>{date(x.voucher_date)}</td>
              <td className={cn(td, 'whitespace-nowrap')}><Link className="hover:text-primary hover:underline" to={`/vouchers/${x.id}/print`}>{x.voucher_type} {x.voucher_no}</Link></td>
              <td className={td}>{(kind === 'purchase' ? x.supplier_inv_no : x.vehicle_no) ?? '-'}</td>
              <td className={td}>{x.party}{x.gstin && <div className="text-xs text-muted-foreground">{x.gstin}</div>}</td>
              <td className={tdNum}>{Number(x.kg) ? `${num(x.kg)} kg` : '-'}</td>
              <td className={tdNum}>{inr(x.taxable, 2)}</td><td className={tdNum}>{inr(x.gst, 2)}</td><td className={cn(tdNum, 'font-medium')}>{inr(x.total, 2)}</td>
            </tr>
          ))}
          {rows.length > 0 && <tr className="border-t-2 font-semibold"><td className={td} colSpan={4}>Total</td><td className={tdNum}>{num(sum('kg'))} kg</td><td className={tdNum}>{inr(sum('taxable'), 2)}</td><td className={tdNum}>{inr(sum('gst'), 2)}</td><td className={tdNum}>{inr(sum('total'), 2)}</td></tr>}
        </Table>
      </Section>
    </>
  )
}

const monthKey = (d = new Date()) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
const monthRange = (m: string) => { const [y, mo] = m.split('-').map(Number); return [`${m}-01`, iso(new Date(y, mo, 0))] }

/** GSTR-1 sections and the GSTR-3B summary for a month, ready to copy into the GST portal or offline tool. */
function GstReturns({ month }: { month: string }) {
  const [from, to] = monthRange(month)
  const g1 = useApi<any>(`/reports/gstr1?from=${from}&to=${to}`)
  const g3 = useApi<any>(`/reports/gstr3b?from=${from}&to=${to}`)
  const d = g1.data, b = g3.data
  const taxCells = (r: any) => <><td className={tdNum}>{inr(r.taxable, 2)}</td><td className={tdNum}>{r.igst ? inr(r.igst, 2) : '-'}</td><td className={tdNum}>{r.cgst ? inr(r.cgst, 2) : '-'}</td><td className={tdNum}>{r.sgst ? inr(r.sgst, 2) : '-'}</td></>
  const csvBtn = (name: string, head: string[], rows: any[][]) => <Button size="sm" variant="outline" onClick={() => saveCsv(`${name}-${month}.csv`, head, rows)} disabled={!rows.length}><FileSpreadsheet className="h-4 w-4" />Excel</Button>
  return (
    <>
      {b && <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat label="Taxable outward" value={inr(b.outward_taxable.taxable)} hint={`Nil / exempt ${inr(b.outward_nil_exempt)}`} />
        <Stat label="Output tax" value={inr(b.outward_taxable.igst + b.outward_taxable.cgst + b.outward_taxable.sgst)} />
        <Stat label="Input tax credit" value={inr(b.itc.igst + b.itc.cgst + b.itc.sgst)} />
        <Stat label="Tax to pay (cash)" value={inr(b.total_payable)} tone={b.total_payable > 0 ? 'warn' : 'good'} hint="Before interest and late fee" />
      </div>}
      {d?.warnings?.length > 0 && <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{d.warnings.map((w: string) => <div key={w}>{w}</div>)}</div>}
      {b && <Section title="GSTR-3B summary">
        <Table head={['Section', 'Taxable value', 'IGST', 'CGST', 'SGST']}>
          <tr><td className={td}>3.1(a) Outward taxable supplies</td>{taxCells(b.outward_taxable)}</tr>
          <tr><td className={td}>3.1(c) Nil rated and exempted outward</td><td className={tdNum}>{inr(b.outward_nil_exempt, 2)}</td><td className={tdNum}>-</td><td className={tdNum}>-</td><td className={tdNum}>-</td></tr>
          <tr><td className={td}>4(A)(5) Input tax credit (all other ITC)</td><td className={tdNum} />{(['igst', 'cgst', 'sgst'] as const).map((t) => <td key={t} className={tdNum}>{b.itc[t] ? inr(b.itc[t], 2) : '-'}</td>)}</tr>
          <tr><td className={td}>5 Exempt / nil inward (intra-state | inter-state)</td><td className={tdNum}>{inr(b.inward_exempt.intra, 2)} | {inr(b.inward_exempt.inter, 2)}</td><td className={tdNum} /><td className={tdNum} /><td className={tdNum} /></tr>
          <tr className="font-semibold"><td className={td}>6.1 Tax payable in cash</td><td className={tdNum}>{inr(b.total_payable, 2)}</td>{(['igst', 'cgst', 'sgst'] as const).map((t) => <td key={t} className={tdNum}>{inr(b.tax_payable[t], 2)}</td>)}</tr>
        </Table>
      </Section>}
      {d && <>
        <Section title={`GSTR-1 · B2B invoices (${d.b2b.length})`} flush actions={csvBtn('gstr1-b2b', ['GSTIN', 'Receiver', 'Invoice No', 'Invoice date', 'Invoice value', 'Place of supply', 'Rate', 'Taxable value', 'IGST', 'CGST', 'SGST'],
          d.b2b.map((r: any) => [r.gstin, r.party, r.invoice_no, r.invoice_date, r.invoice_value, r.pos, r.rate, r.taxable, r.igst, r.cgst, r.sgst]))}>
          <Table head={['GSTIN / receiver', 'Invoice', 'Place of supply', 'Rate', 'Taxable', 'IGST', 'CGST', 'SGST']} empty={!d.b2b.length}>
            {d.b2b.map((r: any, i: number) => <tr key={i}><td className={td}><div className="font-mono text-xs">{r.gstin}</div><div className="text-xs text-muted-foreground">{r.party}</div></td>
              <td className={cn(td, 'whitespace-nowrap')}>{r.invoice_no} · {date(r.invoice_date)}</td><td className={td}>{r.pos}</td><td className={tdNum}>{r.rate}%</td>{taxCells(r)}</tr>)}
          </Table>
        </Section>
        <Section title="GSTR-1 · B2C small (B2CS)" flush actions={csvBtn('gstr1-b2cs', ['Type', 'Place of supply', 'Rate', 'Taxable value', 'IGST', 'CGST', 'SGST'], d.b2cs.map((r: any) => [r.type, r.pos, r.rate, r.taxable, r.igst, r.cgst, r.sgst]))}>
          <Table head={['Place of supply', 'Type', 'Rate', 'Taxable', 'IGST', 'CGST', 'SGST']} empty={!d.b2cs.length}>
            {d.b2cs.map((r: any, i: number) => <tr key={i}><td className={td}>{r.pos}</td><td className={td}>{r.type}</td><td className={tdNum}>{r.rate}%</td>{taxCells(r)}</tr>)}
          </Table>
        </Section>
        <Section title="GSTR-1 · HSN summary" flush actions={csvBtn('gstr1-hsn', ['HSN', 'UQC', 'Total quantity', 'Rate', 'Taxable value', 'IGST', 'CGST', 'SGST'], d.hsn.map((r: any) => [r.hsn, r.uqc, r.qty, r.rate, r.taxable, r.igst, r.cgst, r.sgst]))}>
          <Table head={['HSN', 'Quantity', 'Rate', 'Taxable', 'IGST', 'CGST', 'SGST']} empty={!d.hsn.length}>
            {d.hsn.map((r: any, i: number) => <tr key={i}><td className={cn(td, r.hsn === 'NO HSN' && 'text-amber-700')}>{r.hsn}</td><td className={tdNum}>{r.qty ? `${num(r.qty)} kg` : '-'}</td><td className={tdNum}>{r.rate}%</td>{taxCells(r)}</tr>)}
          </Table>
        </Section>
        <Section title="GSTR-1 · Nil rated, exempted and documents issued">
          <div className="grid gap-4 md:grid-cols-2">
            <Table head={['Nil rated supplies', 'Value']}>
              <tr><td className={td}>Intra-state to registered</td><td className={tdNum}>{inr(d.nil.intra_b2b, 2)}</td></tr>
              <tr><td className={td}>Intra-state to unregistered</td><td className={tdNum}>{inr(d.nil.intra_b2c, 2)}</td></tr>
              <tr><td className={td}>Inter-state to registered</td><td className={tdNum}>{inr(d.nil.inter_b2b, 2)}</td></tr>
              <tr><td className={td}>Inter-state to unregistered</td><td className={tdNum}>{inr(d.nil.inter_b2c, 2)}</td></tr>
            </Table>
            <Table head={['Invoices issued', '']}>
              <tr><td className={td}>Serial from - to</td><td className={tdNum}>{d.docs.total ? `${d.docs.first_no ?? '-'} - ${d.docs.last_no ?? '-'}` : '-'}</td></tr>
              <tr><td className={td}>Total</td><td className={tdNum}>{d.docs.total}</td></tr>
              <tr><td className={td}>Cancelled</td><td className={tdNum}>{d.docs.cancelled}</td></tr>
              <tr><td className={td}>Net issued</td><td className={tdNum}>{d.docs.total - d.docs.cancelled}</td></tr>
            </Table>
          </div>
        </Section>
      </>}
    </>
  )
}

function Tds({ fy }: { fy: string }) {
  const r = useApi<any>(`/reports/tds-194q?fy=${fy}`)
  const d = r.data
  const rows: any[] = d?.rows ?? []
  const short = rows.reduce((s, x) => s + Math.max(0, x.short), 0)
  const exportCsv = () => saveCsv(`tds-194q-${fy}.csv`, ['PAN', 'Parties', 'Purchases', 'Above threshold', 'TDS due', 'TDS deducted', 'Short'],
    rows.map((x) => [x.pan, x.parties, x.purchases, x.above_threshold, x.tds_due, x.tds_deducted, x.short]))
  return (
    <>
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat label="Threshold per PAN" value={d ? inr(d.threshold) : '-'} hint={d ? `${d.rate_pct}% above it` : undefined} />
        <Stat label="Suppliers above threshold" value={rows.filter((x) => x.above_threshold > 0).length} />
        <Stat label="TDS deducted" value={inr(rows.reduce((s, x) => s + x.tds_deducted, 0))} />
        <Stat label="Short deducted" value={inr(short)} tone={short > 0 ? 'bad' : 'good'} hint={short > 0 ? 'Book a TDS journal for the gap' : 'All deducted'} />
      </div>
      <Section title={`TDS 194Q · FY ${fy}`} flush actions={<Button size="sm" variant="outline" onClick={exportCsv} disabled={!rows.length}><FileSpreadsheet className="h-4 w-4" />Excel</Button>}>
        <Table head={['Supplier', 'PAN', 'Purchases', 'Above threshold', 'TDS due', 'Deducted', 'Short']} empty={!r.loading && !rows.length}>
          {rows.map((x, i) => (
            <tr key={i} className="hover:bg-muted/30">
              <td className={td}>{x.parties}</td>
              <td className={cn(td, 'font-mono text-xs')}>{x.pan ?? <span className="font-sans text-amber-700">PAN missing</span>}</td>
              <td className={tdNum}>{inr(x.purchases)}</td><td className={tdNum}>{x.above_threshold ? inr(x.above_threshold) : '-'}</td>
              <td className={tdNum}>{inr(x.tds_due)}</td><td className={tdNum}>{inr(x.tds_deducted)}</td>
              <td className={cn(tdNum, x.short > 0 ? 'font-semibold text-red-700' : 'text-muted-foreground')}>{x.short ? inr(x.short) : '-'}</td>
            </tr>
          ))}
        </Table>
      </Section>
    </>
  )
}

function StockMovement({ from, to }: { from: string; to: string }) {
  const r = useApi<any[]>(`/reports/stock-movement?from=${from}&to=${to}`)
  const rows = r.data ?? []
  const exportCsv = () => saveCsv(`stock-movement-${from}-to-${to}.csv`, ['Item', 'Opening kg', 'Opening value', 'Inward kg', 'Inward value', 'Outward kg', 'Outward value', 'Closing kg', 'Closing value'],
    rows.map((x) => [x.name, x.opening_kg, x.opening_value, x.in_kg, x.in_value, x.out_kg, x.out_value, x.closing_kg, x.closing_value]))
  const cell = (k: string, v: string) => <td className={tdNum}><div>{Number(k) ? `${num(k)} kg` : '-'}</div>{Number(v) ? <div className="text-xs text-muted-foreground">{inr(v)}</div> : null}</td>
  return (
    <Section title={`Stock movement · ${date(from)} to ${date(to)}`} flush actions={<Button size="sm" variant="outline" onClick={exportCsv} disabled={!rows.length}><FileSpreadsheet className="h-4 w-4" />Excel</Button>}>
      <Table head={['Item', 'Opening', 'Inward', 'Outward', 'Closing']} empty={!r.loading && !rows.length}>
        {rows.map((x) => (
          <tr key={x.id} className="hover:bg-muted/30">
            <td className={td}>{x.name}<div className="text-xs capitalize text-muted-foreground">{x.kind}</div></td>
            {cell(x.opening_kg, x.opening_value)}{cell(x.in_kg, x.in_value)}{cell(x.out_kg, x.out_value)}{cell(x.closing_kg, x.closing_value)}
          </tr>
        ))}
        {rows.length > 0 && <tr className="border-t-2 font-semibold"><td className={td}>Total value</td>
          {(['opening_value', 'in_value', 'out_value', 'closing_value'] as const).map((k) => <td key={k} className={tdNum}>{inr(rows.reduce((s, x) => s + Number(x[k]), 0))}</td>)}</tr>}
      </Table>
    </Section>
  )
}

export default function Reports() {
  const [tab, setTab] = useState<Tab>('tb')
  const [from, setFrom] = useState(fyStart())
  const [to, setTo] = useState(iso(new Date()))
  const [fy, setFy] = useState(fyOf())
  const [month, setMonth] = useState(monthKey())
  const fys = [0, 1, 2].map((n) => fyOf(new Date(new Date().getFullYear() - n, new Date().getMonth(), 1)))
  return (
    <Page>
      <PageHeader title="Reports" sub="Tally-style reports from the same books. Every report exports to Excel."
        ask="Summarise this year's purchases, sales and TDS for me"
        actions={<Button size="sm" variant="outline" onClick={() => window.print()}><Printer className="h-4 w-4" />Print</Button>} />
      <div className="flex flex-wrap items-center gap-3">
        <div className="flex flex-wrap rounded-md border p-0.5 text-sm">
          {TABS.map((t) => <button key={t.k} onClick={() => setTab(t.k)} className={cn('rounded px-3 py-1.5', tab === t.k ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground')}>{t.label}</button>)}
        </div>
        <div className="flex flex-wrap items-center gap-2 text-sm">
          {tab === 'gst' ? <>
            <span className="text-muted-foreground">Return period</span>
            <input type="month" className="h-9 rounded-md border bg-field px-2" value={month} onChange={(e) => e.target.value && setMonth(e.target.value)} aria-label="Return month" />
          </> : tab === 'tds' ? <>
            <span className="text-muted-foreground">Financial year</span>
            <select className="h-9 rounded-md border bg-field px-2" value={fy} onChange={(e) => setFy(e.target.value)}>{fys.map((f) => <option key={f}>{f}</option>)}</select>
          </> : <>
            {tab !== 'tb' && tab !== 'out' && <><span className="text-muted-foreground">From</span><DateInput v={from} set={setFrom} /></>}
            {tab !== 'out' && <><span className="text-muted-foreground">{tab === 'tb' ? 'As on' : 'to'}</span><DateInput v={to} set={setTo} /></>}
          </>}
        </div>
      </div>
      {tab === 'tb' && <TrialBalance to={to} />}
      {tab === 'out' && <Outstandings />}
      {(tab === 'purchase' || tab === 'sales') && <Register kind={tab} from={from} to={to} />}
      {tab === 'gst' && <GstReturns month={month} />}
      {tab === 'tds' && <Tds fy={fy} />}
      {tab === 'stock' && <StockMovement from={from} to={to} />}
    </Page>
  )
}
