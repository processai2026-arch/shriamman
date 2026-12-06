import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { Page, PageHeader, Section, Loadable } from '@/components/page'
import { Input } from '@/components/ui/input'
import { Button } from '@/components/ui/button'
import { BusyLabel } from '@/components/ui/loader'

function RuleRow({ r, canEdit, onSaved }: { r: any; canEdit: boolean; onSaved: () => void }) {
  const parsed = (() => { try { return JSON.parse(r.value) } catch { return r.value } })()
  const [v, setV] = useState(typeof parsed === 'object' ? JSON.stringify(parsed) : String(parsed))
  const [busy, setBusy] = useState(false)
  const dirty = v !== (typeof parsed === 'object' ? JSON.stringify(parsed) : String(parsed))
  const save = async () => {
    setBusy(true)
    let value: unknown = v
    if (v === 'true' || v === 'false') value = v === 'true'
    else if (v.trim() !== '' && !isNaN(Number(v))) value = Number(v)
    try { await api(`/rules/${r.key}`, { method: 'PUT', body: { value } }); toast.success('Saved'); onSaved() } catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <div className="flex flex-wrap items-center gap-3 border-b px-4 py-3 last:border-b-0">
      <div className="min-w-0 flex-1"><div className="text-sm font-medium">{r.label}</div><div className="text-[11px] text-muted-foreground">{r.key}</div></div>
      {typeof parsed === 'boolean' ? (
        <select disabled={!canEdit} className="h-9 rounded-md border bg-field px-2 text-sm" value={v} onChange={(e) => setV(e.target.value)}><option value="true">Yes</option><option value="false">No</option></select>
      ) : <Input disabled={!canEdit} className="h-9 w-40" value={v} onChange={(e) => setV(e.target.value)} />}
      {dirty && <Button size="sm" className="h-9" onClick={save} disabled={busy}><BusyLabel busy={busy}>Save</BusyLabel></Button>}
    </div>
  )
}

export default function Rules() {
  const q = useApi<any[]>('/rules')
  const { isOwner } = useAuth()
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => (
      <Page className="max-w-4xl">
        <PageHeader title="Rules & tolerances" sub="These decide what Kynetropo Agent accepts by itself and what it brings to you. Every change is logged." />
        <Section flush>{q.data!.map((r) => <RuleRow key={r.key} r={r} canEdit={isOwner} onSaved={q.reload} />)}</Section>
      </Page>
    )}</Loadable>
  )
}
