import { useApi } from '@/lib/useApi'
import { dateTime, inr, num, words } from '@/lib/format'
import { Page, PageHeader, Stat, Section, Table, td, tdNum, Loadable } from '@/components/page'

export default function WalletPage() {
  const w = useApi<any>('/wallet')
  const u = useApi<any>('/wallet/usage?days=30')
  return (
    <Loadable loading={(w.loading && !w.data) || (u.loading && !u.data)} error={w.error ?? u.error}>{() => (
      <Page>
        <PageHeader back="/settings/ai" title="AI wallet" sub={`Pay as you go. Each AI call costs the model's price × ₹${Number(w.data.usd_to_inr)} per $ + ${Number(w.data.margin_pct)}%. Free-tier models cost nothing. Cached context is billed at the cheaper cache rate.`} />
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
          <Stat label="Balance" value={inr(w.data.available_inr, 2)} tone={w.data.low ? 'warn' : 'good'} hint={w.data.low ? 'Low: please top up' : `Alert below ${inr(w.data.low_alert_inr)}`} />
          <Stat label="Spent, 30 days" value={inr(u.data.by_day.reduce((a: number, d: any) => a + Number(d.inr), 0), 2)} hint={`${u.data.by_day.reduce((a: number, d: any) => a + Number(d.calls), 0)} AI calls`} />
          <Stat label="Tokens served from cache" value={num(u.data.cache_saved_tokens)} hint="Billed at the cache-read rate" />
          <Stat label="Top-up" value="Manual" hint="Ask Kynetropo to credit a top-up; online payment comes next" />
        </div>
        <div className="grid gap-5 lg:grid-cols-2">
          <Section title="By task" flush>
            <Table head={['Task', 'Calls', 'Input', 'Output', 'Cost']} empty={!u.data.by_task.length}>
              {u.data.by_task.map((t: any) => <tr key={t.task}><td className={td}>{words(t.task)}</td><td className={tdNum}>{t.calls}</td><td className={tdNum}>{num(t.input)}</td><td className={tdNum}>{num(t.output)}</td><td className={tdNum}>{inr(t.inr, 2)}</td></tr>)}
            </Table>
          </Section>
          <Section title="By model" flush>
            <Table head={['Model', 'Calls', 'Failed', 'Cost']} empty={!u.data.by_model.length}>
              {u.data.by_model.map((t: any, i: number) => <tr key={i}><td className={td}>{t.label ?? '-'}</td><td className={tdNum}>{t.calls}</td><td className={tdNum}>{t.failed}</td><td className={tdNum}>{inr(t.inr, 2)}</td></tr>)}
            </Table>
          </Section>
        </div>
        <Section title="Wallet ledger" flush>
          <Table head={['When', 'Entry', 'Amount', 'Balance', 'Note']} empty={!u.data.ledger.length}>
            {u.data.ledger.map((l: any, i: number) => <tr key={i}><td className={td}>{dateTime(l.at)}</td><td className={td}>{words(l.kind)}</td><td className={tdNum}>{inr(l.amount_inr, 4)}</td><td className={tdNum}>{inr(l.balance_after, 2)}</td><td className={td}>{l.note ?? ''}</td></tr>)}
          </Table>
        </Section>
      </Page>
    )}</Loadable>
  )
}
