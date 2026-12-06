import { useState } from 'react'
import { useParams } from 'react-router-dom'
import { toast } from 'sonner'
import { IndianRupee, BookUser, FolderTree, BadgeIndianRupee, Phone, MapPin, Sparkles, BookOpen, ArrowDownLeft, ArrowUpRight, Scale } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, drCr, inr } from '@/lib/format'
import { Stat, Section, Table, td, tdNum, Loadable, Choice } from '@/components/page'
import { askAI } from '@/components/layout/AppShell'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { DetailStats } from '@/components/shared/DetailStats'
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
        <RecordDetailPage>
          <RecordProfileHeader backTo="/ledgers" backLabel="Ledgers" crumb={s.ledger.name} icon={BookUser}
            eyebrow={s.ledger.group_name} title={s.ledger.name}
            subtitle={s.ledger.gstin ? <span>GSTIN {s.ledger.gstin}</span> : undefined}
            facts={[
              { icon: FolderTree, label: 'Group', value: s.ledger.group_name },
              { icon: BadgeIndianRupee, label: 'GSTIN', value: s.ledger.gstin ?? '' },
              { icon: Phone, label: 'Phone', value: s.ledger.phone ?? '', href: s.ledger.phone ? `tel:${s.ledger.phone}` : undefined },
              { icon: MapPin, label: 'State', value: s.ledger.state_name ?? '' },
            ]}
            actions={<>
              <Button variant="outline" onClick={() => askAI(`${s.ledger.name} ledger balance and pending bills`)}><Sparkles className="h-4 w-4 text-primary" />Ask AI</Button>
              <Button onClick={() => setPay(true)}><IndianRupee className="h-4 w-4" />Payment <kbd className="ml-1 rounded bg-white/20 px-1 text-[10px]">F5</kbd></Button>
            </>} />
          <DetailStats>
            <Stat label="Opening" value={drCr(s.opening)} icon={BookOpen} />
            <Stat label="Debits" value={inr(s.rows.reduce((t: number, r: any) => t + Math.max(0, Number(r.amount)), 0), 2)} icon={ArrowDownLeft} />
            <Stat label="Credits" value={inr(s.rows.reduce((t: number, r: any) => t + Math.max(0, -Number(r.amount)), 0), 2)} icon={ArrowUpRight} />
            <Stat label="Closing" value={drCr(s.closing)} icon={Scale} tone={Number(s.closing) < 0 ? 'warn' : 'good'} hint={Number(s.closing) < 0 ? 'We owe them' : Number(s.closing) > 0 ? 'They owe us' : 'Settled'} />
          </DetailStats>
          <Section title="Statement" flush>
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
                  <Choice value={f.bank ?? ''} onChange={(v) => setF({ ...f, bank: v })} placeholder="Choose bank…" options={(banks.data ?? []).map((b) => ({ value: b.id, label: b.name }))} /></div>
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
        </RecordDetailPage>
      )
    }}</Loadable>
  )
}
