import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { Package, Layers, Tag, Scale, Percent, Boxes, ArrowLeftRight, IdCard, History, IndianRupee, Sparkles, Warehouse } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { date, inr, num } from '@/lib/format'
import { Stat, Section, Table, td, tdNum, Loadable, Choice, ErrorBox } from '@/components/page'
import { askAI } from '@/components/layout/AppShell'
import { useAuth } from '@/contexts/Auth'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { DetailStats } from '@/components/shared/DetailStats'
import { DetailFieldGrid } from '@/components/shared/DetailFieldGrid'
import { InlineField } from '@/components/shared/InlineField'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'
import { KIND } from './Items'
import { cn } from '@/lib/utils'

const STAGE: Record<string, string> = { raw: 'Raw', wip: 'In milling', finished: 'Finished' }

type LedgerRow = {
  id: number; godown_id: number; godown: string; state: string; direction: number
  bags: string; kg: string; voucher_date: string; voucher_no: string; type: string; party: string | null
  running_bags: string; running_kg: string; negative_day: boolean; voucher_link: string | null
}

function ItemLedger({ id }: { id: string }) {
  const godowns = useApi<{ id: number; name: string }[]>('/masters/godowns')
  const [godown, setGodown] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const valid = !from || !to || from <= to
  const params = new URLSearchParams({ godown_id: godown, from, to })
  const q = useApi<{ opening: LedgerRow[]; moves: LedgerRow[] }>(valid ? `/stock/items/${id}/ledger?${params}` : null)
  const opening = q.data?.opening ?? []
  const moves = q.data?.moves ?? []
  return (
    <Section title="Stock ledger" flush>
      <div className="grid gap-3 px-4 py-3 sm:grid-cols-3">
        <label className="space-y-1 text-sm"><span>Godown</span><Choice value={godown} onChange={setGodown} options={[
          { value: '', label: 'All godowns' }, ...(godowns.data ?? []).map((g) => ({ value: String(g.id), label: g.name })),
        ]} /></label>
        <label className="space-y-1 text-sm"><span>From date</span><Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
        <label className="space-y-1 text-sm"><span>To date</span><Input type="date" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} /></label>
      </div>
      {!valid ? <ErrorBox>Choose an end date on or after the start date.</ErrorBox> : q.error ? <ErrorBox>{q.error}</ErrorBox> : q.loading ? (
        <p className="px-4 py-3 text-sm text-muted-foreground">Loading movements…</p>
      ) : (
        <Table head={['Date', 'Voucher', 'Party', 'Godown', 'Stage', 'Bags moved', 'Kg moved', 'Running bags', 'Running kg']} empty={!moves.length && !opening.length}>
          {opening.map((m) => (
            <tr key={m.godown_id} className={cn('bg-muted/35 font-medium', m.negative_day && 'bg-red-50 text-destructive')}>
              <td className={td}>{from ? date(from) : '—'}</td><td className={td}>{m.negative_day ? 'Opening stock · Below zero' : 'Opening stock'}</td><td className={td}>—</td>
              <td className={td}>{m.godown}</td><td className={td} colSpan={3}></td>
              <td className={tdNum}>{num(m.running_bags, 3)}</td><td className={tdNum}>{num(m.running_kg, 3)}</td>
            </tr>
          ))}
          {moves.map((m) => (
            <tr key={m.id} className={cn('hover:bg-muted/40', m.negative_day && 'bg-red-50 text-destructive')}>
              <td className={cn(td, 'whitespace-nowrap')}>{date(m.voucher_date)}{m.negative_day && <div className="text-xs font-medium">Below zero that day</div>}</td>
              <td className={td}>{m.voucher_link ? <Link className="font-medium text-primary hover:underline" to={m.voucher_link}>{m.type} {m.voucher_no}</Link> : `${m.type} ${m.voucher_no}`}</td>
              <td className={td}>{m.party ?? '—'}</td><td className={td}>{m.godown}</td><td className={td}>{STAGE[m.state] ?? m.state}</td>
              <td className={tdNum}>{num(m.direction * Number(m.bags), 3)}</td><td className={tdNum}>{num(m.direction * Number(m.kg), 3)}</td>
              <td className={cn(tdNum, 'font-medium')}>{num(m.running_bags, 3)}</td><td className={cn(tdNum, 'font-medium')}>{num(m.running_kg, 3)}</td>
            </tr>
          ))}
        </Table>
      )}
    </Section>
  )
}

