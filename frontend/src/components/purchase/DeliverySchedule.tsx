import { useId, useState } from 'react'
import { Plus } from 'lucide-react'
import { Link } from 'react-router-dom'
import { toast } from 'sonner'
import { Choice, ErrorBox, Pill, Section } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { BusyLabel, SectionLoader } from '@/components/ui/loader'
import { Textarea } from '@/components/ui/textarea'
import { api } from '@/lib/api'
import { date, dateTime } from '@/lib/format'
import { useApi } from '@/lib/useApi'

export type DeliveryPlanInput = {
  expected_from?: string | null
  expected_to?: string | null
  qty_kg?: string | number | null
}

type DeliveryPlan = DeliveryPlanInput & {
  id: number
  plan_no: number
  status: 'planned' | 'linked' | 'waived' | 'cancelled'
  actual_load_id: number | null
  actual_load_no: number | null
  actual_vehicle_no: string | null
  reason: string | null
  updated_at: string
}

type ActualLoad = {
  id: number
  load_no: number
  vehicle_no: string
  status: string
  theni_net_kg: string | number | null
  theni_at: string | null
}

export type DeliveryScheduleOptions = {
  deal_id: number
  deal_status: 'draft' | 'open' | 'complete' | 'settled' | 'cancelled'
  can_edit: boolean
  can_dismiss: boolean
  plans: DeliveryPlan[]
  available_loads: ActualLoad[]
}

const EMPTY_PLAN: DeliveryPlanInput = { expected_from: null, expected_to: null, qty_kg: null }
const MAX_PLANS = 100
const STATUS = {
  planned: { style: 'pending', label: 'Planned' },
  linked: { style: 'complete', label: 'Arrival linked' },
  waived: { style: 'ignored', label: 'Waived' },
  cancelled: { style: 'cancelled', label: 'Cancelled' },
}

function PlanFields({ value, onChange, disabled }: {
  value: DeliveryPlanInput; onChange: (value: DeliveryPlanInput) => void; disabled: boolean
}) {
  return <div className="grid gap-3 sm:grid-cols-3">
    <label className="space-y-1 text-sm"><span>Expected date or window start</span>
      <Input type="date" value={value.expected_from ?? ''} max="9999-12-31" disabled={disabled}
        onChange={(e) => {
          const start = e.target.value || null
          onChange({ ...value, expected_from: start, expected_to: start ? value.expected_to : null })
        }} />
    </label>
    <label className="space-y-1 text-sm"><span>Window end (optional)</span>
      <Input type="date" value={value.expected_to ?? ''} min={value.expected_from ?? undefined} max="9999-12-31"
        disabled={disabled || !value.expected_from} onChange={(e) => onChange({ ...value, expected_to: e.target.value || null })} />
    </label>
    <label className="space-y-1 text-sm"><span>Planned kg (optional)</span>
      <Input type="number" min="0.001" max="99999999999.999" step="0.001" value={value.qty_kg ?? ''} disabled={disabled}
        onChange={(e) => onChange({ ...value, qty_kg: e.target.value || null })} />
    </label>
  </div>
}

/** Controlled builder for unsaved orders, including an Agent approval card. */
export function DeliveryScheduleBuilder({ value, onChange, disabled = false }: {
  value: DeliveryPlanInput[]; onChange: (value: DeliveryPlanInput[]) => void; disabled?: boolean
}) {
  return <fieldset className="space-y-3" disabled={disabled}>
    <legend className="text-sm font-medium">Planned deliveries</legend>
    <p className="text-sm text-muted-foreground">Add a row for each planned lorry. Leave the date blank if it is unknown.</p>
    {value.map((plan, index) => <fieldset key={index} className="space-y-2 rounded-md border p-3">
      <legend className="px-1 text-sm font-medium">Planned lorry {index + 1}</legend>
      <PlanFields value={plan} disabled={disabled}
        onChange={(next) => onChange(value.map((row, i) => i === index ? next : row))} />
      <Button type="button" size="sm" variant="ghost" disabled={disabled} aria-label={`Remove planned lorry ${index + 1}`}
        onClick={() => onChange(value.filter((_, i) => i !== index))}>Remove</Button>
    </fieldset>)}
    <Button type="button" size="sm" variant="outline" disabled={disabled || value.length >= MAX_PLANS}
      onClick={() => onChange([...value, { ...EMPTY_PLAN }])}><Plus /> Add planned lorry</Button>
  </fieldset>
}

