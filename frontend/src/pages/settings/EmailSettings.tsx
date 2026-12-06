import { useEffect, useState } from 'react'
import { toast } from 'sonner'
import { Mail, Plus, RotateCw, Send, X } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { dateTime } from '@/lib/format'
import { Page, PageHeader, Section, Pill, Table, td, Loadable } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { cn } from '@/lib/utils'

type Settings = {
  smtp_host: string | null; smtp_port: number; smtp_secure: 'ssl' | 'tls' | 'none'; smtp_user: string | null; has_password: boolean
  from_addr: string | null; from_name: string; reply_to: string | null; alert_emails: string[]; alert_kinds: string[]
  kinds: Record<string, string>; configured: boolean
}

// Common providers: picking one fills the server, port and security. Gmail and Outlook need an app password.
const PRESETS: { name: string; host: string; port: number; secure: 'ssl' | 'tls'; note: string }[] = [
  { name: 'Gmail / Google Workspace', host: 'smtp.gmail.com', port: 587, secure: 'tls', note: 'Use an app password (Google account → Security → App passwords), not the normal password.' },
  { name: 'Outlook / Microsoft 365', host: 'smtp.office365.com', port: 587, secure: 'tls', note: 'SMTP sending must be allowed for the mailbox in Microsoft 365.' },
  { name: 'Zoho Mail', host: 'smtp.zoho.in', port: 465, secure: 'ssl', note: 'Use smtp.zoho.com if the account is not on the India data centre.' },
  { name: 'Hostinger email', host: 'smtp.hostinger.com', port: 465, secure: 'ssl', note: 'The full email address is the username.' },
]

