import { useState } from 'react'
import { Plus, Layers, Package } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { num } from '@/lib/format'
import { Page, PageHeader, ErrorBox, Choice, Stat } from '@/components/page'
import { useAuth } from '@/contexts/Auth'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { ListTabs } from '@/components/shared/ListTabs'
import { StackedCell } from '@/components/shared/StackedCell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { useClientList } from '@/hooks/useClientList'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'

/** Stock items (Tally stock items): raw urad, dal, by-products, packing. Names match the Tally item names. */
export const KIND: Record<string, string> = { raw: 'Raw', finished: 'Finished dal', byproduct: 'By-product', packing: 'Packing', trading: 'Trading' }

function NewItem({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const [f, setF] = useState<Record<string, string>>({ kind: 'finished', commodity: 'Urad', pack_kg: '50', hsn: '0713', gst_rate: '0' })
  const [busy, setBusy] = useState(false)
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement>) => setF({ ...f, [k]: e.target.value })
  const save = async () => {
    setBusy(true)
    try {
      await api('/masters/items', { body: { ...f, pack_kg: f.pack_kg ? Number(f.pack_kg) : null, gst_rate: Number(f.gst_rate || 0) } })
      toast.success(`Item “${f.name}” created`); onSaved()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-w-lg">
        <DialogHeader><DialogTitle>New stock item</DialogTitle></DialogHeader>
        <div className="space-y-3">
          <div className="space-y-1.5"><Label>Item name (as in Tally)</Label><Input value={f.name ?? ''} onChange={set('name')} placeholder="50kgs Orid Dhall (Dolphin)" /></div>
          <div className="grid grid-cols-2 gap-3">
            <div className="space-y-1.5"><Label>Kind</Label><Choice value={f.kind} onChange={(v) => setF({ ...f, kind: v })} options={Object.entries(KIND).map(([value, label]) => ({ value, label }))} /></div>
            <div className="space-y-1.5"><Label>Commodity</Label><Input value={f.commodity ?? ''} onChange={set('commodity')} /></div>
            <div className="space-y-1.5"><Label>Grade</Label><Input value={f.grade ?? ''} onChange={set('grade')} placeholder="FAQ, SQ, Nadu" /></div>
            <div className="space-y-1.5"><Label>Brand</Label><Input value={f.brand ?? ''} onChange={set('brand')} placeholder="Dolphin, Camel" /></div>
            <div className="space-y-1.5"><Label>Bag size (kg)</Label><Input inputMode="decimal" value={f.pack_kg ?? ''} onChange={set('pack_kg')} placeholder="Blank = loose" /></div>
            <div className="space-y-1.5"><Label>HSN</Label><Input value={f.hsn ?? ''} onChange={set('hsn')} /></div>
            <div className="space-y-1.5"><Label>GST %</Label><Choice value={f.gst_rate} onChange={(v) => setF({ ...f, gst_rate: v })} options={['0', '5', '12', '18'].map((r) => ({ value: r, label: `${r}%` }))} /></div>
          </div>
        </div>
        <DialogFooter><Button variant="outline" onClick={onClose}>Cancel</Button><Button onClick={save} disabled={busy || !(f.name ?? '').trim() || !(f.commodity ?? '').trim()}><BusyLabel busy={busy}>Create item</BusyLabel></Button></DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export default function Items() {
  const q = useApi<any[]>('/masters/items')
  const { me, isOwner } = useAuth()
  const canCreate = isOwner || me?.role === 'manager'
  const [creating, setCreating] = useState(false)
  const rows = q.data ?? []
  const list = useClientList(rows, {
    loading: q.loading && !q.data,
    search: (i) => [i.name, i.brand, i.grade, i.hsn],
    filters: { kind: (i, v) => i.kind === v, commodity: (i, v) => i.commodity === v },
    tabKeys: ['kind'],
    sort: { name: (i) => i.name, pack: (i) => Number(i.pack_kg ?? 0) },
    defaultSort: 'name', reload: q.reload,
  })
  const commodities = [...new Set(rows.map((i) => i.commodity as string))].sort()
  const columns: Column<any>[] = [
    { key: 'name', label: 'Item', sortKey: 'name', render: (i) => <StackedCell primary={i.name} secondary={[i.grade, i.brand].filter(Boolean).join(' · ') || undefined} /> },
    { key: 'kind', label: 'Kind', render: (i) => KIND[i.kind] ?? i.kind },
    { key: 'commodity', label: 'Commodity', render: (i) => i.commodity },
    { key: 'pack', label: 'Bag size', sortKey: 'pack', align: 'right', render: (i) => (i.pack_kg ? `${num(i.pack_kg)} kg` : 'Loose') },
    { key: 'unit', label: 'Unit', render: (i) => i.unit },
    { key: 'hsn', label: 'HSN', render: (i) => i.hsn ?? '—' },
    { key: 'gst', label: 'GST', align: 'right', render: (i) => `${Number(i.gst_rate)}%` },
    { key: 'reorder', label: 'Reorder at', align: 'right', render: (i) => (i.reorder_bags ? `${num(i.reorder_bags)} bags` : '—') },
  ]
  return (
    <Page>
      <PageHeader title="Items" sub="Stock items with the same names as Tally, so imports and exports line up." ask="Which items are below reorder level?"
        actions={canCreate && <Button onClick={() => setCreating(true)}><Plus className="h-4 w-4" />New item</Button>} />
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Items" value={q.data ? String(rows.length) : undefined} icon={Package} />
        {(['raw', 'finished', 'byproduct'] as const).map((k) => <Stat key={k} label={KIND[k]} value={q.data ? String(rows.filter((i) => i.kind === k).length) : undefined} icon={Layers} />)}
      </div>
      {creating && <NewItem onClose={() => setCreating(false)} onSaved={() => { setCreating(false); q.reload() }} />}
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <div>
          <ListTabs ariaLabel="Item kind" value={list.filters.kind ?? ''} onValueChange={(v) => list.setFilter('kind', v)}
            tabs={[{ value: '', label: 'All', count: q.data ? list.beforeTabs.length : undefined },
              ...Object.entries(KIND).filter(([v]) => rows.some((i) => i.kind === v)).map(([v, l]) => ({ value: v, label: l, count: list.beforeTabs.filter((i) => i.kind === v).length }))]} />
          <ListShell list={list} columns={columns} itemLabel="items" searchPlaceholder="Search item, brand, grade or HSN"
            filters={<FilterSelect icon={Layers} value={list.filters.commodity ?? ''} onChange={(v) => list.setFilter('commodity', v)} allLabel="All commodities" options={commodities.map((c) => ({ value: c, label: c }))} />}
            rowHref={(i) => `/inventory/items/${i.id}`} empty="No items yet" />
        </div>
      )}
    </Page>
  )
}
