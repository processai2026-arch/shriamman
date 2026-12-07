import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Plus, Waypoints } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, inr, num, words } from '@/lib/format'
import { Page, PageHeader, Pill, ErrorBox, DateRange } from '@/components/page'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { ListTabs } from '@/components/shared/ListTabs'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { SegmentedTabs } from '@/components/shared/SegmentedTabs'
import { useClientList } from '@/hooks/useClientList'
import { Button } from '@/components/ui/button'
import { BusyLabel, SectionLoader } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
function fyStart(now = new Date()) { return new Date(now.getMonth() >= 3 ? now.getFullYear() : now.getFullYear() - 1, 3, 1) }
const PRESETS: [string, () => [string, string]][] = [
  ['Today', () => [iso(new Date()), iso(new Date())]],
  ['This month', () => { const n = new Date(); return [iso(new Date(n.getFullYear(), n.getMonth(), 1)), iso(n)] }],
  ['Last month', () => { const n = new Date(); return [iso(new Date(n.getFullYear(), n.getMonth() - 1, 1)), iso(new Date(n.getFullYear(), n.getMonth(), 0))] }],
  ['This FY', () => [iso(fyStart()), iso(new Date())]],
]

export default function DayBook() {
  const [range, setRange] = useState<[string, string]>(() => PRESETS[3][1]())
  const q = useApi<any[]>(`/vouchers?from=${range[0]}&to=${range[1]}`)
  const [openId, setOpenId] = useState<number | null>(null)
  const v = useApi<any>(openId ? `/vouchers/${openId}` : null)
  const [busy, setBusy] = useState(false)
  const cancel = async () => {
    if (!confirm('Cancel this voucher? It stays in the Day Book marked cancelled, and its entries and stock are reversed.')) return
    setBusy(true)
    try { await api(`/vouchers/${openId}/cancel`, { method: 'POST', body: {} }); toast.success('Cancelled'); setOpenId(null); q.reload() } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  const rows = q.data ?? []
  const list = useClientList(rows, {
    loading: q.loading && !q.data,
    search: (r) => [r.voucher_no, r.party, r.narration, r.type],
    filters: { type: (r, v) => r.type === v, via: (r, v) => r.via === v },
    tabKeys: ['type'],
    sort: { date: (r) => r.voucher_date, no: (r) => Number(r.voucher_no) || r.voucher_no, party: (r) => r.party ?? '', amount: (r) => Number(r.amount ?? 0) },
    defaultSort: 'date', defaultDir: 'desc',
    reload: q.reload,
  })
  const types = [...new Set(rows.map((r) => r.type as string))].sort()
  const vias = [...new Set(rows.map((r) => r.via as string))].sort()
  const columns: Column<any>[] = [
    { key: 'date', label: 'Date', sortKey: 'date', className: 'whitespace-nowrap', render: (r) => date(r.voucher_date) },
    { key: 'type', label: 'Type', render: (r) => <span className="font-medium">{r.type}</span> },
    { key: 'no', label: 'No', sortKey: 'no', render: (r) => r.voucher_no },
    { key: 'party', label: 'Party', sortKey: 'party', render: (r) => r.party ?? '—' },
    { key: 'narration', label: 'Narration', className: 'max-w-xs truncate text-muted-foreground', render: (r) => r.narration || '—' },
    { key: 'amount', label: 'Amount', sortKey: 'amount', align: 'right', render: (r) => (r.amount ? inr(r.amount, 2) : '—') },
    { key: 'via', label: 'Via', className: 'capitalize', render: (r) => r.via },
    { key: 'status', label: 'Status', render: (r) => <Pill s={r.status} /> },
  ]
  return (
    <Page>
      <PageHeader title="Day Book" sub="Every voucher in Tally terms. 'Via' shows whether it came from a screen, Kynetropo Agent or an import." ask="Summarise today's vouchers"
        actions={<Button asChild><Link to="/vouchers/new"><Plus className="h-4 w-4" />New voucher</Link></Button>} />
      <div className="flex flex-wrap items-center gap-2">
        <SegmentedTabs value={PRESETS.find(([, fn]) => { const r = fn(); return r[0] === range[0] && r[1] === range[1] })?.[0] ?? ''}
          onChange={(v) => { const p = PRESETS.find(([l]) => l === v); if (p) setRange(p[1]()) }}
          tabs={PRESETS.map(([l]) => ({ value: l, label: l }))} />
        <DateRange from={range[0]} to={range[1]} onChange={(f, t) => setRange([f, t])} />
      </div>
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <div>
          <ListTabs ariaLabel="Voucher type" value={list.filters.type ?? ''} onValueChange={(v) => list.setFilter('type', v)}
            tabs={[{ value: '', label: 'All', count: q.data ? list.beforeTabs.length : undefined }, ...types.map((t) => ({ value: t, label: t, count: list.beforeTabs.filter((r) => r.type === t).length }))]} />
          <ListShell list={list} columns={columns} itemLabel="vouchers" searchPlaceholder="Search number, party or narration"
            filters={<FilterSelect icon={Waypoints} value={list.filters.via ?? ''} onChange={(v) => list.setFilter('via', v)} allLabel="Any source" options={vias.map((v) => ({ value: v, label: v.charAt(0).toUpperCase() + v.slice(1) }))} />}
            rowHref={(r) => `/vouchers/${r.id}`} empty="No vouchers in these dates" />
        </div>
      )}
      <Dialog open={!!openId} onOpenChange={(o) => !o && setOpenId(null)}>
        <DialogContent className="max-w-2xl">
          <DialogHeader><DialogTitle>{v.data ? `${v.data.type} · No ${v.data.voucher_no} · ${date(v.data.voucher_date)}` : 'Voucher'}</DialogTitle></DialogHeader>
          {!v.data ? <SectionLoader /> : (
            <div className="space-y-4">
              {v.data.narration && <p className="text-sm text-muted-foreground">{v.data.narration}</p>}
              <table className="w-full text-sm">
                <thead><tr className="border-b text-left text-xs text-muted-foreground"><th className="py-1.5">Ledger</th><th>Bill ref</th><th className="text-right">Dr</th><th className="text-right">Cr</th></tr></thead>
                <tbody className="divide-y">
                  {v.data.entries.map((e: any) => (
                    <tr key={e.id}><td className="py-1.5">{e.ledger}</td><td className="text-xs text-muted-foreground">{e.bill_ref_kind ? `${words(e.bill_ref_kind)} ${e.bill_ref_no ?? ''}` : ''}</td>
                      <td className="text-right tabular-nums">{Number(e.amount) > 0 ? inr(e.amount, 2) : ''}</td><td className="text-right tabular-nums">{Number(e.amount) < 0 ? inr(-e.amount, 2) : ''}</td></tr>
                  ))}
                </tbody>
              </table>
              {v.data.moves?.length > 0 && (
                <table className="w-full text-sm">
                  <thead><tr className="border-b text-left text-xs text-muted-foreground"><th className="py-1.5">Item</th><th>Godown</th><th>State</th><th className="text-right">In / Out kg</th></tr></thead>
                  <tbody className="divide-y">{v.data.moves.map((m: any) => <tr key={m.id}><td className="py-1.5">{m.item}</td><td>{m.godown}</td><td>{m.state}</td><td className="text-right tabular-nums">{m.direction > 0 ? '+' : '−'}{num(m.kg)}</td></tr>)}</tbody>
                </table>
              )}
              <div className="flex justify-end gap-2">
                <Button variant="outline" size="sm" onClick={() => window.open(`/vouchers/${openId}/print`, '_blank')}>Print / PDF</Button>
                {v.data.status === 'active' && <Button variant="outline" size="sm" onClick={cancel} disabled={busy}><BusyLabel busy={busy}>Cancel voucher</BusyLabel></Button>}
              </div>
            </div>
          )}
        </DialogContent>
      </Dialog>
    </Page>
  )
}
