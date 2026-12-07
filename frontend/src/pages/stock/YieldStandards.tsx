import { Gauge } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { num } from '@/lib/format'
import { Page, PageHeader, Section, Table, td, tdNum, ErrorBox } from '@/components/page'

/*
 * What 100 kg of raw urad should give: dal, split, husk, kurunai, dust and loss. A finished batch that
 * falls outside standard ± tolerance raises a "needs you" for the owner.
 */
export default function YieldStandards() {
  const q = useApi<any[]>('/yield-standards')
  const rows = q.data ?? []
  const total = rows.reduce((s, r) => s + Number(r.pct), 0)
  return (
    <Page>
      <PageHeader title="Yield standards" sub="The expected outturn per 100 kg of raw urad. Each batch is checked against these when it is finished." ask="How did our last milling batches compare to the yield standard?" />
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <Section title="Outturn per 100 kg" flush>
          <Table head={['Output', 'Goes to item', 'Standard %', 'Tolerance ±', 'Accepted range', '']} empty={!q.loading && !rows.length}>
            {rows.map((r) => (
              <tr key={r.output_kind} className="hover:bg-muted/30">
                <td className={td}><span className="font-medium">{r.label}</span></td>
                <td className={td}>{r.item ?? '—'}</td>
                <td className={tdNum}>{num(r.pct, 2)}%</td>
                <td className={tdNum}>{num(r.tolerance_pct, 2)}%</td>
                <td className={tdNum}>{num(Math.max(0, r.pct - r.tolerance_pct), 2)}% – {num(Number(r.pct) + Number(r.tolerance_pct), 2)}%</td>
                <td className={td}><div className="h-2 w-40 overflow-hidden rounded-full bg-muted"><div className="h-full rounded-full bg-primary" style={{ width: `${Math.min(100, Number(r.pct))}%` }} /></div></td>
              </tr>
            ))}
            {rows.length > 0 && <tr className="border-t-2 font-semibold"><td className={td} colSpan={2}><span className="inline-flex items-center gap-2"><Gauge className="h-4 w-4" />Total</span></td>
              <td className={tdNum}>{num(total, 2)}%</td><td className={td} colSpan={3}>{Math.abs(total - 100) < 0.01 ? 'Adds up to 100%' : <span className="text-warning">Should add up to 100%</span>}</td></tr>}
          </Table>
        </Section>
      )}
    </Page>
  )
}
