import { useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { CalendarDays, ClipboardCheck, FileText, History, Plus, User, Warehouse } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { date, num } from '@/lib/format'
import { useAuth } from '@/contexts/Auth'
import { Choice, ErrorBox, Field, Loadable, Page, PageHeader, Pill, Section, Table, td, tdNum } from '@/components/page'
import { RecordTabs, ActivityTab, useTab } from '@/components/record'
import { RecordDetailPage } from '@/components/shared/RecordDetailPage'
import { RecordProfileHeader } from '@/components/shared/RecordProfileHeader'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { useClientList } from '@/hooks/useClientList'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'

type BookLine = {
  item_id: number; item: string; brand: string | null; pack_kg: string | null; book_bags: string; book_kg: string
}
type CountLine = BookLine & { counted_bags: string; counted_kg: string; diff_bags: string; diff_kg: string; note: string | null }
type Count = {
  id: number; godown: string; count_date: string; counted_by: number; counted_by_name: string; approved_by_name: string | null
  status: 'draft' | 'approved' | 'cancelled'; note: string | null; lines: CountLine[]
  approval_note: string | null
  stock_voucher_id: number | null; stock_voucher_no: string | null; journal_voucher_id?: number; journal_voucher_no?: string
}

const countLabel = { draft: 'Draft', approved: 'Approved', cancelled: 'Cancelled' }
const ownerApprovalNote = 'Counted and approved by the owner'

function ItemName({ row }: { row: BookLine }) {
  return <><div className="font-medium">{row.item}</div><div className="text-xs text-muted-foreground">
    {[row.brand, row.pack_kg ? `${num(row.pack_kg, 3)} kg bag` : 'Loose'].filter(Boolean).join(' · ')}
  </div></>
}

function CountForm({ godown, onSaved }: { godown: string; onSaved: (id: number) => void }) {
  const book = useApi<BookLine[]>(`/stock/counts/book/${godown}`)
  const [values, setValues] = useState<Record<number, string>>({})
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const rows = book.data ?? []
  const complete = rows.length > 0 && rows.every((r) => values[r.item_id]?.trim() && Number(values[r.item_id]) >= 0)
  const save = async () => {
    setBusy(true)
    try {
      const count = await api<Count>('/stock/counts', { body: { godown_id: Number(godown), note,
        lines: rows.map((r) => ({
          item_id: r.item_id, book_bags: r.book_bags, book_kg: r.book_kg,
          ...(Number(r.pack_kg) > 0 ? { counted_bags: Number(values[r.item_id]) } : { counted_kg: Number(values[r.item_id]) }),
        })),
      } })
      toast.success('Stock count saved as a draft')
      onSaved(count.id)
    } catch (e) { toast.error((e as Error).message) } finally { setBusy(false) }
  }
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); if (complete && !busy) void save() }}>
      {book.error ? <ErrorBox>{book.error}</ErrorBox> : book.loading ? <p className="text-sm text-muted-foreground">Loading book stock…</p> : (
        <Table head={['Item', 'Book bags', 'Book kg', 'Counted quantity', 'Counted kg']} empty={!rows.length}>
          {rows.map((r) => {
            const packed = Number(r.pack_kg) > 0
            const value = values[r.item_id] ?? ''
            return (
              <tr key={r.item_id}>
                <td className={td}><ItemName row={r} /></td>
                <td className={tdNum}>{num(r.book_bags, 3)}</td><td className={tdNum}>{num(r.book_kg, 3)}</td>
                <td className={td}><div className="flex items-center gap-2">
                  <Input aria-label={`Counted ${packed ? 'bags' : 'kg'} of ${r.item}`} className="w-28" type="number" required min="0" step="0.001"
                    value={value} onChange={(e) => setValues({ ...values, [r.item_id]: e.target.value })} />{packed ? 'bags' : 'kg'}
                </div></td>
                <td className={tdNum}>{value === '' ? '—' : num(Number(value) * (packed ? Number(r.pack_kg) : 1), 3)}</td>
              </tr>
            )
          })}
        </Table>
      )}
      {!!rows.length && <Field label="Note" htmlFor="count-note"><Input id="count-note" value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} /></Field>}
      <DialogFooter><Button type="submit" disabled={!complete || busy || book.loading || !!book.error}><BusyLabel busy={busy}>Save draft</BusyLabel></Button></DialogFooter>
    </form>
  )
}

