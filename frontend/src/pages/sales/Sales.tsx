import { useState } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { Plus, Printer, ReceiptIndianRupee, IndianRupee, Wallet, AlarmClock, HandCoins } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, inr, num } from '@/lib/format'
import { Page, PageHeader, Pill, Stat, ErrorBox, Choice, DateRange } from '@/components/page'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { ListTabs } from '@/components/shared/ListTabs'
import { StackedCell } from '@/components/shared/StackedCell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { useClientList } from '@/hooks/useClientList'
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
            <Choice value={f.bank ?? ''} onChange={(v) => setF({ ...f, bank: v })} placeholder="Choose bank…" options={(banks.data ?? []).map((b) => ({ value: b.id, label: b.name }))} /></div>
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
  const { pathname } = useLocation()
  const tab = pathname.startsWith('/sales/dues') ? 'dues' : 'invoices'
  const setTab = (t: 'invoices' | 'dues') => nav(t === 'dues' ? '/sales/dues' : '/sales')
  const [from, setFrom] = useState(fyStart())
  const [to, setTo] = useState(iso(new Date()))
  const inv = useApi<any[]>(`/sales/invoices?from=${from}&to=${to}`)
  const dues = useApi<any[]>('/sales/dues')
  const [receive, setReceive] = useState<any | null>(null)
  const totalDue = (dues.data ?? []).reduce((s, d) => s + Number(d.pending), 0)
  const invList = useClientList(inv.data ?? [], {
    loading: inv.loading && !inv.data,
    search: (r) => [r.voucher_no, r.party, r.vehicle_no],
    filters: { status: (r, v) => r.status === v },
    sort: { date: (r) => r.voucher_date, no: (r) => r.voucher_no, party: (r) => r.party, total: (r) => Number(r.total), due: (r) => r.due_date ?? '' },
    defaultSort: 'date', defaultDir: 'desc', reload: inv.reload,
  })
  const dueList = useClientList(dues.data ?? [], {
    loading: dues.loading && !dues.data,
    search: (d) => [d.party, d.bill],
    filters: { age: (d, v) => (v === 'overdue' ? d.days_overdue > 0 : v === '30' ? d.days_overdue > 30 : !d.days_overdue) },
    sort: { party: (d) => d.party, due: (d) => d.due_date ?? '', overdue: (d) => Number(d.days_overdue ?? 0), pending: (d) => Number(d.pending) },
    defaultSort: 'overdue', defaultDir: 'desc', reload: dues.reload,
  })
  const invCols: Column<any>[] = [
    { key: 'date', label: 'Date', sortKey: 'date', className: 'whitespace-nowrap', render: (r) => date(r.voucher_date) },
    { key: 'no', label: 'Invoice', sortKey: 'no', render: (r) => <span className="font-semibold">{r.voucher_no}</span> },
    { key: 'party', label: 'Party', sortKey: 'party', render: (r) => <StackedCell primary={r.party} secondary={r.vehicle_no || undefined} /> },
    { key: 'kg', label: 'Kg', align: 'right', render: (r) => num(r.kg) },
    { key: 'taxable', label: 'Taxable', align: 'right', render: (r) => inr(r.taxable, 2) },
    { key: 'tax', label: 'GST', align: 'right', render: (r) => inr(r.tax, 2) },
    { key: 'total', label: 'Total', sortKey: 'total', align: 'right', render: (r) => <span className="font-medium">{inr(r.total, 2)}</span> },
    { key: 'due', label: 'Due', sortKey: 'due', className: 'whitespace-nowrap', render: (r) => date(r.due_date) },
    { key: 'status', label: 'Status', render: (r) => <Pill s={r.status} /> },
  ]
  const dueCols: Column<any>[] = [
    { key: 'party', label: 'Party', sortKey: 'party', render: (d) => <span className="font-medium">{d.party}</span> },
    { key: 'bill', label: 'Invoice', render: (d) => <StackedCell primary={d.bill} secondary={`Billed ${date(d.bill_date)}`} /> },
    { key: 'due', label: 'Due date', sortKey: 'due', className: 'whitespace-nowrap', render: (d) => date(d.due_date) },
    { key: 'overdue', label: 'Overdue', sortKey: 'overdue', align: 'right', render: (d) => (d.days_overdue ? <span className={cn(d.days_overdue > 30 ? 'text-destructive' : 'text-warning', 'font-medium')}>{d.days_overdue} days</span> : '—') },
    { key: 'pending', label: 'Pending', sortKey: 'pending', align: 'right', render: (d) => <span className="font-medium">{inr(d.pending, 2)}</span> },
  ]
  return (
    <Page>
      <PageHeader title="Sales" sub="GST invoices for dal and by-products. Stock leaves the FG store at cost; the buyer's bill stays open until it is received."
        ask="Which buyers owe us money and how old are the bills?"
        actions={<Button onClick={() => nav('/sales/new')}><Plus className="h-4 w-4" />New invoice <kbd className="ml-1 rounded bg-white/20 px-1 text-[10px]">F8</kbd></Button>} />
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Invoices in these dates" value={inv.data ? String(inv.data.length) : undefined} icon={ReceiptIndianRupee} />
        <Stat label="Billed" value={inv.data ? inr(inv.data.reduce((s, r) => s + Number(r.total), 0)) : undefined} icon={IndianRupee} tone="good" />
        <Stat label="Buyers owe us" value={dues.data ? inr(totalDue) : undefined} icon={Wallet} tone="warn" />
        <Stat label="Overdue bills" value={dues.data ? String(dues.data.filter((d) => d.days_overdue > 0).length) : undefined} icon={AlarmClock} tone="bad" />
      </div>
      <div>
        <ListTabs ariaLabel="Sales view" value={tab} onValueChange={(v) => setTab(v as 'invoices' | 'dues')}
          tabs={[{ value: 'invoices', label: 'Invoices', count: inv.data?.length }, { value: 'dues', label: 'Dues', count: dues.data?.length }]} />
        {tab === 'invoices' ? (inv.error ? <ErrorBox>{inv.error}</ErrorBox> : (
          <ListShell list={invList} columns={invCols} itemLabel="invoices" searchPlaceholder="Search invoice, party or lorry"
            toolbar={<DateRange from={from} to={to} onChange={(f, t) => { setFrom(f); setTo(t) }} />}
            rowActions={(r) => <DropdownMenuItem onSelect={() => window.open(`/vouchers/${r.id}/print`, '_blank')}><Printer className="h-4 w-4" />Print invoice</DropdownMenuItem>}
            rowHref={(r) => `/vouchers/${r.id}`} rowLabel={(r) => `invoice ${r.voucher_no}`} empty="No invoices in these dates" />
        )) : (dues.error ? <ErrorBox>{dues.error}</ErrorBox> : (
          <ListShell list={dueList} columns={dueCols} itemLabel="bills" searchPlaceholder="Search party or invoice"
            filters={<FilterSelect icon={AlarmClock} value={dueList.filters.age ?? ''} onChange={(v) => dueList.setFilter('age', v)} allLabel="Any age"
              options={[{ value: 'overdue', label: 'Overdue' }, { value: '30', label: 'Over 30 days' }, { value: 'current', label: 'Not yet due' }]} />}
            rowActions={(d) => Number(d.pending) > 0 ? <DropdownMenuItem onSelect={() => setReceive(d)}><HandCoins className="h-4 w-4" />Receive payment</DropdownMenuItem> : null}
            rowLabel={(d) => `bill ${d.bill}`} empty="Nothing is due" />
        ))}
      </div>
      {receive && <Receive due={receive} onClose={() => setReceive(null)} onSaved={() => { dues.reload(); inv.reload() }} />}
    </Page>
  )
}
