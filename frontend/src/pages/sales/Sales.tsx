import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { Plus, Printer } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, inr, num } from '@/lib/format'
import { Page, PageHeader, Section, Pill, Table, td, tdNum, Loadable } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const fyStart = () => { const n = new Date(); return iso(new Date(n.getMonth() >= 3 ? n.getFullYear() : n.getFullYear() - 1, 3, 1)) }

function Receive({ due, onClose, onSaved }: { due: any; onClose: () => void; onSaved: () => void }) {
  const banks = useApi<any[]>('/masters/ledgers?group=Bank%20Accounts')
  const [f, setF] = useState<Record<string, string>>({ amount: String(Number(due.pending)), date: iso(new Date()) })
  const [busy, setBusy] = useState(false)
  const save = async () => {
    setBusy(true)
    try {
      await api('/vouchers/receipt', { body: { party_ledger_id: due.ledger_id, bank_ledger_id: Number(f.bank), amount: Number(f.amount), date: f.date, agst_ref: due.bill, narration: f.narration || null } })
      toast.success('Receipt saved'); onSaved(); onClose()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-w-md">
        <DialogHeader><DialogTitle>Receipt from {due.party}</DialogTitle></DialogHeader>
        <p className="text-sm text-muted-foreground">Against invoice {due.bill} · pending {inr(due.pending, 2)}</p>
        <div className="space-y-3">
          <div className="space-y-1.5"><Label>Into bank</Label>
            <select className="flex h-10 w-full rounded-md border bg-field px-3 text-sm" value={f.bank ?? ''} onChange={(e) => setF({ ...f, bank: e.target.value })}>
              <option value="">Choose…</option>{(banks.data ?? []).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select></div>
          <div className="grid grid-cols-2 gap-3">
            <div className="space-y-1.5"><Label>Amount (₹)</Label><Input inputMode="decimal" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} /></div>
            <div className="space-y-1.5"><Label>Date</Label><Input type="date" value={f.date} onChange={(e) => setF({ ...f, date: e.target.value })} /></div>
          </div>
          <div className="space-y-1.5"><Label>Narration</Label><Input value={f.narration ?? ''} onChange={(e) => setF({ ...f, narration: e.target.value })} placeholder="NEFT / UTR…" /></div>
        </div>
        <DialogFooter><Button variant="outline" onClick={onClose}>Cancel</Button><Button onClick={save} disabled={busy || !f.bank || !Number(f.amount)}><BusyLabel busy={busy}>Save receipt</BusyLabel></Button></DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export default function Sales() {
  const nav = useNavigate()
  const [tab, setTab] = useState<'invoices' | 'dues'>('invoices')
  const [from, setFrom] = useState(fyStart())
  const [to, setTo] = useState(iso(new Date()))
  const inv = useApi<any[]>(`/sales/invoices?from=${from}&to=${to}`)
  const dues = useApi<any[]>('/sales/dues')
  const [receive, setReceive] = useState<any | null>(null)
  const totalDue = (dues.data ?? []).reduce((s, d) => s + Number(d.pending), 0)
  return (
    <Page>
      <PageHeader title="Sales" sub="GST invoices for dal and by-products. Stock leaves the FG store at cost; the buyer's bill stays open until it is received."
        ask="Which buyers owe us money and how old are the bills?"
        actions={<Button size="sm" onClick={() => nav('/sales/new')}><Plus className="h-4 w-4" />New invoice <kbd className="ml-1 rounded bg-white/20 px-1 text-[10px]">F8</kbd></Button>} />
      <div className="flex flex-wrap items-center gap-1">
        {(['invoices', 'dues'] as const).map((k) => (
          <button key={k} onClick={() => setTab(k)} className={cn('rounded-lg px-3 py-1.5 text-sm text-muted-foreground hover:bg-muted', tab === k && 'bg-secondary font-medium text-secondary-foreground')}>
            {k === 'invoices' ? 'Invoices' : `Dues${dues.data ? ` · ${inr(totalDue)}` : ''}`}
          </button>
        ))}
        {tab === 'invoices' && <div className="ml-auto flex items-center gap-2 text-sm">
          <input type="date" className="h-9 rounded-md border bg-field px-2" value={from} onChange={(e) => setFrom(e.target.value)} /><span className="text-muted-foreground">to</span>
          <input type="date" className="h-9 rounded-md border bg-field px-2" value={to} onChange={(e) => setTo(e.target.value)} />
        </div>}
      </div>
      {tab === 'invoices' ? (
        <Loadable loading={inv.loading && !inv.data} error={inv.error}>{() => (
          <Section flush>
            <Table head={['Date', 'Invoice', 'Party', 'Kg', 'Taxable', 'GST', 'Total', 'Due', 'Status', '']} empty={!inv.data!.length}>
              {inv.data!.map((r) => (
                <tr key={r.id} className="hover:bg-muted/40">
                  <td className={cn(td, 'whitespace-nowrap')}>{date(r.voucher_date)}</td><td className={cn(td, 'font-semibold')}>{r.voucher_no}</td>
                  <td className={td}>{r.party}{r.vehicle_no && <div className="text-xs text-muted-foreground">{r.vehicle_no}</div>}</td>
                  <td className={tdNum}>{num(r.kg)}</td><td className={tdNum}>{inr(r.taxable, 2)}</td><td className={tdNum}>{inr(r.tax, 2)}</td><td className={tdNum}>{inr(r.total, 2)}</td>
                  <td className={cn(td, 'whitespace-nowrap')}>{date(r.due_date)}</td><td className={td}><Pill s={r.status} /></td>
                  <td className={td}><button className="rounded p-1.5 text-muted-foreground hover:bg-muted" title="Print invoice" onClick={() => window.open(`/vouchers/${r.id}/print`, '_blank')}><Printer className="h-4 w-4" /></button></td>
                </tr>
              ))}
            </Table>
          </Section>
        )}</Loadable>
      ) : (
        <Loadable loading={dues.loading && !dues.data} error={dues.error}>{() => (
          <Section flush>
            <Table head={['Party', 'Invoice', 'Bill date', 'Due date', 'Overdue', 'Pending', '']} empty={!dues.data!.length}>
              {dues.data!.map((d, i) => (
                <tr key={i} className="hover:bg-muted/40">
                  <td className={cn(td, 'font-medium')}>{d.party}</td><td className={td}>{d.bill}</td><td className={td}>{date(d.bill_date)}</td><td className={td}>{date(d.due_date)}</td>
                  <td className={tdNum}>{d.days_overdue ? <span className={cn(d.days_overdue > 30 ? 'text-destructive' : 'text-warning', 'font-medium')}>{d.days_overdue} days</span> : '-'}</td>
                  <td className={tdNum}>{inr(d.pending, 2)}</td>
                  <td className={td}>{Number(d.pending) > 0 && <Button size="sm" variant="outline" className="h-8" onClick={() => setReceive(d)}>Receive</Button>}</td>
                </tr>
              ))}
            </Table>
          </Section>
        )}</Loadable>
      )}
      {receive && <Receive due={receive} onClose={() => setReceive(null)} onSaved={() => { dues.reload(); inv.reload() }} />}
    </Page>
  )
}
