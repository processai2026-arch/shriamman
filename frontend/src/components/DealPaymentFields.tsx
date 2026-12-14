import { useAuth } from '@/contexts/Auth'
import { useApi } from '@/lib/useApi'
import { date, inr, kg } from '@/lib/format'
import { Choice } from '@/components/page'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'

export type DealPayment = { key: string; deal: string; kind: string; reason: string; cashCutting?: string; cashBasis?: string }
export const emptyDealPayment: DealPayment = { key: '', deal: '', kind: '', reason: '' }

export function dealPaymentBody(value: DealPayment, key: string) {
  if (value.key !== key) return {}
  return { po_id: value.deal ? Number(value.deal) : null, payment_kind: value.kind || null, override_reason: value.reason || null,
    cash_discount_decision: value.cashCutting || null, cash_discount_basis: value.cashBasis ? Number(value.cashBasis) : null }
}

type Deal = { id: number; ref_no: number; date: string; item: string; status?: string; qty_kg: number; balance: number; advance_available: number; settlement_approved: boolean
  open_disputes?: number; cash_discount_mode: 'deal' | 'payment' | 'off'; cash_cutting_rate: number }

export function DealPaymentFields({ ledger, type, amount, value, onChange }: {
  ledger: number; type: 'Payment' | 'Receipt'; amount: number; value: DealPayment; onChange: (v: DealPayment) => void
}) {
  const { isOwner } = useAuth()
  const q = useApi<Deal[]>(`/purchase/deals/open-for/${ledger}`)
  const key = `${ledger}:${type}`
  const selected = value.key === key ? value : emptyDealPayment
  const set = (patch: Partial<DealPayment>) => onChange({ ...selected, ...patch, key })
  const deal = q.data?.find((d) => String(d.id) === selected.deal)
  const final = selected.kind === 'final'
  const payment = type === 'Payment'
  const rate = Number(deal?.cash_cutting_rate ?? 0)
  const canCut = payment && deal && rate > 0 && deal.cash_discount_mode !== 'off' && (deal.cash_discount_mode === 'payment' || !deal.settlement_approved)
  const basis = Number(selected.cashBasis || (amount * 100 / (100 - rate)).toFixed(2))
  const cut = canCut && selected.cashCutting === 'apply' ? Math.round(basis * rate) / 100 : 0
  const limit = deal ? (final ? Math.max(0, deal.balance) : deal.advance_available) : null
  const hasOpenDisputes = (final || deal?.status === 'complete') && !!deal && Number(deal.open_disputes ?? 0) > 0
  const exceeds = payment && limit !== null && amount + cut > limit
  const needsOverride = exceeds || hasOpenDisputes
  return (
    <div className="space-y-3 rounded-lg border p-3">
      <div className="space-y-1.5">
        <Label>Deal</Label>
        <Choice value={selected.deal} placeholder={q.loading ? 'Loading deals…' : 'Pick a deal…'}
          onChange={(dealId) => {
            const picked = q.data?.find((d) => String(d.id) === dealId)
            const defaultKind = !dealId ? '' : (payment && picked?.status === 'complete' ? 'final' : (final ? 'final' : 'advance'))
            set({ deal: dealId, kind: defaultKind, reason: '', cashCutting: '', cashBasis: '' })
          }}
          options={(q.data ?? []).map((d) => ({ value: d.id, label: `Ref ${d.ref_no} · ${d.item}`,
            meta: `${date(d.date)} · ${kg(d.qty_kg)} · ${inr(d.balance, 2)} balance` }))} />
        {q.error && <p className="text-xs text-destructive">{q.error}</p>}
        {q.data?.length === 0 && <p className="text-xs text-muted-foreground">No deals awaiting settlement.</p>}
      </div>
      <div className="space-y-1.5">
        <Label>{type} kind</Label>
        <Choice value={selected.kind} placeholder="Choose how to apply this voucher…"
          onChange={(kind) => set({ kind, deal: kind === 'on_account' ? '' : selected.deal, reason: '', cashCutting: '', cashBasis: '' })}
          options={[
            { value: 'on_account', label: 'On account' },
            { value: 'advance', label: payment ? 'Advance' : 'Advance refund' },
            ...(payment ? [{ value: 'final', label: 'Final payment' }] : []),
          ]} />
      </div>
      {canCut && <div className="space-y-2">
        <Label>Cash cutting on this immediate payment</Label>
        <Choice value={selected.cashCutting ?? ''} placeholder="Confirm whether cash cutting applies…"
          onChange={(cashCutting) => set({ cashCutting, cashBasis: '' })}
          options={[
            { value: 'apply', label: `Apply the agreed ${rate}%` },
            { value: 'skip', label: 'Skip this payment' },
            { value: 'stop', label: 'Do not ask on this deal again' },
          ]} />
        {selected.cashCutting === 'apply' && <>
          <label className="block space-y-1 text-sm">Agreed immediate amount before cutting
            <Input inputMode="decimal" value={selected.cashBasis ?? ''} placeholder={basis.toFixed(2)}
              onChange={(e) => set({ cashBasis: e.target.value })} />
          </label>
          <p className="text-xs text-muted-foreground">Cash cutting {inr(cut, 2)} · Bank or cash payment {inr(amount, 2)} · Amount cleared {inr(amount + cut, 2)}</p>
        </>}
      </div>}
      {final && deal && !deal.settlement_approved && <p className="text-xs text-destructive">Ask the owner to approve the settlement before posting the final payment.</p>}
      {hasOpenDisputes && <p className="text-xs text-destructive">Unresolved disputes exist on this deal. Resolve them or enter an owner override reason to release payment.</p>}
      {limit !== null && <p className="text-xs text-muted-foreground">Allowed without override: {inr(limit, 2)}{deal?.status === 'complete' ? ' (completed deal net balance)' : ''}</p>}
      {needsOverride && (isOwner ? <label className="block space-y-1.5 text-sm">
        <span>{exceeds && limit !== null ? `Reason for paying more than ${inr(limit, 2)}` : 'Owner reason for releasing payment despite open disputes'}</span>
        <Input value={selected.reason} onChange={(e) => set({ reason: e.target.value })} maxLength={500} />
      </label> : <p className="text-xs text-destructive">{hasOpenDisputes ? 'Ask the owner to resolve open disputes or enter an override reason.' : 'Reduce the payment or ask the owner to enter a reason for the difference.'}</p>)}
    </div>
  )
}
