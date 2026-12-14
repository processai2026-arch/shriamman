import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Award, CheckCircle2, AlertTriangle, IndianRupee, Users } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { dateTime, inr, num } from '@/lib/format'
import { Page, PageHeader, Stat, Section, Pill, ErrorBox, Table, td, tdNum } from '@/components/page'
import { DetailStats } from '@/components/shared/DetailStats'
import { ListTabs } from '@/components/shared/ListTabs'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/textarea'
import { BusyLabel } from '@/components/ui/loader'

export default function StaffKpi() {
  const { isOwner } = useAuth()
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const query = new URLSearchParams()
  if (from) query.set('from', from)
  if (to) query.set('to', to)
  const kpiUrl = `/reports/staff-kpi${query.toString() ? `?${query}` : ''}`
  const kpiQ = useApi<any[]>(kpiUrl)
  const battaQ = useApi<any[]>(isOwner ? '/staff/batta-recommendations' : null)

  const [battaTab, setBattaTab] = useState('pending')
  const [deciding, setDeciding] = useState<{ rec: any; decision: 'approved' | 'waived' } | null>(null)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)

  const leaders = kpiQ.data ?? []
  const battaRows = battaQ.data ?? []
  const shownBatta = battaTab ? battaRows.filter((b) => b.status === battaTab) : battaRows

  const avgCompliance = leaders.length
    ? (leaders.reduce((acc, r) => acc + Number(r.avg_score), 0) / leaders.length).toFixed(1)
    : '0.0'
  const totalPerfect = leaders.reduce((acc, r) => acc + Number(r.perfect_lorries ?? 0), 0)
  const totalPendingBatta = leaders.reduce((acc, r) => acc + Number(r.pending_batta_cuts ?? 0), 0)

  const submitBatta = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!deciding) return
    setBusy(true)
    try {
      await api(`/staff/batta-recommendations/${deciding.rec.id}/decide`, {
        body: { decision: deciding.decision, note: note.trim() || undefined },
      })
      toast.success(deciding.decision === 'approved' ? '₹200 batta deduction approved' : 'Batta deduction waived')
      setDeciding(null)
      setNote('')
      await Promise.all([kpiQ.reload(), battaQ.reload()])
    } catch (err) {
      toast.error((err as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Page>
      <PageHeader
        title="Staff KPI & Batta Compliance"
        sub="Ranked yard compliance per loading operator across the 4 GPS photos/video, Ultra Scanner check, and > 50 kg weight explanations — comparing 1st lorry vs 2nd/3rd+ lorries."
        ask="Show operator KPI rankings and pending Rs 200 batta deductions"
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <Input type="date" aria-label="From date" value={from} onChange={(e) => setFrom(e.target.value)} className="w-36" />
            <Input type="date" aria-label="To date" value={to} onChange={(e) => setTo(e.target.value)} className="w-36" />
            {(from || to) && <Button variant="ghost" size="sm" onClick={() => { setFrom(''); setTo('') }}>Clear</Button>}
          </div>
        }
      />

      <DetailStats>
        <Stat label="Operators ranked" value={leaders.length} icon={Users} />
        <Stat label="Avg compliance" value={`${avgCompliance}%`} icon={Award} tone="good" />
        <Stat label="Perfect 6/6 lorries" value={totalPerfect} icon={CheckCircle2} />
        <Stat label="Pending ₹200 batta cuts" value={totalPendingBatta} icon={AlertTriangle} tone={totalPendingBatta > 0 ? 'warn' : undefined} />
      </DetailStats>

      <Section title="Operator KPI Leaderboard" flush>
        {kpiQ.error ? <ErrorBox>{kpiQ.error}</ErrorBox> : (
          <Table
            head={[
              'Rank', 'Operator', 'Lorries', 'Avg Score',
              '1st Lorry Avg', '2nd/3rd+ Lorry Avg',
              'Missed GPS', 'Missed Scanner', 'Missed Wt Expl.',
              'Pending Cuts', 'Approved Cuts (₹)',
            ]}
            empty={!kpiQ.loading && !leaders.length}
          >
            {leaders.map((r) => {
              const first = r.first_lorry_score != null ? Number(r.first_lorry_score) : null
              const later = r.later_lorry_score != null ? Number(r.later_lorry_score) : null
              const dropped = first != null && later != null && later < first
              return (
                <tr key={r.user_id}>
                  <td className={`${td} font-bold`}>#{r.rank}</td>
                  <td className={td}>
                    <div className="font-medium">{r.name}</div>
                    <div className="text-xs capitalize text-muted-foreground">{r.role}</div>
                  </td>
                  <td className={tdNum}>{num(r.lorries_handled)}</td>
                  <td className={`${tdNum} font-semibold`}>{r.avg_score}%</td>
                  <td className={tdNum}>{first != null ? `${first}%` : '—'}</td>
                  <td className={`${tdNum} ${dropped ? 'font-semibold text-destructive' : ''}`}>
                    {later != null ? `${later}%${dropped ? ' ↓' : ''}` : '—'}
                  </td>
                  <td className={tdNum}>{r.missed_gps_count}</td>
                  <td className={tdNum}>{r.missed_scanner_count}</td>
                  <td className={tdNum}>{r.missed_weight_explanations}</td>
                  <td className={tdNum}>{r.pending_batta_cuts}</td>
                  <td className={`${tdNum} font-medium`}>{inr(r.approved_batta_cuts_inr, 0)}</td>
                </tr>
              )
            })}
          </Table>
        )}
      </Section>

      {isOwner && (
        <Section title="₹200 Batta Deduction Recommendations (Owner Approval)" flush>
          <div className="p-4 pb-0">
            <ListTabs
              ariaLabel="Batta status"
              value={battaTab}
              onValueChange={setBattaTab}
              tabs={[
                { value: 'pending', label: 'Pending', count: battaRows.filter((b) => b.status === 'pending').length },
                { value: 'approved', label: 'Approved', count: battaRows.filter((b) => b.status === 'approved').length },
                { value: 'waived', label: 'Waived', count: battaRows.filter((b) => b.status === 'waived').length },
                { value: '', label: 'All', count: battaRows.length },
              ]}
            />
          </div>
          {battaQ.error ? <ErrorBox>{battaQ.error}</ErrorBox> : (
            <Table head={['Lorry', 'Operator', 'Amount', 'Reason / Missed Checks', 'Status', 'Created', '']} empty={!battaQ.loading && !shownBatta.length}>
              {shownBatta.map((b) => (
                <tr key={b.id}>
                  <td className={td}>
                    <Link to={`/purchase/lorries/${b.load_id}`} className="font-semibold text-primary hover:underline">{b.vehicle_no}</Link>
                    <div className="text-xs text-muted-foreground">Ref {b.ref_no} · Lorry #{b.lorry_sequence_of_day} of day</div>
                  </td>
                  <td className={td}>{b.operator_name ?? 'Unassigned'}</td>
                  <td className={`${tdNum} font-semibold`}><IndianRupee className="mr-0.5 inline h-3.5 w-3.5" />{num(b.recommended_amount)}</td>
                  <td className={`${td} max-w-md text-xs`}>
                    <div>{b.reason}</div>
                    {b.decision_note && <div className="mt-1 text-muted-foreground">Note: {b.decision_note}</div>}
                  </td>
                  <td className={td}><Pill s={b.status} /></td>
                  <td className={`${td} whitespace-nowrap text-muted-foreground`}>{dateTime(b.created_at)}</td>
                  <td className={`${td} whitespace-nowrap text-right`}>
                    {b.status === 'pending' && (
                      <div className="flex justify-end gap-1.5">
                        <Button size="sm" variant="destructive" onClick={() => { setNote(''); setDeciding({ rec: b, decision: 'approved' }) }}>Approve ₹{num(b.recommended_amount)} cut</Button>
                        <Button size="sm" variant="outline" onClick={() => { setNote(''); setDeciding({ rec: b, decision: 'waived' }) }}>Waive</Button>
                      </div>
                    )}
                  </td>
                </tr>
              ))}
            </Table>
          )}
        </Section>
      )}

      <Dialog open={!!deciding} onOpenChange={(o) => { if (!o && !busy) setDeciding(null) }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>
              {deciding?.decision === 'approved'
                ? `Approve ₹${deciding.rec.recommended_amount} Batta Deduction`
                : `Waive Batta Deduction (${deciding?.rec.vehicle_no})`}
            </DialogTitle>
          </DialogHeader>
          <form onSubmit={submitBatta} className="space-y-3">
            <p className="text-sm text-muted-foreground">{deciding?.rec.operator_name ?? 'Operator'} · {deciding?.rec.reason}</p>
            <label className="block space-y-1 text-sm">
              <span>Decision note (optional)</span>
              <Textarea rows={2} value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} disabled={busy} />
            </label>
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setDeciding(null)} disabled={busy}>Cancel</Button>
              <Button type="submit" variant={deciding?.decision === 'approved' ? 'destructive' : 'default'} disabled={busy}>
                <BusyLabel busy={busy}>{deciding?.decision === 'approved' ? 'Approve Batta Cut' : 'Waive Batta Cut'}</BusyLabel>
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </Page>
  )
}
