import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { Plus } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { date, inr, tonnes } from '@/lib/format'
import { Page, PageHeader, Section, Pill, Table, td, tdNum, Loadable } from '@/components/page'
import { Button } from '@/components/ui/button'
import { cn } from '@/lib/utils'

const TABS = [['', 'All'], ['open', 'Open'], ['complete', 'Complete'], ['settled', 'Settled'], ['draft', 'Draft']] as const

export default function Deals() {
  const [status, setStatus] = useState('')
  const q = useApi<any[]>(`/purchase/deals${status ? `?status=${status}` : ''}`)
  const { seesMoney } = useAuth()
  const nav = useNavigate()
  return (
    <Page>
      <PageHeader title="Purchase deals" sub="Every deal gets a Ref number and the 12-point checklist. New lorries fill the oldest open deal of that party first."
        ask="Show open deals and what is pending on each"
        actions={seesMoney && <Button size="sm" onClick={() => nav('/purchase/deals/new')}><Plus className="h-4 w-4" />New deal <kbd className="ml-1 rounded bg-white/20 px-1 text-[10px]">F9</kbd></Button>} />
      <div className="flex gap-1">
        {TABS.map(([k, l]) => <button key={k} onClick={() => setStatus(k)} className={cn('rounded-lg px-3 py-1.5 text-sm text-muted-foreground hover:bg-muted', status === k && 'bg-secondary font-medium text-secondary-foreground')}>{l}</button>)}
      </div>
      <Loadable loading={q.loading && !q.data} error={q.error}>{() => (
        <Section flush>
          <Table head={['Ref', 'Date', 'Party', 'Item', 'Ordered', 'Received', 'Short', ...(seesMoney ? ['Rate / kg', 'Billed'] : []), 'Issues', 'Status']} empty={!q.data!.length}>
            {q.data!.map((r) => (
              <tr key={r.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/purchase/deals/${r.id}`)}>
                <td className={cn(td, 'font-semibold')}><Link to={`/purchase/deals/${r.id}`} onClick={(e) => e.stopPropagation()}>{r.ref_no}</Link></td>
                <td className={cn(td, 'whitespace-nowrap')}>{date(r.order_date)}</td>
                <td className={td}>{r.party}{r.broker && <div className="text-xs text-muted-foreground">Broker {r.broker}</div>}</td>
                <td className={td}>{r.item}</td>
                <td className={tdNum}>{tonnes(r.qty_kg)}</td>
                <td className={tdNum}>{tonnes(r.received_kg)}<div className="text-xs text-muted-foreground">{r.loads} loads</div></td>
                <td className={tdNum}>{Number(r.short_kg) > 0 ? `${Number(r.short_kg)} kg` : '-'}</td>
                {seesMoney && <><td className={tdNum}>₹{Number(r.rate_per_kg).toFixed(2)}{r.rate_unit !== 'kg' && <div className="text-xs text-muted-foreground">₹{r.rate_input}/{r.rate_unit}</div>}</td><td className={tdNum}>{inr(r.billed_amount)}</td></>}
                <td className={tdNum}>{r.open_issues > 0 ? <span className="font-medium text-warning">{r.open_issues}</span> : '-'}</td>
                <td className={td}><Pill s={r.status} /></td>
              </tr>
            ))}
          </Table>
        </Section>
      )}</Loadable>
    </Page>
  )
}
