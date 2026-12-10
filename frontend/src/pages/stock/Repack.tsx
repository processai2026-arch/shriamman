import { useMemo, useState } from 'react'
import { PackageOpen, ArrowRight } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { num } from '@/lib/format'
import { Page, PageHeader, Section, Table, td, tdNum, Choice, ErrorBox } from '@/components/page'
import { useAuth } from '@/contexts/Auth'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'

/*
 * Repack finished dal from one bag size or brand to another (50 kg plain → 30 kg Dolphin). Books a Stock
 * Journal in the FG store at the same cost; anything that does not fill a whole bag stays loose.
 */
export default function Repack() {
  const items = useApi<any[]>('/masters/items')
  const stock = useApi<any>('/stock')
  const { me, isOwner } = useAuth()
  const allowed = isOwner || ['manager', 'mill', 'store'].includes(me?.role ?? '')
  const [from, setFrom] = useState(''), [to, setTo] = useState(''), [bags, setBags] = useState('')
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState<{ to_bags: number; packed_kg: number; loose_kg: number; loose_item: string | null } | null>(null)
  const packed = (items.data ?? []).filter((i) => (i.kind === 'finished' || i.kind === 'byproduct') && Number(i.pack_kg) > 0)
  const onHand = useMemo(() => {
    const m: Record<string, number> = {}
    for (const r of stock.data?.rows ?? []) if (r.state === 'finished' && r.godown === 'FG store') m[r.id] = (m[r.id] ?? 0) + Number(r.bags)
    return m
  }, [stock.data])
  const src = packed.find((i) => String(i.id) === from), dst = packed.find((i) => String(i.id) === to)
  const grams = src && Number(bags) > 0 ? Math.round(Number(bags) * Number(src.pack_kg) * 1000) : 0
  const packGrams = dst ? Math.round(Number(dst.pack_kg) * 1000) : 0
  const outBags = packGrams ? Math.floor(grams / packGrams) : 0
  const loose = packGrams ? (grams % packGrams) / 1000 : 0
  const tooMany = src && Number(bags) > (onHand[src.id] ?? 0)
  const save = async () => {
    setBusy(true)
    try {
      const r = await api<any>('/stock/repack', { body: { from_item_id: Number(from), from_bags: Number(bags), to_item_id: Number(to) } })
      setDone(r); toast.success(`Repacked into ${r.to_bags} bags`); setBags(''); stock.reload()
    } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  const opts = (list: any[]) => list.map((i) => ({ value: String(i.id), label: i.name, hint: `${num(onHand[i.id] ?? 0, 1)} bags in FG store` }))
  return (
    <Page>
      <PageHeader title="Repack" sub="Move finished dal from one bag size or brand to another. Cost carries over; the Day Book gets a Stock Journal." ask="Which brands are running low and should we repack?" />
      {items.error ? <ErrorBox>{items.error}</ErrorBox> : (
        <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
          <Section title="Repack bags">
            <div className="space-y-4">
              <div className="space-y-1.5"><Label>From item</Label><Choice value={from} onChange={(v) => { setFrom(v); setDone(null) }} options={opts(packed)} placeholder="Choose the bags to open" /></div>
              <div className="space-y-1.5"><Label>Bags to open</Label><Input inputMode="decimal" value={bags} onChange={(e) => { setBags(e.target.value); setDone(null) }} placeholder="100" />
                {tooMany && <p className="text-xs text-destructive">Only {num(onHand[src.id] ?? 0, 1)} bags in the FG store.</p>}</div>
              <div className="space-y-1.5"><Label>Into item</Label><Choice value={to} onChange={(v) => { setTo(v); setDone(null) }} options={opts(packed.filter((i) => String(i.id) !== from))} placeholder="Choose the new bag" /></div>
              {src && dst && grams > 0 && (
                <div className="flex flex-wrap items-center gap-2 rounded-lg border bg-muted/40 px-3 py-2.5 text-sm">
                  <span className="font-medium">{num(bags)} × {num(src.pack_kg)} kg</span><ArrowRight className="h-4 w-4 text-muted-foreground" />
                  <span className="font-medium">{num(outBags)} × {num(dst.pack_kg)} kg ({num(outBags * packGrams / 1000, 3)} kg packed)</span>
                  {loose > 0 && <span className="text-muted-foreground">+ {num(loose, 3)} kg loose stock</span>}
                </div>
              )}
              {done && <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
                <p>Stock Journal posted</p>
                <p>{done.to_bags} bags of {dst?.name} · {num(done.packed_kg, 3)} kg packed</p>
                {done.loose_kg > 0 && <p>{num(done.loose_kg, 3)} kg loose · {done.loose_item}</p>}
              </div>}
              <Button onClick={save} disabled={!allowed || busy || !src || !dst || from === to || !(Number(bags) >= 0.01) || !!tooMany}>
                <PackageOpen className="h-4 w-4" /><BusyLabel busy={busy}>Repack</BusyLabel>
              </Button>
              {!allowed && <p className="text-xs text-muted-foreground">Manager, mill or store staff repack bags.</p>}
            </div>
          </Section>
          <Section title="Packed stock in FG store" flush>
            <Table head={['Item', 'Bag', 'Bags', 'Kg']} empty={!stock.loading && !packed.some((i) => onHand[i.id])}>
              {packed.filter((i) => onHand[i.id]).map((i) => (
                <tr key={i.id} className="hover:bg-muted/30"><td className={td}>{i.name}</td><td className={tdNum}>{num(i.pack_kg)} kg</td>
                  <td className={tdNum}>{num(onHand[i.id], 1)}</td><td className={tdNum}>{num(onHand[i.id] * Number(i.pack_kg))}</td></tr>
              ))}
            </Table>
          </Section>
        </div>
      )}
    </Page>
  )
}