const columns: Column<Count>[] = [
  { key: 'date', label: 'Count date', sortKey: 'date', render: (r) => date(r.count_date) },
  { key: 'godown', label: 'Godown', sortKey: 'godown', render: (r) => r.godown },
  { key: 'person', label: 'Counted by', render: (r) => r.counted_by_name },
  { key: 'status', label: 'Status', render: (r) => <Pill s={r.status} label={countLabel[r.status]} /> },
]

export default function StockCount() {
  const q = useApi<Count[]>('/stock/counts')
  const godowns = useApi<{ id: number; name: string }[]>('/masters/godowns')
  const nav = useNavigate()
  const [params] = useSearchParams()
  const initialGodown = params.get('godown') ?? ''
  const [open, setOpen] = useState(/^\d+$/.test(initialGodown))
  const [godown, setGodown] = useState(/^\d+$/.test(initialGodown) ? initialGodown : '')
  const list = useClientList(q.data ?? [], {
    loading: q.loading, search: (r) => [r.godown, r.counted_by_name, r.status],
    sort: { date: (r) => r.count_date, godown: (r) => r.godown },
    defaultSort: 'date', defaultDir: 'desc', reload: q.reload,
  })
  return (
    <Page>
      <PageHeader title="Stock count" sub="Record what is in each godown and review the difference before approval."
        actions={<Button onClick={() => { setGodown(''); setOpen(true) }}><Plus className="h-4 w-4" />New count</Button>} />
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <ListShell list={list} columns={columns} itemLabel="counts" searchPlaceholder="Search godown or status"
          rowHref={(r) => `/inventory/stock-count/${r.id}`} empty="No stock counts" />
      )}
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="max-h-[90vh] max-w-4xl overflow-y-auto">
          <DialogHeader><DialogTitle>New stock count</DialogTitle></DialogHeader>
          {godowns.error ? <ErrorBox>{godowns.error}</ErrorBox> : (
            <Field label="Godown" htmlFor="count-godown"><Choice id="count-godown" value={godown} onChange={setGodown} placeholder="Choose a godown"
              options={(godowns.data ?? []).map((g) => ({ value: String(g.id), label: g.name }))} /></Field>
          )}
          {godown && <CountForm key={godown} godown={godown} onSaved={(id) => nav(`/inventory/stock-count/${id}`)} />}
        </DialogContent>
      </Dialog>
    </Page>
  )
}

