import { useAuth } from '@/contexts/Auth'
import { useApi } from '@/lib/useApi'
import { date, inr, kg } from '@/lib/format'
import { Choice } from '@/components/page'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'

export type DealPayment = { key: string; deal: string; kind: string; reason: string }
export const emptyDealPayment: DealPayment = { key: '', deal: '', kind: '', reason: '' }

export function dealPaymentBody(value: DealPayment, key: string) {
  if (value.key !== key) return {}
  return { po_id: value.deal ? Number(value.deal) : null, payment_kind: value.kind || null, override_reason: value.reason || null }
}

type Deal = { id: number; ref_no: number; date: string; item: string; qty_kg: number; balance: number; settlement_approved: boolean }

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
  const exceeds = final && deal && amount > Math.max(0, deal.balance)
  const payment = type === 'Payment'
  return (
    <div className="space-y-3 rounded-lg border p-3">
      <div className="space-y-1.5">
        <Label>Deal</Label>
        <Choice value={selected.deal} placeholder={q.loading ? 'Loading deals…' : 'Pick a deal…'}
          onChange={(deal) => set({ deal, kind: deal ? (final ? 'final' : 'advance') : '', reason: '' })}
          options={(q.data ?? []).map((d) => ({ value: d.id, label: `Ref ${d.ref_no} · ${d.item}`,
            meta: `${date(d.date)} · ${kg(d.qty_kg)} · ${inr(d.balance, 2)} balance` }))} />
        {q.error && <p className="text-xs text-destructive">{q.error}</p>}
        {q.data?.length === 0 && <p className="text-xs text-muted-foreground">No deals awaiting settlement.</p>}
      </div>
      <div className="space-y-1.5">
        <Label>{type} kind</Label>
        <Choice value={selected.kind} placeholder="Choose how to apply this voucher…"
          onChange={(kind) => set({ kind, deal: kind === 'on_account' ? '' : selected.deal, reason: '' })}
          options={[
            { value: 'on_account', label: 'On account' },
            { value: 'advance', label: payment ? 'Advance' : 'Advance refund' },
            ...(payment ? [{ value: 'final', label: 'Final payment' }] : []),
          ]} />
      </div>
      {final && deal && !deal.settlement_approved && <p className="text-xs text-destructive">Ask the owner to approve the settlement before posting the final payment.</p>}
      {exceeds && (isOwner ? <label className="block space-y-1.5 text-sm">
        <span>Reason for paying more than {inr(deal.balance, 2)}</span>
        <Input value={selected.reason} onChange={(e) => set({ reason: e.target.value })} maxLength={500} />
      </label> : <p className="text-xs text-destructive">Reduce the payment or ask the owner to enter a reason for the difference.</p>)}
    </div>
  )
}
