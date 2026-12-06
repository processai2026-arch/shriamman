import { useApi } from '@/lib/useApi'
import { dateTime, words } from '@/lib/format'
import { Page, PageHeader, Section, Table, td, Loadable } from '@/components/page'

export default function Audit() {
  const q = useApi<any[]>('/audit')
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => (
      <Page>
        <PageHeader title="Audit log" sub="Who did what, and whether it came from a screen, Kynetropo Agent or an automatic check." />
        <Section flush>
          <Table head={['When', 'Who', 'Via', 'Action', 'Record', 'Note']} empty={!q.data!.length}>
            {q.data!.map((a) => <tr key={a.id}><td className={td + ' whitespace-nowrap'}>{dateTime(a.at)}</td><td className={td}>{a.user_name ?? 'System'}</td><td className={td + ' capitalize'}>{a.via}</td><td className={td}>{words(a.action)}</td><td className={td}>{words(a.entity)}{a.entity_id ? ` #${a.entity_id}` : ''}</td><td className={td + ' text-muted-foreground'}>{a.note ?? ''}</td></tr>)}
          </Table>
        </Section>
      </Page>
    )}</Loadable>
  )
}
