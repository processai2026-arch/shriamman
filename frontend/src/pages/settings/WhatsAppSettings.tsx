import { useState } from 'react'
import { RefreshCw, Send } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { dateTime } from '@/lib/format'
import { useApi } from '@/lib/useApi'
import { ErrorBox, Field, Loadable, Page, PageHeader, Pill, Section, Table, td } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { BusyLabel } from '@/components/ui/loader'
import { Switch } from '@/components/ui/switch'
import { Textarea } from '@/components/ui/textarea'

type Settings = {
  enabled: boolean
  phone_number_id: string | null
  business_account_id: string | null
  has_token: boolean
  template_name: string | null
  template_language: string
  alert_recipients: string[]
  alert_kinds: string[]
  kinds: Record<string, string>
  configured: boolean
}

type Message = {
  id: number
  recipient: string
  title: string
  status: 'queued' | 'sent' | 'failed'
  last_error: string | null
  created_at: string
  sent_at: string | null
}

export default function WhatsAppSettings() {
  const settings = useApi<Settings>('/settings/whatsapp')
  return (
    <Loadable loading={settings.loading} error={settings.error}>
      {() => settings.data && <WhatsAppForm initial={settings.data} />}
    </Loadable>
  )
}

function WhatsAppForm({ initial }: { initial: Settings }) {
  const [form, setForm] = useState(initial)
  const [recipients, setRecipients] = useState(initial.alert_recipients.join('\n'))
  const [token, setToken] = useState('')
  const [testTo, setTestTo] = useState('')
  const [busy, setBusy] = useState<'save' | 'test' | null>(null)
  const status = useApi<{ recent: Message[] }>('/whatsapp/status')
  const set = (patch: Partial<Settings>) => setForm((value) => ({ ...value, ...patch }))

  const save = async () => {
    setBusy('save')
    try {
      const saved = await api<Settings>('/settings/whatsapp', {
        method: 'PUT',
        body: {
          enabled: form.enabled,
          phone_number_id: form.phone_number_id,
          business_account_id: form.business_account_id,
          template_name: form.template_name,
          template_language: form.template_language,
          access_token: token || undefined,
          alert_recipients: recipients.split(/[\n,]+/).map((number) => number.trim()).filter(Boolean),
          alert_kinds: form.alert_kinds,
        },
      })
      setForm(saved)
      setRecipients(saved.alert_recipients.join('\n'))
      setToken('')
      toast.success('WhatsApp settings saved')
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Could not save WhatsApp settings. Try again.')
    } finally {
      setBusy(null)
    }
  }

  const test = async () => {
    setBusy('test')
    try {
      const result = await api<{ sent: boolean }>('/whatsapp/test', { body: { to: testTo } })
      if (result.sent) toast.success('Meta accepted the test message')
      else toast.error('The test message is queued for retry. Check Recent messages for the error.')
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Could not send the test message. Try again.')
    } finally {
      void status.reload()
      setBusy(null)
    }
  }

  const messages = status.data?.recent ?? []

  return (
    <Page className="max-w-4xl">
      <PageHeader back="/settings" title="WhatsApp" sub="Send selected mill alerts to staff through the Meta WhatsApp Cloud API." />

      <form onSubmit={(event) => { event.preventDefault(); void save() }}>
        <fieldset disabled={busy !== null} className="space-y-4">
          <Section title="Meta account">
            <div className="space-y-4">
              <div className="flex items-center gap-3 text-sm font-medium">
                <Switch id="whatsapp-enabled" checked={form.enabled} onCheckedChange={(enabled) => set({ enabled })} />
                <label htmlFor="whatsapp-enabled">WhatsApp alerts</label>
              </div>
              <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Phone number ID" htmlFor="whatsapp-phone-id">
                  <Input id="whatsapp-phone-id" inputMode="numeric" value={form.phone_number_id ?? ''} onChange={(e) => set({ phone_number_id: e.target.value })} />
                </Field>
                <Field label="Business account ID" htmlFor="whatsapp-business-id">
                  <Input id="whatsapp-business-id" inputMode="numeric" value={form.business_account_id ?? ''} onChange={(e) => set({ business_account_id: e.target.value })} />
                </Field>
                <Field label="Permanent access token" htmlFor="whatsapp-token" className="sm:col-span-2"
                  hint={form.has_token ? 'Token saved. Leave blank to keep it.' : 'Paste the permanent access token from Meta.'}>
                  <Input id="whatsapp-token" type="password" autoComplete="new-password" value={token} onChange={(e) => setToken(e.target.value)} />
                </Field>
                <Field label="Template name" htmlFor="whatsapp-template">
                  <Input id="whatsapp-template" value={form.template_name ?? ''} onChange={(e) => set({ template_name: e.target.value })} />
                </Field>
                <Field label="Template language" htmlFor="whatsapp-language">
                  <Input id="whatsapp-language" value={form.template_language} placeholder="en" onChange={(e) => set({ template_language: e.target.value })} />
                </Field>
              </div>
              <p className="text-sm text-muted-foreground">
                Create the template in Meta WhatsApp Manager and get it approved before sending. In the template body, use {'{{1}}'} for the alert title and {'{{2}}'} for the alert text.
                {' '}Outside the 24-hour chat window, WhatsApp only allows approved templates for messages to staff.
              </p>
            </div>
          </Section>

          <Section title="Recipients and alerts">
            <div className="space-y-4">
              <Field label="Recipient numbers" htmlFor="whatsapp-recipients"
                hint="Enter one number per line. Use 10 digits for Indian numbers or enter + followed by the country code and number.">
                <Textarea id="whatsapp-recipients" rows={3} value={recipients} onChange={(e) => setRecipients(e.target.value)} />
              </Field>
              <div className="grid gap-2 sm:grid-cols-2" role="group" aria-label="Alert types">
                {Object.entries(form.kinds).map(([kind, label]) => (
                  <label key={kind} className="flex items-center gap-2 rounded-md border px-3 py-2 text-sm">
                    <input type="checkbox" className="h-4 w-4 accent-primary" checked={form.alert_kinds.includes(kind)}
                      onChange={(e) => set({ alert_kinds: e.target.checked ? [...form.alert_kinds, kind] : form.alert_kinds.filter((value) => value !== kind) })} />
                    {label}
                  </label>
                ))}
              </div>
            </div>
          </Section>
          <div className="flex justify-end">
            <Button type="submit" disabled={busy !== null}><BusyLabel busy={busy === 'save'}>Save WhatsApp settings</BusyLabel></Button>
          </div>
        </fieldset>
      </form>

      <Section title="Test message">
        <div className="flex flex-wrap items-end gap-2">
          <Field label="Send to" htmlFor="whatsapp-test-to" className="w-full sm:w-64">
            <Input id="whatsapp-test-to" type="tel" value={testTo} onChange={(e) => setTestTo(e.target.value)} />
          </Field>
          <Button variant="outline" disabled={busy !== null || !testTo.trim() || !form.configured} onClick={test}>
            <BusyLabel busy={busy === 'test'}><Send className="h-4 w-4" />Send test message</BusyLabel>
          </Button>
        </div>
        <p className="mt-2 text-xs text-muted-foreground">Save the Meta account and template settings before sending a test.</p>
      </Section>

      <Section title="Recent messages" flush actions={
        <Button variant="ghost" size="sm" disabled={status.loading} onClick={() => void status.reload()}>
          <RefreshCw className="h-4 w-4" />Refresh
        </Button>
      }>
        {status.error && <ErrorBox>{status.error}</ErrorBox>}
        <Table head={['When', 'To', 'Message', 'Status', 'Error']} empty={!status.loading && !status.error && messages.length === 0}>
          {messages.map((message) => (
            <tr key={message.id}>
              <td className={`${td} whitespace-nowrap text-xs`}>{dateTime(message.sent_at ?? message.created_at)}</td>
              <td className={`${td} whitespace-nowrap`}>{message.recipient}</td>
              <td className={td}>{message.title}</td>
              <td className={td}><Pill s={message.status === 'sent' ? 'done' : message.status} label={message.status} /></td>
              <td className={`${td} min-w-48 text-xs text-destructive`}>{message.last_error}</td>
            </tr>
          ))}
        </Table>
      </Section>
    </Page>
  )
}
