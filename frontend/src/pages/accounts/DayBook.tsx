import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Plus } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, inr, num, words } from '@/lib/format'
import { Page, PageHeader, Section, Pill, Table, td, tdNum, Loadable } from '@/components/page'
import { Button } from '@/components/ui/button'
import { BusyLabel, SectionLoader } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
function fyStart(now = new Date()) { return new Date(now.getMonth() >= 3 ? now.getFullYear() : now.getFullYear() - 1, 3, 1) }
const PRESETS: [string, () => [string, string]][] = [
  ['Today', () => [iso(new Date()), iso(new Date())]],
  ['This month', () => { const n = new Date(); return [iso(new Date(n.getFullYear(), n.getMonth(), 1)), iso(n)] }],
  ['Last month', () => { const n = new Date(); return [iso(new Date(n.getFullYear(), n.getMonth() - 1, 1)), iso(new Date(n.getFullYear(), n.getMonth(), 0))] }],
  ['This FY', () => [iso(fyStart()), iso(new Date())]],
]

export default function DayBook() {
  const [range, setRange] = useState<[string, string]>(() => PRESETS[3][1]())
  const q = useApi<any[]>(`/vouchers?from=${range[0]}&to=${range[1]}`)
  const [openId, setOpenId] = useState<number | null>(null)
  const v = useApi<any>(openId ? `/vouchers/${openId}` : null)
  const [busy, setBusy] = useState(false)
  const cancel = async () => {
    if (!confirm('Cancel this voucher? It stays in the Day Book marked cancelled, and its entries and stock are reversed.')) return
    setBusy(true)
    try { await api(`/vouchers/${openId}/cancel`, { method: 'POST', body: {} }); toast.success('Cancelled'); setOpenId(null); q.reload() } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <Page>
      <PageHeader title="Day Book" sub="Every voucher in Tally terms. 'via' shows whether it came from a screen, Kynetropo Agent or an import." ask="Summarise today's vouchers"
        actions={<Button size="sm" asChild><Link to="/vouchers/new"><Plus className="h-4 w-4" />New voucher</Link></Button>} />
      <div className="flex flex-wrap items-center gap-2">
        {PRESETS.map(([label, fn]) => { const r = fn(); const on = r[0] === range[0] && r[1] === range[1]
          return <button key={label} onClick={() => setRange(r)} className={cn('rounded-lg px-3 py-1.5 text-sm text-muted-foreground hover:bg-muted', on && 'bg-secondary font-medium text-secondary-foreground')}>{label}</button> })}
        <input type="date" className="h-9 rounded-md border bg-field px-2 text-sm" value={range[0]} onChange={(e) => setRange([e.target.value, range[1]])} />
        <span className="text-sm text-muted-foreground">to</span>
        <input type="date" className="h-9 rounded-md border bg-field px-2 text-sm" value={range[1]} onChange={(e) => setRange([range[0], e.target.value])} />
        <span className="ml-auto text-xs text-muted-foreground">{q.data ? `${q.data.length} vouchers` : ''}</span>
      </div>
      <Loadable loading={q.loading && !q.data} error={q.error}>{() => (
        <Section flush>
          <Table head={['Date', 'Type', 'No', 'Party', 'Narration', 'Amount', 'Via', 'Status']} empty={!q.data!.length}>
            {q.data!.map((r) => (
              <tr key={r.id} className="cursor-pointer hover:bg-muted/40" onClick={() => setOpenId(r.id)}>
                <td className={cn(td, 'whitespace-nowrap')}>{date(r.voucher_date)}</td>
                <td className={cn(td, 'font-medium')}>{r.type}</td>
                <td className={td}>{r.voucher_no}</td>
                <td className={td}>{r.party ?? '-'}</td>
                <td className={cn(td, 'max-w-xs truncate text-muted-foreground')}>{r.narration}</td>
                <td className={tdNum}>{r.amount ? inr(r.amount, 2) : '-'}</td>
                <td className={cn(td, 'text-xs capitalize')}>{r.via}</td>
                <td className={td}><Pill s={r.status} /></td>
              </tr>
            ))}
          </Table>
        </Section>
      )}</Loadable>
      <Dialog open={!!openId} onOpenChange={(o) => !o && setOpenId(null)}>
        <DialogContent className="max-w-2xl">
          <DialogHeader><DialogTitle>{v.data ? `${v.data.type} · No ${v.data.voucher_no} · ${date(v.data.voucher_date)}` : 'Voucher'}</DialogTitle></DialogHeader>
          {!v.data ? <SectionLoader /> : (
            <div className="space-y-4">
              {v.data.narration && <p className="text-sm text-muted-foreground">{v.data.narration}</p>}
              <table className="w-full text-sm">
                <thead><tr className="border-b text-left text-xs text-muted-foreground"><th className="py-1.5">Ledger</th><th>Bill ref</th><th className="text-right">Dr</th><th className="text-right">Cr</th></tr></thead>
                <tbody className="divide-y">
                  {v.data.entries.map((e: any) => (
                    <tr key={e.id}><td className="py-1.5">{e.ledger}</td><td className="text-xs text-muted-foreground">{e.bill_ref_kind ? `${words(e.bill_ref_kind)} ${e.bill_ref_no ?? ''}` : ''}</td>
                      <td className="text-right tabular-nums">{Number(e.amount) > 0 ? inr(e.amount, 2) : ''}</td><td className="text-right tabular-nums">{Number(e.amount) < 0 ? inr(-e.amount, 2) : ''}</td></tr>
                  ))}
                </tbody>
              </table>
              {v.data.moves?.length > 0 && (
                <table className="w-full text-sm">
                  <thead><tr className="border-b text-left text-xs text-muted-foreground"><th className="py-1.5">Item</th><th>Godown</th><th>State</th><th className="text-right">In / Out kg</th></tr></thead>
                  <tbody className="divide-y">{v.data.moves.map((m: any) => <tr key={m.id}><td className="py-1.5">{m.item}</td><td>{m.godown}</td><td>{m.state}</td><td className="text-right tabular-nums">{m.direction > 0 ? '+' : '−'}{num(m.kg)}</td></tr>)}</tbody>
                </table>
              )}
              <div className="flex justify-end gap-2">
                <Button variant="outline" size="sm" onClick={() => window.open(`/vouchers/${openId}/print`, '_blank')}>Print / PDF</Button>
                {v.data.status === 'active' && <Button variant="outline" size="sm" onClick={cancel} disabled={busy}><BusyLabel busy={busy}>Cancel voucher</BusyLabel></Button>}
              </div>
            </div>
          )}
        </DialogContent>
      </Dialog>
    </Page>
  )
}
