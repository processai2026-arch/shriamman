import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { dateTime, num } from '@/lib/format'
import { Choice, Loadable, Section } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { BusyLabel } from '@/components/ui/loader'

type Plan = {
  load_id?: number
  disposition: 'production' | 'storage'
  mode?: 'immediate' | 'wait' | 'storage' | null
  wait_days?: number | null
  planned_on: string | null
  remind_at?: string | null
  reminded_at?: string | null
  milling_batch_id?: number | null
  milling_batch_no?: string | null
  batch_ready?: boolean
  lot_kg_left?: number | null
  notes: string | null
  completed_at: string | null
  noted_message?: string
  suggested_milling?: {
    load_id: number
    plan_id: number
    godown_id?: number
    input_kg?: number
    batch_ready: boolean
    reason?: string
  }
}

export function MaterialPlan({ id, rejected }: { id: number; rejected: boolean }) {
  const endpoint = `/purchase/lorries/${id}/plan`
  const q = useApi<Plan | null>(endpoint)
  return <Loadable loading={q.loading && q.data === undefined} error={q.error}>{() =>
    <PlanForm key={JSON.stringify(q.data)} loadId={id} saved={q.data ?? null} endpoint={endpoint} rejected={rejected} onChange={q.reload} />}
  </Loadable>
}

