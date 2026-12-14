import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { Plus } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, dateTime, inr, num } from '@/lib/format'
import { Page, PageHeader, Section, Pill, Table, td, tdNum, Loadable, Choice, ErrorBox } from '@/components/page'
import { useAuth } from '@/contexts/Auth'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'

type Lot = {
  load_id: number; vehicle_no: string; party: string; item: string; godown: string; received_date: string
  kg_left: string; outturn_min: string | null; outturn_max: string | null; cost_per_kg?: string
}
type Opening = { item_id: number; item: string; godown_id: number; godown: string; kg: string }

export default function Milling() {
  const q = useApi<any[]>('/stock/milling')
  const nav = useNavigate()
  const std = useApi<any[]>('/yield-standards')
  const sources = useApi<{ lots: Lot[]; opening: Opening[] }>('/stock/lots')
  const { isOwner, me, seesMoney } = useAuth()
  const canMill = isOwner || ['manager', 'mill'].includes(me?.role ?? '')
  const [start, setStart] = useState(false)
  const [finish, setFinish] = useState<any | null>(null)
  const [mode, setMode] = useState<'lots' | 'opening'>('lots')
  const [lotKg, setLotKg] = useState<Record<number, string>>({})
  const [openingKey, setOpeningKey] = useState('')
  const [openingKg, setOpeningKg] = useState('')
  const [out, setOut] = useState<Record<string, string>>({})
  const [totalLossApproved, setTotalLossApproved] = useState(false)
  const [lossReason, setLossReason] = useState('')
  const [busy, setBusy] = useState(false)
  const lots = sources.data?.lots ?? []
  const opening = sources.data?.opening ?? []
  const openingId = (r: Opening) => `${r.item_id}/${r.godown_id}`
  const source = opening.find((r) => openingId(r) === openingKey)
  const picked = lots.filter((l) => lotKg[l.load_id]?.trim() && Number(lotKg[l.load_id]) !== 0)
  const validLots = picked.length > 0 && picked.every((l) => Number(lotKg[l.load_id]) > 0 && Number(lotKg[l.load_id]) <= Number(l.kg_left))
  const validOpening = !!source && Number(openingKg) > 0 && Number(openingKg) <= Number(source.kg)

  const doStart = async () => {
    const body = mode === 'lots'
      ? { lots: picked.map((l) => ({ load_id: l.load_id, kg: Number(lotKg[l.load_id]) })) }
      : { input_item_id: source?.item_id, godown_id: source?.godown_id, input_kg: Number(openingKg) }
    setBusy(true)
    try {
      const b = await api<{ batch_no: string }>('/stock/milling', { body })
      toast.success(`Batch ${b.batch_no} started`)
      setStart(false); setLotKg({}); setOpeningKey(''); setOpeningKg(''); q.reload(); sources.reload()
    }
    catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  const openFinish = (b: any) => {
    setOut(Object.fromEntries((std.data ?? []).map((s) => [s.output_kind, ''])))
    setTotalLossApproved(false)
    setLossReason('')
    setFinish(b)
  }
  const enteredEntries = (std.data ?? [])
    .map((s) => ({ ...s, raw: (out[s.output_kind] ?? '').trim() }))
    .filter((s) => s.raw !== '')
  const parsedValid = enteredEntries.every((s) => Number.isFinite(Number(s.raw)) && Number(s.raw) >= 0)
  const lossEntered = (out.loss ?? '').trim() !== '' && Number.isFinite(Number(out.loss)) && Number(out.loss) >= 0
  const saleable = enteredEntries.reduce((a, s) => a + (s.output_kind === 'loss' ? 0 : Number(s.raw)), 0)
  const total = enteredEntries.reduce((a, s) => a + Number(s.raw), 0)
  const finishInput = Number(finish?.input_kg ?? 0)
  const unaccounted = Math.round((finishInput - total) * 1000) / 1000
  const maxUnaccounted = Math.max(1, Math.round(finishInput * 0.005 * 1000) / 1000)
  const needsTotalLossOverride = saleable <= 0
  const needsVarianceOverride = saleable > 0 && unaccounted > maxUnaccounted
  const needsOwnerOverride = needsTotalLossOverride || needsVarianceOverride
  const canCloseBatch = !!finish && parsedValid && lossEntered
    && total <= finishInput * 1.001
    && (needsOwnerOverride
      ? (isOwner && totalLossApproved && lossReason.trim().length > 0)
      : true)
  const doFinish = async () => {
    if (!canCloseBatch) return
    setBusy(true)
    try {
      const outputs = Object.fromEntries(enteredEntries.map((s) => [s.output_kind, Number(s.raw)]))
      const body: Record<string, any> = { outputs }
      if (needsOwnerOverride) {
        body.total_loss_approved = true
        body.loss_reason = lossReason.trim()
      }
      const r = await api<any>(`/stock/milling/${finish.id}/finish`, { body })
      toast.success(`Batch closed · dal ${r.dal_pct ?? ''}%`); setFinish(null); q.reload(); sources.reload()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }

  return (
    <Page>
      <PageHeader title="Milling" sub="Issue raw stock on a Processing voucher and record the weighed outputs when milling finishes."
        ask="How did the last milling batch do against its expected yield?"
        actions={canMill && <Button size="sm" onClick={() => {
          setMode(!lots.length && opening.length ? 'opening' : 'lots'); setStart(true); sources.reload()
        }}><Plus className="h-4 w-4" />Start batch</Button>} />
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
                <tr key={b.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/milling/${b.id}`)}>
                  <td className={cn(td, 'font-medium')}>{b.batch_no}</td>
                  <td className={td}>{b.item}</td>
                  <td className={tdNum}>{num(b.input_kg)}</td>
                  <td className={cn(td, 'whitespace-nowrap')}>{dateTime(b.started_at)}</td>
                  <td className={cn(td, 'whitespace-nowrap')}>{dateTime(b.ended_at)}</td>
                  <td className={td}>{dal ? <>Dal {num(dal.kg)} kg <span className="text-xs text-muted-foreground">({num((Number(dal.kg) / Number(b.input_kg)) * 100, 1)}%)</span></> : '-'}</td>
                  <td className={td}><Pill s={b.status} /></td>
                  <td className={td}>{canMill && b.status === 'running' && <Button size="sm" variant="outline" className="h-8" onClick={(e) => { e.stopPropagation(); openFinish(b) }}>Finish</Button>}</td>
                </tr>
              )
            })}
          </Table>
        </Section>
      )}</Loadable>

      <Dialog open={start} onOpenChange={setStart}>
        <DialogContent className="max-h-[90vh] max-w-4xl overflow-y-auto">
          <DialogHeader><DialogTitle>Start milling batch</DialogTitle></DialogHeader>
          <div className="flex gap-2">
            <Button type="button" variant={mode === 'lots' ? 'default' : 'outline'} onClick={() => setMode('lots')}>Lorry lots</Button>
            <Button type="button" variant={mode === 'opening' ? 'default' : 'outline'} onClick={() => setMode('opening')}>Opening stock</Button>
          </div>
          {sources.error && <ErrorBox>{sources.error}</ErrorBox>}
          {mode === 'lots' ? (
            <Table head={['Lorry', 'Party', 'Received', 'Kg left', 'Promised outturn', ...(seesMoney ? ['Cost / kg'] : []), 'Kg to mill']} empty={!sources.loading && !lots.length}>
              {lots.map((l) => (
                <tr key={l.load_id}>
                  <td className={td}><div className="font-medium">{l.vehicle_no}</div><div className="text-xs text-muted-foreground">{l.item} · {l.godown}</div></td>
                  <td className={td}>{l.party}</td><td className={td}>{date(l.received_date)}</td><td className={tdNum}>{num(l.kg_left, 3)}</td>
                  <td className={td}>{l.outturn_min != null && l.outturn_max != null ? `${num(l.outturn_min, 2)}–${num(l.outturn_max, 2)}%` : 'Standard'}</td>
                  {seesMoney && <td className={tdNum}>{inr(l.cost_per_kg, 2)}</td>}
                  <td className={td}><Input aria-label={`Kg to mill from ${l.vehicle_no}`} className="w-28" type="number" min="0" step="0.001" max={l.kg_left}
                    value={lotKg[l.load_id] ?? ''} onChange={(e) => setLotKg({ ...lotKg, [l.load_id]: e.target.value })} /></td>
                </tr>
              ))}
            </Table>
          ) : (
            <div className="grid gap-4 sm:grid-cols-2">
              <div className="space-y-1.5"><Label>Raw item and godown</Label><Choice value={openingKey} onChange={setOpeningKey} placeholder="Choose opening stock"
                options={opening.map((r) => ({ value: openingId(r), label: `${r.item} · ${r.godown}`, hint: `${num(r.kg, 3)} kg available` }))} /></div>
              <div className="space-y-1.5"><Label htmlFor="opening-kg">Quantity to mill (kg)</Label><Input id="opening-kg" type="number" min="0.001" max={source?.kg} step="0.001" value={openingKg} onChange={(e) => setOpeningKg(e.target.value)} /></div>
            </div>
          )}
          <DialogFooter><Button variant="outline" onClick={() => setStart(false)}>Cancel</Button><Button disabled={busy || sources.loading || !!sources.error || !(mode === 'lots' ? validLots : validOpening)} onClick={doStart}><BusyLabel busy={busy}>Start batch</BusyLabel></Button></DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={!!finish} onOpenChange={(o) => !o && setFinish(null)}>
        <DialogContent className="max-w-md">
          <DialogHeader><DialogTitle>Finish {finish?.batch_no}</DialogTitle></DialogHeader>
          <p className="text-sm text-muted-foreground">Enter the weighed output for each category and process loss. Expected yields are shown only as hints.</p>
          <div className="space-y-3">
            {(std.data ?? []).map((s) => {
              const pct = s.output_kind === 'dal' ? finish?.expected_dal_pct ?? s.pct : s.pct
              const expectedKg = Math.round(finishInput * Number(pct) / 100)
              return (
                <div key={s.output_kind} className="flex items-center gap-3">
                  <Label className="w-40">{s.label}</Label>
                  <Input inputMode="decimal" placeholder={`Expected ~${num(expectedKg)} kg`}
                    value={out[s.output_kind] ?? ''} onChange={(e) => setOut({ ...out, [s.output_kind]: e.target.value })} />
                </div>
              )
            })}
            <p className="text-xs text-muted-foreground">Saleable {num(saleable, 3)} kg · Total weighed {num(total, 3)} of {num(finish?.input_kg, 3)} kg · Unaccounted {num(unaccounted, 3)} kg</p>
            {lossEntered && saleable <= 0 && (isOwner ? (
              <div className="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-2.5 text-xs">
                <label className="flex items-center gap-2 font-medium text-amber-900">
                  <input type="checkbox" checked={totalLossApproved} onChange={(e) => setTotalLossApproved(e.target.checked)} />
                  Owner approval: close batch with zero saleable output (total loss)
                </label>
                {totalLossApproved && <Input value={lossReason} onChange={(e) => setLossReason(e.target.value)} placeholder="Reason for total loss…" maxLength={500} />}
              </div>
            ) : (
              <p className="text-xs text-destructive">Measured saleable output must exceed 0 kg, or ask the owner to approve a total-loss exception.</p>
            ))}
            {lossEntered && saleable > 0 && unaccounted > maxUnaccounted && (isOwner ? (
              <div className="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-2.5 text-xs">
                <label className="flex items-center gap-2 font-medium text-amber-900">
                  <input type="checkbox" checked={totalLossApproved} onChange={(e) => setTotalLossApproved(e.target.checked)} />
                  Owner approval: close batch with {num(unaccounted, 3)} kg unaccounted variance
                </label>
                {totalLossApproved && <Input value={lossReason} onChange={(e) => setLossReason(e.target.value)} placeholder="Reason for unaccounted variance…" maxLength={500} />}
              </div>
            ) : (
              <p className="text-xs text-destructive">Outputs and process loss leave {num(unaccounted, 3)} kg unaccounted. Enter all weighed outputs and process loss, or ask the owner to approve the variance.</p>
            ))}
          </div>
          <DialogFooter><Button variant="outline" onClick={() => setFinish(null)}>Cancel</Button><Button disabled={busy || !canCloseBatch} onClick={doFinish}><BusyLabel busy={busy}>Close batch</BusyLabel></Button></DialogFooter>
        </DialogContent>
      </Dialog>
    </Page>
  )
}
