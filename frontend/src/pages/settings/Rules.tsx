import { useEffect, useMemo, useState } from 'react'
import { toast } from 'sonner'
import { Truck, Receipt, BellRing, Settings2 } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { inr } from '@/lib/format'
import { Page, PageHeader, Section, Loadable } from '@/components/page'
import { Input } from '@/components/ui/input'
import { Button } from '@/components/ui/button'
import { Switch } from '@/components/ui/switch'
import { BusyLabel } from '@/components/ui/loader'

/*
 * The checks the agent applies by itself, in plain groups with units. One Save for all changes.
 * Values are shown in the unit people think in (the GPS window in hours, stored in minutes).
 */

type Kind = 'number' | 'switch' | 'time' | 'money' | 'coordinate'
type Field = { key: string; label: string; help: string; kind: Kind; unit?: string; scale?: number; max?: number }

const GROUPS: { title: string; sub: string; icon: any; fields: Field[] }[] = [
  { title: 'Lorry checks', sub: 'Set the limits used to check each lorry before it can be posted.', icon: Truck, fields: [
    { key: 'weight_shortage_tolerance_kg', label: 'Weight shortage allowed', help: 'Per lorry, against the supplier’s bill.', kind: 'number', unit: 'kg' },
    { key: 'weight_shortage_tolerance_pct', label: 'Or, as a share of the load', help: 'Whichever of kg or % is reached first.', kind: 'number', unit: '%' },
    { key: 'rate_tolerance_per_kg', label: 'Bill rate difference allowed', help: '0 means any difference from the deal rate comes to you.', kind: 'number', unit: '₹ / kg' },
    { key: 'proforma_kg_tolerance_kg', label: 'Bill and proforma weight difference allowed', help: 'The proforma’s handwritten weight is used when available.', kind: 'number', unit: 'kg' },
    { key: 'gps_photo_max_minutes_after_theni', label: 'Unloading photo must be taken within', help: 'Counted from the weighment at Theni.', kind: 'number', unit: 'hours', scale: 60 },
    { key: 'mill_lat', label: 'Mill latitude', help: 'Enter both coordinates to check where the photo was taken.', kind: 'coordinate', max: 90 },
    { key: 'mill_lng', label: 'Mill longitude', help: 'Leave blank to skip the place check.', kind: 'coordinate', max: 180 },
    { key: 'gps_max_km_from_mill', label: 'Maximum photo distance from the mill', help: 'Used when both mill coordinates are set.', kind: 'number', unit: 'km' },
    { key: 'ocr_min_confidence', label: 'Minimum document reading confidence', help: 'Enter a number from 0 to 1, such as 0.7.', kind: 'number', max: 1 },
    { key: 'auto_accept_when_all_match', label: 'Post automatically when every check passes', help: 'Turn off to post accepted lorries from their detail pages.', kind: 'switch' },
  ] },
  { title: 'Purchase and TDS', sub: 'Used when a deal is entered and when a purchase bill is posted.', icon: Receipt, fields: [
    { key: 'default_cd_percent', label: 'Cash cutting on immediate payment', help: 'Can still be changed on each deal.', kind: 'number', unit: '%' },
    { key: 'purchase_tds_applicable', label: 'Calculate purchase TDS when posting bills', help: 'Set this according to the mill’s eligibility for purchase TDS.', kind: 'switch' },
    { key: 'tds_194q_threshold', label: 'TDS (194Q) starts after purchases of', help: 'Per supplier PAN, per financial year.', kind: 'money', unit: '₹' },
    { key: 'tds_194q_rate', label: 'TDS (194Q) rate', help: 'Deducted on the amount above the limit.', kind: 'number', unit: '%' },
  ] },
  { title: 'Alerts and daily reports', sub: 'When the agent reminds you, and when the daily summaries arrive.', icon: BellRing, fields: [
    { key: 'po_inactivity_hours', label: 'Alert when a deal has been quiet for', help: 'No lorry, payment or message on an open deal.', kind: 'number', unit: 'hours' },
    { key: 'po_silent_remaining_tracking', label: 'Track partially received PO balances silently', help: 'Keep ordered, received, and remaining kg visible without daily nagging once at least one lorry is received.', kind: 'switch' },
    { key: 'milling_alert_hours', label: 'Milling readiness timer', help: 'Hours after milling starts to prompt the pre-filled yield breakdown box.', kind: 'number', unit: 'hours' },
    { key: 'morning_checklist_time', label: 'Morning checklist at', help: 'What needs doing today.', kind: 'time' },
    { key: 'evening_report_time', label: 'Evening report at', help: 'What happened today.', kind: 'time' },
    { key: 'customer_credit_days', label: 'Default customer credit days', help: 'Used when the bill has no due date and the customer ledger has no credit days.', kind: 'number', unit: 'days' },
    { key: 'customer_followup_every_days', label: 'Days between customer follow-ups', help: 'The owner gets a reminder draft at most once per customer during this period.', kind: 'number', unit: 'days' },
  ] },
]
// Rules set in Settings → AI assistant, not here.
const KNOWN = new Set([...GROUPS.flatMap((g) => g.fields.map((f) => f.key)),
  'live_voice_enabled', 'document_ai_privacy', 'agent_reply_language', 'live_voice_name'])

