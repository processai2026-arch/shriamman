import { useState, type FormEvent } from 'react'
import { useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { dateTime, inr, num, words } from '@/lib/format'
import { Choice, ErrorBox, Page, PageHeader, Pill, Stat, Section, Table, td, tdNum, Loadable } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { BusyLabel } from '@/components/ui/loader'
import { useAuth } from '@/contexts/Auth'

type Mode = 'test' | 'live'
type Topup = {
  id: number
  method: 'manual' | 'razorpay'
  amount_inr: number | string
  status: 'pending' | 'paid' | 'failed'
  receipt_no: string | null
  rzp_payment_id: string | null
  rzp_mode: Mode | null
  created_at: string
}
type Wallet = {
  usd_to_inr: number | string
  margin_pct: number | string
  available_inr: number
  low_alert_inr: number | string
  low: boolean
  online_mode: Mode | null
  topups: Topup[]
}
type Settings = {
  mode: Mode
  key_id_last4: string | null
  key_id_saved: boolean
  key_secret_saved: boolean
  webhook_secret_saved: boolean
}

const razorpaySettingsPath = '/wallet/razorpay-settings'
const credentialFields = [
  ['key_id', 'Key ID'],
  ['key_secret', 'Key secret'],
  ['webhook_secret', 'Webhook secret'],
] as const
const emptyCredentials = { key_id: '', key_secret: '', webhook_secret: '' }

function RazorpaySettings({ onChange }: { onChange: () => void }) {
  const q = useApi<Settings>(razorpaySettingsPath)
  const [mode, setMode] = useState<Mode | null>(null)
  const [credentials, setCredentials] = useState(emptyCredentials)
  const [busy, setBusy] = useState<'save' | 'remove' | null>(null)
  const [error, setError] = useState('')
  const selectedMode = mode ?? q.data?.mode ?? 'test'
  const sameMode = selectedMode === q.data?.mode
  const changed = !sameMode || Object.values(credentials).some((value) => value.trim())
  const complete = credentialFields.every(([field]) => credentials[field].trim() || (sameMode && q.data?.[`${field}_saved`]))

  const change = async (action: 'save' | 'remove') => {
    setBusy(action)
    setError('')
    try {
      const settings = await api<Settings>(razorpaySettingsPath, action === 'save'
        ? { method: 'PUT', body: { mode: selectedMode, ...credentials } }
        : { method: 'DELETE' })
      q.setData(settings)
      setMode(null)
      setCredentials(emptyCredentials)
      onChange()
      toast.success(action === 'save' ? 'Razorpay settings saved' : 'Razorpay removed')
    } catch (e) {
      setError((e as Error).message)
    } finally {
      setBusy(null)
    }
  }
  return (
    <Section title="Razorpay">
      <Loadable loading={q.loading} error={q.error}>{() => (
        <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void change('save') }}>
          <div className="max-w-xs space-y-1.5">
            <Label htmlFor="razorpay-mode">Mode</Label>
            <Choice id="razorpay-mode" value={selectedMode} onChange={(v) => setMode(v as Mode)} disabled={!!busy}
              options={[{ value: 'test', label: 'Test' }, { value: 'live', label: 'Live' }]} />
          </div>
          <div className="grid gap-3 sm:grid-cols-3">
            {credentialFields.map(([field, label]) => (
              <div key={field} className="space-y-1.5">
                <Label htmlFor={`razorpay-${field}`}>{label}</Label>
                <Input id={`razorpay-${field}`} type="password" autoComplete="new-password" maxLength={255} value={credentials[field]}
                  disabled={!!busy} onChange={(e) => setCredentials({ ...credentials, [field]: e.target.value })}
                  placeholder={sameMode && q.data?.[`${field}_saved`]
                    ? field === 'key_id' ? `Saved · ends in ${q.data.key_id_last4}` : 'Saved'
                    : undefined} />
              </div>
            ))}
          </div>
          {error && <ErrorBox>{error}</ErrorBox>}
          <div className="flex gap-2">
            <Button type="submit" disabled={!!busy || !complete || !changed}><BusyLabel busy={busy === 'save'}>Save</BusyLabel></Button>
            {q.data?.key_id_saved && <Button type="button" variant="outline" disabled={!!busy}
              onClick={() => { if (window.confirm('Remove Razorpay and turn off new online top-ups?')) void change('remove') }}>
              <BusyLabel busy={busy === 'remove'}>Remove</BusyLabel>
            </Button>}
          </div>
        </form>
      )}</Loadable>
    </Section>
  )
}

const amounts = ['500', '1000', '2000', '5000']

