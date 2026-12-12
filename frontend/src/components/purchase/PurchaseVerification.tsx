import { Link } from 'react-router-dom'
import { Section, Table, td, tdNum, Pill, Loadable } from '@/components/page'
import { useApi } from '@/lib/useApi'
import { inr, kg, words } from '@/lib/format'
import { HBarList } from '@/components/charts'

type Load = {
  id: number; vehicle_no: string; status: string; bill_no: string | null; bill_amount: number | null
  origin_net_kg: number | null; theni_net_kg: number | null; shortage_kg: number | null
  evidence: { label: string; status: string; kg: number | null; issues: string[] }[]
}
type Claim = {
  id: number; kind: string; status: string; proposed: number | null; amount: number | null
  booked: number | null; voucher_id: number | null
}
type Verification = {
  verification: 'verified' | 'unverified' | 'cancelled'
  loads: Load[]; claims: Claim[]; tasks: { kind: string; detail: string; link: string }[]
  clearance: Record<string, number>
  petty_expenses: { id: number; voucher_no: string; ledger: string; amount: number }[]
  petty_expense_total: number
  settlement: { status: string; stale: boolean; totals: { balance_to_pay: number } } | null
}

const clearanceRows = [
  ['billed', 'Purchase bills'], ['paid', 'Net payments'], ['tds', 'TDS deducted'],
  ['freight_recovered', 'Freight recovered'], ['debit_notes', 'Claim recoveries'],
  ['cash_discount', 'Cash cutting'], ['balance_payable', 'Booked balance payable'],
] as const
const weight = (value: number | null) => value === null ? '—' : kg(value)
const money = (value: number | null) => value === null ? '—' : inr(value, 2)