export function StockCountDetail() {
  const { id } = useParams()
  const { isOwner, seesMoney, me } = useAuth()
  const q = useApi<Count>(`/stock/counts/${id}`)
  const [tab, setTab] = useTab('variance', ['variance', 'vouchers', 'activity'] as const)
  const [action, setAction] = useState<'approve' | 'cancel' | null>(null)
  const [ownerConfirmed, setOwnerConfirmed] = useState(false)
  const [busy, setBusy] = useState(false)
  const submit = async () => {
    setBusy(true)
    try {
      const body = action === 'approve' && ownerConfirmed ? { note: ownerApprovalNote } : {}
      const result = await api<Count>(`/stock/counts/${id}/${action}`, { body })
      q.setData(result)
      toast.success(action === 'approve' ? 'Stock count approved' : 'Stock count cancelled')
      setAction(null)
    } catch (e) { toast.error((e as Error).message) } finally { setBusy(false) }
  }
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const c = q.data!
      const drafts = c.status === 'draft'
      const isMaker = Number(c.counted_by) === Number(me?.id)
      const needsOwnerConfirmation = action === 'approve' && isMaker
      const canCancel = (drafts && isMaker) || (isOwner && c.status !== 'cancelled')
      const vouchers = [
        { id: c.stock_voucher_id, label: `Physical Stock ${c.stock_voucher_no ?? ''}` },
        { id: c.journal_voucher_id, label: `Journal ${c.journal_voucher_no ?? ''}` },
      ].filter((v) => v.id)
      return (
        <RecordDetailPage>
          <RecordProfileHeader backTo="/inventory/stock-count" backLabel="Stock count" crumb={c.godown} icon={ClipboardCheck}
            title={c.godown} eyebrow="Physical stock count" status={<Pill s={c.status} label={countLabel[c.status]} />}
            facts={[
              { icon: CalendarDays, label: 'Count date', value: date(c.count_date) },
              { icon: User, label: 'Counted by', value: c.counted_by_name },
              { icon: User, label: 'Approved by', value: c.approved_by_name ?? '' },
            ]}
            actions={<>
              {canCancel && <Button variant="outline" onClick={() => setAction('cancel')}>Cancel count</Button>}
              {isOwner && drafts && <Button onClick={() => { setTab('variance'); setOwnerConfirmed(false); setAction('approve') }}>Approve count</Button>}
            </>} />
          <RecordTabs value={tab} onChange={setTab} tabs={[
            { value: 'variance', label: 'Variance', icon: Warehouse, count: c.lines.length },
            { value: 'vouchers', label: 'Vouchers', icon: FileText, hidden: !seesMoney || !vouchers.length },
            { value: 'activity', label: 'Activity', icon: History, hidden: !seesMoney },
          ]}>
            {tab === 'variance' && <Section title="Book stock and physical count" flush>
              {c.note && <p className="px-4 py-3 text-sm text-muted-foreground">{c.note}</p>}
              {c.approval_note && <p className="px-4 py-3 text-sm text-muted-foreground">{c.approval_note}</p>}
              <Table head={['Item', 'Book bags', 'Counted bags', 'Difference (bags)', 'Book kg', 'Counted kg', 'Difference (kg)']}>
                {c.lines.map((l) => (
                  <tr key={l.item_id}>
                    <td className={td}><ItemName row={l} /></td>
                    <td className={tdNum}>{num(l.book_bags, 3)}</td><td className={tdNum}>{num(l.counted_bags, 3)}</td>
                    <td className={cn(tdNum, Number(l.diff_bags) < 0 && 'text-destructive', 'font-medium')}>{num(l.diff_bags, 3)}</td>
                    <td className={tdNum}>{num(l.book_kg, 3)}</td><td className={tdNum}>{num(l.counted_kg, 3)}</td>
                    <td className={cn(tdNum, Number(l.diff_kg) < 0 && 'text-destructive', 'font-medium')}>{num(l.diff_kg, 3)}</td>
                  </tr>
                ))}
              </Table>
            </Section>}
            {tab === 'vouchers' && seesMoney && <Section title="Posted vouchers">
              <ul className="space-y-2">{vouchers.map((v) => <li key={v.id}><Link className="font-medium text-primary hover:underline" to={`/vouchers/${v.id}`}>{v.label}</Link></li>)}</ul>
            </Section>}
            {tab === 'activity' && seesMoney && <ActivityTab entity="stock_count" id={c.id} />}
          </RecordTabs>
          <Dialog open={action !== null} onOpenChange={(next) => { if (!next && !busy) setAction(null) }}>
            <DialogContent>
              <DialogHeader><DialogTitle>{action === 'approve' ? 'Approve stock count' : 'Cancel stock count'}</DialogTitle></DialogHeader>
              <p className="text-sm text-muted-foreground">
                {action === 'approve' ? 'Review the bags and kg that will be adjusted. Approval posts a Physical Stock voucher and records any value difference in a Journal.'
                  : c.status === 'approved' ? 'The stock adjustment and its Journal will be reversed.' : 'The draft will be marked cancelled.'}
              </p>
              {action === 'approve' && <Table head={['Item', 'Difference (bags)', 'Difference (kg)']} empty={!c.lines.some((l) => Number(l.diff_bags) || Number(l.diff_kg))}>
                {c.lines.filter((l) => Number(l.diff_bags) || Number(l.diff_kg)).map((l) => (
                  <tr key={l.item_id}><td className={td}>{l.item}</td><td className={tdNum}>{num(l.diff_bags, 3)}</td><td className={tdNum}>{num(l.diff_kg, 3)}</td></tr>
                ))}
              </Table>}
              {needsOwnerConfirmation && <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={ownerConfirmed} onChange={(e) => setOwnerConfirmed(e.target.checked)} disabled={busy} />
                {ownerApprovalNote}
              </label>}
              <DialogFooter><Button variant="outline" onClick={() => setAction(null)} disabled={busy}>Back</Button>
                <Button onClick={submit} disabled={busy || (needsOwnerConfirmation && !ownerConfirmed)}>
                  <BusyLabel busy={busy}>{action === 'approve' ? 'Approve and post' : 'Cancel count'}</BusyLabel>
                </Button>
              </DialogFooter>
            </DialogContent>
          </Dialog>
        </RecordDetailPage>
      )
    }}</Loadable>
  )
}
