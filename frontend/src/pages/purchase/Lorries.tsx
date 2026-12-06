import { Link, useNavigate } from 'react-router-dom'
import { useApi } from '@/lib/useApi'
import { dateTime, num } from '@/lib/format'
import { Page, PageHeader, Section, Pill, Table, td, tdNum, Loadable } from '@/components/page'
import { cn } from '@/lib/utils'

export default function Lorries() {
  const q = useApi<any[]>('/purchase/lorries')
  const nav = useNavigate()
  return (
    <Page>
      <PageHeader title="Lorries & documents" sub="Forward a lorry's bill, weighbridge slips, LR, RC, 194C declaration and GPS photo. Kynetropo Agent reads them and runs every check."
        ask="Show recent lorries and which ones need me" />
      <Loadable loading={q.loading && !q.data} error={q.error}>{() => (
        <Section flush>
          <Table head={['Lorry', 'Deal', 'Party', 'Bill', 'Bags', 'Origin kg', 'Theni kg', 'Short', 'Docs', 'Status', 'Came']} empty={!q.data!.length}>
            {q.data!.map((l) => (
              <tr key={l.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/purchase/lorries/${l.id}`)}>
                <td className={cn(td, 'font-semibold')}><Link to={`/purchase/lorries/${l.id}`} onClick={(e) => e.stopPropagation()}>{l.vehicle_no}</Link></td>
                <td className={td}>Ref {l.ref_no} · L{l.load_no}</td>
                <td className={td}>{l.party}</td>
                <td className={td}>{l.bill_no ?? '-'}</td>
                <td className={tdNum}>{l.bags ?? '-'}</td>
                <td className={tdNum}>{num(l.origin_net_kg)}</td>
                <td className={tdNum}>{num(l.theni_net_kg)}</td>
                <td className={tdNum}>{Number(l.shortage_kg) ? num(l.shortage_kg) : '-'}</td>
                <td className={tdNum}>{l.docs}{l.mismatches > 0 && <span className="ml-1 text-xs text-destructive">· {l.mismatches} ✗</span>}</td>
                <td className={td}><Pill s={l.status} /></td>
                <td className={cn(td, 'whitespace-nowrap text-xs text-muted-foreground')}>{dateTime(l.created_at)}</td>
              </tr>
            ))}
          </Table>
        </Section>
      )}</Loadable>
    </Page>
  )
}
