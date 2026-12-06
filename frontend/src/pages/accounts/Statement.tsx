import { useState } from 'react'
import { useParams } from 'react-router-dom'
import { toast } from 'sonner'
import { IndianRupee } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, drCr, inr } from '@/lib/format'
import { Page, PageHeader, Stat, Section, Table, td, tdNum, Loadable } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'

export default function Statement() {
  const { id } = useParams()
  const q = useApi<any>(`/ledgers/${id}/statement`)
  const banks = useApi<any[]>('/masters/ledgers?group=Bank%20Accounts')
  const [pay, setPay] = useState(false)
  const [f, setF] = useState<Record<string, string>>({ date: new Date().toISOString().slice(0, 10) })
  const [busy, setBusy] = useState(false)
  const submit = async () => {
    setBusy(true)
    try {
      await api('/vouchers/payment', { body: { party_ledger_id: Number(id), bank_ledger_id: Number(f.bank), amount: Number(f.amount), date: f.date, agst_ref: f.agst_ref || null, narration: f.narration || null } })
      toast.success('Payment saved'); setPay(false); setF({ date: f.date }); q.reload()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const s = q.data
      return (
        <Page>
          <PageHeader back="/ledgers" title={s.ledger.name} sub={`${s.ledger.group_name}${s.ledger.gstin ? ' · GSTIN ' + s.ledger.gstin : ''}`} ask={`${s.ledger.name} ledger balance and pending bills`}
            actions={<Button size="sm" onClick={() => setPay(true)}><IndianRupee className="h-4 w-4" />Payment <kbd className="ml-1 rounded bg-white/20 px-1 text-[10px]">F5</kbd></Button>} />
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-3">
            <Stat label="Opening" value={drCr(s.opening)} />
            <Stat label="Closing" value={drCr(s.closing)} tone={Number(s.closing) < 0 ? 'warn' : undefined} hint={Number(s.closing) < 0 ? 'We owe them' : Number(s.closing) > 0 ? 'They owe us' : 'Settled'} />
          </div>
          <Section flush>
            <Table head={['Date', 'Type', 'No', 'Narration', 'Bill ref', 'Debit', 'Credit', 'Balance']} empty={!s.rows.length}>
              {s.rows.map((r: any, i: number) => (
                <tr key={i} className="hover:bg-muted/40">
                  <td className={cn(td, 'whitespace-nowrap')}>{date(r.voucher_date)}</td><td className={td}>{r.type}</td><td className={td}>{r.voucher_no}</td>
                  <td className={cn(td, 'max-w-xs truncate text-muted-foreground')}>{r.narration}</td><td className={td}>{r.bill_ref_no ?? ''}</td>
                  <td className={tdNum}>{Number(r.amount) > 0 ? inr(r.amount, 2) : ''}</td><td className={tdNum}>{Number(r.amount) < 0 ? inr(-r.amount, 2) : ''}</td>
                  <td className={tdNum}>{drCr(r.running)}</td>
                </tr>
              ))}
            </Table>
          </Section>
          <Dialog open={pay} onOpenChange={setPay}>
            <DialogContent className="max-w-md">
              <DialogHeader><DialogTitle>Payment to {s.ledger.name}</DialogTitle></DialogHeader>
              <div className="space-y-3">
                <div className="space-y-1.5"><Label>From bank</Label>
                  <select className="flex h-10 w-full rounded-md border bg-field px-3 text-sm" value={f.bank ?? ''} onChange={(e) => setF({ ...f, bank: e.target.value })}>
                    <option value="">Choose…</option>{(banks.data ?? []).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select></div>
                <div className="grid grid-cols-2 gap-3">
                  <div className="space-y-1.5"><Label>Amount (₹)</Label><Input inputMode="decimal" value={f.amount ?? ''} onChange={(e) => setF({ ...f, amount: e.target.value })} /></div>
                  <div className="space-y-1.5"><Label>Date</Label><Input type="date" value={f.date} onChange={(e) => setF({ ...f, date: e.target.value })} /></div>
                </div>
                <div className="space-y-1.5"><Label>Agst Ref (bill no, optional)</Label><Input value={f.agst_ref ?? ''} onChange={(e) => setF({ ...f, agst_ref: e.target.value })} placeholder="On account if empty" /></div>
                <div className="space-y-1.5"><Label>Narration</Label><Input value={f.narration ?? ''} onChange={(e) => setF({ ...f, narration: e.target.value })} placeholder="RTGS UTR…" /></div>
                {f.amount && <p className="text-xs text-muted-foreground">{inr(Number(f.amount), 2)} Dr {s.ledger.name} · Cr bank</p>}
              </div>
              <DialogFooter><Button variant="outline" onClick={() => setPay(false)}>Cancel</Button><Button disabled={busy || !f.bank || !f.amount} onClick={submit}><BusyLabel busy={busy}>Save payment</BusyLabel></Button></DialogFooter>
            </DialogContent>
          </Dialog>
        </Page>
      )
    }}</Loadable>
  )
}