function AddMoney({ mode }: { mode: Mode }) {
  const [preset, setPreset] = useState(amounts[0])
  const [custom, setCustom] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const amount = preset === 'custom' ? custom : preset

  const pay = async (e: FormEvent) => {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const { url } = await api<{ url: string }>('/wallet/payment-link', { body: { amount } })
      window.location.assign(url)
    } catch (e) {
      setError((e as Error).message)
      setBusy(false)
    }
  }
  return (
    <Dialog onOpenChange={(open) => { if (open) setError('') }}>
      <DialogTrigger asChild><Button>Add money</Button></DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Add money</DialogTitle>
          <DialogDescription>{mode === 'test' ? 'Test payments credit this wallet without charging real money.' : 'Continue to Razorpay to pay securely.'}</DialogDescription>
        </DialogHeader>
        <form onSubmit={pay} className="space-y-4">
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
            {amounts.map((value) => <Button key={value} type="button" variant={preset === value ? 'default' : 'outline'}
              aria-pressed={preset === value} disabled={busy} onClick={() => setPreset(value)}>{inr(Number(value))}</Button>)}
          </div>
          <Button type="button" variant={preset === 'custom' ? 'secondary' : 'ghost'} disabled={busy}
            aria-pressed={preset === 'custom'} onClick={() => setPreset('custom')}>Custom amount</Button>
          {preset === 'custom' && <div className="space-y-1.5">
            <Label htmlFor="wallet-amount">Amount in rupees</Label>
            <Input id="wallet-amount" type="number" min={100} max={50000} step="0.01" inputMode="decimal" value={custom} required
              disabled={busy} onChange={(e) => setCustom(e.target.value)} placeholder="₹100 to ₹50,000" autoFocus />
          </div>}
          {error && <ErrorBox>{error}</ErrorBox>}
          <DialogFooter>
            <Button type="submit" disabled={busy}><BusyLabel busy={busy}>Continue to Razorpay</BusyLabel></Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

const paymentMessages = new Map([
  ['paid', 'Payment received. Your AI wallet has been credited.'],
  ['failed', 'The top-up could not be credited. Check the top-up below and contact Kynetropo if you were charged.'],
  ['pending', 'Your payment is awaiting confirmation. Refresh the wallet to check for updates.'],
  ['unverified', 'We could not verify the payment return. Check your top-ups below for the latest status.'],
])

export default function WalletPage() {
  const { me } = useAuth()
  const [params] = useSearchParams()
  const paymentMessage = paymentMessages.get(params.get('payment') ?? '')
  const w = useApi<Wallet>('/wallet')
  const u = useApi<any>('/wallet/usage?days=30')
  return (
    <Loadable loading={(w.loading && !w.data) || (u.loading && !u.data)} error={w.error ?? u.error}>{() => w.data && (
      <Page>
        <PageHeader back="/settings/ai" title="AI wallet" sub={`Pay as you go. Each AI call costs the model's price × ₹${Number(w.data.usd_to_inr)} per $ + ${Number(w.data.margin_pct)}%. Free-tier models cost nothing. Cached context is billed at the cheaper cache rate.`}
          actions={me?.role === 'owner' && w.data.online_mode ? <AddMoney mode={w.data.online_mode} /> : undefined} />
        {paymentMessage && <div role="status" className="rounded-xl border bg-card p-4 text-sm">{paymentMessage}</div>}
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
          <Stat label="Balance" value={inr(w.data.available_inr, 2)} tone={w.data.low ? 'warn' : 'good'} hint={w.data.low ? 'Low: please top up' : `Alert below ${inr(w.data.low_alert_inr)}`} />
          <Stat label="Spent, 30 days" value={inr(u.data.by_day.reduce((a: number, d: any) => a + Number(d.inr), 0), 2)} hint={`${u.data.by_day.reduce((a: number, d: any) => a + Number(d.calls), 0)} AI calls`} />
          <Stat label="Tokens served from cache" value={num(u.data.cache_saved_tokens)} hint="Billed at the cache-read rate" />
          <Stat label="Top-up" value={w.data.online_mode ? 'Razorpay' : 'Manual'}
            hint={w.data.online_mode === 'test' ? 'Test mode' : w.data.online_mode === 'live' ? 'Live mode' : 'Ask Kynetropo to credit a top-up'} />
        </div>
        {me?.role === 'super_admin' && <RazorpaySettings onChange={w.reload} />}
        <Section title="Recent top-ups" flush>
          <Table head={['When', 'Method', 'Amount', 'Status', 'Receipt']} empty={!w.data.topups.length}>
            {w.data.topups.map((topup) => (
              <tr key={topup.id}>
                <td className={td}>{dateTime(topup.created_at)}</td>
                <td className={td}>{topup.method === 'manual' ? 'Manual' : topup.rzp_mode === 'test' ? 'Razorpay (Test)' : 'Razorpay'}</td>
                <td className={tdNum}>{inr(topup.amount_inr, 2)}</td>
                <td className={td}><Pill s={topup.status} /></td>
                <td className={td}>{topup.receipt_no ?? topup.rzp_payment_id ?? '—'}</td>
              </tr>
            ))}
          </Table>
        </Section>
        <div className="grid gap-5 lg:grid-cols-2">
          <Section title="By task" flush>
            <Table head={['Task', 'Calls', 'Input', 'Output', 'Cost']} empty={!u.data.by_task.length}>
              {u.data.by_task.map((t: any) => <tr key={t.task}><td className={td}>{t.task === 'voice_live' ? 'Live voice' : words(t.task)}</td><td className={tdNum}>{t.calls}</td><td className={tdNum}>{num(t.input)}</td><td className={tdNum}>{num(t.output)}</td><td className={tdNum}>{inr(t.inr, 2)}</td></tr>)}
            </Table>
          </Section>
          <Section title="By model" flush>
            <Table head={['Model', 'Calls', 'Failed', 'Cost']} empty={!u.data.by_model.length}>
              {u.data.by_model.map((t: any, i: number) => <tr key={i}><td className={td}>{t.label ?? '-'}</td><td className={tdNum}>{t.calls}</td><td className={tdNum}>{t.failed}</td><td className={tdNum}>{inr(t.inr, 2)}</td></tr>)}
            </Table>
          </Section>
        </div>
        <Section title="Wallet ledger" flush>
          <Table head={['When', 'Entry', 'Amount', 'Balance', 'Note']} empty={!u.data.ledger.length}>
            {u.data.ledger.map((l: any, i: number) => <tr key={i}><td className={td}>{dateTime(l.at)}</td><td className={td}>{words(l.kind)}</td><td className={tdNum}>{inr(l.amount_inr, 4)}</td><td className={tdNum}>{inr(l.balance_after, 2)}</td><td className={td}>{l.note ?? ''}</td></tr>)}
          </Table>
        </Section>
      </Page>
    )}</Loadable>
  )
}
