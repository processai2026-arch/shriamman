import { useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Plus, FolderTree } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { drCr } from '@/lib/format'
import { Page, PageHeader, ErrorBox, Choice } from '@/components/page'
import { useAuth } from '@/contexts/Auth'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { useClientList } from '@/hooks/useClientList'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'

const PARTY = ['Sundry Creditors', 'Sundry Debtors']

/** Create a ledger under a Tally group. Parties are named "Place - Party" as in their Tally. */
export function NewLedger({ onClose, onSaved, group = 'Indirect Expenses' }: { onClose: () => void; onSaved: (id: number) => void; group?: string }) {
  const groups = useApi<{ id: number; name: string; nature: string }[]>('/masters/ledger-groups')
  const [f, setF] = useState<Record<string, string>>({ group })
  const [busy, setBusy] = useState(false)
  const party = PARTY.includes(f.group)
  const name = party && f.place ? `${f.place.trim()} - ${(f.name ?? '').trim()}` : (f.name ?? '').trim()
  const save = async () => {
    setBusy(true)
    try {
      const r = await api<any>('/masters/ledgers', { body: { name, group: f.group, gstin: f.gstin || null, phone: f.phone || null,
        opening_balance: f.opening ? Number(f.opening) * (f.openingSide === 'Cr' ? -1 : 1) : 0 } })
      toast.success(`Ledger "${name}" created`); onSaved(r.id)
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-w-md">
        <DialogHeader><DialogTitle>New ledger</DialogTitle></DialogHeader>
        <div className="space-y-3">
          <div className="space-y-1.5"><Label>Under (group)</Label>
            <Choice value={f.group} onChange={(v) => setF({ ...f, group: v })} options={(groups.data ?? []).map((g) => ({ value: g.name, label: g.name, hint: g.nature }))} /></div>
          <div className={cn('grid gap-3', party && 'grid-cols-[120px_1fr]')}>
            {party && <div className="space-y-1.5"><Label>Place</Label><Input value={f.place ?? ''} onChange={(e) => setF({ ...f, place: e.target.value })} placeholder="Madurai" /></div>}
            <div className="space-y-1.5"><Label>{party ? 'Party name' : 'Ledger name'}</Label><Input value={f.name ?? ''} onChange={(e) => setF({ ...f, name: e.target.value })} placeholder={party ? 'Sri Murugan Traders' : 'Bank Charges'} /></div>
          </div>
          {name && <p className="text-xs text-muted-foreground">Will be saved as <span className="font-medium text-foreground">{name}</span></p>}
          {party && <div className="grid grid-cols-2 gap-3">
            <div className="space-y-1.5"><Label>GSTIN</Label><Input value={f.gstin ?? ''} onChange={(e) => setF({ ...f, gstin: e.target.value.toUpperCase() })} maxLength={15} /></div>
            <div className="space-y-1.5"><Label>Phone</Label><Input value={f.phone ?? ''} onChange={(e) => setF({ ...f, phone: e.target.value })} /></div>
          </div>}
          <div className="grid grid-cols-[1fr_90px] gap-3">
            <div className="space-y-1.5"><Label>Opening balance (₹)</Label><Input inputMode="decimal" value={f.opening ?? ''} onChange={(e) => setF({ ...f, opening: e.target.value })} placeholder="0" /></div>
            <div className="space-y-1.5"><Label>Dr / Cr</Label>
              <Choice value={f.openingSide ?? 'Dr'} onChange={(v) => setF({ ...f, openingSide: v })} options={[{ value: 'Dr', label: 'Dr' }, { value: 'Cr', label: 'Cr' }]} /></div>
          </div>
        </div>
        <DialogFooter><Button variant="outline" onClick={onClose}>Cancel</Button><Button onClick={save} disabled={busy || !(f.name ?? '').trim() || (party && !(f.place ?? '').trim())}><BusyLabel busy={busy}>Create ledger</BusyLabel></Button></DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export default function Ledgers() {
  const q = useApi<any[]>('/masters/ledgers')
  const nav = useNavigate()
  const { seesMoney } = useAuth()
  const [creating, setCreating] = useState(false)
  const rows = q.data ?? []
  const groups = useMemo(() => [...new Set(rows.map((l) => l.group_name as string))].sort(), [rows])
  const list = useClientList(rows, {
    loading: q.loading && !q.data,
    search: (l) => [l.name, l.group_name, l.gstin],
    filters: { group: (l, v) => l.group_name === v },
    sort: { name: (l) => l.name, group: (l) => l.group_name, balance: (l) => Number(l.balance ?? 0) },
    defaultSort: 'name',
    reload: q.reload,
  })
  const columns: Column<any>[] = [
    { key: 'name', label: 'Ledger', sortKey: 'name', render: (l) => <span className="font-medium">{l.name}{l.is_broker && <span className="ml-1.5 rounded border px-1 text-[10px] font-normal text-muted-foreground">broker</span>}</span> },
    { key: 'group', label: 'Group', sortKey: 'group', render: (l) => l.group_name },
    { key: 'gstin', label: 'GSTIN', render: (l) => l.gstin ?? '—' },
    ...(seesMoney ? [{ key: 'balance', label: 'Closing balance', sortKey: 'balance', align: 'right', render: (l: any) => drCr(l.balance) } as Column<any>] : []),
  ]
  return (
    <Page>
      <PageHeader title="Ledgers" sub="Tally names: “Place - Party”. Balances are Dr / Cr as in Tally." ask="Which parties do we owe the most?"
        actions={<Button onClick={() => setCreating(true)}><Plus className="h-4 w-4" />New ledger</Button>} />
      {creating && <NewLedger onClose={() => setCreating(false)} onSaved={(id) => { setCreating(false); q.reload(); nav(`/ledgers/${id}`) }} />}
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <ListShell list={list} columns={columns} itemLabel="ledgers" searchPlaceholder="Search ledger, group or GSTIN"
          filters={<FilterSelect icon={FolderTree} value={list.filters.group ?? ''} onChange={(v) => list.setFilter('group', v)} allLabel="All groups" options={groups.map((g) => ({ value: g, label: g }))} />}
          rowHref={(l) => `/ledgers/${l.id}`} empty="No ledgers yet" />
      )}
    </Page>
  )
}
