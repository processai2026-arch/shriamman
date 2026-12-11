import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { dateTime } from '@/lib/format'
import { Choice, Loadable, Section } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { BusyLabel } from '@/components/ui/loader'

type Plan = { disposition: 'production' | 'storage'; planned_on: string | null; notes: string | null; completed_at: string | null }

export function MaterialPlan({ id, rejected }: { id: number; rejected: boolean }) {
  const endpoint = `/purchase/lorries/${id}/plan`
  const q = useApi<Plan | null>(endpoint)
  return <Loadable loading={q.loading && q.data === undefined} error={q.error}>{() =>
    <PlanForm key={JSON.stringify(q.data)} saved={q.data ?? null} endpoint={endpoint} rejected={rejected} onChange={q.reload} />}
  </Loadable>
}

function PlanForm({ saved, endpoint, rejected, onChange }: { saved: Plan | null; endpoint: string; rejected: boolean; onChange: () => void }) {
  const [disposition, setDisposition] = useState(saved?.disposition ?? '')
  const [day, setDay] = useState(saved?.planned_on ?? '')
  const [notes, setNotes] = useState(saved?.notes ?? '')
  const [busy, setBusy] = useState(false)
  const save = async (complete: boolean) => {
    setBusy(true)
    try {
      if (complete) await api(`${endpoint}/complete`, { method: 'POST' })
      else await api(endpoint, { method: 'PUT', body: { disposition, planned_on: day || null, notes } })
      toast.success(complete ? 'Material plan completed' : 'Material plan saved')
      onChange()
    } catch (e) { toast.error((e as Error).message) }
    finally { setBusy(false) }
  }
  return <Section title="Material plan">
    <div className="grid max-w-3xl gap-3 sm:grid-cols-2">
      <div className="space-y-1 text-sm">
        <span>Next step</span>
        <Choice value={disposition} onChange={(v) => setDisposition(v as Plan['disposition'])} placeholder="Choose how to use the material"
          options={[{ value: 'production', label: 'Move into production' }, { value: 'storage', label: 'Hold in inventory' }]} />
      </div>
      <label className="space-y-1 text-sm"><span>{disposition === 'storage' ? 'Review stock on' : 'Planned production date'}</span>
        <Input type="date" value={day} onChange={(e) => setDay(e.target.value)} />
      </label>
      <label className="space-y-1 text-sm sm:col-span-2"><span>Planning notes (optional)</span>
        <Textarea maxLength={700} value={notes} onChange={(e) => setNotes(e.target.value)} />
      </label>
      {saved?.completed_at && <p className="text-sm text-muted-foreground sm:col-span-2">Completed {dateTime(saved.completed_at)}</p>}
      <div className="flex flex-wrap gap-2 sm:col-span-2">
        <Button disabled={rejected || busy || !disposition} onClick={() => void save(false)}><BusyLabel busy={busy}>Save plan</BusyLabel></Button>
        {saved && !saved.completed_at && <Button variant="outline" disabled={rejected || busy} onClick={() => void save(true)}>Mark plan done</Button>}
      </div>
    </div>
  </Section>
}
