import { useState } from 'react'
import { Link } from 'react-router-dom'
import { AlertTriangle, ShieldAlert, Plus, ShieldCheck } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { dateTime } from '@/lib/format'
import { Page, PageHeader, Stat, Section, Pill, ErrorBox, Choice, Table, td } from '@/components/page'
import { DetailStats } from '@/components/shared/DetailStats'
import { ListTabs } from '@/components/shared/ListTabs'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { BusyLabel } from '@/components/ui/loader'

export const INCIDENT_CATEGORIES = [
  { value: 'torn_tarpaulin', label: 'Torn tarpaulin' },
  { value: 'rain_wet', label: 'Rain wet cargo' },
  { value: 'damaged_bags', label: 'Damaged bags' },
  { value: 'late_arrival', label: 'Late arrival' },
  { value: 'drunk_driver', label: 'Drunk driver' },
  { value: 'theft_suspicion', label: 'Theft suspicion' },
  { value: 'other', label: 'Other problem' },
]

export function ReportIncidentDialog({ defaultVehicle = '', defaultLoadId, onClose, onSaved }: {
  defaultVehicle?: string; defaultLoadId?: number; onClose: () => void; onSaved: () => void | Promise<void>
}) {
  const [vehicleNo, setVehicleNo] = useState(defaultVehicle)
  const [category, setCategory] = useState('')
  const [driverName, setDriverName] = useState('')
  const [description, setDescription] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const submit = async (e: React.FormEvent) => {
    e.preventDefault()
    setBusy(true); setError('')
    try {
      await api('/purchase/lorry-incidents', {
        body: {
          vehicle_no: vehicleNo,
          ...(defaultLoadId ? { load_id: defaultLoadId } : {}),
          category,
          driver_name: driverName.trim() || undefined,
          description: description.trim(),
        },
      })
      toast.success('Lorry problem logged and owner alerted')
      await onSaved()
      onClose()
    } catch (err) {
      setError((err as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose() }}>
      <DialogContent className="max-w-lg">
        <DialogHeader><DialogTitle>Log Problem Creating Box Incident</DialogTitle></DialogHeader>
        <form onSubmit={submit} className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2">
            <label className="space-y-1 text-sm">
              <span>Lorry registration</span>
              <Input required value={vehicleNo} disabled={busy || !!defaultLoadId} placeholder="TN60AB1234"
                onChange={(e) => setVehicleNo(e.target.value.toUpperCase())} />
            </label>
            <div className="space-y-1 text-sm">
              <Label>Problem category</Label>
              <Choice value={category} onChange={setCategory} placeholder="Choose problem type…" options={INCIDENT_CATEGORIES} disabled={busy} />
            </div>
          </div>
          <label className="block space-y-1 text-sm">
            <span>Driver name (optional)</span>
            <Input value={driverName} onChange={(e) => setDriverName(e.target.value)} maxLength={120} disabled={busy} />
          </label>
          <label className="block space-y-1 text-sm">
            <span>What happened?</span>
            <Textarea required rows={3} value={description} onChange={(e) => setDescription(e.target.value)} maxLength={2000} disabled={busy}
              placeholder="Describe the incident clearly for the owner…" />
          </label>
          {error && <ErrorBox>{error}</ErrorBox>}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose} disabled={busy}>Cancel</Button>
            <Button type="submit" disabled={busy || !vehicleNo.trim() || !category || !description.trim()}>
              <BusyLabel busy={busy}>Submit incident</BusyLabel>
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

export default function LorryIncidents() {
  const { isOwner, isQc } = useAuth()
  const incQ = useApi<any[]>('/purchase/lorry-incidents')
  const wlQ = useApi<any[]>(isQc ? null : '/purchase/watchlist')
  const [tab, setTab] = useState<'all' | 'pending' | 'watchlist'>('all')
  const [openLog, setOpenLog] = useState(false)
  const [deciding, setDeciding] = useState<{ row: any; action: 'ignored' | 'watchlisted' } | null>(null)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)

  const incidents = incQ.data ?? []
  const watchlist = wlQ.data ?? []
  const pendingCount = incidents.filter((r) => r.owner_action === 'pending').length
  const shown = tab === 'pending' ? incidents.filter((r) => r.owner_action === 'pending') : incidents

  const reloadAll = async () => {
    await incQ.reload()
    if (!isQc) await wlQ.reload()
  }

  const submitDecision = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!deciding) return
    setBusy(true)
    try {
      await api(`/purchase/lorry-incidents/${deciding.row.id}/decide`, {
        body: { action: deciding.action, note: note.trim() || undefined },
      })
      toast.success(deciding.action === 'watchlisted' ? `${deciding.row.vehicle_no} added to watchlist` : 'Incident ignored')
      setDeciding(null)
      setNote('')
      await reloadAll()
    } catch (err) {
      toast.error((err as Error).message)
    } finally {
      setBusy(false)
    }
  }

  const clearWatchlist = async (vehicleNo: string) => {
    setBusy(true)
    try {
      await api('/purchase/watchlist/clear', { body: { vehicle_no: vehicleNo } })
      toast.success(`${vehicleNo} removed from watchlist`)
      await reloadAll()
    } catch (err) {
      toast.error((err as Error).message)
    } finally {
      setBusy(false)
    }
  }

  const catLabel = (c: string) => INCIDENT_CATEGORIES.find((x) => x.value === c)?.label ?? c.replace(/_/g, ' ')

  const tabs = [
    { value: 'all', label: 'All incidents', count: incidents.length },
    { value: 'pending', label: 'Pending owner review', count: pendingCount },
    ...(!isQc ? [{ value: 'watchlist', label: 'Active watchlist', count: watchlist.length }] : []),
  ]

  return (
    <Page>
      <PageHeader
        title="Problem Creating Box & Watchlist"
        sub="Log lorry problems at the yard so the owner can ignore or add repeat offenders to the active watchlist."
        ask="Show pending Problem Box incidents and watchlisted lorries"
        actions={<Button onClick={() => setOpenLog(true)}><Plus className="h-4 w-4" />Report problem</Button>}
      />
      <DetailStats>
        <Stat label="Pending owner decision" value={pendingCount} icon={AlertTriangle} tone={pendingCount > 0 ? 'warn' : undefined} />
        <Stat label="Total logged incidents" value={incidents.length} icon={ShieldAlert} />
        {!isQc && <Stat label="Watchlisted vehicles" value={watchlist.length} icon={ShieldCheck} tone={watchlist.length > 0 ? 'bad' : 'good'} />}
      </DetailStats>

      <ListTabs ariaLabel="Incident tabs" value={tab} onValueChange={(v) => setTab(v as any)} tabs={tabs} />

      {tab === 'watchlist' && !isQc ? (
        <Section title="Watchlisted lorries" flush>
          {wlQ.error ? <ErrorBox>{wlQ.error}</ErrorBox> : (
            <Table head={['Vehicle', 'Reason', 'Watchlisted by', 'Incidents', 'When', '']} empty={!wlQ.loading && !watchlist.length}>
              {watchlist.map((v) => (
                <tr key={v.id}>
                  <td className={`${td} font-semibold text-destructive`}>{v.regn_no}</td>
                  <td className={td}>{v.watchlist_reason}</td>
                  <td className={td}>{v.watchlisted_by_name ?? 'Owner'}</td>
                  <td className={td}>{v.incident_count} ({v.latest_category ? catLabel(v.latest_category) : 'Incident'})</td>
                  <td className={`${td} whitespace-nowrap text-muted-foreground`}>{dateTime(v.watchlisted_at)}</td>
                  <td className={`${td} text-right`}>
                    {isOwner && (
                      <Button size="sm" variant="outline" disabled={busy} onClick={() => void clearWatchlist(v.regn_no)}>
                        Clear watchlist
                      </Button>
                    )}
                  </td>
                </tr>
              ))}
            </Table>
          )}
        </Section>
      ) : (
        <Section title={tab === 'pending' ? 'Incidents waiting for owner' : 'Incident log'} flush>
          {incQ.error ? <ErrorBox>{incQ.error}</ErrorBox> : (
            <Table head={['Lorry', 'Category', 'Description', 'Reported by', 'Decision', 'When', '']} empty={!incQ.loading && !shown.length}>
              {shown.map((r) => (
                <tr key={r.id}>
                  <td className={td}>
                    <div className="font-semibold">
                      {r.load_id ? <Link to={`/purchase/lorries/${r.load_id}`} className="text-primary hover:underline">{r.vehicle_no}</Link> : r.vehicle_no}
                    </div>
                    {r.vehicle_watchlisted && <span className="inline-block rounded bg-destructive/10 px-1.5 py-0.5 text-[11px] font-medium text-destructive">On Watchlist</span>}
                    {r.driver_name && <div className="text-xs text-muted-foreground">Driver: {r.driver_name}</div>}
                  </td>
                  <td className={`${td} whitespace-nowrap font-medium`}>{catLabel(r.category)}</td>
                  <td className={`${td} max-w-md text-sm`}>
                    <div>{r.description}</div>
                    {r.decision_note && <div className="mt-1 text-xs text-muted-foreground">Owner note: {r.decision_note}</div>}
                  </td>
                  <td className={`${td} whitespace-nowrap`}>{r.reported_by_name}</td>
                  <td className={td}>
                    <Pill s={r.owner_action} label={r.owner_action === 'watchlisted' ? 'Watchlisted' : r.owner_action === 'ignored' ? 'Ignored' : 'Pending'} />
                  </td>
                  <td className={`${td} whitespace-nowrap text-muted-foreground`}>{dateTime(r.reported_at)}</td>
                  <td className={`${td} whitespace-nowrap text-right`}>
                    {isOwner && r.owner_action === 'pending' && (
                      <div className="flex justify-end gap-1.5">
                        <Button size="sm" variant="destructive" onClick={() => { setNote(''); setDeciding({ row: r, action: 'watchlisted' }) }}>Watchlist</Button>
                        <Button size="sm" variant="outline" onClick={() => { setNote(''); setDeciding({ row: r, action: 'ignored' }) }}>Ignore</Button>
                      </div>
                    )}
                  </td>
                </tr>
              ))}
            </Table>
          )}
        </Section>
      )}

      {openLog && <ReportIncidentDialog onClose={() => setOpenLog(false)} onSaved={reloadAll} />}

      <Dialog open={!!deciding} onOpenChange={(o) => { if (!o && !busy) setDeciding(null) }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{deciding?.action === 'watchlisted' ? `Add ${deciding.row.vehicle_no} to Watchlist` : `Ignore Incident on ${deciding?.row.vehicle_no}`}</DialogTitle>
          </DialogHeader>
          <form onSubmit={submitDecision} className="space-y-3">
            <p className="text-sm text-muted-foreground">{deciding?.row.description}</p>
            <label className="block space-y-1 text-sm">
              <span>{deciding?.action === 'watchlisted' ? 'Watchlist reason / instruction on arrival' : 'Note (optional)'}</span>
              <Textarea rows={2} value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} disabled={busy} />
            </label>
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setDeciding(null)} disabled={busy}>Cancel</Button>
              <Button type="submit" variant={deciding?.action === 'watchlisted' ? 'destructive' : 'default'} disabled={busy}>
                <BusyLabel busy={busy}>{deciding?.action === 'watchlisted' ? 'Confirm Watchlist' : 'Ignore Incident'}</BusyLabel>
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </Page>
  )
}