export default function EmailSettings() {
  const q = useApi<Settings>('/settings/email')
  const status = useApi<{ configured: boolean; recent: any[] }>('/email/status')
  const [f, setF] = useState<Settings | null>(null)
  const [pass, setPass] = useState('')
  const [newAlert, setNewAlert] = useState('')
  const [testTo, setTestTo] = useState('')
  const [busy, setBusy] = useState<string | null>(null)
  const [note, setNote] = useState('')
  useEffect(() => { if (q.data) setF(q.data) }, [q.data])

  const set = (patch: Partial<Settings>) => setF((s) => (s ? { ...s, ...patch } : s))
  const addAlert = () => {
    const e = newAlert.trim()
    if (!e || !f) return
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e)) { toast.error('That email address does not look right'); return }
    if (!f.alert_emails.includes(e)) set({ alert_emails: [...f.alert_emails, e] })
    setNewAlert('')
  }
  const save = async () => {
    if (!f) return
    setBusy('save')
    try {
      const r = await api<{ configured: boolean }>('/settings/email', { method: 'PUT', body: { ...f, smtp_pass: pass || undefined } })
      setPass(''); q.reload(); status.reload()
      toast.success(r.configured ? 'Email settings saved' : 'Saved. Add the mail server and send-from address to start sending.')
    } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  const test = async () => {
    setBusy('test')
    try {
      const r = await api<{ sent: boolean; configured: boolean }>('/email/test', { body: { to: testTo } })
      status.reload()
      if (r.sent) toast.success(`Test email sent to ${testTo}`)
      else toast.error(r.configured ? 'The mail server did not accept it. See the error in Recent emails below.' : 'Save the mail server settings first.')
    } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  const retry = async (id: number) => {
    try { const r = await api<{ sent: boolean }>(`/email/${id}/retry`, { method: 'POST' }); toast[r.sent ? 'success' : 'error'](r.sent ? 'Sent' : 'Still not sent'); status.reload() } catch (e: any) { toast.error(e.message) }
  }

  return (
    <Loadable loading={!f} error={q.error}>{() => f && (
      <Page className="max-w-4xl">
        <PageHeader title="Email" sub="The account that sends Debit Notes, invoices and payment advice to parties, and who gets the mill's alerts by email." />

        <Section title={<span className="inline-flex items-center gap-2"><Mail className="h-4 w-4" />Send customer mail from</span>}
          actions={<Pill s={f.configured ? 'ok' : 'pending'} label={f.configured ? 'Ready to send' : 'Not set up'} />}>
          <div className="space-y-4">
            <div className="flex flex-wrap gap-2">
              {PRESETS.map((p) => (
                <button key={p.name} onClick={() => { set({ smtp_host: p.host, smtp_port: p.port, smtp_secure: p.secure }); setNote(p.note) }}
                  className={cn('rounded-md border px-3 py-1.5 text-xs', f.smtp_host === p.host ? 'border-primary bg-primary/10 text-primary' : 'hover:bg-muted')}>{p.name}</button>
              ))}
            </div>
            {note && <p className="rounded-md bg-sky-50 px-3 py-2 text-xs text-sky-900">{note}</p>}
            <div className="grid gap-3 sm:grid-cols-[1fr_110px_130px]">
              <div className="space-y-1.5"><Label htmlFor="host">Mail server (SMTP)</Label><Input id="host" value={f.smtp_host ?? ''} onChange={(e) => set({ smtp_host: e.target.value })} placeholder="smtp.gmail.com" /></div>
              <div className="space-y-1.5"><Label htmlFor="port">Port</Label><Input id="port" inputMode="numeric" value={f.smtp_port} onChange={(e) => set({ smtp_port: Number(e.target.value) || 587 })} /></div>
              <div className="space-y-1.5"><Label htmlFor="sec">Security</Label>
                <select id="sec" className="flex h-10 w-full rounded-md border bg-field px-3 text-sm" value={f.smtp_secure} onChange={(e) => set({ smtp_secure: e.target.value as Settings['smtp_secure'] })}>
                  <option value="tls">TLS (587)</option><option value="ssl">SSL (465)</option><option value="none">None</option>
                </select></div>
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5"><Label htmlFor="user">Username</Label><Input id="user" autoComplete="off" value={f.smtp_user ?? ''} onChange={(e) => set({ smtp_user: e.target.value })} placeholder="accounts@ammandhall.in" /></div>
              <div className="space-y-1.5"><Label htmlFor="pass">Password</Label>
                <Input id="pass" type="password" autoComplete="new-password" value={pass} onChange={(e) => setPass(e.target.value)} placeholder={f.has_password ? 'Saved (type to change)' : 'App password'} />
                <p className="text-[11px] text-muted-foreground">Stored encrypted. It is never shown again.</p></div>
            </div>
            <div className="grid gap-3 sm:grid-cols-3">
              <div className="space-y-1.5"><Label htmlFor="from">Send from (email)</Label><Input id="from" type="email" value={f.from_addr ?? ''} onChange={(e) => set({ from_addr: e.target.value })} placeholder="accounts@ammandhall.in" /></div>
              <div className="space-y-1.5"><Label htmlFor="fname">Sender name</Label><Input id="fname" value={f.from_name} onChange={(e) => set({ from_name: e.target.value })} /></div>
              <div className="space-y-1.5"><Label htmlFor="reply">Replies go to (optional)</Label><Input id="reply" type="email" value={f.reply_to ?? ''} onChange={(e) => set({ reply_to: e.target.value })} placeholder="owner@ammandhall.in" /></div>
            </div>
          </div>
        </Section>

        <Section title="Send alerts to">
          <div className="space-y-4">
            <div className="flex flex-wrap gap-2">
              {f.alert_emails.map((e) => (
                <span key={e} className="inline-flex items-center gap-1 rounded-full border bg-muted/40 py-1 pl-3 pr-1 text-sm">{e}
                  <button onClick={() => set({ alert_emails: f.alert_emails.filter((x) => x !== e) })} className="rounded-full p-0.5 hover:bg-muted" aria-label={`Remove ${e}`}><X className="h-3.5 w-3.5" /></button></span>
              ))}
              {!f.alert_emails.length && <span className="text-sm text-muted-foreground">No one yet. Alerts only show in the bell until you add an address.</span>}
            </div>
            <div className="flex max-w-md gap-2">
              <Input type="email" value={newAlert} onChange={(e) => setNewAlert(e.target.value)} onKeyDown={(e) => e.key === 'Enter' && addAlert()} placeholder="owner@ammandhall.in" aria-label="Alert email" />
              <Button variant="outline" onClick={addAlert}><Plus className="h-4 w-4" />Add</Button>
            </div>
            <div>
              <div className="mb-2 text-sm font-medium">Which alerts go by email</div>
              <div className="grid gap-2 sm:grid-cols-2">
                {Object.entries(f.kinds).map(([k, label]) => (
                  <label key={k} className="flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm hover:bg-muted/40">
                    <input type="checkbox" className="h-4 w-4 accent-primary" checked={f.alert_kinds.includes(k)}
                      onChange={(e) => set({ alert_kinds: e.target.checked ? [...f.alert_kinds, k] : f.alert_kinds.filter((x) => x !== k) })} />{label}
                  </label>
                ))}
              </div>
            </div>
          </div>
        </Section>

        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="flex gap-2">
            <Input type="email" className="w-64" value={testTo} onChange={(e) => setTestTo(e.target.value)} placeholder="Send a test to…" aria-label="Test email address" />
            <Button variant="outline" disabled={!testTo || !!busy} onClick={test}><BusyLabel busy={busy === 'test'}><Send className="h-4 w-4" />Send test</BusyLabel></Button>
          </div>
          <Button onClick={save} disabled={!!busy}><BusyLabel busy={busy === 'save'}>Save email settings</BusyLabel></Button>
        </div>

        <Section title="Recent emails" flush>
          <Table head={['When', 'To', 'Subject', 'Status', '']} empty={!status.loading && !(status.data?.recent ?? []).length}>
            {(status.data?.recent ?? []).map((m) => (
              <tr key={m.id}>
                <td className={cn(td, 'whitespace-nowrap text-xs')}>{dateTime(m.sent_at ?? m.created_at)}</td>
                <td className={cn(td, 'text-xs')}>{m.to_addr}</td>
                <td className={td}><div className="max-w-[280px] truncate" title={m.subject}>{m.subject}</div>{m.last_error && <div className="text-xs text-red-700">{m.last_error}</div>}</td>
                <td className={td}><Pill s={m.status === 'sent' ? 'done' : m.status === 'failed' ? 'failed' : 'queued'} label={m.status} /></td>
                <td className={cn(td, 'text-right')}>{m.status !== 'sent' && <Button size="sm" variant="ghost" className="h-7" onClick={() => retry(m.id)}><RotateCw className="h-3.5 w-3.5" />Retry</Button>}</td>
              </tr>
            ))}
          </Table>
        </Section>
      </Page>
    )}</Loadable>
  )
}
