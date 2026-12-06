import { Link } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { inr, issue } from '@/lib/format'
import { Page, PageHeader, Section, Loadable } from '@/components/page'
import { DecideButtons } from '@/components/agent/Cards'

export function NeedsYouList({ items, onDone, limit }: { items: any[]; onDone?: () => void; limit?: number }) {
  const act = {
    execute: async () => {}, ask: () => {},
    decide: async (id: number, decision: 'yes' | 'no' | 'alter', amount?: number) => {
      try { await api(`/exceptions/${id}/decide`, { body: { decision, alter: decision === 'alter' ? { amount } : null } }); toast.success('Saved'); setTimeout(() => onDone?.(), 900) }
      catch (e: any) { toast.error(e.message); throw e }
    },
  }
  const list = limit ? items.slice(0, limit) : items
  if (!list.length) return <p className="px-4 py-6 text-center text-sm text-muted-foreground">Nothing waiting for you. Every check passed.</p>
  return (
    <ul className="divide-y">
      {list.map((it, i) => (
        <li key={it.exception_id ?? `q${i}`} className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
          <span className="min-w-[12rem] flex-1">
            <span className="block text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">{issue(it.kind)}{it.ref_no ? ` · Ref ${it.ref_no}` : ''}</span>
            <span className="text-sm">{it.text}</span>
            {it.load_id ? <Link to={`/purchase/lorries/${it.load_id}`} className="ml-1 text-xs text-primary hover:underline">open</Link> : null}
          </span>
          {it.amount ? <span className="text-sm font-semibold tabular-nums">{inr(it.amount)}</span> : null}
          {it.exception_id ? <DecideButtons id={it.exception_id} amount={it.amount} act={act} /> : null}
        </li>
      ))}
    </ul>
  )
}

export default function NeedsYou() {
  const q = useApi<any>('/exceptions')
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => (
      <Page>
        <PageHeader title="Needs you" sub="Yes = recover from the supplier · No = let it go · Alter = change the amount (for example split 50/50)" ask="Explain what needs me today and what you suggest" />
        <Section flush><NeedsYouList items={q.data.items} onDone={q.reload} /></Section>
        {q.data.accepted_silently_7d > 0 && <p className="text-xs text-muted-foreground">{q.data.accepted_silently_7d} lorries passed every check this week and were accepted without asking you.</p>}
      </Page>
    )}</Loadable>
  )
}
