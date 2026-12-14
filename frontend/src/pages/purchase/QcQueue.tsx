import { useState } from 'react'
import { Link } from 'react-router-dom'
import { ClipboardCheck, Scale, AlertTriangle, CheckCircle2 } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { dateTime, num } from '@/lib/format'
import { Page, PageHeader, Stat, Section, Pill, ErrorBox } from '@/components/page'
import { DetailStats } from '@/components/shared/DetailStats'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { ListTabs } from '@/components/shared/ListTabs'
import { StackedCell } from '@/components/shared/StackedCell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { useClientList } from '@/hooks/useClientList'
import { Button } from '@/components/ui/button'

const TABS = [
  ['', 'All'],
  ['pending', 'Pending QC'],
  ['issues_found', 'Issues found'],
  ['ok', 'QC passed'],
] as const

const DEFECT_NAMES: Record<string, string> = {
  small_grain: 'Small grain (Podi)',
  mud: 'Mud (Mannu)',
  dust: 'Dust (Thoosi)',
  damaged_bags: 'Damaged bags',
  foreign_matter: 'Foreign matter',
}

export default function QcQueue() {
  const q = useApi<any[]>('/purchase/qc/queue')
  const [statusTab, setStatusTab] = useState('')
  const rows = q.data ?? []

  const filteredByTab = rows.filter((r) => !statusTab || r.qc_status === statusTab)
  const list = useClientList(filteredByTab, {
    loading: q.loading && !q.data,
    search: (r) => [r.vehicle_no, r.ref_no, r.party, r.item, r.notes],
    filters: { item: (r, v) => r.item === v },
    sort: {
      lorry: (r) => r.vehicle_no,
      origin: (r) => Number(r.origin_net_kg ?? 0),
      theni: (r) => Number(r.theni_net_kg ?? 0),
      shortage: (r) => Number(r.qc_shortage_kg ?? r.shortage_kg ?? 0),
      came: (r) => r.created_at,
    },
    defaultSort: 'came',
    defaultDir: 'desc',
    reload: q.reload,
  })

  const items = [...new Set(rows.map((r) => r.item as string).filter(Boolean))].sort()
  const count = (s: string) => rows.filter((r) => !s || r.qc_status === s).length
  const pendingCount = count('pending')
  const issueCount = count('issues_found')
  const okCount = count('ok')

  const formatDefects = (r: any) => {
    const d = r.defects_json ?? {}
    const tags: string[] = []
    for (const [k, lbl] of Object.entries(DEFECT_NAMES)) {
      if (d[k]) tags.push(lbl)
    }
    if (d.moisture_pct != null) tags.push(`Moisture ${d.moisture_pct}%`)
    if (d.mesh6_g != null) tags.push(`6m ${d.mesh6_g}g`)
    if (d.mesh4_g != null) tags.push(`4m ${d.mesh4_g}g`)
    return tags
  }

  const columns: Column<any>[] = [
    {
      key: 'lorry',
      label: 'Lorry',
      sortKey: 'lorry',
      render: (r) => <StackedCell primary={r.vehicle_no} secondary={`Ref ${r.ref_no} · Load ${r.load_no} (#${r.lorry_sequence_of_day ?? 1})`} />,
    },
    {
      key: 'party',
      label: 'Party & Commodity',
      render: (r) => <StackedCell primary={r.party} secondary={`${r.item}${r.bags ? ` · ${r.bags} bags` : ''}`} />,
    },
    {
      key: 'origin',
      label: 'Origin kg',
      sortKey: 'origin',
      align: 'right',
      render: (r) => num(r.origin_net_kg),
    },
    {
      key: 'theni',
      label: 'Theni kg',
      sortKey: 'theni',
      align: 'right',
      render: (r) => num(r.theni_net_kg),
    },
    {
      key: 'shortage',
      label: 'Shortage / Claimable',
      sortKey: 'shortage',
      align: 'right',
      render: (r) => {
        const shortKg = Number(r.qc_shortage_kg ?? r.shortage_kg ?? 0)
        const claimKg = Number(r.claimable_shortage_kg ?? 0)
        return (
          <div className="text-right tabular-nums">
            <div>{shortKg > 0 ? `${num(shortKg)} kg` : '0 kg'}</div>
            {claimKg > 0 && <div className="text-xs font-medium text-destructive">{num(claimKg)} kg excess (&gt;50 kg)</div>}
          </div>
        )
      },
    },
    {
      key: 'defects',
      label: 'Defects / Notes',
      render: (r) => {
        const tags = formatDefects(r)
        return (
          <div className="max-w-xs space-y-1 text-xs">
            {tags.length > 0 && <div className="flex flex-wrap gap-1">{tags.map((t) => <span key={t} className="rounded bg-amber-50 px-1.5 py-0.5 text-amber-800 border border-amber-200">{t}</span>)}</div>}
            {r.notes && <div className="truncate text-muted-foreground">{r.notes}</div>}
            {!tags.length && !r.notes && <span className="text-muted-foreground">—</span>}
          </div>
        )
      },
    },
    {
      key: 'qc_status',
      label: 'QC Status',
      render: (r) => (
        <div className="space-y-1">
          <Pill s={r.qc_status} label={r.qc_status === 'pending' ? 'Pending QC' : r.qc_status === 'issues_found' ? 'Issues Found' : 'OK'} />
          {r.owner_reviewed_at && <div className="text-[11px] text-emerald-700">Owner reviewed</div>}
        </div>
      ),
    },
    {
      key: 'came',
      label: 'Arrived',
      sortKey: 'came',
      className: 'whitespace-nowrap text-muted-foreground',
      render: (r) => dateTime(r.created_at),
    },
    {
      key: 'action',
      label: '',
      align: 'right',
      render: (r) => (
        <Button asChild size="sm" variant={r.qc_status === 'pending' ? 'default' : 'outline'}>
          <Link to={`/purchase/lorries/${r.load_id}?tab=qc`}>{r.qc_status === 'pending' ? 'Inspect' : 'View / Update'}</Link>
        </Button>
      ),
    },
  ]

  return (
    <Page>
      <PageHeader
        title="Quality Control Queue"
        sub="Inspect arriving lorries for grain defects, moisture, and weight shortage (50 kg permissible allowance). Physical inspection details only."
        ask="Which lorries are waiting for Quality Control inspection?"
      />
      <DetailStats>
        <Stat label="Waiting for QC" value={pendingCount} icon={ClipboardCheck} tone={pendingCount > 0 ? 'warn' : undefined} />
        <Stat label="Issues found" value={issueCount} icon={AlertTriangle} tone={issueCount > 0 ? 'bad' : undefined} />
        <Stat label="QC passed" value={okCount} icon={CheckCircle2} tone="good" />
        <Stat label="Permissible shortage" value="50 kg" icon={Scale} hint="Excess above 50 kg goes to owner review" />
      </DetailStats>
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <Section title="Lorries" flush>
          <div className="p-4 pb-0">
            <ListTabs
              ariaLabel="QC Status"
              value={statusTab}
              onValueChange={setStatusTab}
              tabs={TABS.map(([v, label]) => ({ value: v, label, count: q.data ? count(v) : undefined }))}
            />
          </div>
          <ListShell
            list={list}
            columns={columns}
            itemLabel="lorries"
            searchPlaceholder="Search vehicle number, Ref, party or commodity"
            filters={<FilterSelect value={list.filters.item ?? ''} onChange={(v) => list.setFilter('item', v)} allLabel="All commodities" options={items.map((i) => ({ value: i, label: i }))} />}
            rowHref={(r) => `/purchase/lorries/${r.load_id}?tab=qc`}
            empty="No lorries in the QC queue yet"
          />
        </Section>
      )}
    </Page>
  )
}
