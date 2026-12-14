import { useEffect, useState } from 'react'
import { toast } from 'sonner'
import { Clock, RotateCcw } from 'lucide-react'
import { api } from '@/lib/api'
import { useAuth } from '@/contexts/Auth'
import { num } from '@/lib/format'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { BusyLabel } from '@/components/ui/loader'
import { cn } from '@/lib/utils'

export type YieldProposalRow = {
  output_kind: string
  label: string
  tamil_hint?: string | null
  stock_item_id?: number | null
  stock_item_name?: string | null
  bag_kg?: number | null
  standard_pct: number
  suggested_kg: number
  suggested_bags?: number | null
  loose_kg?: number | null
  tolerance_pct: number
  tolerance_kg?: number
}

export type YieldProposal = {
  batch_id: number
  batch_no: string
  status?: string
  input_item?: string
  godown?: string
  fg_godown_name?: string
  input_kg: number
  expected_dal_pct?: number
  expected_basis?: string | null
  alert_hours?: number
  elapsed_hours?: number
  is_ready?: boolean
  ready_snoozed_until?: string | null
  rows: YieldProposalRow[]
  defaults?: Record<string, number>
}

export function YieldBreakdownEditor({
  batchId,
  initialProposal,
  onFinished,
  onSnoozed,
  onCancel,
  compact = false,
}: {
  batchId: number
  initialProposal?: YieldProposal | null
  onFinished?: (res: any) => void
  onSnoozed?: (res: any) => void
  onCancel?: () => void
  compact?: boolean
}) {
  const { isOwner, me } = useAuth()
  const canMill = isOwner || ['manager', 'mill'].includes(me?.role ?? '')
  const [proposal, setProposal] = useState<YieldProposal | null>(initialProposal ?? null)
  const [loading, setLoading] = useState(!initialProposal)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [weights, setWeights] = useState<Record<string, string>>({})
  const [totalLossApproved, setTotalLossApproved] = useState(false)
  const [lossReason, setLossReason] = useState('')
  const [busy, setBusy] = useState<'finish' | 'snooze' | null>(null)
  const [doneText, setDoneText] = useState<string | null>(null)

  const seedDefaults = (p: YieldProposal) => {
    const next: Record<string, string> = {}
    for (const r of p.rows) {
      next[r.output_kind] = String(r.suggested_kg ?? 0)
    }
    setWeights(next)
    setTotalLossApproved(false)
    setLossReason('')
  }

  useEffect(() => {
    if (initialProposal) {
      setProposal(initialProposal)
      seedDefaults(initialProposal)
      setLoading(false)
      return
    }
    let alive = true
    setLoading(true)
    setLoadError(null)
    api<YieldProposal>(`/stock/milling/${batchId}/yield-proposal`)
      .then((res) => {
        if (!alive) return
        setProposal(res)
        seedDefaults(res)
      })
      .catch((e: any) => {
        if (!alive) return
        setLoadError(e?.message ?? 'Could not load yield breakdown.')
      })
      .finally(() => {
        if (alive) setLoading(false)
      })
    return () => {
      alive = false
    }
  }, [batchId, initialProposal])

  if (loading) {
    return <div className="p-3 text-xs text-muted-foreground">Loading pre-filled yield breakdown…</div>
  }
  if (loadError || !proposal) {
    return <div className="rounded-md bg-destructive/10 p-3 text-xs text-destructive">{loadError ?? 'Yield breakdown unavailable.'}</div>
  }

  const inputKg = Number(proposal.input_kg || 0)
  const rows = proposal.rows ?? []
  const parsedValid = rows.every((r) => {
    const raw = (weights[r.output_kind] ?? '').trim()
    return raw !== '' && Number.isFinite(Number(raw)) && Number(raw) >= 0
  })
  const lossRaw = (weights.loss ?? '').trim()
  const lossEntered = lossRaw !== '' && Number.isFinite(Number(lossRaw)) && Number(lossRaw) >= 0
  const saleable = rows.reduce((acc, r) => acc + (r.output_kind === 'loss' ? 0 : Number(weights[r.output_kind] || 0)), 0)
  const total = rows.reduce((acc, r) => acc + Number(weights[r.output_kind] || 0), 0)
  const unaccounted = Math.round((inputKg - total) * 1000) / 1000
  const maxUnaccounted = Math.max(1, Math.round(inputKg * 0.005 * 1000) / 1000)
  const exceedsInput = total > inputKg * 1.001
  const needsTotalLossOverride = saleable <= 0
  const needsVarianceOverride = saleable > 0 && unaccounted > maxUnaccounted
  const needsOwnerOverride = needsTotalLossOverride || needsVarianceOverride

  const canClose = canMill && parsedValid && lossEntered && !exceedsInput && !doneText
    && proposal.status !== 'done' && proposal.status !== 'cancelled'
    && (needsOwnerOverride ? (isOwner && totalLossApproved && lossReason.trim().length > 0) : true)

  const submitFinish = async () => {
    if (!canClose) return
    setBusy('finish')
    try {
      const outputs = Object.fromEntries(rows.map((r) => [r.output_kind, Number(weights[r.output_kind] ?? 0)]))
      const body: Record<string, any> = { outputs }
      if (needsOwnerOverride) {
        body.total_loss_approved = true
        body.loss_reason = lossReason.trim()
      }
      const res = await api<any>(`/stock/milling/${proposal.batch_id}/finish`, { body })
      const msg = `Batch ${proposal.batch_no} closed · dal ${res.dal_pct ?? ''}% posted to ${proposal.fg_godown_name ?? 'FG store'}`
      setDoneText(msg)
      toast.success(msg)
      onFinished?.(res)
    } catch (e: any) {
      toast.error(e?.message ?? 'Failed to close milling batch.')
    } finally {
      setBusy(null)
    }
  }

  const snooze = async (hours = 6) => {
    setBusy('snooze')
    try {
      const res = await api<any>(`/stock/milling/${proposal.batch_id}/snooze`, { body: { hours } })
      toast.success(res.noted_message ?? `Reminder snoozed for ${hours} hours`)
      onSnoozed?.(res)
    } catch (e: any) {
      toast.error(e?.message ?? 'Could not snooze batch reminder.')
    } finally {
      setBusy(null)
    }
  }

  return (
    <div className={cn('space-y-3', compact ? 'text-xs' : 'text-sm')}>
      <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-muted/30 px-3 py-2">
        <div className="space-y-0.5">
          <div className="font-semibold">
            {proposal.batch_no} · {proposal.input_item} ({num(inputKg, 3)} kg)
          </div>
          <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
            <span className="inline-flex items-center gap-1">
              <Clock className="h-3 w-3" />
              {num(proposal.elapsed_hours ?? 0, 1)}h / {proposal.alert_hours ?? 48}h
            </span>
            {proposal.is_ready && (
              <span className="rounded-full bg-success/15 px-2 py-0.5 text-[11px] font-medium text-success">
                48h Ready
              </span>
            )}
            <span>FG Godown: {proposal.fg_godown_name ?? 'FG store'}</span>
          </div>
        </div>
        <Button type="button" size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => seedDefaults(proposal)} disabled={!!busy || !!doneText}>
          <RotateCcw className="mr-1 h-3 w-3" />Reset defaults
        </Button>
      </div>

      <div className="divide-y rounded-lg border">
        {rows.map((r) => {
          const val = Number(weights[r.output_kind] || 0)
          const actualPct = inputKg > 0 ? (val / inputKg) * 100 : 0
          const outOfRange = Math.abs(actualPct - r.standard_pct) > r.tolerance_pct
          const bagKg = r.bag_kg ? Number(r.bag_kg) : 0
          const wholeBags = bagKg > 0 ? Math.floor(val / bagKg) : 0
          const loose = bagKg > 0 ? Math.round((val - wholeBags * bagKg) * 1000) / 1000 : 0
          return (
            <div key={r.output_kind} className="grid grid-cols-1 gap-2 px-3 py-2 sm:grid-cols-[1fr_auto] sm:items-center">
              <div className="min-w-0">
                <div className="flex flex-wrap items-baseline gap-1.5">
                  <span className="font-medium">{r.label}</span>
                  {r.tamil_hint && <span className="text-xs text-muted-foreground">({r.tamil_hint})</span>}
                  <span className={cn('text-[11px] tabular-nums', outOfRange ? 'font-medium text-warning' : 'text-muted-foreground')}>
                    · {num(actualPct, 1)}% (std {num(r.standard_pct, 1)}% ±{num(r.tolerance_pct, 1)})
                  </span>
                </div>
                <div className="text-[11px] text-muted-foreground">
                  {r.stock_item_name ? (
                    <>
                      → {r.stock_item_name}
                      {bagKg > 0 && ` · ${wholeBags} bags × ${num(bagKg)} kg${loose > 0 ? ` + ${num(loose, 3)} kg loose` : ''}`}
                    </>
                  ) : (
                    r.output_kind === 'loss' ? 'Process / moisture loss (no stock item)' : 'Standard output'
                  )}
                </div>
              </div>
              <div className="flex items-center gap-1.5">
                <Input
                  aria-label={`${r.label} weight in kg`}
                  inputMode="decimal"
                  type="number"
                  min="0"
                  step="0.001"
                  disabled={!!busy || !!doneText || !canMill}
                  className={cn('h-8 w-28 text-right tabular-nums', compact && 'text-xs')}
                  value={weights[r.output_kind] ?? ''}
                  onChange={(e) => setWeights((prev) => ({ ...prev, [r.output_kind]: e.target.value }))}
                />
                <span className="text-xs text-muted-foreground">kg</span>
              </div>
            </div>
          )
        })}
      </div>

      <div className="rounded-lg bg-muted/30 px-3 py-2 text-xs text-muted-foreground">
        Saleable <span className="font-medium text-foreground">{num(saleable, 3)} kg</span> · Total weighed{' '}
        <span className="font-medium text-foreground">{num(total, 3)}</span> of {num(inputKg, 3)} kg · Unaccounted{' '}
        <span className={cn('font-medium', unaccounted > maxUnaccounted ? 'text-destructive' : 'text-foreground')}>{num(unaccounted, 3)} kg</span>
      </div>

      {exceedsInput && (
        <p className="text-xs text-destructive">Total weighed outputs ({num(total, 3)} kg) exceed input ({num(inputKg, 3)} kg).</p>
      )}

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
        <p className="text-xs text-destructive">Outputs leave {num(unaccounted, 3)} kg unaccounted. Adjust weights or ask the owner to approve variance.</p>
      ))}

      {!canMill && (
        <p className="text-xs text-muted-foreground">Ask a manager or mill supervisor to confirm and post to stock.</p>
      )}

      {doneText ? (
        <div className="rounded-md bg-success/10 px-3 py-2 text-xs font-medium text-success">{doneText}</div>
      ) : (
        <div className="flex flex-wrap justify-end gap-2">
          {onCancel && <Button type="button" size="sm" variant="ghost" onClick={onCancel} disabled={!!busy}>Cancel</Button>}
          {canMill && proposal.status !== 'done' && (
            <Button type="button" size="sm" variant="outline" onClick={() => void snooze(6)} disabled={!!busy}>
              <BusyLabel busy={busy === 'snooze'}>Snooze 6h</BusyLabel>
            </Button>
          )}
          <Button type="button" size="sm" onClick={() => void submitFinish()} disabled={!!busy || !canClose}>
            <BusyLabel busy={busy === 'finish'}>Confirm & Post to Stock</BusyLabel>
          </Button>
        </div>
      )}
    </div>
  )
}
