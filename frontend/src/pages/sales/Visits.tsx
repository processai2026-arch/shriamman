import { useState } from 'react'
import { MapPin, Plus, X } from 'lucide-react'
import { toast } from 'sonner'
import { Choice, ErrorBox, Field, Page, PageHeader } from '@/components/page'
import { ListShell, type Column } from '@/components/shared/ListShell'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { BusyLabel } from '@/components/ui/loader'
import { useClientList } from '@/hooks/useClientList'
import { api } from '@/lib/api'
import { date } from '@/lib/format'
import { useApi } from '@/lib/useApi'
import { today, type Customer } from './orderData'

type Visit = {
  id: number; visit_date: string; customer: string; visitor: string; note: string; next_visit: string | null
  latitude: string | null; longitude: string | null
}

const columns: Column<Visit>[] = [
  { key: 'date', label: 'Visit date', sortKey: 'date', render: (v) => date(v.visit_date) },
  { key: 'customer', label: 'Customer', sortKey: 'customer', render: (v) => v.customer },
  { key: 'visitor', label: 'Visited by', render: (v) => v.visitor },
  { key: 'note', label: 'Note', render: (v) => <span className="whitespace-pre-wrap break-words">{v.note}</span> },
  { key: 'next', label: 'Next visit', sortKey: 'next', render: (v) => date(v.next_visit) },
  { key: 'location', label: 'GPS', render: (v) => v.latitude !== null && v.longitude !== null
    ? <span className="whitespace-nowrap">{Number(v.latitude).toFixed(6)}, {Number(v.longitude).toFixed(6)}</span> : '—' },
]

function VisitForm({ onSaved }: { onSaved: () => void }) {
  const customers = useApi<Customer[]>('/sales/customers')
  const [customer, setCustomer] = useState('')
  const [visitDate, setVisitDate] = useState(today)
  const [next, setNext] = useState('')
  const [note, setNote] = useState('')
  const [location, setLocation] = useState<{ latitude: string; longitude: string } | null>(null)
  const [locating, setLocating] = useState(false)
  const [gpsError, setGpsError] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const locate = () => {
    if (!navigator.geolocation) { setGpsError('Location is unavailable on this device. You can still save the visit.'); return }
    setLocating(true)
    setGpsError('')
    navigator.geolocation.getCurrentPosition(({ coords }) => {
      setLocation({ latitude: coords.latitude.toFixed(6), longitude: coords.longitude.toFixed(6) })
      setLocating(false)
    }, () => {
      setLocating(false)
      setGpsError('Location could not be read. Check the phone’s location permissions or save the visit without it.')
    }, { enableHighAccuracy: true, timeout: 12000 })
  }
  const save = async () => {
    setBusy(true)
    setError('')
    try {
      await api('/sales/visits', { body: { customer_ledger_id: customer, visit_date: visitDate, next_visit: next, note, ...location } })
      toast.success('Visit recorded')
      onSaved()
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }
  return <DialogContent className="max-h-[90vh] overflow-y-auto">
    <DialogHeader><DialogTitle>Record customer visit</DialogTitle></DialogHeader>
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); if (!busy && !locating && customer && note.trim()) void save() }}>
      {customers.error && <ErrorBox>{customers.error}</ErrorBox>}
      <Field label="Customer" htmlFor="visit-customer" required><Choice id="visit-customer" value={customer} onChange={setCustomer}
        options={(customers.data ?? []).map((c) => ({ value: c.id, label: c.name }))} placeholder="Choose customer" /></Field>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Visit date" htmlFor="visit-date" required><Input id="visit-date" type="date" required value={visitDate} onChange={(e) => setVisitDate(e.target.value)} /></Field>
        <Field label="Next visit" htmlFor="visit-next"><Input id="visit-next" type="date" min={visitDate} value={next} onChange={(e) => setNext(e.target.value)} /></Field>
      </div>
      <Field label="Note" htmlFor="visit-note" required><Textarea id="visit-note" required maxLength={2000} value={note} onChange={(e) => setNote(e.target.value)} /></Field>
      <div className="flex flex-wrap items-center gap-2">
        <Button type="button" variant="outline" disabled={locating || busy} onClick={locate}><BusyLabel busy={locating}><MapPin className="h-4 w-4" />Use phone location</BusyLabel></Button>
        {location && <><span className="text-sm text-muted-foreground">{location.latitude}, {location.longitude}</span>
          <Button type="button" size="icon" variant="ghost" aria-label="Remove location" onClick={() => setLocation(null)}><X className="h-4 w-4" /></Button></>}
      </div>
      {gpsError && <p role="status" className="text-sm text-muted-foreground">{gpsError}</p>}
      {error && <ErrorBox>{error}</ErrorBox>}
      <DialogFooter><Button type="submit" disabled={busy || locating || !customer || !note.trim()}><BusyLabel busy={busy}>Save visit</BusyLabel></Button></DialogFooter>
    </form>
  </DialogContent>
}

export default function Visits() {
  const q = useApi<Visit[]>('/sales/visits')
  const [open, setOpen] = useState(false)
  const list = useClientList(q.data ?? [], {
    loading: q.loading && !q.data, search: (v) => [v.customer, v.note, v.visitor],
    sort: { date: (v) => v.visit_date, customer: (v) => v.customer, next: (v) => v.next_visit },
    defaultSort: 'date', defaultDir: 'desc', reload: q.reload,
  })
  return (
    <Page>
      <PageHeader title="Customer visits" actions={<Button onClick={() => setOpen(true)}><Plus className="h-4 w-4" />Record visit</Button>} />
      {q.error ? <ErrorBox>{q.error}</ErrorBox> : <ListShell list={list} columns={columns} itemLabel="visits"
        searchPlaceholder="Search customer, note or visitor" empty="No customer visits recorded" />}
      <Dialog open={open} onOpenChange={setOpen}>
        {open && <VisitForm onSaved={() => { setOpen(false); void q.reload() }} />}
      </Dialog>
    </Page>
  )
}
