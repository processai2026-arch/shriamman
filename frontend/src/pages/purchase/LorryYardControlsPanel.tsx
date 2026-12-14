import { useState } from 'react'
import { toast } from 'sonner'
import { ShieldCheck, Camera, Video, Scale, UserCheck } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { dateTime, num } from '@/lib/format'
import { Section, Pill, ErrorBox, Choice } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { BusyLabel } from '@/components/ui/loader'

export type YardControls = {
  strict_gate: boolean
  gps_slots: {
    kind: string
    label: string
    status: string
    required: boolean
    document_id: number | null
    media: 'photo' | 'video' | null
    lat: number | null
    lng: number | null
    captured_at: string | null
    issues: string[]
    can_waive: boolean
    waiver: { actor: string | null; reason: string | null; at: string | null } | null
  }[]
  gps_completed_count: number
  gps_total_count: number
  scanner: {
    status: string
    checked_at: string | null
    checked_by_name: string | null
    notes: string | null
    waive_reason: string | null
  }
  weights: {
    origin_gross_kg: number | null
    origin_tare_kg: number | null
    theni_gross_kg: number | null
    theni_tare_kg: number | null
    tare_diff_kg: number | null
    gross_diff_kg: number | null
    tare_tolerance_kg: number
    gross_tolerance_kg: number
    tare_weight_variance: boolean
    gross_weight_variance: boolean
    variance_detected: boolean
    explanation_required: boolean
    explained: boolean
    explanation: string | null
    explained_at: string | null
    explained_by_name?: string | null
  }
  operator: {
    user_id: number | null
    name: string | null
    lorry_sequence_of_day: number
  }
}

async function getGeoMeta(): Promise<Record<string, string>> {
  const captured_at = new Date().toISOString()
  if (typeof navigator === 'undefined' || !navigator.geolocation) return { captured_at }
  return await new Promise((resolve) => {
    const timer = window.setTimeout(() => resolve({ captured_at }), 2500)
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        window.clearTimeout(timer)
        resolve({
          lat: String(pos.coords.latitude),
          lng: String(pos.coords.longitude),
          captured_at,
        })
      },
      () => {
        window.clearTimeout(timer)
        resolve({ captured_at })
      },
      { timeout: 2000, maximumAge: 60000 }
    )
  })
}

