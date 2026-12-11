import { type FormEvent, useState } from 'react'
import { toast } from 'sonner'
import { Choice, Section, Table, td, tdNum } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import { inr } from '@/lib/format'
import { useApi } from '@/lib/useApi'

type Opening = { party_ledger_id: number; party: string; purchase_basis: number; deducted: number; note: string }
type Ledger = { id: number; name: string; group_name: string }
const empty = { party: '', basis: '', tax: '', note: '' }

export function TdsOpening({ fy, onSave }: { fy: string; onSave: () => void }) {
  const q = useApi<Opening[]>(`/reports/tds-194q/opening?fy=${encodeURIComponent(fy)}`)
  const ledgers = useApi<Ledger[]>('/masters/ledgers')
  const [draft, setDraft] = useState(empty)
  const [busy, setBusy] = useState(false)
  function select(party: string) {
    const current = q.data?.find((row) => String(row.party_ledger_id) === party)
    setDraft(current ? { party, basis: String(current.purchase_basis), tax: String(current.deducted), note: current.note } : { ...empty, party })
  }
  async function save(event: FormEvent) {
    event.preventDefault()
    setBusy(true)
    try {
      await api('/reports/tds-194q/opening', { method: 'PUT', body: { party_ledger_id: Number(draft.party), fiscal_year: fy,
        purchase_basis: Number(draft.basis), deducted: Number(draft.tax), note: draft.note } })
      toast.success('Opening figures saved')
      setDraft(empty)
      q.reload()
      onSave()
    } catch (e) { toast.error((e as Error).message) }
    finally { setBusy(false) }
  }
  return <Section title="Opening supplier figures">
    <p className="mb-3 text-sm text-muted-foreground">Enter purchases and TDS from this financial year that were recorded outside this ERP. Ledgers sharing a PAN use one opening figure.</p>
    <form onSubmit={(e) => void save(e)} className="mb-5 grid gap-3 md:grid-cols-4">
      <Choice ariaLabel="Supplier" value={draft.party} onChange={select} placeholder="Choose supplier"
        options={(ledgers.data ?? []).filter((ledger) => ledger.group_name === 'Sundry Creditors').map((ledger) => ({ value: ledger.id, label: ledger.name }))} />
      <Input aria-label="Outside purchase amount" type="number" min="0" step="0.01" required value={draft.basis} placeholder="Purchase amount"
        onChange={(e) => setDraft({ ...draft, basis: e.target.value })} />
      <Input aria-label="TDS already recorded" type="number" min="0" step="0.01" required value={draft.tax} placeholder="TDS already recorded"
        onChange={(e) => setDraft({ ...draft, tax: e.target.value })} />
      <Input aria-label="Source of opening figures" required value={draft.note} maxLength={500} placeholder="Source of figures"
        onChange={(e) => setDraft({ ...draft, note: e.target.value })} />
      <Button className="justify-self-start" disabled={busy || !draft.party || !draft.note.trim()}>Save opening figures</Button>
    </form>
    {(q.error || ledgers.error) && <p className="text-sm text-destructive">{q.error ?? ledgers.error}</p>}
    <Table head={['Supplier', 'Purchase amount', 'TDS recorded', 'Source']} empty={!q.data?.length}>
      {q.data?.map((row) => <tr key={row.party_ledger_id}><td className={td}>{row.party}</td>
        <td className={tdNum}>{inr(row.purchase_basis, 2)}</td><td className={tdNum}>{inr(row.deducted, 2)}</td><td className={td}>{row.note}</td></tr>)}
    </Table>
  </Section>
}
