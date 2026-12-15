import { useState } from 'react'
import { toast } from 'sonner'
import { ArrowDown, ArrowUp, KeyRound, X, Plus } from 'lucide-react'
import { api } from '@/lib/api'
import { num } from '@/lib/format'
import { Section, Pill, Table, td, tdNum, Choice } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { BusyLabel } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { cn } from '@/lib/utils'

const ids = (v: string | number[]) => (Array.isArray(v) ? v : String(v).replace(/[{}]/g, '').split(',').filter(Boolean).map(Number))
const TASK_HINT: Record<string, string> = {
  agent_chat: 'Chat and actions in the AI panel', voice_thinker: 'Complex reasoning and advanced actions escalated from Live Talk',
  extract_entities: 'Pull party, qty, rate from a voice note or message', ocr_document: 'Read bills, slips, RC, photos',
  voice_transcribe: 'Voice notes to text', digest: 'Morning checklist and evening report', bank_categorise: 'Match bank statement lines', compact: 'Summarise long chats to save context',
}
const PRICE_FIELDS = { in_usd: 'Text input', out_usd: 'Text output', audio_in_usd: 'Audio input', audio_out_usd: 'Audio output' }
type PriceKey = keyof typeof PRICE_FIELDS
const priceKeys = Object.keys(PRICE_FIELDS) as PriceKey[]

function RouteRow({ r, models, onSaved }: { r: any; models: any[]; onSaved: () => void }) {
  const [chain, setChain] = useState<number[]>(ids(r.model_ids))
  const [busy, setBusy] = useState(false)
  const dirty = chain.join(',') !== ids(r.model_ids).join(',')
  const byId = Object.fromEntries(models.map((m) => [m.id, m]))
  const move = (i: number, d: number) => setChain((c) => { const n = [...c]; const j = i + d; if (j < 0 || j >= n.length) return c; [n[i], n[j]] = [n[j], n[i]]; return n })
  const save = async () => {
    setBusy(true)
    try { await api(`/ai/routes/${r.task}`, { method: 'PUT', body: { model_ids: chain } }); toast.success('Routing saved'); onSaved() } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <div className="border-b px-4 py-3 last:border-b-0">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div><div className="text-sm font-semibold">{r.label ?? r.task}</div><div className="text-xs text-muted-foreground">{TASK_HINT[r.task] ?? r.task} · {r.mode} mode</div></div>
        {dirty && <Button size="sm" className="h-8" onClick={save} disabled={busy}><BusyLabel busy={busy}>Save</BusyLabel></Button>}
      </div>
      <ol className="mt-2 flex flex-wrap items-center gap-1.5">
        {chain.map((mid, i) => (
          <li key={`${mid}-${i}`} className="flex items-center gap-1">
            {i > 0 && <span className="text-xs text-muted-foreground">then</span>}
            <span className="inline-flex items-center gap-1 rounded-lg border bg-card py-1 pl-2 pr-1 text-xs">
              <span className="font-medium">{byId[mid]?.label ?? `#${mid}`}</span>
              {byId[mid]?.is_free_tier && <span className="rounded bg-success/10 px-1 text-[10px] text-success">free</span>}
              <button className="rounded p-0.5 hover:bg-muted" onClick={() => move(i, -1)} title="Earlier"><ArrowUp className="h-3 w-3" /></button>
              <button className="rounded p-0.5 hover:bg-muted" onClick={() => move(i, 1)} title="Later"><ArrowDown className="h-3 w-3" /></button>
              <button className="rounded p-0.5 hover:bg-muted" onClick={() => setChain((c) => c.filter((_, j) => j !== i))} title="Remove"><X className="h-3 w-3" /></button>
            </span>
          </li>
        ))}
        <li>
          <Choice className="h-8 w-40 text-xs" value="" placeholder="+ add model" onChange={(v) => v && setChain((c) => [...c, Number(v)])} options={models.filter((m) => m.is_active && !chain.includes(m.id)).map((m) => ({ value: m.id, label: m.label }))} />
        </li>
      </ol>
    </div>
  )
}