export function PurchaseVerification({ dealId }: { dealId: number }) {
  const q = useApi<Verification>(`/purchase/deals/${dealId}/verification`)
  return <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
    const v = q.data
    if (!v) return null
    // Every document's weight side by side, so a 30 t bill against a 30.5 t slip stands out.
    const documentWeights = v.loads.flatMap((load) => [
      ...(load.origin_net_kg == null ? [] : [{ key: `${load.id}-origin`, label: 'Dispatched', value: Number(load.origin_net_kg) }]),
      ...(load.theni_net_kg == null ? [] : [{ key: `${load.id}-theni`, label: 'Received at Theni', value: Number(load.theni_net_kg) }]),
      ...load.evidence.filter((doc) => doc.kg != null).map((doc) => ({ key: `${load.id}-${doc.label}`, label: doc.label, value: Number(doc.kg) })),
    ].map((row) => ({ ...row, label: v.loads.length > 1 ? `${load.vehicle_no} · ${row.label}` : row.label, hint: `${load.vehicle_no} · ${row.label}`,
      to: `/purchase/lorries/${load.id}` })))
    const sum = (rows: Claim[], pick: (claim: Claim) => number | null) => rows.reduce((total, claim) => total + Number(pick(claim) ?? 0), 0)
    const negotiating = sum(v.claims.filter((claim) => ['open', 'deferred'].includes(claim.status)), (claim) => claim.proposed)
    const agreed = sum(v.claims.filter((claim) => ['yes', 'alter'].includes(claim.status) && !claim.voucher_id), (claim) => claim.amount)
    const adjustments = [
      { key: 'negotiating', label: 'In negotiation', hint: 'Claims still being negotiated with the supplier', value: negotiating },
      { key: 'agreed', label: 'Agreed, to book', hint: 'Agreed with the supplier, Debit Note not yet booked', value: agreed },
      { key: 'recovered', label: 'Debit Notes', hint: 'Recovered by Debit Note', value: Number(v.clearance.debit_notes ?? 0) },
      { key: 'cash', label: 'Cash cutting', value: Number(v.clearance.cash_discount ?? 0) },
      { key: 'tds', label: 'TDS', hint: 'TDS deducted', value: Number(v.clearance.tds ?? 0) },
      { key: 'freight', label: 'Freight recovered', value: Number(v.clearance.freight_recovered ?? 0) },
    ].filter((row) => row.value > 0)
    return <>
      <Section title="Purchase verification" actions={<Pill s={v.verification === 'verified' ? 'complete' : v.verification === 'cancelled' ? 'cancelled' : 'pending'}
        label={{ verified: 'Verified', unverified: 'Unverified', cancelled: 'Cancelled' }[v.verification]} />}>
        {v.tasks.length > 0 ? <ul className="list-disc space-y-1 pl-4 text-sm">
          {v.tasks.map((task, index) => <li key={`${task.link}-${index}`}>
            <Link className="text-primary hover:underline" to={task.link}>{task.detail}</Link>
          </li>)}
        </ul> : <p className="text-sm text-muted-foreground">No purchase tasks are outstanding.</p>}
      </Section>
      <Section title="Lorry weights and evidence" flush>
        <Table head={['Lorry / invoice', 'Dispatched', 'Received', 'Shortage', 'Evidence', 'Billed']} empty={!v.loads.length}>
          {v.loads.map((load) => <tr key={load.id}>
            <td className={td}><Link to={`/purchase/lorries/${load.id}`} className="text-primary hover:underline">{load.vehicle_no}</Link>
              <div className="text-xs text-muted-foreground">{load.bill_no || words(load.status)}</div></td>
            <td className={tdNum}>{weight(load.origin_net_kg)}</td><td className={tdNum}>{weight(load.theni_net_kg)}</td>
            <td className={tdNum}>{weight(load.shortage_kg)}</td>
            <td className={td}><details>
              <summary className="cursor-pointer">{load.evidence.length ? `${load.evidence.filter((row) => ['verified', 'on_file'].includes(row.status)).length} verified · ${load.evidence.length} tracked` : 'Open lorry for evidence'}</summary>
              <ul className="mt-1 space-y-1 text-xs">{load.evidence.map((doc) => <li key={doc.label}>
                {doc.label} · {words(doc.status)}{doc.kg == null ? '' : ` · ${kg(doc.kg)}`}
                {doc.issues.length > 0 && <div className="text-muted-foreground">{doc.issues.join(' ')}</div>}
              </li>)}</ul>
            </details></td>
            <td className={tdNum}>{money(load.bill_amount)}</td>
          </tr>)}
        </Table>
      </Section>
      <Section title="Weights by slip and document">
        <HBarList empty="No lorry weights yet" format={(n) => kg(n)} data={documentWeights} />
      </Section>
      <Section title="Supplier claims" flush>
        <Table head={['Reason', 'Status', 'Proposed', 'Agreed', 'Booked']} empty={!v.claims.length}>
          {v.claims.map((claim) => <tr key={claim.id}>
            <td className={td}><Link className="text-primary hover:underline" to={`/needs-you?claim=${claim.id}`}>{words(claim.kind)}</Link></td>
            <td className={td}>{({ yes: 'Agreed', alter: 'Adjusted', no: 'Waived' } as Record<string, string>)[claim.status] ?? words(claim.status)}</td>
            <td className={tdNum}>{money(claim.proposed)}</td>
            <td className={tdNum}>{money(['yes', 'alter'].includes(claim.status) ? claim.amount : null)}</td>
            <td className={tdNum}>{claim.voucher_id
              ? <Link className="text-primary hover:underline" to={`/vouchers/${claim.voucher_id}/print`}>{money(claim.booked)}</Link>
              : money(claim.booked)}</td>
          </tr>)}
        </Table>
      </Section>
      <Section title="Deductions and recoveries">
        <p className="mb-3 text-sm">Still open to adjust with the supplier: <span className="font-semibold tabular-nums">{inr(negotiating + agreed, 2)}</span></p>
        <HBarList empty="No deductions or recoveries yet" format={(n) => inr(n, 0)} data={adjustments} />
      </Section>
      <Section title="Clearance and purchase expenses">
        <dl className="max-w-lg space-y-2 text-sm">
          {clearanceRows.map(([key, label]) => <div key={key} className="flex justify-between gap-3">
            <dt>{label}</dt><dd className="tabular-nums">{inr(v.clearance[key] ?? 0, 2)}</dd>
          </div>)}
          {v.settlement && !v.settlement.stale && <div className="flex justify-between gap-3">
            <dt>{v.settlement.status === 'approved' ? 'Approved settlement balance' : 'Proposed settlement balance'}</dt>
            <dd className="tabular-nums">{inr(v.settlement.totals.balance_to_pay, 2)}</dd>
          </div>}
          <div className="flex justify-between gap-3 border-t pt-2"><dt>Petty expenses paid by the mill</dt>
            <dd className="tabular-nums">{inr(v.petty_expense_total, 2)}</dd></div>
          {v.petty_expenses.map((expense) => <div key={`${expense.id}-${expense.ledger}`} className="flex justify-between gap-3 pl-3 text-xs">
            <dt><Link className="text-primary hover:underline" to={`/vouchers/${expense.id}/print`}>{expense.voucher_no} · {expense.ledger}</Link></dt>
            <dd className="tabular-nums">{inr(expense.amount, 2)}</dd>
          </div>)}
        </dl>
      </Section>
    </>
  }}</Loadable>
}
