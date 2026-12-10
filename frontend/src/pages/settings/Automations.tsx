import { Navigate } from 'react-router-dom'
import { useAuth } from '@/contexts/Auth'
import { useApi } from '@/lib/useApi'
import { dateTime } from '@/lib/format'
import { ErrorBox, Page, PageHeader, Section, Table, td } from '@/components/page'
import { SectionLoader } from '@/components/ui/loader'

type Automation = {
  kind: string; title: string; when: string; what: string
  last: { status: string; created_at: string; finished_at: string | null } | null
}
const statuses: Record<string, string> = { done: 'Completed', failed: 'Failed', running: 'Running', queued: 'Waiting' }

export default function Automations() {
  const { isOwner } = useAuth()
  const jobs = useApi<{ automations: Automation[] }>(isOwner ? '/jobs' : null)
  if (!isOwner) return <Navigate to="/settings" replace />
  return (
    <Page className="max-w-5xl">
      <PageHeader back="/settings" title="Automations" />
      <Section title="Scheduled checks and reports" flush>
        {jobs.error ? <ErrorBox>{jobs.error}</ErrorBox> : jobs.loading ? <SectionLoader label="Loading automations" /> : (
          <Table head={['Automation', 'Schedule', 'Last run']}>
            {(jobs.data?.automations ?? []).map((job) => (
              <tr key={job.kind}>
                <td className={td}><div className="font-medium">{job.title}</div><div className="text-xs text-muted-foreground">{job.what}</div></td>
                <td className={td}>{job.when}</td>
                <td className={td}>{job.last ? <>{statuses[job.last.status] ?? 'Scheduled'}<div className="text-xs text-muted-foreground">{dateTime(job.last.finished_at ?? job.last.created_at)}</div></> : 'No runs yet'}</td>
              </tr>
            ))}
          </Table>
        )}
      </Section>
    </Page>
  )
}