/** One stock item: where it sits, every movement in and out, and its master details. */
export default function ItemDetail() {
  const { id = '' } = useParams()
  const { seesMoney } = useAuth()
  const q = useApi<any>(`/masters/items/${id}`)
  const [tab, setTab] = useTab('stock', ['stock', 'moves', 'details', 'activity'] as const)
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const { item: i, balances, moves } = q.data
      const kg = balances.reduce((s: number, b: any) => s + Number(b.kg), 0)
      const bags = balances.reduce((s: number, b: any) => s + Number(b.bags), 0)
      const value = balances.reduce((s: number, b: any) => s + Number(b.value ?? 0), 0)
      const inKg = moves.filter((m: any) => m.direction > 0).reduce((s: number, m: any) => s + Number(m.kg), 0)
      const outKg = moves.filter((m: any) => m.direction < 0).reduce((s: number, m: any) => s + Number(m.kg), 0)
      return (
        <RecordDetailPage>
          <RecordProfileHeader backTo="/inventory/items" backLabel="Items" crumb={i.name} icon={Package}
            eyebrow={KIND[i.kind] ?? i.kind} title={i.name}
            subtitle={<span>{[i.commodity, i.grade, i.brand].filter(Boolean).join(' · ')}</span>}
            facts={[
              { icon: Layers, label: 'Kind', value: KIND[i.kind] ?? i.kind },
              { icon: Scale, label: 'Bag size', value: i.pack_kg ? `${num(i.pack_kg)} kg` : 'Loose' },
              { icon: Tag, label: 'HSN', value: i.hsn ?? '' },
              { icon: Percent, label: 'GST', value: `${Number(i.gst_rate)}%` },
            ]}
            actions={<Button variant="outline" onClick={() => askAI(`${i.name}: stock now, where it is, and how fast it is moving`)}><Sparkles className="h-4 w-4 text-primary" />Ask AI</Button>} />
          <DetailStats>
            <Stat label="On hand" value={`${num(kg)} kg`} icon={Boxes} hint={`${num(bags, 1)} bags`} />
            <Stat label="Godowns" value={String(new Set(balances.map((b: any) => b.godown)).size)} icon={Warehouse} />
            <Stat label="In / out (recent)" value={`${num(inKg / 1000, 1)} t / ${num(outKg / 1000, 1)} t`} icon={ArrowLeftRight} />
            {seesMoney ? <Stat label="Value at cost" value={inr(value)} icon={IndianRupee} hint={kg > 0 ? `₹${(value / kg).toFixed(2)} / kg` : undefined} />
              : <Stat label="Reorder at" value={i.reorder_bags ? `${num(i.reorder_bags)} bags` : '—'} icon={Boxes} />}
          </DetailStats>
          <RecordTabs value={tab} onChange={setTab} tabs={[
            { value: 'stock', label: 'Stock by godown', icon: Warehouse, count: balances.length },
            { value: 'moves', label: 'Movements', icon: ArrowLeftRight },
            { value: 'details', label: 'Details', icon: IdCard },
            { value: 'activity', label: 'Activity', icon: History, hidden: !seesMoney },
          ]}>
            {tab === 'stock' && (
              <Section title="Where it sits now" flush>
                <Table head={['Godown', 'Stage', 'Bags', 'Kg', ...(seesMoney ? ['Value'] : [])]} empty={!balances.length}>
                  {balances.map((b: any, n: number) => (
                    <tr key={n} className="hover:bg-muted/40"><td className={cn(td, 'font-medium')}>{b.godown}</td><td className={td}>{STAGE[b.state] ?? b.state}</td>
                      <td className={tdNum}>{num(b.bags, 1)}</td><td className={tdNum}>{num(b.kg)}</td>{seesMoney && <td className={tdNum}>{inr(b.value)}</td>}</tr>
                  ))}
                </Table>
              </Section>
            )}
            {tab === 'moves' && <ItemLedger id={id} />}
            {tab === 'details' && (
              <Section title="Item details">
                <DetailFieldGrid cols={3}>
                  {([['Name (as in Tally)', i.name], ['Kind', KIND[i.kind] ?? i.kind], ['Commodity', i.commodity], ['Grade', i.grade], ['Brand', i.brand], ['Bag size', i.pack_kg ? `${num(i.pack_kg)} kg` : 'Loose'],
                    ['Unit', i.unit], ['HSN', i.hsn], ['GST', `${Number(i.gst_rate)}%`], ['Reorder at', i.reorder_bags ? `${num(i.reorder_bags)} bags` : ''], ['Active', i.is_active ? 'Yes' : 'No'], ['Created', date(i.created_at)]] as [string, any][])
                    .map(([k, v]) => <InlineField key={k} label={k} value={v ?? ''} />)}
                </DetailFieldGrid>
              </Section>
            )}
            {tab === 'activity' && <ActivityTab entity="stock_item" id={i.id} />}
          </RecordTabs>
        </RecordDetailPage>
      )
    }}</Loadable>
  )
}