/** The full routing and model tables: kept for Kynetropo support, folded away under Advanced on the AI page. */
export function AiAdvanced({ d, reload }: { d: any; reload: () => void }) {
  const [keysFor, setKeysFor] = useState<any | null>(null)
  const [keys, setKeys] = useState<string[]>([''])
  const [addModel, setAddModel] = useState(false)
  const [pricesFor, setPricesFor] = useState<{ id: number; label: string } | null>(null)
  const [prices, setPrices] = useState<Partial<Record<PriceKey, string>>>({})
  const [m, setM] = useState<Record<string, any>>({ provider: 'gemini', context_tokens: '1000000' })
  const [busy, setBusy] = useState(false)
  const saveKeys = async () => {
    setBusy(true)
    try { const r = await api<any>(`/ai/providers/${keysFor.key}/keys`, { method: 'PUT', body: { keys: keys.filter((k) => k.trim()) } }); toast.success(`${r.keys} key(s) saved, encrypted`); setKeysFor(null); setKeys(['']); reload() }
    catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  const saveModel = async () => {
    setBusy(true)
    try { await api('/ai/models', { body: { ...m, context_tokens: Number(m.context_tokens), in_usd: Number(m.in_usd || 0), out_usd: Number(m.out_usd || 0), cache_read_usd: Number(m.cache_read_usd || 0) } }); toast.success('Model added'); setAddModel(false); reload() }
    catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  const editPrices = (model: any) => {
    setPricesFor(model)
    setPrices(Object.fromEntries(priceKeys.map((key) => [key, String(model[key] ?? 0)])))
  }
  const savePrices = async () => {
    if (!pricesFor) return
    setBusy(true)
    try {
      await api(`/ai/models/${pricesFor.id}/prices`, { method: 'PUT', body: prices })
      setPricesFor(null); reload(); toast.success('Token prices saved')
    } catch (e) { toast.error((e as Error).message) } finally { setBusy(false) }
  }
  return (
        <div className="space-y-6">
          <p className="text-sm text-muted-foreground">Each task tries its models in order. A model that is rate-limited rests for a minute and the next one answers. The built-in model needs no key and always answers last.</p>
          <Section title="Routing by task" flush>{d.routes.filter((r: any) => r.task !== 'voice_live').map((r: any) => <RouteRow key={r.task} r={r} models={d.models} onSaved={reload} />)}</Section>
          <Section title="Providers and keys" flush>
            <Table head={['Provider', 'Kind', 'Keys', '']}>
              {d.providers.map((p: any) => (
                <tr key={p.key}>
                  <td className={cn(td, 'font-medium')}>{p.label}</td><td className={td}>{p.kind}</td>
                  <td className={td}>{p.kind === 'scripted' ? 'not needed' : p.keys ? `${p.keys} saved (encrypted)` : <span className="text-muted-foreground">none · uses server env if set</span>}</td>
                  <td className={cn(td, 'text-right')}>{p.kind !== 'scripted' && <Button size="sm" variant="outline" className="h-8" onClick={() => { setKeysFor(p); setKeys(['']) }}><KeyRound className="h-3.5 w-3.5" />Set keys</Button>}</td>
                </tr>
              ))}
            </Table>
          </Section>
          <Section title="Models" actions={<Button size="sm" variant="outline" className="h-8" onClick={() => setAddModel(true)}><Plus className="h-3.5 w-3.5" />Add model</Button>} flush>
            <Table head={['Model', 'Provider', 'Can do', 'Context', 'Text in $/1M', 'Text out $/1M', 'Cache read $/1M', 'Audio in $/1M', 'Audio out $/1M', '']}>
              {d.models.map((x: any) => (
                <tr key={x.id}>
                  <td className={td}><div className="font-medium">{x.label}</div><div className="text-xs text-muted-foreground">{x.model_id}</div></td>
                  <td className={td}>{x.provider}</td>
                  <td className={cn(td, 'text-xs')}>{[x.vision && 'photos', x.audio && 'voice', x.tools && 'tools', x.cache && 'cache'].filter(Boolean).join(' · ')}</td>
                  <td className={tdNum}>{num(x.context_tokens / 1000)}k</td><td className={tdNum}>{Number(x.in_usd)}</td><td className={tdNum}>{Number(x.out_usd)}</td><td className={tdNum}>{Number(x.cache_read_usd)}</td>
                  <td className={tdNum}>{x.audio ? Number(x.audio_in_usd) : '—'}</td><td className={tdNum}>{x.audio ? Number(x.audio_out_usd) : '—'}</td>
                  <td className={td}><div className="flex items-center gap-2">
                    {x.is_free_tier && <Pill s="ok" label="free tier" />}
                    {x.audio && d.providers.some((p: any) => p.key === x.provider && p.kind === 'gemini') && <Button size="sm" variant="outline" onClick={() => editPrices(x)}>Edit prices</Button>}
                  </div></td>
                </tr>
              ))}
            </Table>
          </Section>
          {d.calls_today.length > 0 && (
            <Section title="Today" flush>
              <Table head={['Model', 'Calls', 'Failed', 'Input tokens', 'Cached']}>
                {d.calls_today.map((c: any, i: number) => <tr key={i}><td className={td}>{c.label ?? 'Unknown'}</td><td className={tdNum}>{c.calls}</td><td className={tdNum}>{c.failed}</td><td className={tdNum}>{num(c.input)}</td><td className={tdNum}>{num(c.cached)}</td></tr>)}
              </Table>
            </Section>
          )}
          <Dialog open={!!pricesFor} onOpenChange={(open) => { if (!open) setPricesFor(null) }}>
            <DialogContent className="max-w-md">
              <DialogHeader><DialogTitle>Token prices for {pricesFor?.label}</DialogTitle></DialogHeader>
              <p className="text-sm text-muted-foreground">Enter provider prices in US dollars per million tokens.</p>
              <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void savePrices() }}>
                <div className="grid grid-cols-2 gap-3 text-sm">
                  {priceKeys.map((key) => <label key={key} className="space-y-1"><span>{PRICE_FIELDS[key]}</span>
                    <Input type="number" inputMode="decimal" min={0} max={999999.9999} step={0.0001} required value={prices[key] ?? ''}
                      onChange={(e) => setPrices((current) => ({ ...current, [key]: e.target.value }))} />
                  </label>)}
                </div>
                <DialogFooter><Button type="button" variant="outline" onClick={() => setPricesFor(null)}>Cancel</Button><Button type="submit" disabled={busy}><BusyLabel busy={busy}>Save prices</BusyLabel></Button></DialogFooter>
              </form>
            </DialogContent>
          </Dialog>
          <Dialog open={!!keysFor} onOpenChange={(o) => !o && setKeysFor(null)}>
            <DialogContent className="max-w-md">
              <DialogHeader><DialogTitle>{keysFor?.label} keys</DialogTitle></DialogHeader>
              <p className="text-sm text-muted-foreground">Keys are encrypted on the server and never shown again. Add several free keys: when one hits its limit the next is used. Saving replaces the saved keys.</p>
              <div className="space-y-2">
                {keys.map((k, i) => <Input key={i} type="password" autoComplete="off" placeholder={`Key ${i + 1}`} value={k} onChange={(e) => setKeys((ks) => ks.map((x, j) => (j === i ? e.target.value : x)))} />)}
                <Button variant="ghost" size="sm" onClick={() => setKeys((ks) => [...ks, ''])}><Plus className="h-3.5 w-3.5" />Another key</Button>
              </div>
              <DialogFooter><Button variant="outline" onClick={() => setKeysFor(null)}>Cancel</Button><Button onClick={saveKeys} disabled={busy}><BusyLabel busy={busy}>Save keys</BusyLabel></Button></DialogFooter>
            </DialogContent>
          </Dialog>
          <Dialog open={addModel} onOpenChange={setAddModel}>
            <DialogContent className="max-w-md">
              <DialogHeader><DialogTitle>Add a model</DialogTitle></DialogHeader>
              <div className="grid grid-cols-2 gap-3 text-sm">
                <label className="col-span-2 space-y-1"><span className="text-xs text-muted-foreground">Provider</span>
                  <Choice value={m.provider} onChange={(v) => setM({ ...m, provider: v })} options={d.providers.filter((p: any) => p.kind !== 'scripted').map((p: any) => ({ value: p.key, label: p.label }))} /></label>
                <label className="space-y-1"><span className="text-xs text-muted-foreground">Model id</span><Input value={m.model_id ?? ''} onChange={(e) => setM({ ...m, model_id: e.target.value })} /></label>
                <label className="space-y-1"><span className="text-xs text-muted-foreground">Name shown</span><Input value={m.label ?? ''} onChange={(e) => setM({ ...m, label: e.target.value })} /></label>
                <label className="space-y-1"><span className="text-xs text-muted-foreground">Input $ / 1M</span><Input inputMode="decimal" value={m.in_usd ?? ''} onChange={(e) => setM({ ...m, in_usd: e.target.value })} /></label>
                <label className="space-y-1"><span className="text-xs text-muted-foreground">Output $ / 1M</span><Input inputMode="decimal" value={m.out_usd ?? ''} onChange={(e) => setM({ ...m, out_usd: e.target.value })} /></label>
                <label className="space-y-1"><span className="text-xs text-muted-foreground">Cache read $ / 1M</span><Input inputMode="decimal" value={m.cache_read_usd ?? ''} onChange={(e) => setM({ ...m, cache_read_usd: e.target.value })} /></label>
                <label className="space-y-1"><span className="text-xs text-muted-foreground">Context tokens</span><Input inputMode="numeric" value={m.context_tokens} onChange={(e) => setM({ ...m, context_tokens: e.target.value })} /></label>
                <div className="col-span-2 flex flex-wrap gap-3 text-xs">{['vision', 'audio', 'cache'].map((k) => <label key={k} className="flex items-center gap-1.5"><input type="checkbox" checked={!!m[k]} onChange={(e) => setM({ ...m, [k]: e.target.checked })} />{k === 'vision' ? 'Reads photos' : k === 'audio' ? 'Hears voice' : 'Prompt caching'}</label>)}</div>
              </div>
              <DialogFooter><Button variant="outline" onClick={() => setAddModel(false)}>Cancel</Button><Button onClick={saveModel} disabled={busy || !m.model_id || !m.label}><BusyLabel busy={busy}>Add</BusyLabel></Button></DialogFooter>
            </DialogContent>
          </Dialog>
        </div>
  )
}
