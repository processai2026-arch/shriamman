import { type FormEvent, useState } from 'react'
import { Link } from 'react-router-dom'
import { toast } from 'sonner'
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Button } from '@/components/ui/button'
import { Textarea } from '@/components/ui/textarea'
import { Loadable, Table, td, tdNum } from '@/components/page'
import { useAuth } from '@/contexts/Auth'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, kg } from '@/lib/format'

export type StockExceptionKey = { voucher_id: number; item_id: number; godown_id: number; state: string }
type Movement = { id: number; voucher_no: string; voucher_date: string; voucher_type: string; change_kg: number; balance_kg: number; balance_bags: number }
type Investigation = { item: string; godown: string; trail: Movement[]; possible_recovery: Movement | null
  count: { id: number; count_date: string } | null
  resolution: { voucher_id: number; voucher_no: string; resolution_note: string; status: string } | null }

export function StockInvestigation({ entry, close, reload }: { entry: StockExceptionKey; close: () => void; reload: () => void }) {
  const { isOwner } = useAuth()
  const path = `/purchase/stock-exceptions/${entry.voucher_id}`
  const query = new URLSearchParams({ item_id: String(entry.item_id), godown_id: String(entry.godown_id), state: entry.state })
  const q = useApi<Investigation>(`${path}/trail?${query}`)
  const [correction, setCorrection] = useState('')
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const save = async (event: FormEvent) => {
    event.preventDefault()
    setBusy(true)
    try {
      await api(`${path}/resolve`, { body: { ...entry, correction_voucher_id: Number(correction), resolution_note: note } })
      toast.success('Stock discrepancy resolution saved')
      reload()
      close()
    } catch (e) { toast.error((e as Error).message) }
    finally { setBusy(false) }
  }
  return <Dialog open onOpenChange={(open) => { if (!open && !busy) close() }}>
    <DialogContent className="max-w-4xl">
      <DialogHeader><DialogTitle>Trace stock discrepancy</DialogTitle></DialogHeader>
      <Loadable loading={q.loading} error={q.error}>{() => q.data && <div className="space-y-3">
        <p className="text-sm">{q.data.item} · {q.data.godown} · {entry.state}</p>
        <div className="max-h-[40vh] overflow-auto rounded border">
          <Table head={['Date', 'Voucher', 'Movement', 'Running weight', 'Running bags']} empty={!q.data.trail.length}>
            {q.data.trail.map((row) => <tr key={row.id} className={row.id === entry.voucher_id ? 'bg-destructive/10' : undefined}>
              <td className={td}>{date(row.voucher_date)}</td>
              <td className={td}><Link to={`/vouchers/${row.id}`} className="text-primary hover:underline">{row.voucher_type} {row.voucher_no}</Link></td>
              <td className={tdNum}>{kg(row.change_kg)}</td><td className={tdNum}>{kg(row.balance_kg)}</td><td className={tdNum}>{row.balance_bags}</td>
            </tr>)}
          </Table>
        </div>
        {q.data.resolution && <p className="text-sm">
          {q.data.resolution.status === 'active' ? 'Reviewed with voucher ' : 'Previous correction was cancelled '}
          <Link to={`/vouchers/${q.data.resolution.voucher_id}`} className="text-primary hover:underline">{q.data.resolution.voucher_no}</Link>
          {' · '}{q.data.resolution.resolution_note}
        </p>}
        <p className="text-sm text-muted-foreground">
          Check the first negative movement against its source. If physical stock differs from the books, record a stock count for the godown.
        </p>
        <div className="flex gap-4 text-sm">
          {entry.state === 'wip' ? <Link to="/milling" className="text-primary hover:underline">Review milling batches</Link>
            : <Link to={`/inventory/stock-count?godown=${entry.godown_id}`} className="text-primary hover:underline">Open stock counts</Link>}
          {entry.state !== 'wip' && q.data.count && <Link to={`/inventory/stock-count/${q.data.count.id}`} className="text-primary hover:underline">Latest count · {date(q.data.count.count_date)}</Link>}
        </div>
        {isOwner && q.data.resolution?.status !== 'active' && <form onSubmit={(e) => void save(e)} className="space-y-2">
          {q.data.possible_recovery && <Button type="button" variant="outline" size="sm"
            onClick={() => setCorrection(String(q.data?.possible_recovery?.id ?? ''))}>Select possible recovery · {q.data.possible_recovery.voucher_no}</Button>}
          <Input aria-label="Correcting voucher ID" type="number" min="1" placeholder="Correcting voucher ID" value={correction}
            onChange={(e) => setCorrection(e.target.value)} required />
          <Textarea aria-label="What caused the discrepancy and how was it corrected?" placeholder="What caused the discrepancy and how was it corrected?"
            maxLength={700} value={note} onChange={(e) => setNote(e.target.value)} required />
          <Button disabled={busy || !correction || !note.trim()}>Save confirmed resolution</Button>
        </form>}
      </div>}</Loadable>
    </DialogContent>
  </Dialog>
}
