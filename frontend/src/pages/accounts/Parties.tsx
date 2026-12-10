import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Plus, MapPin, Users, IndianRupee, BadgeCheck } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { drCr, inr } from '@/lib/format'
import { Page, PageHeader, ErrorBox, Stat } from '@/components/page'
import { useAuth } from '@/contexts/Auth'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { StackedCell } from '@/components/shared/StackedCell'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { useClientList } from '@/hooks/useClientList'
import { Button } from '@/components/ui/button'
import { NewLedger } from './Ledgers'

/*
 * Suppliers (Sundry Creditors) or customers (Sundry Debtors): the party master for the module, with
 * place, GSTIN, phone and the running balance. Opening a party shows its ledger statement.
 */

const KIND = {
  suppliers: { group: 'Sundry Creditors', title: 'Suppliers', one: 'supplier', sub: 'Urad sellers and brokers, named “Place - Party” as in Tally. A credit balance is what the mill owes.',
    ask: 'Which suppliers do we owe the most, and which have quiet deals?', owe: 'We owe them' },
  customers: { group: 'Sundry Debtors', title: 'Customers', one: 'customer', sub: 'Dal buyers, named “Place - Party” as in Tally. A debit balance is what the buyer owes the mill.',
    ask: 'Which customers owe us the most and how old are their bills?', owe: 'They owe us' },
} as const

export default function Parties({ kind }: { kind: keyof typeof KIND }) {
  const k = KIND[kind]
  const customers = kind === 'customers'
  const q = useApi<any[]>(customers ? '/sales/customers' : `/masters/ledgers?group=${encodeURIComponent(k.group)}`)
  const nav = useNavigate()
  const { seesMoney } = useAuth()
  const [creating, setCreating] = useState(false)
  const rows = q.data ?? []
  const list = useClientList(rows, {
    loading: q.loading && !q.data,
    search: (l) => [l.name, l.gstin, l.phone, l.place],
    filters: { place: (l, v) => (l.place ?? '') === v, gst: (l, v) => (v === 'yes' ? !!l.gstin : !l.gstin) },
    sort: { name: (l) => l.name, balance: (l) => Math.abs(Number(l.balance ?? 0)) },
    defaultSort: 'name', reload: q.reload,
  })
  const places = [...new Set(rows.map((l) => l.place).filter(Boolean) as string[])].sort()
  const balance = rows.reduce((s, l) => s + Number(l.balance ?? 0), 0)
  const columns: Column<any>[] = [
    { key: 'name', label: k.title.slice(0, -1), sortKey: 'name', render: (l) => <StackedCell primary={l.party_name ?? l.name} secondary={l.place ?? undefined} /> },
    { key: 'gstin', label: 'GSTIN', render: (l) => (l.gstin ? <span className="font-mono text-xs">{l.gstin}</span> : <span className="text-muted-foreground">Unregistered</span>) },
    { key: 'phone', label: 'Phone', render: (l) => l.phone ?? '—' },
    ...(customers ? [
      { key: 'credit_days', label: 'Credit days', render: (l) => l.credit_days ?? '—',
        edit: { field: 'credit_days', value: (l) => l.credit_days, type: 'number' } },
      { key: 'credit_status', label: 'Credit status', render: (l) => {
        const warnings = [l.over_credit_limit && 'Over credit limit', l.overdue && 'Payment overdue'].filter(Boolean)
        return warnings.length ? <span className="font-medium text-amber-700">{warnings.join(' · ')}</span>
          : l.over_credit_limit === null ? 'Limit not set' : 'Within limit'
      } },
    ] as Column<any>[] : []),
    ...(customers && seesMoney ? [{ key: 'credit_limit', label: 'Credit limit', align: 'right', render: (l) => inr(l.credit_limit, 2),
      edit: { field: 'credit_limit', value: (l) => l.credit_limit, type: 'number' } } as Column<any>] : []),
    ...(kind === 'suppliers' ? [{ key: 'broker', label: 'Type', render: (l: any) => (l.is_broker ? 'Broker' : 'Seller') } as Column<any>] : []),
    ...(seesMoney ? [{ key: 'balance', label: 'Balance', sortKey: 'balance', align: 'right', render: (l: any) => <span className="font-medium">{drCr(l.balance)}</span> } as Column<any>] : []),
  ]
  return (
    <Page>
      <PageHeader title={k.title} sub={seesMoney ? k.sub : undefined} ask={seesMoney ? k.ask : undefined}
        actions={seesMoney && <Button onClick={() => setCreating(true)}><Plus className="h-4 w-4" />New {k.one}</Button>} />
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-3">
        <Stat label={k.title} value={q.data ? String(rows.length) : undefined} icon={Users} />
        <Stat label="With GSTIN" value={q.data ? String(rows.filter((l) => l.gstin).length) : undefined} icon={BadgeCheck} />
        {seesMoney && <Stat label={k.owe} value={q.data ? inr(Math.abs(balance)) : undefined} icon={IndianRupee} tone="warn" />}
      </div>
      {creating && <NewLedger group={k.group} onClose={() => setCreating(false)} onSaved={(id) => { setCreating(false); q.reload(); nav(`/ledgers/${id}`) }} />}
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : (
        <ListShell list={list} columns={columns} itemLabel={kind} searchPlaceholder="Search name, place, GSTIN or phone"
          filters={<>
            <FilterSelect icon={MapPin} value={list.filters.place ?? ''} onChange={(v) => list.setFilter('place', v)} allLabel="All places" options={places.map((p) => ({ value: p, label: p }))} />
            <FilterSelect icon={BadgeCheck} value={list.filters.gst ?? ''} onChange={(v) => list.setFilter('gst', v)} allLabel="Any GST" options={[{ value: 'yes', label: 'Registered' }, { value: 'no', label: 'Unregistered' }]} />
          </>}
          rowHref={(l) => (seesMoney ? `/${kind === 'suppliers' ? 'purchase/suppliers' : 'sales/customers'}/${l.id}` : null)}
          onSaveRow={customers && seesMoney ? async (l, changes) => {
            try {
              await api('/sales/customers/' + l.id + '/credit', { method: 'PUT', body: changes })
              await q.reload()
              toast.success('Credit terms saved')
              return true
            } catch (e) { toast.error((e as Error).message); return false }
          } : undefined} empty={`No ${kind} yet`} />
      )}
    </Page>
  )
}
