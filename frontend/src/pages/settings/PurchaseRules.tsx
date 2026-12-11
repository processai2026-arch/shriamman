import { useState } from 'react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { Button } from '@/components/ui/button'
import { Textarea } from '@/components/ui/textarea'
import { Choice, Loadable, Page, PageHeader, Section, Table, td } from '@/components/page'

const stages = { order: 'Order and vendor', arrival: 'Arrival', evidence: 'Lorry evidence and claims', payment: 'Payment', planning: 'Material plan', reporting: 'Reports' }
const categories = { approval: 'Approval', question: 'Question', task: 'Task' }
type Rule = { id: number; stage: keyof typeof stages; category: keyof typeof categories; instruction: string; enabled: boolean }
const initial: Omit<Rule, 'id'> = { stage: 'order', category: 'question', instruction: '', enabled: true }
const endpoint = '/agent/purchase-rules'

export default function PurchaseRules() {
  const q = useApi<Rule[]>(endpoint)
  const [id, setId] = useState<number | null>(null)
  const [draft, setDraft] = useState(initial)
  const [busy, setBusy] = useState(false)
  const clear = () => { setId(null); setDraft(initial) }
  const save = async (event: React.FormEvent) => {
    event.preventDefault()
    setBusy(true)
    try {
      await api(id === null ? endpoint : `${endpoint}/${id}`, { method: id === null ? 'POST' : 'PUT', body: draft })
      toast.success('Purchase rule saved')
      clear()
      q.reload()
    } catch (e) { toast.error((e as Error).message) }
    finally { setBusy(false) }
  }
  return <Loadable loading={q.loading && !q.data} error={q.error}>{() => <Page className="max-w-5xl">
    <PageHeader title="Agent purchase rules" back="/settings/rules" sub="Set what the Agent should ask, propose or bring to you at each purchase step." />
    <Section title={id === null ? 'New rule' : 'Edit rule'}>
      <form className="space-y-3" onSubmit={(e) => void save(e)}>
        <div className="grid gap-2 sm:grid-cols-2">
          <div className="space-y-1 text-sm"><span>Purchase step</span>
            <Choice value={draft.stage} onChange={(stage) => setDraft({ ...draft, stage: stage as Rule['stage'] })}
              options={Object.entries(stages).map(([value, label]) => ({ value, label }))} />
          </div>
          <div className="space-y-1 text-sm"><span>Rule type</span>
            <Choice value={draft.category} onChange={(category) => setDraft({ ...draft, category: category as Rule['category'] })}
              options={Object.entries(categories).map(([value, label]) => ({ value, label }))} />
          </div>
        </div>
        <label className="block space-y-1 text-sm"><span>Instruction</span>
          <Textarea maxLength={650} required value={draft.instruction} onChange={(e) => setDraft({ ...draft, instruction: e.target.value })} />
        </label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={draft.enabled}
          onChange={(e) => setDraft({ ...draft, enabled: e.target.checked })} />Active</label>
        <div className="flex gap-2">
          <Button disabled={busy || !draft.instruction.trim()}>Save rule</Button>
          {id !== null && <Button type="button" variant="outline" onClick={clear}>Cancel edit</Button>}
        </div>
      </form>
    </Section>
    <Section title="Saved rules" flush>
      <Table head={['Step', 'Type', 'Instruction', 'Status', '']} empty={!q.data?.length}>
        {q.data?.map((rule) => <tr key={rule.id}>
          <td className={td}>{stages[rule.stage]}</td><td className={td}>{categories[rule.category]}</td>
          <td className={td}>{rule.instruction}</td><td className={td}>{rule.enabled ? 'Active' : 'Off'}</td>
          <td className={td}><Button variant="ghost" size="sm" onClick={() => { setId(rule.id); setDraft(rule) }}>Edit</Button></td>
        </tr>)}
      </Table>
    </Section>
  </Page>}</Loadable>
}
