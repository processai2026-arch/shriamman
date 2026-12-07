import { Link, useNavigate, useParams } from 'react-router-dom'
import { Factory, Scale, Gauge, TrendingDown, Clock, Warehouse, User, Package, Truck, FileText, History, Sparkles } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { date, dateTime, num } from '@/lib/format'
import { Stat, Section, Table, td, tdNum, Loadable, Pill } from '@/components/page'
import { askAI } from '@/components/layout/AppShell'
import { useAuth } from '@/contexts/Auth'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { DetailStats } from '@/components/shared/DetailStats'
import { Button } from '@/components/ui/button'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'
import { cn } from '@/lib/utils'

/** One milling batch: raw urad in, each output against the yield standard, the lorries milled and its vouchers. */
export default function MillingDetail() {
  const { id } = useParams()
  const nav = useNavigate()
  const { seesMoney } = useAuth()
  const q = useApi<any>(`/stock/milling/${id}`)
  const [tab, setTab] = useTab('outturn', ['outturn', 'lorries', 'vouchers', 'activity'] as const)
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const b = q.data
      const done = b.status === 'done'
      const outs: any[] = b.outputs
      const got = outs.filter((o) => o.output_kind !== 'loss').reduce((s, o) => s + Number(o.kg ?? 0), 0)
      const dal = outs.find((o) => o.output_kind === 'dal')
      const dalPct = dal?.kg != null ? (Number(dal.kg) / Number(b.input_kg)) * 100 : null
      const loss = done ? Number(b.input_kg) - got : null
      const off = outs.filter((o) => o.kg != null && Math.abs((Number(o.kg) / Number(b.input_kg)) * 100 - Number(o.pct)) > Number(o.tolerance_pct)).length
      return (
        <RecordDetailPage>
          <RecordProfileHeader backTo="/milling" backLabel="Milling batches" crumb={b.batch_no} icon={Factory}
            eyebrow={`Batch ${b.batch_no}`} status={<Pill s={b.status} />} title={b.item}
            subtitle={<span>{num(b.input_kg)} kg milled{b.godown ? ` from ${b.godown}` : ''}</span>}
            facts={[
              { icon: Clock, label: 'Started', value: dateTime(b.started_at) },
              { icon: Clock, label: done ? 'Finished' : 'Expected end', value: dateTime(done ? b.ended_at : b.expected_end) },
              { icon: Warehouse, label: 'From godown', value: b.godown ?? '' },
              { icon: User, label: 'Started by', value: b.started_by ?? '' },
            ]}
            actions={<Button variant="outline" onClick={() => askAI(`How did milling batch ${b.batch_no} do against the yield standard?`)}><Sparkles className="h-4 w-4 text-primary" />Ask AI</Button>} />
          <DetailStats>
            <Stat label="Raw in" value={`${num(b.input_kg)} kg`} icon={Scale} />
            <Stat label="Dal out" value={dal?.kg != null ? `${num(dal.kg)} kg` : '—'} icon={Package} tone="good" hint={dalPct != null ? `${num(dalPct, 1)}% · expected ${num(b.expected_dal_pct ?? dal?.pct, 1)}%` : `Expected ${num(b.expected_dal_pct ?? dal?.pct, 1)}%`} />
            <Stat label="Loss" value={loss != null ? `${num(loss)} kg` : '—'} icon={TrendingDown} tone={loss != null && loss > 0 ? 'warn' : undefined} hint={loss != null ? `${num((loss / Number(b.input_kg)) * 100, 2)}% of input` : 'Known when the batch is finished'} />
            <Stat label="Outside standard" value={done ? String(off) : '—'} icon={Gauge} tone={off ? 'bad' : done ? 'good' : undefined} hint={done ? (off ? 'Raised in Needs you' : 'Every output in range') : 'Running'} />
          </DetailStats>
          <RecordTabs value={tab} onChange={setTab} tabs={[
            { value: 'outturn', label: 'Outturn', icon: Gauge, count: outs.length },
            { value: 'lorries', label: 'Lorries milled', icon: Truck, count: b.loads.length },
            { value: 'vouchers', label: 'Vouchers', icon: FileText, count: b.vouchers.length, hidden: !seesMoney },
            { value: 'activity', label: 'Activity', icon: History, hidden: !seesMoney },
          ]}>
            {tab === 'outturn' && (
              <Section title="Outturn against the standard" flush>
                <Table head={['Output', 'Goes to item', 'Kg', 'Actual %', 'Standard %', 'Range', '']}>
                  {outs.map((o) => {
                    const pct = o.kg != null ? (Number(o.kg) / Number(b.input_kg)) * 100 : null
                    const bad = pct != null && Math.abs(pct - Number(o.pct)) > Number(o.tolerance_pct)
                    return (
                      <tr key={o.output_kind} className="hover:bg-muted/40">
                        <td className={cn(td, 'font-medium')}>{o.label}</td><td className={td}>{o.item ?? '—'}</td>
                        <td className={tdNum}>{o.kg != null ? num(o.kg) : '—'}</td>
                        <td className={cn(tdNum, bad && 'font-semibold text-destructive')}>{pct != null ? `${num(pct, 2)}%` : '—'}</td>
                        <td className={tdNum}>{num(o.pct, 2)}%</td>
                        <td className={tdNum}>{num(Math.max(0, Number(o.pct) - Number(o.tolerance_pct)), 1)} – {num(Number(o.pct) + Number(o.tolerance_pct), 1)}%</td>
                        <td className={td}>{pct != null && <Pill s={bad ? 'issue' : 'ok'} label={bad ? 'Outside' : 'In range'} />}</td>
                      </tr>
                    )
                  })}
                </Table>
                {!done && <p className="px-4 py-3 text-sm text-muted-foreground">The batch is still running. Finish it from Milling batches with the weighed outputs.</p>}
              </Section>
            )}
            {tab === 'lorries' && (
              <Section title="Lorries milled in this batch" flush>
                <Table head={['Lorry', 'Deal', 'Party', 'Bags', 'Theni kg']} empty={!b.loads.length}>
                  {b.loads.map((l: any) => (
                    <tr key={l.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/purchase/lorries/${l.id}`)}>
                      <td className={cn(td, 'font-medium')}>{l.vehicle_no}</td><td className={td}><Link to={`/purchase/deals/${l.po_id}`} onClick={(e) => e.stopPropagation()} className="hover:underline">Ref {l.ref_no}</Link> · L{l.load_no}</td>
                      <td className={td}>{l.party}</td><td className={tdNum}>{l.bags ?? '—'}</td><td className={tdNum}>{num(l.theni_net_kg)}</td>
                    </tr>
                  ))}
                </Table>
                {!b.loads.length && <p className="px-4 pb-3 text-sm text-muted-foreground">Milled from raw stock in the godown, not from named lorries.</p>}
              </Section>
            )}
            {tab === 'vouchers' && (
              <Section title="Vouchers" flush>
                <Table head={['Date', 'Voucher', 'What it did', 'Status']} empty={!b.vouchers.length}>
                  {b.vouchers.map((v: any) => (
                    <tr key={v.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/vouchers/${v.id}`)}>
                      <td className={cn(td, 'whitespace-nowrap')}>{date(v.voucher_date)}</td><td className={cn(td, 'font-medium')}>{v.type} {v.voucher_no}</td>
                      <td className={cn(td, 'text-muted-foreground')}>{v.id === b.issue_voucher_id ? 'Raw urad issued to milling' : 'Dal and by-products into stock'}</td><td className={td}><Pill s={v.status} /></td>
                    </tr>
                  ))}
                </Table>
              </Section>
            )}
            {tab === 'activity' && <ActivityTab entity="milling_batch" id={b.id} />}
          </RecordTabs>
        </RecordDetailPage>
      )
    }}</Loadable>
  )
}
