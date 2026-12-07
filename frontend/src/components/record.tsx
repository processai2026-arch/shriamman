import type { ReactNode } from 'react'
import { useSearchParams } from 'react-router-dom'
import { History, Monitor, Sparkles, Bot, Upload, Cog } from 'lucide-react'
import { useApi } from '@/lib/useApi'
import { dateTime, words } from '@/lib/format'
import { Section } from '@/components/page'
import { DetailTabs, type DetailTab } from '@/components/shared/DetailTabs'
import { SectionLoader } from '@/components/ui/loader'

/*
 * The sub-tabs of a record page, Diamond Fencing style. The open tab is kept in the address
 * (?tab=…), so Back, a refresh or a shared link land on the same tab.
 */
export function useTab<T extends string>(fallback: T, allowed: readonly T[]): [T, (t: T) => void] {
  const [sp, setSp] = useSearchParams()
  const raw = sp.get('tab') as T | null
  const tab = raw && allowed.includes(raw) ? raw : fallback
  const set = (t: T) => setSp((p) => { const n = new URLSearchParams(p); if (t === fallback) n.delete('tab'); else n.set('tab', t); return n }, { replace: true })
  return [tab, set]
}

export function RecordTabs<T extends string>({ tabs, value, onChange, children }: { tabs: (DetailTab & { value: T; hidden?: boolean })[]; value: T; onChange: (t: T) => void; children: ReactNode }) {
  return (
    <div className="space-y-4">
      <DetailTabs value={value} onValueChange={(v) => onChange(v as T)} tabs={tabs.filter((t) => !t.hidden)} />
      <div className="space-y-5">{children}</div>
    </div>
  )
}

const VIA: Record<string, { icon: any; label: string }> = {
  screen: { icon: Monitor, label: 'On screen' }, agent: { icon: Sparkles, label: 'Kynetropo Agent' }, auto: { icon: Bot, label: 'Automatic' },
  import: { icon: Upload, label: 'Import' }, system: { icon: Cog, label: 'System' },
}

/** Who did what to this record and when (the audit log), plus any rows the page adds. */
export function ActivityTab({ entity, id, extra = [] }: { entity: string; id: string | number; extra?: { at: string; title: string; by?: string }[] }) {
  const q = useApi<any[]>(`/audit/${entity}/${id}`)
  if (q.loading && !q.data) return <SectionLoader label="Loading activity" />
  const rows = [
    ...(q.data ?? []).map((a) => ({ at: a.at as string, title: `${words(a.action).replace(/^./, (c) => c.toUpperCase())}${a.note ? ` · ${a.note}` : ''}`, by: a.user_name ?? undefined, via: a.via as string })),
    ...extra.map((e) => ({ ...e, via: 'screen' })),
  ].sort((a, b) => (a.at < b.at ? 1 : -1))
  return (
    <Section title="Activity" flush>
      {q.error && <p className="px-4 py-3 text-sm text-muted-foreground">{q.error}</p>}
      {!rows.length ? <p className="px-4 py-8 text-center text-sm text-muted-foreground">Nothing recorded yet.</p> : (
        <ol className="divide-y">
          {rows.map((r, i) => {
            const v = VIA[r.via] ?? VIA.screen
            return (
              <li key={i} className="flex items-start gap-3 px-4 py-3">
                <span className="mt-0.5 grid h-8 w-8 shrink-0 place-items-center rounded-full bg-primary/10 text-primary"><History className="h-4 w-4" /></span>
                <span className="min-w-0 flex-1">
                  <span className="block text-sm font-medium">{r.title}</span>
                  <span className="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground">
                    <span>{dateTime(r.at)}</span>{r.by && <span>· {r.by}</span>}<span className="inline-flex items-center gap-1">· <v.icon className="h-3 w-3" />{v.label}</span>
                  </span>
                </span>
              </li>
            )
          })}
        </ol>
      )}
    </Section>
  )
}
