import { Link, useSearchParams } from 'react-router-dom'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { date, inr, issue } from '@/lib/format'
import { Page, PageHeader, Section, Pill, Loadable } from '@/components/page'
import { ClaimActions } from '@/components/ClaimActions'

function NeedsYouList({ items, onDone, focus }: { items: any[]; onDone: () => void; focus: number }) {
  const { seesMoney } = useAuth()
  if (!items.length) return <p className="px-4 py-6 text-center text-sm text-muted-foreground">Nothing waiting for a decision.</p>
  const list = focus ? [...items].sort((a, b) => Number(b.exception_id === focus) - Number(a.exception_id === focus)) : items
  return (
    <ul className="divide-y">
      {list.map((it, i) => (
        <li key={it.exception_id ?? `q${i}`} className="space-y-2 px-4 py-3">
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div>
              <p className="text-xs font-semibold text-muted-foreground">{issue(it.kind)}{it.ref_no ? ` · Ref ${it.ref_no}` : ''}</p>
              <p className="text-sm">{it.text} {it.load_id && <Link to={`/purchase/lorries/${it.load_id}?tab=decisions`} className="text-xs text-primary hover:underline">Open lorry</Link>}</p>
              {it.follow_up_on && <p className="text-sm">Follow up on {date(it.follow_up_on)}{it.follow_up_note && ` · ${it.follow_up_note}`}</p>}
            </div>
            <div className="flex items-center gap-2">
              {Number(it.amount) > 0 && <span className="text-sm font-semibold tabular-nums">{inr(it.amount, 2)}</span>}
              {['yes', 'no', 'alter'].includes(it.status) && <Pill s={it.status} label={it.status === 'yes' ? 'Recover' : it.status === 'no' ? 'Let go' : 'Altered'} />}
            </div>
          </div>
          {seesMoney && it.exception_id ? <ClaimActions id={it.exception_id} status={it.status ?? 'open'} amount={it.amount}
            canLetter={!!it.load_id} initialHistory={it.exception_id === focus} followUp={it.follow_up_on} followUpNote={it.follow_up_note} onChange={onDone} /> : null}
        </li>
      ))}
    </ul>
  )
}

export default function NeedsYou() {
  const [params] = useSearchParams()
  const focus = Number(params.get('claim'))
  const q = useApi<any>('/exceptions')
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => (
      <Page>
        <PageHeader title="Needs you" sub="Yes = recover from the supplier · No = let it go · Alter = change the amount (for example split 50/50)" ask="Explain what needs me today and what you suggest" />
        {q.data.waiting?.some((it: any) => it.exception_id === focus) && <Section title="Waiting for supplier" flush>
          <NeedsYouList items={q.data.waiting} onDone={q.reload} focus={focus} />
        </Section>}
        <Section title="To decide" flush><NeedsYouList items={q.data.items} onDone={q.reload} focus={focus} /></Section>
        {q.data.waiting?.length > 0 && !q.data.waiting.some((it: any) => it.exception_id === focus) && <Section title="Waiting for supplier" flush>
          <NeedsYouList items={q.data.waiting} onDone={q.reload} focus={focus} />
        </Section>}
        {q.data.decided?.length > 0 && <Section title="Decided" flush>
          <NeedsYouList items={q.data.decided} onDone={q.reload} focus={focus} />
        </Section>}
        {q.data.accepted_silently_7d > 0 && <p className="text-xs text-muted-foreground">{q.data.accepted_silently_7d} lorries passed every check this week and were accepted without asking you.</p>}
      </Page>
    )}</Loadable>
  )
}