export function LorryYardControlsPanel({
  loadId,
  yard,
  documents,
  editable,
  canEditControls,
  openDocument,
  reload,
}: {
  loadId: number
  yard: YardControls | null | undefined
  documents: any[]
  editable: boolean
  canEditControls: boolean
  openDocument: (doc: any) => void
  reload: () => void | Promise<void>
}) {
  const { isOwner } = useAuth()
  const canAssignOp = canEditControls && editable
  const opsQ = useApi<any[]>(canAssignOp ? '/purchase/operators' : null)

  const [busySlot, setBusySlot] = useState<string | null>(null)
  const [waiveSlot, setWaiveSlot] = useState<{ kind: string; label: string } | null>(null)
  const [waiveReason, setWaiveReason] = useState('')

  const [scannerDialog, setScannerDialog] = useState<'issue' | 'waived' | null>(null)
  const [scannerNotes, setScannerNotes] = useState('')
  const [createIncident, setCreateIncident] = useState(true)

  const [weightEdit, setWeightEdit] = useState(false)
  const [wForm, setWForm] = useState({ origin_gross_kg: '', origin_tare_kg: '', theni_gross_kg: '', theni_tare_kg: '' })
  const [explanation, setExplanation] = useState('')
  const [selectedOp, setSelectedOp] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  if (!yard) return null

  const uploadSlotFile = async (slotKind: string, file: File) => {
    setBusySlot(slotKind); setError('')
    try {
      const geo = await getGeoMeta()
      const form = new FormData()
      form.append('file', file)
      form.append('load_id', String(loadId))
      form.append('doc_type', slotKind)
      form.append('source', 'upload')
      for (const [k, v] of Object.entries(geo)) form.append(k, v)
      await api('/documents', { form })
      toast.success('GPS yard evidence uploaded')
      await reload()
    } catch (e) {
      toast.error((e as Error).message)
    } finally {
      setBusySlot(null)
    }
  }

  const submitWaiveSlot = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!waiveSlot || !waiveReason.trim()) return
    setBusy(true)
    try {
      await api(`/purchase/lorries/${loadId}/evidence`, { body: { action: 'waive', kind: waiveSlot.kind, reason: waiveReason.trim() } })
      toast.success(`${waiveSlot.label} waived`)
      setWaiveSlot(null); setWaiveReason('')
      await reload()
    } catch (err) { toast.error((err as Error).message) } finally { setBusy(false) }
  }

  const runScanner = async (status: 'ok' | 'issue' | 'waived') => {
    setBusy(true); setError('')
    try {
      await api(`/purchase/lorries/${loadId}/scanner-check`, {
        body: {
          status,
          notes: scannerNotes.trim() || undefined,
          reason: status === 'waived' ? scannerNotes.trim() : undefined,
          create_incident: status === 'issue' ? createIncident : false,
        },
      })
      toast.success(status === 'ok' ? 'Ultra Scanner signed off OK' : status === 'issue' ? 'Scanner issue flagged to owner' : 'Scanner check waived')
      setScannerDialog(null); setScannerNotes('')
      await reload()
    } catch (err) { toast.error((err as Error).message) } finally { setBusy(false) }
  }

  const saveWeights = async (e: React.FormEvent) => {
    e.preventDefault()
    setBusy(true)
    try {
      await api(`/purchase/lorries/${loadId}/weights`, { body: wForm })
      toast.success('Gross and tare weighments saved')
      setWeightEdit(false)
      await reload()
    } catch (err) { toast.error((err as Error).message) } finally { setBusy(false) }
  }

  const saveExplanation = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!explanation.trim()) return
    setBusy(true)
    try {
      await api(`/purchase/lorries/${loadId}/weight-explanation`, { body: { explanation: explanation.trim() } })
      toast.success('Weight variance explanation saved')
      setExplanation('')
      await reload()
    } catch (err) { toast.error((err as Error).message) } finally { setBusy(false) }
  }

  const assignOperator = async () => {
    if (!selectedOp) return
    setBusy(true)
    try {
      await api(`/purchase/lorries/${loadId}/operator`, { method: 'PUT', body: { operator_user_id: Number(selectedOp) } })
      toast.success('Loading operator updated')
      setSelectedOp('')
      await reload()
    } catch (err) { toast.error((err as Error).message) } finally { setBusy(false) }
  }

  const w = yard.weights
  const opOptions = (opsQ.data ?? []).map((u) => ({ value: String(u.id), label: `${u.name} (${u.role})` }))

  return (
    <div className="space-y-6">
      <Section
        title={`Yard Operator & GPS Photo/Video Controls (${yard.gps_completed_count}/${yard.gps_total_count})`}
        actions={<Pill s={yard.gps_completed_count === 4 ? 'ok' : 'pending'} label={yard.strict_gate ? 'Strict gate on' : 'KPI tracked'} />}
      >
        <div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-muted/20 p-3 text-sm">
          <div className="flex items-center gap-2">
            <UserCheck className="h-4 w-4 text-primary" />
            <span>Loading operator: <strong>{yard.operator.name ?? 'Unassigned'}</strong></span>
            <span className="rounded bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary">Lorry #{yard.operator.lorry_sequence_of_day} of day</span>
          </div>
          {canAssignOp && opOptions.length > 0 && (
            <div className="flex items-center gap-2">
              <div className="w-52">
                <Choice value={selectedOp} onChange={setSelectedOp} placeholder="Assign / change operator…" options={opOptions} disabled={busy} />
              </div>
              <Button size="sm" variant="outline" disabled={busy || !selectedOp} onClick={() => void assignOperator()}>Assign</Button>
            </div>
          )}
        </div>

        <ul className="divide-y">
          {yard.gps_slots.map((slot) => {
            const doc = documents.find((d) => Number(d.id) === Number(slot.document_id))
            const isClean = slot.kind === 'gps_clean_area'
            return (
              <li key={slot.kind} className="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                <div>
                  <div className="flex items-center gap-2">
                    {isClean ? <Video className="h-4 w-4 text-muted-foreground" /> : <Camera className="h-4 w-4 text-muted-foreground" />}
                    <span className="font-medium">{slot.label}</span>
                    <Pill s={slot.status} />
                    {slot.media && <span className="rounded bg-muted px-1.5 py-0.5 text-[11px] uppercase">{slot.media}</span>}
                  </div>
                  {(slot.lat != null || slot.captured_at) && (
                    <p className="mt-0.5 text-xs text-muted-foreground">
                      {slot.lat != null && slot.lng != null ? `GPS ${slot.lat.toFixed(5)}, ${slot.lng.toFixed(5)}` : 'No GPS coordinates'}
                      {slot.captured_at ? ` · ${dateTime(slot.captured_at)}` : ''}
                    </p>
                  )}
                  {slot.issues.map((iss) => <p key={iss} className="text-xs text-destructive">{iss}</p>)}
                  {slot.waiver && <p className="text-xs text-muted-foreground">Waived by {slot.waiver.actor ?? 'Owner'}{slot.waiver.reason ? ` · ${slot.waiver.reason}` : ''}</p>}
                </div>
                <div className="flex flex-wrap items-center gap-2">
                  {doc && <Button size="sm" variant="ghost" onClick={() => openDocument(doc)}>View {slot.media === 'video' ? 'video' : 'photo'}</Button>}
                  {canEditControls && editable && (
                    <label className="inline-flex cursor-pointer items-center">
                      <input
                        type="file"
                        className="sr-only"
                        accept={isClean ? 'image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime' : 'image/jpeg,image/png,image/webp'}
                        disabled={busySlot === slot.kind}
                        onChange={(e) => {
                          const f = e.target.files?.[0]
                          e.target.value = ''
                          if (f) void uploadSlotFile(slot.kind, f)
                        }}
                      />
                      <span className="inline-flex h-8 items-center rounded-md border bg-background px-3 text-xs font-medium hover:bg-muted">
                        {busySlot === slot.kind ? 'Uploading…' : slot.document_id ? 'Replace' : isClean ? 'Upload Photo/Video' : 'Upload GPS Photo'}
                      </span>
                    </label>
                  )}
                  {isOwner && editable && slot.can_waive && (
                    <Button size="sm" variant="outline" onClick={() => { setWaiveReason(''); setWaiveSlot({ kind: slot.kind, label: slot.label }) }}>Waive</Button>
                  )}
                </div>
              </li>
            )
          })}
        </ul>
      </Section>

      <Section
        title="Lorry Ultra Scanner Sign-Off"
        actions={<Pill s={yard.scanner.status} label={yard.scanner.status === 'ok' ? 'Checked OK' : yard.scanner.status === 'issue' ? 'Anomaly Flagged' : yard.scanner.status === 'waived' ? 'Waived' : 'Pending'} />}
      >
        <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
          <div className="space-y-1">
            <div className="flex items-center gap-2">
              <ShieldCheck className="h-4 w-4 text-primary" />
              <span>{yard.scanner.checked_by_name ? `Checked by ${yard.scanner.checked_by_name} · ${dateTime(yard.scanner.checked_at)}` : 'Awaiting Ultra Scanner verification at yard.'}</span>
            </div>
            {yard.scanner.notes && <p className="text-muted-foreground">Notes: {yard.scanner.notes}</p>}
            {yard.scanner.waive_reason && <p className="text-muted-foreground">Waiver reason: {yard.scanner.waive_reason}</p>}
          </div>
          {canEditControls && editable && (
            <div className="flex flex-wrap gap-2">
              <Button size="sm" variant="outline" disabled={busy} onClick={() => void runScanner('ok')}>Mark Scanner OK</Button>
              <Button size="sm" variant="destructive" disabled={busy} onClick={() => { setScannerNotes(''); setCreateIncident(true); setScannerDialog('issue') }}>Flag Issue</Button>
              {isOwner && <Button size="sm" variant="ghost" disabled={busy} onClick={() => { setScannerNotes(''); setScannerDialog('waived') }}>Owner Waive</Button>}
            </div>
          )}
        </div>
      </Section>

      <Section
        title="Tare (Empty) & Gross (Loaded) Weight ±50 kg Cross-Check"
        actions={canEditControls && editable && (
          <Button size="sm" variant="outline" onClick={() => {
            setWForm({
              origin_gross_kg: w.origin_gross_kg != null ? String(w.origin_gross_kg) : '',
              origin_tare_kg: w.origin_tare_kg != null ? String(w.origin_tare_kg) : '',
              theni_gross_kg: w.theni_gross_kg != null ? String(w.theni_gross_kg) : '',
              theni_tare_kg: w.theni_tare_kg != null ? String(w.theni_tare_kg) : '',
            })
            setWeightEdit(true)
          }}>Update Weighment</Button>
        )}
      >
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                <th className="py-2 pr-3">Weight Basis</th>
                <th className="py-2 px-3 text-right">Origin (kg)</th>
                <th className="py-2 px-3 text-right">Theni (kg)</th>
                <th className="py-2 px-3 text-right">Diff (kg)</th>
                <th className="py-2 pl-3">Tolerance Check</th>
              </tr>
            </thead>
            <tbody className="divide-y">
              <tr>
                <td className="py-2 pr-3 font-medium">Loaded (Gross)</td>
                <td className="py-2 px-3 text-right tabular-nums">{w.origin_gross_kg != null ? num(w.origin_gross_kg) : '—'}</td>
                <td className="py-2 px-3 text-right tabular-nums">{w.theni_gross_kg != null ? num(w.theni_gross_kg) : '—'}</td>
                <td className={`py-2 px-3 text-right tabular-nums font-medium ${w.gross_weight_variance ? 'text-destructive' : ''}`}>
                  {w.gross_diff_kg != null ? `${w.gross_diff_kg >= 0 ? '+' : ''}${num(w.gross_diff_kg)}` : '—'}
                </td>
                <td className="py-2 pl-3">
                  {w.gross_diff_kg == null ? <span className="text-muted-foreground">Not compared</span>
                    : w.gross_weight_variance ? <Pill s="issue" label={`> ±${w.gross_tolerance_kg} kg`} />
                      : <Pill s="ok" label="Within ±50 kg" />}
                </td>
              </tr>
              <tr>
                <td className="py-2 pr-3 font-medium">Empty (Tare)</td>
                <td className="py-2 px-3 text-right tabular-nums">{w.origin_tare_kg != null ? num(w.origin_tare_kg) : '—'}</td>
                <td className="py-2 px-3 text-right tabular-nums">{w.theni_tare_kg != null ? num(w.theni_tare_kg) : '—'}</td>
                <td className={`py-2 px-3 text-right tabular-nums font-medium ${w.tare_weight_variance ? 'text-destructive' : ''}`}>
                  {w.tare_diff_kg != null ? `${w.tare_diff_kg >= 0 ? '+' : ''}${num(w.tare_diff_kg)}` : '—'}
                </td>
                <td className="py-2 pl-3">
                  {w.tare_diff_kg == null ? <span className="text-muted-foreground">Not compared</span>
                    : w.tare_weight_variance ? <Pill s="issue" label={`> ±${w.tare_tolerance_kg} kg`} />
                      : <Pill s="ok" label="Within ±50 kg" />}
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        {w.explained && (
          <div className="mt-3 rounded-lg border bg-emerald-50/50 p-3 text-sm">
            <div className="font-medium text-emerald-800">Operator explanation recorded{w.explained_by_name ? ` by ${w.explained_by_name}` : ''}</div>
            <div className="mt-0.5 text-muted-foreground">{w.explanation}</div>
          </div>
        )}

        {w.explanation_required && (
          <div className="mt-3 rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm">
            <div className="flex items-center gap-2 font-semibold text-destructive">
              <Scale className="h-4 w-4" />Mandatory Operator Explanation Required (&gt; ±50 kg difference)
            </div>
            {canEditControls && editable && (
              <form onSubmit={saveExplanation} className="mt-2 space-y-2">
                <Textarea required rows={2} value={explanation} onChange={(e) => setExplanation(e.target.value)} maxLength={1000}
                  placeholder="Explain why empty (tare) or loaded (gross) weight differed by more than 50 kg…" disabled={busy} />
                <Button size="sm" type="submit" disabled={busy || !explanation.trim()}>
                  <BusyLabel busy={busy}>Submit explanation</BusyLabel>
                </Button>
              </form>
            )}
          </div>
        )}
      </Section>

      {error && <ErrorBox>{error}</ErrorBox>}

      <Dialog open={!!waiveSlot} onOpenChange={(o) => { if (!o && !busy) setWaiveSlot(null) }}>
        <DialogContent>
          <DialogHeader><DialogTitle>Waive {waiveSlot?.label}</DialogTitle></DialogHeader>
          <form onSubmit={submitWaiveSlot} className="space-y-3">
            <Textarea required rows={2} placeholder="Owner waiver reason…" value={waiveReason} onChange={(e) => setWaiveReason(e.target.value)} maxLength={500} />
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setWaiveSlot(null)}>Cancel</Button>
              <Button type="submit" disabled={busy || !waiveReason.trim()}><BusyLabel busy={busy}>Save waiver</BusyLabel></Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={!!scannerDialog} onOpenChange={(o) => { if (!o && !busy) setScannerDialog(null) }}>
        <DialogContent>
          <DialogHeader><DialogTitle>{scannerDialog === 'issue' ? 'Flag Lorry Ultra Scanner Anomaly' : 'Waive Ultra Scanner Check'}</DialogTitle></DialogHeader>
          <form onSubmit={(e) => { e.preventDefault(); if (scannerDialog) void runScanner(scannerDialog) }} className="space-y-3">
            <Textarea required rows={3} value={scannerNotes} onChange={(e) => setScannerNotes(e.target.value)} maxLength={1000}
              placeholder={scannerDialog === 'issue' ? 'Describe the anomaly detected by the scanner…' : 'Owner reason to waive scanner check…'} />
            {scannerDialog === 'issue' && (
              <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={createIncident} onChange={(e) => setCreateIncident(e.target.checked)} />
                Also log a Theft Suspicion entry in Problem Creating Box
              </label>
            )}
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setScannerDialog(null)}>Cancel</Button>
              <Button type="submit" variant={scannerDialog === 'issue' ? 'destructive' : 'default'} disabled={busy || !scannerNotes.trim()}>
                <BusyLabel busy={busy}>{scannerDialog === 'issue' ? 'Flag Anomaly' : 'Confirm Waiver'}</BusyLabel>
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={weightEdit} onOpenChange={(o) => { if (!o && !busy) setWeightEdit(false) }}>
        <DialogContent>
          <DialogHeader><DialogTitle>Update Origin &amp; Theni Gross / Tare Weights</DialogTitle></DialogHeader>
          <form onSubmit={saveWeights} className="space-y-3">
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="space-y-1 text-sm"><span>Origin Gross (kg)</span>
                <Input type="number" step="0.001" min="0" value={wForm.origin_gross_kg} onChange={(e) => setWForm((f) => ({ ...f, origin_gross_kg: e.target.value }))} /></label>
              <label className="space-y-1 text-sm"><span>Origin Tare (kg)</span>
                <Input type="number" step="0.001" min="0" value={wForm.origin_tare_kg} onChange={(e) => setWForm((f) => ({ ...f, origin_tare_kg: e.target.value }))} /></label>
              <label className="space-y-1 text-sm"><span>Theni Gross (kg)</span>
                <Input type="number" step="0.001" min="0" value={wForm.theni_gross_kg} onChange={(e) => setWForm((f) => ({ ...f, theni_gross_kg: e.target.value }))} /></label>
              <label className="space-y-1 text-sm"><span>Theni Tare (kg)</span>
                <Input type="number" step="0.001" min="0" value={wForm.theni_tare_kg} onChange={(e) => setWForm((f) => ({ ...f, theni_tare_kg: e.target.value }))} /></label>
            </div>
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setWeightEdit(false)}>Cancel</Button>
              <Button type="submit" disabled={busy}><BusyLabel busy={busy}>Save weighments</BusyLabel></Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  )
}
