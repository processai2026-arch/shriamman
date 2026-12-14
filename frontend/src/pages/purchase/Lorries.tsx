import { User } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { toast } from 'sonner'
import { api, fileUrl } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { dateTime, num, words } from '@/lib/format'
import { Choice, Page, PageHeader, Pill, ErrorBox, Section, Table, td } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { BusyLabel } from '@/components/ui/loader'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { ListTabs } from '@/components/shared/ListTabs'
import { StackedCell } from '@/components/shared/StackedCell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { useClientList } from '@/hooks/useClientList'

const TABS = [['', 'All'], ['needs_you', 'Needs you'], ['reading', 'Reading'], ['arriving', 'Arriving'], ['accepted', 'Accepted'], ['posted', 'Posted']] as const

export default function Lorries() {
  const { isQc } = useAuth()
  const q = useApi<any[]>('/purchase/lorries')
  const waiting = useApi<any[]>(isQc ? null : '/documents/unmatched')
  const [document, setDocument] = useState<any>(null)
  const [dealId, setDealId] = useState('')
  const [loadId, setLoadId] = useState('')
  const [busy, setBusy] = useState(false)
  const deals = useApi<any[]>(document ? '/purchase/deals' : null)
  const deal = useApi<any>(document && dealId ? `/purchase/deals/${dealId}` : null)
  const loadOptions = String(deal.data?.id) === dealId
    ? deal.data.loads_list.filter((l: any) => ['arriving', 'reading', 'needs_you', 'accepted'].includes(l.status))
      .map((l: any) => ({ value: String(l.id), label: `${l.vehicle_no} · Load ${l.load_no}${l.bill_no ? ` · Bill ${l.bill_no}` : ''}` }))
    : []
  const canCreate = document?.vehicle_no && ['open', 'draft'].includes(deal.data?.status) && String(deal.data?.id) === dealId
  const assign = async () => {
    if (!dealId || (!canCreate && !loadId)) return
    setBusy(true)
    try {
      const result = await api<{ load_id: number }>(`/documents/${document.id}/assign`, { body: {
        po_id: Number(dealId), ...(loadId ? { load_id: Number(loadId) } : {}),
      } })
      toast.success('Document assigned', { description: <Link to={`/purchase/lorries/${result.load_id}`} className="text-primary underline">Open lorry</Link> })
      setDocument(null)
      await Promise.all([waiting.reload(), q.reload()])
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  const rows = q.data ?? []
  const list = useClientList(rows, {
    loading: q.loading && !q.data,
    search: (l) => [l.vehicle_no, l.ref_no, l.party, isQc ? '' : l.bill_no],
    filters: { status: (l, v) => l.status === v, party: (l, v) => l.party === v },
    tabKeys: ['status'],
    sort: { lorry: (l) => l.vehicle_no, party: (l) => l.party, origin: (l) => Number(l.origin_net_kg), theni: (l) => Number(l.theni_net_kg), short: (l) => Number(l.shortage_kg), came: (l) => l.created_at },
    defaultSort: 'came', defaultDir: 'desc',
    reload: q.reload,
  })
  const parties = [...new Set(rows.map((r) => r.party as string))].sort()
  const count = (s: string) => list.beforeTabs.filter((r) => !s || r.status === s).length

  const columns: Column<any>[] = [
    { key: 'lorry', label: 'Lorry', sortKey: 'lorry', render: (l) => (
      <div>
        <StackedCell primary={l.vehicle_no} secondary={`Ref ${l.ref_no} · Load ${l.load_no}`} />
        {l.watchlisted && <span className="mt-0.5 inline-block rounded bg-destructive/10 px-1.5 py-0.5 text-[10px] font-semibold text-destructive">Watchlisted</span>}
      </div>
    ) },
    { key: 'party', label: 'Party', sortKey: 'party', render: (l) => <StackedCell primary={l.party} secondary={!isQc && l.bill_no ? `Bill ${l.bill_no}` : undefined} /> },
    { key: 'bags', label: 'Bags', align: 'right', render: (l) => l.bags ?? '—' },
    { key: 'origin', label: 'Origin kg', sortKey: 'origin', align: 'right', render: (l) => num(l.origin_net_kg) },
    { key: 'theni', label: 'Theni kg', sortKey: 'theni', align: 'right', render: (l) => num(l.theni_net_kg) },
    { key: 'short', label: 'Short', sortKey: 'short', align: 'right', render: (l) => (Number(l.shortage_kg) ? <span className="font-medium text-warning">{num(l.shortage_kg)}</span> : '—') },
    { key: 'qc', label: 'QC', render: (l) => <Pill s={l.qc_status ?? 'pending'} label={l.qc_status === 'issues_found' ? 'Issues' : l.qc_status === 'ok' ? 'OK' : 'Pending'} /> },
    { key: 'docs', label: 'Docs', align: 'right', render: (l) => <>{l.docs}{l.mismatches > 0 && <span className="ml-1 text-xs font-medium text-destructive">· {l.mismatches} ✗</span>}</> },
    { key: 'status', label: 'Status', render: (l) => <Pill s={l.status} /> },
    { key: 'came', label: 'Came', sortKey: 'came', className: 'whitespace-nowrap text-muted-foreground', render: (l) => dateTime(l.created_at) },
  ]

  return (
    <Page>
      <PageHeader title="Lorries & documents" sub="Forward a lorry's bill, weighbridge slips, LR, RC, 194C declaration and GPS photo. Kynetropo Agent reads them and runs every check."
        ask="Show recent lorries and which ones need me" />
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <div>
          <ListTabs ariaLabel="Lorry status" value={list.filters.status ?? ''} onValueChange={(v) => list.setFilter('status', v)}
            tabs={TABS.map(([v, l]) => ({ value: v, label: l, count: q.data ? count(v) : undefined }))} />
          <ListShell list={list} columns={columns} itemLabel="lorries" searchPlaceholder="Search lorry number, Ref, party or bill"
            filters={<FilterSelect icon={User} value={list.filters.party ?? ''} onChange={(v) => list.setFilter('party', v)} allLabel="All parties" options={parties.map((p) => ({ value: p, label: p }))} />}
            rowHref={(l) => `/purchase/lorries/${l.id}`} empty="No lorries yet" />
        </div>
      )}
      {!isQc && <Section title="Documents waiting for a lorry" flush>
        {waiting.error ? <ErrorBox>{waiting.error}</ErrorBox> : <Table head={['Document', 'Lorry number', 'Why it is waiting', '']} empty={!waiting.loading && !waiting.data?.length}>
          {(waiting.data ?? []).map((d) => <tr key={d.id}>
            <td className={td}><a href={fileUrl(d.id)} target="_blank" rel="noreferrer" className="font-medium text-primary hover:underline">{d.original_name || words(d.doc_type)}</a>
              {d.page_no && <span className="ml-2 text-xs text-muted-foreground">Page {d.page_no}</span>}</td>
            <td className={td}>{d.vehicle_no || 'Unread'}</td>
            <td className={td}>{d.match_reason}</td>
            <td className={td}><Button variant="outline" size="sm" onClick={() => { setDocument(d); setDealId(d.po_id ? String(d.po_id) : ''); setLoadId('') }}>Assign</Button></td>
          </tr>)}
        </Table>}
      </Section>}
      <Dialog open={!!document} onOpenChange={(open) => { if (!open && !busy) setDocument(null) }}>
        <DialogContent>
          <DialogHeader><DialogTitle>Assign document to a lorry</DialogTitle></DialogHeader>
          {document && <p className="text-sm text-muted-foreground">{document.match_reason}</p>}
          {(deals.error || deal.error) && <ErrorBox>{deals.error || deal.error}</ErrorBox>}
          <Choice ariaLabel="Purchase deal" value={dealId} placeholder="Choose a deal" disabled={busy || deals.loading}
            options={(deals.data ?? []).filter((d) => !['cancelled', 'settled'].includes(d.status))
              .map((d) => ({ value: d.id, label: `Ref ${d.ref_no} · ${d.party}`, hint: d.item }))}
            onChange={(value) => { setDealId(value); setLoadId('') }} />
          {dealId && <Choice ariaLabel="Lorry" value={loadId} placeholder={canCreate ? `New lorry · ${document.vehicle_no}` : 'Choose an existing lorry'}
            options={loadOptions} disabled={busy || deal.loading} onChange={setLoadId} />}
          <div className="flex justify-end">
            <Button disabled={busy || !dealId || (!canCreate && !loadId)} onClick={() => void assign()}><BusyLabel busy={busy}>Assign document</BusyLabel></Button>
          </div>
        </DialogContent>
      </Dialog>
    </Page>
  )
}
