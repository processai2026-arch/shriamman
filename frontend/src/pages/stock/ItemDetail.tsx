import { useNavigate, useParams } from 'react-router-dom'
import { Package, Layers, Tag, Scale, Percent, Boxes, ArrowLeftRight, IdCard, History, IndianRupee, Sparkles, Warehouse } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { date, inr, num } from '@/lib/format'
import { Stat, Section, Table, td, tdNum, Loadable } from '@/components/page'
import { askAI } from '@/components/layout/AppShell'
import { useAuth } from '@/contexts/Auth'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { DetailStats } from '@/components/shared/DetailStats'
import { DetailFieldGrid } from '@/components/shared/DetailFieldGrid'
import { InlineField } from '@/components/shared/InlineField'
import { Button } from '@/components/ui/button'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'
import { KIND } from './Items'
import { cn } from '@/lib/utils'

const STAGE: Record<string, string> = { raw: 'Raw', wip: 'In milling', finished: 'Finished' }

/** One stock item: where it sits, every movement in and out, and its master details. */
export default function ItemDetail() {
  const { id } = useParams()
  const nav = useNavigate()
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
            { value: 'moves', label: 'Movements', icon: ArrowLeftRight, count: moves.length },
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
            {tab === 'moves' && (
              <Section title="Movements in and out" flush>
                <Table head={['Date', 'Voucher', 'Godown', 'Stage', 'In kg', 'Out kg', ...(seesMoney ? ['Rate / kg'] : [])]} empty={!moves.length}>
                  {moves.map((m: any) => (
                    <tr key={m.id} className={cn('hover:bg-muted/40', seesMoney && 'cursor-pointer')} onClick={() => seesMoney && nav(`/vouchers/${m.voucher_id}`)}>
                      <td className={cn(td, 'whitespace-nowrap')}>{date(m.voucher_date)}</td>
                      <td className={td}><span className="font-medium">{m.type} {m.voucher_no}</span>{m.narration && <div className="max-w-xs truncate text-xs text-muted-foreground">{m.narration}</div>}</td>
                      <td className={td}>{m.godown}</td><td className={td}>{STAGE[m.state] ?? m.state}</td>
                      <td className={cn(tdNum, 'text-emerald-700')}>{m.direction > 0 ? num(m.kg) : ''}</td><td className={cn(tdNum, 'text-amber-700')}>{m.direction < 0 ? num(m.kg) : ''}</td>
                      {seesMoney && <td className={tdNum}>{m.rate_per_kg ? `₹${Number(m.rate_per_kg).toFixed(2)}` : '—'}</td>}
                    </tr>
                  ))}
                </Table>
              </Section>
            )}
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
