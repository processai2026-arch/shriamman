import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { inr, num } from '@/lib/format'
import { Page, PageHeader, Stat, Section, Table, td, tdNum, Loadable } from '@/components/page'
import { cn } from '@/lib/utils'

const STATE: Record<string, string> = { raw: 'Raw', wip: 'In milling', finished: 'Finished' }

export default function Stock() {
  const q = useApi<any>('/stock')
  const { seesMoney } = useAuth()
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const s = q.data
      const groups = ['raw', 'wip', 'finished'].map((k) => [k, s.rows.filter((r: any) => r.state === k)] as const).filter(([, r]) => r.length)
      return (
        <Page>
          <PageHeader title="Stock summary" sub="Bags and kg by godown. Stock can never go below zero: the books refuse it." ask="Stock evlo irukku? Anything below reorder level?" />
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <Stat label="Raw urad" value={`${num(s.totals.raw / 1000, 2)} t`} />
            <Stat label="In milling" value={`${num(s.totals.wip / 1000, 2)} t`} />
            <Stat label="Finished & by-products" value={`${num(s.totals.finished / 1000, 2)} t`} />
            {seesMoney ? <Stat label="Stock value" value={inr(s.totals.value)} hint="At purchase cost" /> : <Stat label="Below reorder" value={s.below_reorder} />}
          </div>
          {groups.map(([k, rows]) => (
            <Section key={k} title={STATE[k] ?? k} flush>
              <Table head={['Item', 'Godown', 'Bags', 'Kg', ...(seesMoney ? ['Value', 'Rate / kg'] : [])]}>
                {rows.map((r: any, i: number) => (
                  <tr key={i} className="hover:bg-muted/40">
                    <td className={cn(td, 'font-medium')}>{r.name}{r.brand && <span className="ml-1 text-xs text-muted-foreground">{r.brand}</span>}</td>
                    <td className={td}>{r.godown}</td>
                    <td className={tdNum}>{num(r.bags, 1)}</td>
                    <td className={tdNum}>{num(r.kg)}</td>
                    {seesMoney && <><td className={tdNum}>{inr(r.value)}</td><td className={tdNum}>{Number(r.kg) > 0 && r.value != null ? `₹${(Number(r.value) / Number(r.kg)).toFixed(2)}` : '-'}</td></>}
                  </tr>
                ))}
              </Table>
            </Section>
          ))}
        </Page>
      )
    }}</Loadable>
  )
}