const parse = (raw: string) => { try { return JSON.parse(raw) } catch { return raw } }
/** Stored value to what the box shows. */
const toShown = (f: Field, v: any) => (f.kind === 'switch' ? String(!!v) : f.scale ? String(Number(v) / f.scale) : String(v ?? ''))
/** What the box shows back to the stored value. */
const toStored = (f: Field, s: string): unknown => {
  if (f.kind === 'switch') return s === 'true'
  if (f.kind === 'time') return s
  if (f.kind === 'coordinate' && !s.trim()) return ''
  const n = Number(s)
  return f.scale ? Math.round(n * f.scale) : n
}

export default function Rules() {
  const q = useApi<any[]>('/rules')
  const { isOwner } = useAuth()
  const [vals, setVals] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const stored = useMemo(() => Object.fromEntries((q.data ?? []).map((r) => [r.key, parse(r.value)])), [q.data])
  // Rules the page has no plain field for yet still show, with their own label, so nothing is hidden.
  const others: Field[] = (q.data ?? []).filter((r) => !KNOWN.has(r.key)).map((r) => ({ key: r.key, label: r.label, help: '', kind: typeof parse(r.value) === 'boolean' ? 'switch' : typeof parse(r.value) === 'number' ? 'number' : 'time' }))
  const groups = others.length ? [...GROUPS, { title: 'Other', sub: '', icon: Settings2, fields: others }] : GROUPS
  const fields = groups.flatMap((g) => g.fields).filter((f) => f.key in stored)
  const original = useMemo(() => Object.fromEntries(fields.map((f) => [f.key, toShown(f, stored[f.key])])), [stored]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { setVals(original) }, [original])
  const changed = fields.filter((f) => vals[f.key] !== undefined && vals[f.key] !== original[f.key])
  const bad = changed.filter((f) => {
    const v = vals[f.key].trim()
    const n = Number(v)
    if (f.kind === 'coordinate') return !!v && (!Number.isFinite(n) || Math.abs(n) > (f.max ?? 180))
    return (f.kind === 'number' || f.kind === 'money') && (!v || !Number.isFinite(n) || n < 0 || (f.max !== undefined && n > f.max))
  })

  const save = async () => {
    setBusy(true)
    try {
      for (const f of changed) await api(`/rules/${f.key}`, { method: 'PUT', body: { value: toStored(f, vals[f.key]) } })
      toast.success(`${changed.length} change${changed.length > 1 ? 's' : ''} saved`); q.reload()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }

  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => (
      <Page className="max-w-4xl pb-20">
        <PageHeader back="/settings" title="Checks & limits" sub={isOwner ? 'Set what can be posted automatically and what needs review. Every change is logged.' : 'Only the owner can change these.'} />
        {groups.map((g) => (
          <Section key={g.title} title={<span className="inline-flex items-center gap-2"><g.icon className="h-4 w-4" />{g.title}</span>} flush>
            {g.sub && <p className="border-b px-5 py-3 text-sm text-muted-foreground">{g.sub}</p>}
            {g.fields.filter((f) => f.key in stored).map((f) => {
              const v = vals[f.key] ?? ''
              return (
                <div key={f.key} className="flex flex-wrap items-center gap-x-6 gap-y-2 border-b px-5 py-4 last:border-b-0">
                  <label htmlFor={`r-${f.key}`} className="min-w-0 flex-1">
                    <div className="text-sm font-medium">{f.label}</div>
                    {f.help && <div className="text-xs text-muted-foreground">{f.help}</div>}
                  </label>
                  {f.kind === 'switch' ? (
                    <Switch id={`r-${f.key}`} disabled={!isOwner} checked={v === 'true'} onCheckedChange={(c) => setVals({ ...vals, [f.key]: String(c) })} />
                  ) : (
                    <div className="flex items-center gap-2">
                      {f.kind === 'money' && <span className="text-sm text-muted-foreground">₹</span>}
                      <Input id={`r-${f.key}`} disabled={!isOwner} type={f.kind === 'time' ? 'time' : 'text'} inputMode={f.kind === 'time' ? undefined : 'decimal'}
                        className={f.kind === 'money' ? 'h-9 w-36 text-right' : 'h-9 w-28 text-right'} value={v} onChange={(e) => setVals({ ...vals, [f.key]: e.target.value })} />
                      {f.unit && f.kind !== 'money' && <span className="w-14 text-sm text-muted-foreground">{f.unit}</span>}
                      {f.kind === 'money' && <span className="w-24 text-xs text-muted-foreground">{!isNaN(Number(v)) && v ? inr(Number(v)) : ''}</span>}
                    </div>
                  )}
                </div>
              )
            })}
          </Section>
        ))}
        {isOwner && changed.length > 0 && (
          <div className="sticky bottom-24 z-10 flex items-center justify-between gap-3 rounded-xl border bg-card px-5 py-3 shadow-lg">
            <span className="text-sm">{bad.length ? <span className="text-destructive">Check the value for {bad.map((f) => f.label).join(', ')}.</span> : `${changed.length} unsaved change${changed.length > 1 ? 's' : ''}`}</span>
            <div className="flex gap-2">
              <Button variant="outline" onClick={() => setVals(original)} disabled={busy}>Undo</Button>
              <Button onClick={save} disabled={busy || bad.length > 0}><BusyLabel busy={busy}>Save changes</BusyLabel></Button>
            </div>
          </div>
        )}
      </Page>
    )}</Loadable>
  )
}
