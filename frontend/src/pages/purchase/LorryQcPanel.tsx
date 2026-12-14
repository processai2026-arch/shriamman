import { useState } from 'react'
import { toast } from 'sonner'
import { ClipboardCheck, AlertTriangle } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { dateTime, num } from '@/lib/format'
import { Section, Pill, ErrorBox } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { BusyLabel } from '@/components/ui/loader'

const DEFECT_OPTIONS = [
  ['small_grain', 'Small grain (Podi)'],
  ['mud', 'Mud (Mannu)'],
  ['dust', 'Dust (Thoosi)'],
  ['damaged_bags', 'Damaged bags'],
  ['foreign_matter', 'Foreign matter'],
] as const

export function LorryQcPanel({ load, onSaved }: { load: any; onSaved: () => void | Promise<void> }) {
  const { me, isOwner, seesMoney } = useAuth()
  const canSubmit = (isOwner || ['qc', 'mill', 'manager'].includes(me?.role ?? '')) && load.status !== 'rejected'
  const q = useApi<any>(`/purchase/lorries/${load.id}/qc-report`)

  const latest = q.data?.latest ?? load.qc_report
  const permissible = Number(q.data?.permissible_shortage_kg ?? 50)

  const [status, setStatus] = useState<'ok' | 'issues_found'>('ok')
  const [originKg, setOriginKg] = useState<string>(() => load.origin_net_kg != null ? String(load.origin_net_kg) : '')
  const [theniKg, setTheniKg] = useState<string>(() => load.theni_net_kg != null ? String(load.theni_net_kg) : '')
  const [defects, setDefects] = useState<Record<string, boolean>>({})
  const [moisturePct, setMoisturePct] = useState('')
  const [mesh6G, setMesh6G] = useState('')
  const [mesh4G, setMesh4G] = useState('')
  const [deductionPerKg, setDeductionPerKg] = useState('')
  const [notes, setNotes] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const oVal = originKg !== '' ? Number(originKg) : null
  const tVal = theniKg !== '' ? Number(theniKg) : null
  const previewShortage = oVal != null && tVal != null ? Math.max(0, oVal - tVal) : 0
  const previewClaimable = Math.max(0, previewShortage - permissible)

  const submit = async (e: React.FormEvent) => {
    e.preventDefault()
    setBusy(true); setError('')
    try {
      await api(`/purchase/lorries/${load.id}/qc-report`, {
        body: {
          status,
          origin_weight_kg: originKg !== '' ? Number(originKg) : undefined,
          theni_weight_kg: theniKg !== '' ? Number(theniKg) : undefined,
          ...defects,
          moisture_pct: moisturePct !== '' ? Number(moisturePct) : undefined,
          mesh6_g: mesh6G !== '' ? Number(mesh6G) : undefined,
          mesh4_g: mesh4G !== '' ? Number(mesh4G) : undefined,
          ...(seesMoney && deductionPerKg !== '' ? { suggested_deduction_per_kg: Number(deductionPerKg) } : {}),
          notes: notes.trim() || undefined,
        },
      })
      toast.success(status === 'issues_found' ? 'QC issues logged and owner alerted' : 'QC inspection saved OK')
      setNotes('')
      await Promise.all([q.reload(), onSaved()])
    } catch (err) {
      setError((err as Error).message)
    } finally {
      setBusy(false)
    }
  }

  const reports = q.data?.reports ?? []

  return (
    <div className="space-y-6">
      {latest && (
        <Section
          title="Latest Quality Control Report"
          actions={<Pill s={latest.status} label={latest.status === 'issues_found' ? 'Issues Found' : 'QC Passed'} />}
        >
          <div className="grid gap-4 text-sm sm:grid-cols-3">
            <div>
              <div className="text-xs text-muted-foreground">Shortage vs Permissible ({permissible} kg)</div>
              <div className="font-semibold tabular-nums">
                {num(latest.shortage_kg)} kg short · {Number(latest.claimable_shortage_kg) > 0
                  ? <span className="text-destructive">{num(latest.claimable_shortage_kg)} kg claimable</span>
                  : 'Within tolerance'}
              </div>
            </div>
            <div>
              <div className="text-xs text-muted-foreground">Inspected by</div>
              <div className="font-medium">{latest.inspected_by_name} · {dateTime(latest.inspected_at)}</div>
            </div>
            <div>
              <div className="text-xs text-muted-foreground">Owner Review</div>
              <div className="font-medium">{latest.owner_reviewed_at ? `Reviewed by ${latest.owner_reviewed_by_name ?? 'Owner'}` : latest.status === 'issues_found' ? 'Pending owner review' : 'Cleared'}</div>
            </div>
          </div>
          {latest.defects_json && Object.keys(latest.defects_json).length > 0 && (
            <div className="mt-3 flex flex-wrap gap-1.5 text-xs">
              {DEFECT_OPTIONS.filter(([k]) => latest.defects_json[k]).map(([, lbl]) => (
                <span key={lbl} className="rounded border border-amber-200 bg-amber-50 px-2 py-0.5 text-amber-800">{lbl}</span>
              ))}
              {latest.defects_json.moisture_pct != null && <span className="rounded border bg-muted px-2 py-0.5">Moisture {latest.defects_json.moisture_pct}%</span>}
              {latest.defects_json.mesh6_g != null && <span className="rounded border bg-muted px-2 py-0.5">6-mesh {latest.defects_json.mesh6_g} g</span>}
              {latest.defects_json.mesh4_g != null && <span className="rounded border bg-muted px-2 py-0.5">4-mesh {latest.defects_json.mesh4_g} g</span>}
            </div>
          )}
          {seesMoney && latest.suggested_deduction_per_kg != null && (
            <p className="mt-2 text-sm font-medium text-destructive">Suggested deduction: ₹{latest.suggested_deduction_per_kg}/kg</p>
          )}
          {latest.notes && <p className="mt-2 text-sm text-muted-foreground">{latest.notes}</p>}
        </Section>
      )}

      {canSubmit && (
        <Section title="Submit Quality Control Inspection" actions={<ClipboardCheck className="h-4 w-4 text-primary" />}>
          <form onSubmit={submit} className="space-y-4">
            <div className="flex flex-wrap gap-3">
              <Button type="button" variant={status === 'ok' ? 'default' : 'outline'} onClick={() => setStatus('ok')}>
                Quality OK (No Issues)
              </Button>
              <Button type="button" variant={status === 'issues_found' ? 'destructive' : 'outline'} onClick={() => setStatus('issues_found')}>
                <AlertTriangle className="h-4 w-4" />Issues Found (Alert Owner)
              </Button>
            </div>

            <div className="grid gap-3 sm:grid-cols-3">
              <label className="space-y-1 text-sm">
                <span>Origin Weight (kg)</span>
                <Input type="number" step="0.001" min="0" value={originKg} onChange={(e) => setOriginKg(e.target.value)} disabled={busy} />
              </label>
              <label className="space-y-1 text-sm">
                <span>Theni Weight (kg)</span>
                <Input type="number" step="0.001" min="0" value={theniKg} onChange={(e) => setTheniKg(e.target.value)} disabled={busy} />
              </label>
              <div className="rounded-lg border bg-muted/20 p-2.5 text-sm">
                <div className="text-xs text-muted-foreground">Auto Shortage Check ({permissible} kg free)</div>
                <div className="font-semibold tabular-nums">
                  {num(previewShortage)} kg · {previewClaimable > 0 ? <span className="text-destructive">{num(previewClaimable)} kg claimable</span> : 'Within 50 kg'}
                </div>
              </div>
            </div>

            <div className="space-y-1.5 text-sm">
              <div className="font-medium">Grain &amp; Bag Defects</div>
              <div className="flex flex-wrap gap-4">
                {DEFECT_OPTIONS.map(([key, label]) => (
                  <label key={key} className="flex items-center gap-2">
                    <input
                      type="checkbox"
                      checked={!!defects[key]}
                      disabled={busy}
                      onChange={(e) => setDefects((d) => ({ ...d, [key]: e.target.checked }))}
                    />
                    <span>{label}</span>
                  </label>
                ))}
              </div>
            </div>

            <div className="grid gap-3 sm:grid-cols-4">
              <label className="space-y-1 text-sm">
                <span>Moisture %</span>
                <Input type="number" step="0.01" min="0" max="100" value={moisturePct} onChange={(e) => setMoisturePct(e.target.value)} disabled={busy} />
              </label>
              <label className="space-y-1 text-sm">
                <span>6-mesh sample (g)</span>
                <Input type="number" step="0.01" min="0" value={mesh6G} onChange={(e) => setMesh6G(e.target.value)} disabled={busy} />
              </label>
              <label className="space-y-1 text-sm">
                <span>4-mesh sample (g)</span>
                <Input type="number" step="0.01" min="0" value={mesh4G} onChange={(e) => setMesh4G(e.target.value)} disabled={busy} />
              </label>
              {seesMoney && (
                <label className="space-y-1 text-sm">
                  <span>Suggested deduction (₹/kg)</span>
                  <Input type="number" step="0.01" min="0" value={deductionPerKg} onChange={(e) => setDeductionPerKg(e.target.value)} disabled={busy} />
                </label>
              )}
            </div>

            <label className="block space-y-1 text-sm">
              <span>Inspection Notes</span>
              <Textarea rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={2000} disabled={busy}
                placeholder="Physical observations on sample quality, moisture, torn bags, etc." />
            </label>

            {error && <ErrorBox>{error}</ErrorBox>}
            <Button type="submit" variant={status === 'issues_found' ? 'destructive' : 'default'} disabled={busy}>
              <BusyLabel busy={busy}>{status === 'issues_found' ? 'Submit Issues & Alert Owner' : 'Submit QC Report'}</BusyLabel>
            </Button>
          </form>
        </Section>
      )}

      {reports.length > 1 && (
        <Section title={`Inspection History (${reports.length})`}>
          <ul className="divide-y text-sm">
            {reports.map((r: any) => (
              <li key={r.id} className="flex flex-wrap items-center justify-between gap-2 py-2.5">
                <div>
                  <span className="font-medium">{r.inspected_by_name}</span> · <span className="text-muted-foreground">{dateTime(r.inspected_at)}</span>
                  {r.notes && <p className="text-xs text-muted-foreground">{r.notes}</p>}
                </div>
                <div className="flex items-center gap-2">
                  <span className="text-xs tabular-nums">{num(r.shortage_kg)} kg short ({num(r.claimable_shortage_kg)} kg claimable)</span>
                  <Pill s={r.status} />
                </div>
              </li>
            ))}
          </ul>
        </Section>
      )}
    </div>
  )
}