type Editor = { kind: 'add'; value: DeliveryPlanInput[] }
  | { kind: 'edit'; planId: number; value: DeliveryPlanInput }
  | { kind: 'link'; planId: number; loadId: string }
  | { kind: 'dismiss'; planId: number; status: 'waived' | 'cancelled'; reason: string }

/** Management panel for a saved purchase deal. */
export function DeliverySchedule({ dealId, onChange }: { dealId: number; onChange?: () => void }) {
  return <SchedulePanel key={dealId} dealId={dealId} onChange={onChange} />
}

function SchedulePanel({ dealId, onChange }: { dealId: number; onChange?: () => void }) {
  const endpoint = `/purchase/deals/${dealId}/delivery-schedule`
  const q = useApi<DeliveryScheduleOptions>(endpoint)
  const [editor, setEditor] = useState<Editor | null>(null)
  const [busy, setBusy] = useState(false)
  const loadLabel = useId()

  async function save(draft: Editor) {
    setBusy(true)
    try {
      switch (draft.kind) {
        case 'add':
          await api(endpoint, { method: 'POST', body: { delivery_plans: draft.value } })
          break
        case 'edit':
          await api(`${endpoint}/${draft.planId}`, { method: 'PUT', body: draft.value })
          break
        case 'link':
          await api(`${endpoint}/${draft.planId}/link`, { method: 'POST', body: { actual_load_id: Number(draft.loadId), confirmed: true } })
          break
        case 'dismiss':
          await api(`${endpoint}/${draft.planId}/dismiss`, { method: 'POST', body: { status: draft.status, reason: draft.reason } })
          break
      }
    } catch (error) {
      toast.error((error as Error).message)
      setBusy(false)
      return
    }
    setEditor(null)
    toast.success('Delivery schedule updated')
    await q.reload()
    setBusy(false)
    onChange?.()
  }

  function actions(draft: Editor, label: string, disabled = false) {
    return <div className="flex flex-wrap gap-2">
      <Button type="button" size="sm" disabled={busy || disabled} onClick={() => void save(draft)}>
        <BusyLabel busy={busy}>{label}</BusyLabel>
      </Button>
      <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => setEditor(null)}>Back</Button>
    </div>
  }

  const data = q.data
  const availableLoads = data?.available_loads ?? []
  return <Section title="Delivery schedule" actions={data?.can_edit && !editor && !q.error && <Button type="button" size="sm"
    variant="outline" disabled={busy} onClick={() => setEditor({ kind: 'add', value: [{ ...EMPTY_PLAN }] })}><Plus /> Plan deliveries</Button>}>
    {q.loading && !data && <SectionLoader label="Loading delivery schedule" />}
    {q.error && <ErrorBox>{q.error} <Button type="button" size="sm" variant="ghost" disabled={q.loading} onClick={() => void q.reload()}>Retry</Button></ErrorBox>}
    {data && !q.error && <div className="space-y-4">
      {editor?.kind === 'add' && data.can_edit && <div className="space-y-3 rounded-md border p-3">
        <DeliveryScheduleBuilder value={editor.value} onChange={(value) => setEditor({ ...editor, value })} disabled={busy} />
        {actions(editor, 'Save planned deliveries', !editor.value.length)}
      </div>}
      {!data.plans.length && !editor && <p className="text-sm text-muted-foreground">No lorries have been planned for this deal.</p>}
      {data.plans.map((plan) => {
        const active = editor && editor.kind !== 'add' && editor.planId === plan.id ? editor : null
        const dates = plan.expected_from ? date(plan.expected_from) +
          (plan.expected_to && plan.expected_to !== plan.expected_from ? ` to ${date(plan.expected_to)}` : '') : 'Date unknown'
        const weight = plan.qty_kg == null ? null : `${Number(plan.qty_kg).toLocaleString('en-IN', { maximumFractionDigits: 3 })} kg`
        return <article key={plan.id} className="space-y-3 rounded-md border p-3">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-sm font-medium">Planned lorry {plan.plan_no}</h3>
            <Pill s={STATUS[plan.status].style} label={STATUS[plan.status].label} />
          </div>
          <div className="space-y-1 text-sm text-muted-foreground">
            <p>{dates}{weight && ` · ${weight}`}</p>
            {plan.actual_load_id && <p><Link className="text-primary hover:underline" to={`/purchase/lorries/${plan.actual_load_id}`}>
              Load {plan.actual_load_no} · {plan.actual_vehicle_no}
            </Link> · {dateTime(plan.updated_at)}</p>}
            {plan.reason && <p>{plan.reason} · {dateTime(plan.updated_at)}</p>}
          </div>
          {data.can_edit && plan.status === 'planned' && <>
            {!editor && <div className="flex flex-wrap gap-2">
              <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => setEditor({ kind: 'edit', planId: plan.id,
                value: { expected_from: plan.expected_from, expected_to: plan.expected_to, qty_kg: plan.qty_kg } })}>Edit plan</Button>
              <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => setEditor({ kind: 'link', planId: plan.id, loadId: '' })}>Link arrival</Button>
              {data.can_dismiss && <>
                <Button type="button" size="sm" variant="ghost" disabled={busy}
                  onClick={() => setEditor({ kind: 'dismiss', planId: plan.id, status: 'waived', reason: '' })}>Waive reminder</Button>
                <Button type="button" size="sm" variant="ghost" disabled={busy}
                  onClick={() => setEditor({ kind: 'dismiss', planId: plan.id, status: 'cancelled', reason: '' })}>Cancel plan</Button>
              </>}
            </div>}
            {active?.kind === 'edit' && <>
              <PlanFields value={active.value} onChange={(value) => setEditor({ ...active, value })} disabled={busy} />
              {actions(active, 'Save plan')}
            </>}
            {active?.kind === 'link' && <>
              {availableLoads.length > 0 ? <div className="max-w-md space-y-1 text-sm">
                <label htmlFor={loadLabel}>Lorry that arrived for this plan</label>
                <Choice id={loadLabel} value={active.loadId} onChange={(loadId) => setEditor({ ...active, loadId })}
                  placeholder="Choose actual lorry" disabled={busy} options={availableLoads.map((load) => ({
                    value: load.id, label: `${load.vehicle_no} · Load ${load.load_no}`, hint: load.theni_at ? dateTime(load.theni_at) : null,
                  }))} />
              </div> : <p className="text-sm text-muted-foreground">There are no unlinked actual lorries on this deal. Record the arrival first.</p>}
              {actions(active, 'Confirm arrival link', !availableLoads.some((load) => String(load.id) === active.loadId))}
            </>}
            {active?.kind === 'dismiss' && data.can_dismiss && <>
              <label className="block max-w-md space-y-1 text-sm"><span>Reason for {active.status === 'waived' ? 'waiving this reminder' : 'cancelling this plan'}</span>
                <Textarea value={active.reason} onChange={(e) => setEditor({ ...active, reason: e.target.value })} disabled={busy} maxLength={500} />
              </label>
              {actions(active, active.status === 'waived' ? 'Confirm waiver' : 'Confirm cancellation', !active.reason.trim())}
            </>}
          </>}
        </article>
      })}
    </div>}
  </Section>
}
