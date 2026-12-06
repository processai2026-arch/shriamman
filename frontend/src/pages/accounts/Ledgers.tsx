import { useMemo, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { Plus, Search } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { drCr } from '@/lib/format'
import { Page, PageHeader, Section, Table, td, tdNum, Loadable } from '@/components/page'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'

const PARTY = ['Sundry Creditors', 'Sundry Debtors']

/** Create a ledger under a Tally group. Parties are named "Place - Party" as in their Tally. */
function NewLedger({ onClose, onSaved }: { onClose: () => void; onSaved: (id: number) => void }) {
  const groups = useApi<{ id: number; name: string; nature: string }[]>('/masters/ledger-groups')
  const [f, setF] = useState<Record<string, string>>({ group: 'Indirect Expenses' })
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
            <select className="flex h-10 w-full rounded-md border bg-field px-3 text-sm" value={f.group} onChange={(e) => setF({ ...f, group: e.target.value })}>
              {(groups.data ?? []).map((g) => <option key={g.id} value={g.name}>{g.name}</option>)}
            </select></div>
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
              <select className="flex h-10 w-full rounded-md border bg-field px-3 text-sm" value={f.openingSide ?? 'Dr'} onChange={(e) => setF({ ...f, openingSide: e.target.value })}><option>Dr</option><option>Cr</option></select></div>
          </div>
        </div>
        <DialogFooter><Button variant="outline" onClick={onClose}>Cancel</Button><Button onClick={save} disabled={busy || !(f.name ?? '').trim() || (party && !(f.place ?? '').trim())}><BusyLabel busy={busy}>Create ledger</BusyLabel></Button></DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export default function Ledgers() {
  const q = useApi<any[]>('/masters/ledgers')
  const [s, setS] = useState('')
  const [group, setGroup] = useState('')
  const nav = useNavigate()
  const [creating, setCreating] = useState(false)
  const groups = useMemo(() => [...new Set((q.data ?? []).map((l) => l.group_name))].sort(), [q.data])
  const rows = (q.data ?? []).filter((l) => (!group || l.group_name === group) && (!s || l.name.toLowerCase().includes(s.toLowerCase())))
  return (
    <Page>
      <PageHeader title="Ledgers" sub="Tally names: “Place - Party”. Balances are Dr / Cr as in Tally." ask="Which parties do we owe the most?"
        actions={<Button size="sm" onClick={() => setCreating(true)}><Plus className="h-4 w-4" />New ledger</Button>} />
      {creating && <NewLedger onClose={() => setCreating(false)} onSaved={(id) => { setCreating(false); q.reload(); nav(`/ledgers/${id}`) }} />}
      <div className="flex flex-wrap gap-2">
        <div className="relative w-full max-w-xs"><Search className="absolute left-2.5 top-2.5 h-4 w-4 text-muted-foreground" /><Input className="pl-8" placeholder="Search ledger" value={s} onChange={(e) => setS(e.target.value)} /></div>
        <select className="h-10 rounded-md border bg-field px-3 text-sm" value={group} onChange={(e) => setGroup(e.target.value)}><option value="">All groups</option>{groups.map((g) => <option key={g}>{g}</option>)}</select>
      </div>
      <Loadable loading={q.loading && !q.data} error={q.error}>{() => (
        <Section flush>
          <Table head={['Ledger', 'Group', 'GSTIN', 'Closing balance']} empty={!rows.length}>
            {rows.map((l) => (
              <tr key={l.id} className="cursor-pointer hover:bg-muted/40" onClick={() => nav(`/ledgers/${l.id}`)}>
                <td className={cn(td, 'font-medium')}><Link to={`/ledgers/${l.id}`} onClick={(e) => e.stopPropagation()}>{l.name}</Link>{l.is_broker && <span className="ml-1.5 rounded bg-muted px-1 text-[10px] text-muted-foreground">broker</span>}</td>
                <td className={td}>{l.group_name}</td>
                <td className={cn(td, 'text-xs')}>{l.gstin ?? '-'}</td>
                <td className={tdNum}>{drCr(l.balance)}</td>
              </tr>
            ))}
          </Table>
        </Section>
      )}</Loadable>
    </Page>
  )
}