function PlanForm({
  loadId,
  saved,
  endpoint,
  rejected,
  onChange,
}: {
  loadId: number
  saved: Plan | null
  endpoint: string
  rejected: boolean
  onChange: () => void
}) {
  const nav = useNavigate()
  const { isOwner, me } = useAuth()
  const canMill = isOwner || ['manager', 'mill'].includes(me?.role ?? '')
  const initialAction = saved?.mode === 'immediate' ? 'immediate' : saved?.mode === 'wait' ? 'wait' : (saved?.disposition ?? '')
  const [action, setAction] = useState<'production' | 'storage' | 'immediate' | 'wait' | ''>(initialAction as any)
  const [waitDays, setWaitDays] = useState(String(saved?.wait_days ?? 2))
  const [day, setDay] = useState(saved?.planned_on ?? '')
  const [notes, setNotes] = useState(saved?.notes ?? '')
  const [busy, setBusy] = useState(false)

  const savePlan = async (overrideAction?: 'immediate' | 'wait' | 'production' | 'storage', overrideDays?: number) => {
    const chosen = overrideAction || action
    if (!chosen) return
    setBusy(true)
    try {
      const body: Record<string, any> = { notes }
      if (chosen === 'immediate') {
        body.action = 'immediate'
      } else if (chosen === 'wait') {
        body.action = 'wait'
        body.wait_days = Math.max(1, Math.min(90, overrideDays ?? (Number(waitDays) || 1)))
      } else {
        body.disposition = chosen
        body.planned_on = day || null
      }
      const res = await api<Plan>(endpoint, { method: 'PUT', body })
      toast.success(res.noted_message ?? 'Material plan saved')
      onChange()
    } catch (e) { toast.error((e as Error).message) }
    finally { setBusy(false) }
  }

  const snoozePlan = async (days: number) => {
    setBusy(true)
    try {
      const res = await api<Plan>(`${endpoint}/snooze`, { body: { days } })
      toast.success(res.noted_message ?? `Snoozed by ${days} days`)
      onChange()
    } catch (e) { toast.error((e as Error).message) }
    finally { setBusy(false) }
  }

  const markComplete = async () => {
    setBusy(true)
    try {
      await api(`${endpoint}/complete`, { method: 'POST' })
      toast.success('Material plan completed')
      onChange()
    } catch (e) { toast.error((e as Error).message) }
    finally { setBusy(false) }
  }

  const startMillingNow = async () => {
    if (!saved?.lot_kg_left || saved.lot_kg_left <= 0) return
    setBusy(true)
    try {
      const b = await api<{ id: number; batch_no: string }>('/stock/milling', {
        body: { lots: [{ load_id: loadId, kg: saved.lot_kg_left }], plan_id: loadId },
      })
      toast.success(`Batch ${b.batch_no} started (48h timer)`)
      nav(`/milling/${b.id}`)
    } catch (e) { toast.error((e as Error).message) }
    finally { setBusy(false) }
  }

  const isDue = saved?.mode === 'wait' && saved.remind_at && new Date(saved.remind_at).getTime() <= Date.now() && !saved.milling_batch_id

  return <Section title="Material plan & processing schedule">
    <div className="space-y-4 max-w-3xl">
      <div className="flex flex-wrap gap-2">
        <Button type="button" size="sm" variant={action === 'immediate' ? 'default' : 'outline'} disabled={rejected || busy}
          onClick={() => { setAction('immediate'); void savePlan('immediate') }}>
          Process immediately
        </Button>
        <Button type="button" size="sm" variant={action === 'wait' && waitDays === '1' ? 'default' : 'outline'} disabled={rejected || busy}
          onClick={() => { setAction('wait'); setWaitDays('1'); void savePlan('wait', 1) }}>
          Wait 1 day
        </Button>
        <Button type="button" size="sm" variant={action === 'wait' && waitDays === '2' ? 'default' : 'outline'} disabled={rejected || busy}
          onClick={() => { setAction('wait'); setWaitDays('2'); void savePlan('wait', 2) }}>
          Wait 2 days
        </Button>
        <Button type="button" size="sm" variant={action === 'storage' ? 'default' : 'outline'} disabled={rejected || busy}
          onClick={() => setAction('storage')}>
          Hold in storage
        </Button>
      </div>

      {saved?.mode === 'wait' && !saved.milling_batch_id && (
        <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-muted/30 px-3 py-2 text-xs">
          <span>
            {isDue
              ? `Milling wait timer finished (${saved.planned_on ?? ''}). Ready to process.`
              : `Milling reminder scheduled for ${saved.planned_on ?? ''} (${saved.wait_days ?? 1}d wait).`}
          </span>
          <div className="flex flex-wrap gap-1.5">
            {canMill && saved.batch_ready && (
              <Button type="button" size="sm" className="h-7 text-xs" disabled={rejected || busy} onClick={() => void startMillingNow()}>
                Start milling ({num(saved.lot_kg_left ?? 0, 3)} kg)
              </Button>
            )}
            <Button type="button" size="sm" variant="outline" className="h-7 text-xs" disabled={rejected || busy} onClick={() => void snoozePlan(1)}>
              Snooze +1d
            </Button>
            <Button type="button" size="sm" variant="outline" className="h-7 text-xs" disabled={rejected || busy} onClick={() => void snoozePlan(2)}>
              Snooze +2d
            </Button>
          </div>
        </div>
      )}

      {saved?.mode === 'immediate' && saved.batch_ready && canMill && (
        <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-primary/40 bg-primary/5 px-3 py-2 text-xs">
          <span className="font-medium">Marked for immediate milling — {num(saved.lot_kg_left ?? 0, 3)} kg ready in raw lot.</span>
          <Button type="button" size="sm" className="h-7 text-xs" disabled={rejected || busy} onClick={() => void startMillingNow()}>
            Start milling batch (48h timer)
          </Button>
        </div>
      )}

      {saved?.milling_batch_id && (
        <div className="rounded-lg border bg-success/5 px-3 py-2 text-xs">
          Linked to milling batch{' '}
          <Link to={`/milling/${saved.milling_batch_id}`} className="font-medium text-primary hover:underline">
            {saved.milling_batch_no ?? `#${saved.milling_batch_id}`}
          </Link>
        </div>
      )}

      <div className="grid gap-3 sm:grid-cols-2">
        <div className="space-y-1 text-sm">
          <span>Next step</span>
          <Choice value={action} onChange={(v) => setAction(v as any)} placeholder="Choose how to use the material"
            options={[
              { value: 'immediate', label: 'Process immediately (mill today)' },
              { value: 'wait', label: 'Wait N days before milling' },
              { value: 'production', label: 'Move into production (specific date)' },
              { value: 'storage', label: 'Hold in inventory' },
            ]} />
        </div>
        {action === 'wait' ? (
          <label className="space-y-1 text-sm">
            <span>Wait days before milling reminder</span>
            <Input type="number" min="1" max="90" value={waitDays} onChange={(e) => setWaitDays(e.target.value)} />
          </label>
        ) : action !== 'immediate' ? (
          <label className="space-y-1 text-sm"><span>{action === 'storage' ? 'Review stock on' : 'Planned production date'}</span>
            <Input type="date" value={day} onChange={(e) => setDay(e.target.value)} />
          </label>
        ) : <div />}
        <label className="space-y-1 text-sm sm:col-span-2"><span>Planning notes (optional)</span>
          <Textarea maxLength={700} value={notes} onChange={(e) => setNotes(e.target.value)} />
        </label>
        {saved?.completed_at && <p className="text-sm text-muted-foreground sm:col-span-2">Completed {dateTime(saved.completed_at)}</p>}
        <div className="flex flex-wrap gap-2 sm:col-span-2">
          <Button disabled={rejected || busy || !action} onClick={() => void savePlan()}><BusyLabel busy={busy}>Save plan</BusyLabel></Button>
          {saved && !saved.completed_at && <Button variant="outline" disabled={rejected || busy} onClick={() => void markComplete()}>Mark plan done</Button>}
        </div>
      </div>
    </div>
  </Section>
}
