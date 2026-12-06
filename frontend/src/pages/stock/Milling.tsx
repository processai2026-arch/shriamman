import { useState } from 'react'
import { toast } from 'sonner'
import { Plus } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { dateTime, num } from '@/lib/format'
import { Page, PageHeader, Section, Pill, Table, td, tdNum, Loadable } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'

const sel = 'flex h-10 w-full rounded-md border border-input bg-field px-3 text-sm focus:outline-none focus:ring-2 focus:ring-ring'

export default function Milling() {
  const q = useApi<any[]>('/stock/milling')
  const std = useApi<any[]>('/yield-standards')
  const stock = useApi<any>('/stock')
  const [start, setStart] = useState(false)
  const [finish, setFinish] = useState<any | null>(null)
  const [f, setF] = useState<Record<string, string>>({})
  const [out, setOut] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const raw = (stock.data?.rows ?? []).filter((r: any) => r.state === 'raw' && Number(r.kg) > 0)

  const doStart = async () => {
    setBusy(true)
    try { const b = await api<any>('/stock/milling', { body: { input_item_id: Number(f.item), input_kg: Number(f.kg) } }); toast.success(`Batch ${b.batch_no} started`); setStart(false); setF({}); q.reload(); stock.reload() }
    catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  const openFinish = (b: any) => {
    const input = Number(b.input_kg)
    setOut(Object.fromEntries((std.data ?? []).filter((s) => s.output_kind !== 'loss').map((s) => [s.output_kind, String(Math.round((input * Number(s.pct)) / 100))])))
    setFinish(b)
  }
  const doFinish = async () => {
    setBusy(true)
    try {
      const r = await api<any>(`/stock/milling/${finish.id}/finish`, { body: { outputs: Object.fromEntries(Object.entries(out).map(([k, v]) => [k, Number(v || 0)])) } })
      toast.success(`Batch closed · dal ${r.dal_pct ?? ''}%`); setFinish(null); q.reload(); stock.reload()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  const total = Object.values(out).reduce((a, v) => a + Number(v || 0), 0)

  return (
    <Page>
      <PageHeader title="Milling" sub="Raw urad goes in (Processing voucher), dal and by-products come out. Yield outside the standard raises a 'needs you'."
        ask="How did the last milling batch do against standard yield?"
        actions={<Button size="sm" onClick={() => setStart(true)}><Plus className="h-4 w-4" />Start batch</Button>} />
      {std.data && (
        <div className="flex flex-wrap gap-2">
          {std.data.map((s) => <span key={s.output_kind} className="rounded-full border bg-card px-3 py-1 text-xs"><span className="text-muted-foreground">{s.label}</span> <span className="font-semibold">{Number(s.pct)}%</span> <span className="text-muted-foreground">± {Number(s.tolerance_pct)}</span></span>)}
        </div>
      )}
      <Loadable loading={q.loading && !q.data} error={q.error}>{() => (
        <Section flush>
          <Table head={['Batch', 'Raw item', 'Input kg', 'Started', 'Ended', 'Output', 'Status', '']} empty={!q.data!.length}>
            {q.data!.map((b) => {
              const outs: any[] = typeof b.outputs === 'string' ? JSON.parse(b.outputs) : b.outputs ?? []
              const dal = outs.find((o) => o.output_kind === 'dal')
              return (
                <tr key={b.id} className="hover:bg-muted/40">
                  <td className={cn(td, 'font-medium')}>{b.batch_no}</td>
                  <td className={td}>{b.item}</td>
                  <td className={tdNum}>{num(b.input_kg)}</td>
                  <td className={cn(td, 'whitespace-nowrap')}>{dateTime(b.started_at)}</td>
                  <td className={cn(td, 'whitespace-nowrap')}>{dateTime(b.ended_at)}</td>
                  <td className={td}>{dal ? <>Dal {num(dal.kg)} kg <span className="text-xs text-muted-foreground">({num((Number(dal.kg) / Number(b.input_kg)) * 100, 1)}%)</span></> : '-'}</td>
                  <td className={td}><Pill s={b.status} /></td>
                  <td className={td}>{b.status === 'running' && <Button size="sm" variant="outline" className="h-8" onClick={() => openFinish(b)}>Finish</Button>}</td>
                </tr>
              )
            })}
          </Table>
        </Section>
      )}</Loadable>

      <Dialog open={start} onOpenChange={setStart}>
        <DialogContent className="max-w-md">
          <DialogHeader><DialogTitle>Start milling batch</DialogTitle></DialogHeader>
          <div className="space-y-4">
            <div className="space-y-1.5"><Label>Raw item</Label>
              <select className={sel} value={f.item ?? ''} onChange={(e) => setF({ ...f, item: e.target.value })}>
                <option value="">Choose…</option>{raw.map((r: any) => <option key={r.id + r.godown} value={r.id}>{r.name} · {num(r.kg)} kg in {r.godown}</option>)}
              </select></div>
            <div className="space-y-1.5"><Label>Quantity to mill (kg)</Label><Input inputMode="decimal" value={f.kg ?? ''} onChange={(e) => setF({ ...f, kg: e.target.value })} /></div>
          </div>
          <DialogFooter><Button variant="outline" onClick={() => setStart(false)}>Cancel</Button><Button disabled={busy || !f.item || !f.kg} onClick={doStart}><BusyLabel busy={busy}>Start batch</BusyLabel></Button></DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={!!finish} onOpenChange={(o) => !o && setFinish(null)}>
        <DialogContent className="max-w-md">
          <DialogHeader><DialogTitle>Finish {finish?.batch_no}</DialogTitle></DialogHeader>
          <p className="text-sm text-muted-foreground">Weigh each output. Filled from the standard yield; change to the actual weights.</p>
          <div className="space-y-3">
            {(std.data ?? []).filter((s) => s.output_kind !== 'loss').map((s) => (
              <div key={s.output_kind} className="flex items-center gap-3"><Label className="w-40">{s.label}</Label><Input inputMode="decimal" value={out[s.output_kind] ?? ''} onChange={(e) => setOut({ ...out, [s.output_kind]: e.target.value })} /></div>
            ))}
            <p className="text-xs text-muted-foreground">Total {num(total)} kg of {num(finish?.input_kg)} kg · loss {num(Number(finish?.input_kg ?? 0) - total)} kg</p>
          </div>
          <DialogFooter><Button variant="outline" onClick={() => setFinish(null)}>Cancel</Button><Button disabled={busy} onClick={doFinish}><BusyLabel busy={busy}>Close batch</BusyLabel></Button></DialogFooter>
        </DialogContent>
      </Dialog>
    </Page>
  )
}
