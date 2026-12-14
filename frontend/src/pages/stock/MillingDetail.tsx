import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { toast } from 'sonner'
import { Factory, Scale, Gauge, TrendingDown, Clock, Warehouse, User, Package, Truck, FileText, History, Sparkles } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, dateTime, num } from '@/lib/format'
import { Stat, Section, Table, td, tdNum, Loadable, Pill } from '@/components/page'
import { askAI } from '@/lib/askAI'
import { useAuth } from '@/contexts/Auth'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { DetailStats } from '@/components/shared/DetailStats'
import { YieldBreakdownEditor } from '@/components/stock/YieldBreakdownEditor'
import { Button } from '@/components/ui/button'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'
import { cn } from '@/lib/utils'

/** One milling batch: raw urad in, each output against the yield standard, the lorries milled and its vouchers. */
export default function MillingDetail() {
  const { id } = useParams()
  const nav = useNavigate()
  const { isOwner, me, seesMoney } = useAuth()
  const canMill = isOwner || ['manager', 'mill'].includes(me?.role ?? '')
  const q = useApi<any>(`/stock/milling/${id}`)
  const [tab, setTab] = useTab('outturn', ['outturn', 'lorries', 'vouchers', 'activity'] as const)
  const [showYieldBox, setShowYieldBox] = useState<boolean | null>(null)
  const [snoozing, setSnoozing] = useState(false)
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const b = q.data
      const done = b.status === 'done'
      const cancelled = b.status === 'cancelled'
      const outs: any[] = b.outputs
      const got = outs.filter((o) => o.output_kind !== 'loss').reduce((s, o) => s + Number(o.kg ?? 0), 0)
      const dal = outs.find((o) => o.output_kind === 'dal')
      const dalPct = dal?.kg != null ? (Number(dal.kg) / Number(b.input_kg)) * 100 : null
      const loss = done ? Number(b.input_kg) - got : null
      const expectedOf = (o: any) => Number(o.output_kind === 'dal' ? b.expected_dal_pct ?? o.pct : o.pct)
      const off = outs.filter((o) => o.kg != null && Math.abs((Number(o.kg) / Number(b.input_kg)) * 100 - expectedOf(o)) > Number(o.tolerance_pct)).length
      const godowns = [...new Set(b.loads.map((l: any) => l.godown).filter(Boolean))].join(', ') || b.godown
      const items = [...new Set(b.loads.map((l: any) => l.item).filter(Boolean))].join(', ') || b.item
      const dueEpoch = b.expected_end ? new Date(b.expected_end).getTime() : 0
      const snoozeEpoch = b.ready_snoozed_until ? new Date(b.ready_snoozed_until).getTime() : 0
      const nowMs = Date.now()
      const isReady = !done && !cancelled && dueEpoch > 0 && dueEpoch <= nowMs
      const snoozedFuture = snoozeEpoch > nowMs
      const yieldBoxOpen = canMill && !done && !cancelled && (showYieldBox ?? (isReady && !snoozedFuture))
      const snooze6h = async () => {
        setSnoozing(true)
        try {
          const res = await api<any>(`/stock/milling/${b.id}/snooze`, { body: { hours: 6 } })
          toast.success(res.noted_message ?? 'Snoozed reminder for 6 hours')
          setShowYieldBox(false)
          q.reload()
        } catch (e: any) { toast.error(e.message) }
        finally { setSnoozing(false) }
      }
      return (
        <RecordDetailPage>
          <RecordProfileHeader backTo="/milling" backLabel="Milling batches" crumb={b.batch_no} icon={Factory}
            eyebrow={`Batch ${b.batch_no}`} status={<div className="flex items-center gap-1.5"><Pill s={b.status} />{isReady && !snoozedFuture && <span className="rounded-full bg-success/15 px-2 py-0.5 text-xs font-medium text-success">{b.alert_hours ?? 48}h Ready</span>}</div>} title={items}
            subtitle={<span>{num(b.input_kg)} kg input</span>}
            facts={[
              { icon: Clock, label: 'Started', value: dateTime(b.started_at) },
              { icon: Clock, label: done ? 'Finished' : `${b.alert_hours ?? 48}h check`, value: done ? dateTime(b.ended_at) : (isReady ? `Ready (${dateTime(b.expected_end)})` : dateTime(b.expected_end)) },
              { icon: Warehouse, label: 'From godowns', value: godowns ?? '' },
              { icon: User, label: 'Started by', value: b.started_by ?? '' },
            ]}
            actions={
              <div className="flex flex-wrap gap-2">
                {canMill && !done && !cancelled && (
                  <Button onClick={() => setShowYieldBox((v) => !(v ?? yieldBoxOpen))}>
                    {yieldBoxOpen ? 'Hide yield box' : 'Finish batch (Yield Box)'}
                  </Button>
                )}
                {canMill && isReady && !snoozedFuture && (
                  <Button variant="outline" disabled={snoozing} onClick={() => void snooze6h()}>Snooze 6h</Button>
                )}
                <Button variant="outline" onClick={() => askAI(`How did milling batch ${b.batch_no} do against the yield standard?`)}><Sparkles className="h-4 w-4 text-primary" />Ask AI</Button>
              </div>
            } />
          {yieldBoxOpen && (
            <Section title={`Confirm ${b.alert_hours ?? 48}h milling yield breakdown`}>
              <YieldBreakdownEditor batchId={b.id} onFinished={() => { setShowYieldBox(false); q.reload() }} onSnoozed={() => { setShowYieldBox(false); q.reload() }} />
            </Section>
          )}
          <DetailStats>
            <Stat label="Raw in" value={`${num(b.input_kg)} kg`} icon={Scale} />
            <Stat label="Dal out" value={dal?.kg != null ? `${num(dal.kg)} kg` : '—'} icon={Package} tone="good" hint={dalPct != null ? `${num(dalPct, 1)}% · expected ${num(b.expected_dal_pct ?? dal?.pct, 1)}%` : `Expected ${num(b.expected_dal_pct ?? dal?.pct, 1)}%`} />
            <Stat label="Loss" value={loss != null ? `${num(loss)} kg` : '—'} icon={TrendingDown} tone={loss != null && loss > 0 ? 'warn' : undefined} hint={loss != null ? `${num((loss / Number(b.input_kg)) * 100, 2)}% of input` : 'Known when the batch is finished'} />
            <Stat label="Outputs outside range" value={done ? String(off) : '—'} icon={Gauge} tone={off ? 'bad' : done ? 'good' : undefined} />
          </DetailStats>
          <RecordTabs value={tab} onChange={setTab} tabs={[
            { value: 'outturn', label: 'Outturn', icon: Gauge, count: outs.length },
            { value: 'lorries', label: 'Lorries milled', icon: Truck, count: b.loads.length },
            { value: 'vouchers', label: 'Vouchers', icon: FileText, count: b.vouchers.length, hidden: !seesMoney },
            { value: 'activity', label: 'Activity', icon: History, hidden: !seesMoney },
          ]}>
            {tab === 'outturn' && (
              <Section title="Outturn against expected yield" flush>
                <Table head={['Output', 'Goes to item', 'Kg', 'Actual %', 'Expected %', 'Range', '']}>
                  {outs.map((o) => {
                    const pct = o.kg != null ? (Number(o.kg) / Number(b.input_kg)) * 100 : null
                    const expected = expectedOf(o)
                    const bad = pct != null && Math.abs(pct - expected) > Number(o.tolerance_pct)
                    return (
                      <tr key={o.output_kind} className="hover:bg-muted/40">
                        <td className={cn(td, 'font-medium')}>{o.label}</td><td className={td}>{o.item ?? '—'}</td>
                        <td className={tdNum}>{o.kg != null ? num(o.kg) : '—'}</td>
                        <td className={cn(tdNum, bad && 'font-semibold text-destructive')}>{pct != null ? `${num(pct, 2)}%` : '—'}</td>
                        <td className={tdNum}>{num(expected, 2)}%</td>
                        <td className={tdNum}>{num(Math.max(0, expected - Number(o.tolerance_pct)), 1)} – {num(expected + Number(o.tolerance_pct), 1)}%</td>
                        <td className={td}>{pct != null && <Pill s={bad ? 'issue' : 'ok'} label={bad ? 'Outside' : 'In range'} />}</td>
                      </tr>
                    )
                  })}
                </Table>
                {!done && <p className="px-4 py-3 text-sm text-muted-foreground">The batch is still running. Use Finish batch (Yield Box) above or finish it from Milling batches.</p>}
              </Section>
            )}
            {tab === 'lorries' && (
              <Section title="Lorries milled in this batch" flush>
                {b.expected_basis && <p className="px-4 py-3 text-sm text-muted-foreground">{b.expected_basis}</p>}
                <Table head={['Lorry', 'Deal', 'Party', 'Kg milled', 'Promised outturn', 'Batch dal yield']} empty={!b.loads.length}>
                  {b.loads.map((l: any) => (
                    <tr key={l.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/purchase/lorries/${l.id}`)}>
                      <td className={cn(td, 'font-medium')}>{l.vehicle_no}</td><td className={td}><Link to={`/purchase/deals/${l.po_id}`} onClick={(e) => e.stopPropagation()} className="hover:underline">Ref {l.ref_no}</Link> · L{l.load_no}</td>
                      <td className={td}>{l.party}</td><td className={tdNum}>{l.kg != null ? num(l.kg, 3) : '—'}</td>
                      <td className={tdNum}>{l.outturn_min != null && l.outturn_max != null ? `${num(l.outturn_min, 2)}–${num(l.outturn_max, 2)}%` : l.expected_pct != null ? `Standard ${num(l.expected_pct, 2)}%` : '—'}</td>
                      <td className={tdNum}>{dalPct != null ? `${num(dalPct, 2)}%` : '—'}</td>
                    </tr>
                  ))}
                </Table>
                {!b.loads.length && <p className="px-4 pb-3 text-sm text-muted-foreground">Milled from opening stock.</p>}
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
