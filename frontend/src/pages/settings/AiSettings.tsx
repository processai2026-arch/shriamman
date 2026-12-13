import { useState } from 'react'
import { Link } from 'react-router-dom'
import { toast } from 'sonner'
import { Bot, CheckCircle2, ChevronDown, CircleAlert, ExternalLink, KeyRound, Sparkles, Trash2, Wallet, Zap, Gem, Crown } from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { dateTime, inr, num } from '@/lib/format'
import { Choice, ErrorBox, Page, PageHeader, Section, Stat, Loadable } from '@/components/page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { BusyLabel } from '@/components/ui/loader'
import { cn } from '@/lib/utils'
import { AiAdvanced } from './AiModels'
import type { ReadingMode } from '@/components/DocumentUploadDialog'

/*
 * The AI assistant, set up in three steps: paste a key, test it, pick Free or Best quality.
 * The task-by-task routing and the model price list are folded under Advanced.
 */

const PROVIDERS: { key: string; name: string; tag: string; tagTone: 'free' | 'paid'; what: string; link: string; linkLabel: string; icon: any }[] = [
  { key: 'gemini', name: 'Google Gemini', tag: 'Recommended · free', tagTone: 'free', icon: Gem,
    what: 'Chat, reading bills and weighment slips, and Tamil or English voice notes.', link: 'https://aistudio.google.com/apikey', linkLabel: 'Get a free key' },
  { key: 'groq', name: 'Groq', tag: 'Backup · free', tagTone: 'free', icon: Zap,
    what: 'Answers when Gemini is busy. Text only.', link: 'https://console.groq.com/keys', linkLabel: 'Get a free key' },
  { key: 'gemini_paid', name: 'Google Gemini (paid)', tag: 'Paid · for go-live', tagTone: 'paid', icon: Gem,
    what: 'Gemini 3.8 Flash for chat, bills, slips and voice notes, on a Google Cloud (Vertex AI) or paid AI Studio key. Charged to the AI wallet. Live Talk keeps the free key.',
    link: 'https://console.cloud.google.com/apis/credentials', linkLabel: 'Get a key' },
  { key: 'anthropic', name: 'Claude', tag: 'Paid · for go-live', tagTone: 'paid', icon: Crown,
    what: 'The most careful answers for real work. Charged to the AI wallet.', link: 'https://console.anthropic.com/settings/keys', linkLabel: 'Get a key' },
]

const hasKey = (p: any) => Number(p?.keys ?? 0) > 0 || !!p?.server_key
const idsOf = (v: string | number[]) => (Array.isArray(v) ? v : String(v).replace(/[{}]/g, '').split(',').filter(Boolean).map(Number))

function ProviderCard({ p, provider, onSaved }: { p: (typeof PROVIDERS)[number]; provider: any; onSaved: () => void }) {
  const [key, setKey] = useState('')
  const [busy, setBusy] = useState<string | null>(null)
  const [result, setResult] = useState<{ ok: boolean; text: string } | null>(null)
  const keys = Number(provider?.keys ?? 0)
  const serverKey = !!provider?.server_key
  const save = async () => {
    setBusy('save'); setResult(null)
    try {
      await api(`/ai/providers/${p.key}/keys`, { method: 'PUT', body: { keys: [key.trim()], append: true } })
      setKey(''); onSaved()
      // Check the new key straight away, so a wrong paste shows now and not in the middle of work.
      const t = await api<any>(`/ai/providers/${p.key}/test`, { method: 'POST', body: {} })
      setResult(t.ok ? { ok: true, text: `Key saved and working. ${t.model} answered in ${(t.ms / 1000).toFixed(1)} s.` } : { ok: false, text: `Key saved, but the test failed: ${t.message}` })
    } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  const test = async () => {
    setBusy('test'); setResult(null)
    try {
      const t = await api<any>(`/ai/providers/${p.key}/test`, { method: 'POST', body: {} })
      setResult(t.ok ? { ok: true, text: `Working. ${t.model} answered in ${(t.ms / 1000).toFixed(1)} s${t.keys > 1 ? ` (key ${t.key_no} of ${t.keys})` : ''}.` } : { ok: false, text: t.message })
    } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  const remove = async () => {
    if (!confirm(`Remove the saved ${p.name} key${keys > 1 ? 's' : ''}? The assistant moves to the next AI in line.`)) return
    setBusy('remove'); setResult(null)
    try { await api(`/ai/providers/${p.key}/keys`, { method: 'PUT', body: { keys: [] } }); toast.success(`${p.name} key removed`); onSaved() } catch (e: any) { toast.error(e.message) } finally { setBusy(null) }
  }
  return (
    <div className="flex flex-col rounded-xl border bg-card p-5 shadow-sm">
      <div className="flex items-start gap-3">
        <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary"><p.icon className="h-5 w-5" /></span>
        <div className="min-w-0">
          <div className="font-semibold">{p.name}</div>
          <div className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1">
            <span className={cn('rounded-full px-2 py-0.5 text-[11px] font-medium', p.tagTone === 'free' ? 'bg-emerald-50 text-emerald-700' : 'bg-violet-50 text-violet-700')}>{p.tag}</span>
            {keys > 0 || serverKey
              ? <span className="inline-flex items-center gap-1 text-xs font-medium text-emerald-700"><CheckCircle2 className="h-3.5 w-3.5" />Connected{keys > 1 ? ` · ${keys} keys` : !keys ? ' (server key)' : ''}</span>
              : <span className="text-xs text-muted-foreground">Not connected</span>}
          </div>
        </div>
      </div>
      <p className="mt-3 text-sm text-muted-foreground">{p.what}</p>
      <div className="mt-4 flex gap-2">
        <Input type="password" autoComplete="off" value={key} onChange={(e) => setKey(e.target.value)} onKeyDown={(e) => e.key === 'Enter' && key.trim() && save()}
          placeholder={keys ? 'Paste another key (optional)' : 'Paste the key here'} aria-label={`${p.name} key`} />
        <Button onClick={save} disabled={!key.trim() || !!busy}><BusyLabel busy={busy === 'save'}>Save</BusyLabel></Button>
      </div>
      {result && (
        <p className={cn('mt-3 flex items-start gap-1.5 rounded-md px-3 py-2 text-xs', result.ok ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-800')}>
          {result.ok ? <CheckCircle2 className="mt-px h-3.5 w-3.5 shrink-0" /> : <CircleAlert className="mt-px h-3.5 w-3.5 shrink-0" />}{result.text}
        </p>
      )}
      <div className="mt-auto flex flex-wrap items-center gap-x-3 gap-y-1 pt-4 text-sm">
        <a href={p.link} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 font-medium text-primary hover:underline">{p.linkLabel}<ExternalLink className="h-3.5 w-3.5" /></a>
        {(keys > 0 || serverKey) && <>
          <span className="text-muted-foreground">·</span>
          <button onClick={test} disabled={!!busy} className="font-medium text-foreground hover:underline disabled:opacity-50">{busy === 'test' ? 'Testing…' : 'Test'}</button>
          {keys > 0 && <span className="text-muted-foreground">·</span>}
          {keys > 0 && <button onClick={remove} disabled={!!busy} className="inline-flex items-center gap-1 text-muted-foreground hover:text-destructive disabled:opacity-50"><Trash2 className="h-3.5 w-3.5" />Remove</button>}
        </>}
      </div>
    </div>
  )
}

function ModeCard({ active, title, sub, icon: Icon, warn, onPick, busy }: { active: boolean; title: string; sub: string; icon: any; warn?: string; onPick: () => void; busy: boolean }) {
  return (
    <button onClick={onPick} disabled={busy || active} aria-pressed={active}
      className={cn('flex w-full items-start gap-3 rounded-xl border p-4 text-left transition-colors', active ? 'border-primary bg-primary/5 ring-1 ring-primary' : 'bg-card hover:bg-muted/40')}>
      <span className={cn('mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full border-2', active ? 'border-primary' : 'border-muted-foreground/40')}>
        {active && <span className="h-2.5 w-2.5 rounded-full bg-primary" />}
      </span>
      <span className="min-w-0">
        <span className="flex items-center gap-1.5 font-semibold"><Icon className="h-4 w-4 text-primary" />{title}</span>
        <span className="mt-1 block text-sm text-muted-foreground">{sub}</span>
        {warn && <span className="mt-2 flex items-center gap-1 text-xs text-amber-700"><CircleAlert className="h-3.5 w-3.5" />{warn}</span>}
      </span>
    </button>
  )
}

const privacyModes = [
  { value: 'paid', label: 'Paid AI only' },
  { value: 'any', label: 'Any connected AI (testing)' },
  { value: 'off', label: 'Off' },
]

type Privacy = { mode: ReadingMode; automatic: boolean; accepted_name: string | null; accepted_at: string | null }

function DocumentPrivacySettings({ providers }: { providers: string[] }) {
  const q = useApi<Privacy>('/ai/document-privacy')
  const [mode, setMode] = useState<ReadingMode | null>(null)
  const [accept, setAccept] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const save = async () => {
    setBusy(true); setError('')
    try {
      q.setData(await api<Privacy>('/ai/document-privacy', { method: 'PUT', body: { mode: mode ?? undefined, accept } }))
      setMode(null); setAccept(false); toast.success('Document reading settings saved')
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }
  return <Section title="Reading documents with AI">
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => <div className="space-y-3 text-sm">
      <Choice value={mode ?? q.data?.mode ?? ''} onChange={(value) => setMode(value as ReadingMode)} options={privacyModes}
        ariaLabel="Reading documents with AI" className="max-w-sm" disabled={busy} />
      {q.data?.automatic && <p className="text-muted-foreground">The default changes to Paid AI only when a paid key is connected.</p>}
      <p>For reading or transcription, the full photo, PDF or recording goes to the AI service configured for that task. The original may contain personal details.</p>
      <p>{providers.length ? `These tasks can use ${providers.join(', ')}.` : 'Connect a service in AI settings to read documents or transcribe recordings.'} Free plans may use what you send to improve their AI. Use them with sample data.</p>
      <p>The ERP keeps the original file privately and redacts identity and bank numbers in extracted fields. Deal extraction can send the transcript as masked text to the configured text AI.</p>
      <p>Paid AI only skips free models. The owner must approve each bank file before sending it in this mode. With Off, files stay on the server and staff enter the figures by hand.</p>
      {(mode ?? q.data?.mode) === 'paid' && <p className="text-muted-foreground">For paid call transcription, add your billed Google Gemini connection and audio model under Advanced, then choose that model for Voice notes to text.</p>}
      {q.data?.accepted_at && <p className="text-muted-foreground">Accepted by {q.data.accepted_name ?? 'the owner'} on {dateTime(q.data.accepted_at)}.</p>}
      {!q.data?.accepted_at && <label className="flex items-start gap-2">
        <input type="checkbox" className="mt-1" checked={accept} onChange={(e) => setAccept(e.target.checked)} disabled={busy} />
        I accept how documents and recordings are shared and stored.
      </label>}
      {error && <ErrorBox>{error}</ErrorBox>}
      <Button onClick={() => void save()} disabled={busy || (!accept && (!mode || (mode === q.data?.mode && !q.data?.automatic)))}><BusyLabel busy={busy}>Save document settings</BusyLabel></Button>
    </div>}</Loadable>
  </Section>
}

type LiveModel = { provider: string; provider_label?: string; model_id: string; label: string }
const liveModelKey = (model: LiveModel) => `${model.provider}/${model.model_id}`
const noLiveModel = 'none'

function LiveVoiceSettings({ connected, enabled, selected, onSaved }: {
  connected: boolean; enabled: boolean; selected: LiveModel | undefined; onSaved: () => void
}) {
  const models = useApi<LiveModel[]>(connected ? '/ai/live-voice/models' : null)
  const [toggle, setToggle] = useState<boolean | null>(null)
  const [choice, setChoice] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const saved = selected ? liveModelKey(selected) : noLiveModel
  const available = (connected ? models.data ?? [] : [])
  const options = selected && !available.some((m) => liveModelKey(m) === saved) ? [selected, ...available] : available
  // The owner's chosen default: Gemini 4 Live, offered until another model is saved.
  const preferred = selected ? undefined : available.find((m) => m.model_id.replace(/^models\//, '') === 'gemini-4-live')
  const current = choice ?? (preferred ? liveModelKey(preferred) : saved)
  const newModel = current !== saved
  const save = async () => {
    setBusy(true); setError('')
    try {
      const model = current === noLiveModel ? null : available.find((m) => liveModelKey(m) === current)
      await api('/ai/live-voice', { method: 'PUT', body: { enabled: toggle ?? enabled, ...(newModel && { model }) } })
      onSaved(); setToggle(null); setChoice(null)
      toast.success('Live voice settings saved')
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }
  return <Section title="Live voice">
    <div className="max-w-xl space-y-3 text-sm">
      <p>Live voice sends conversation audio to Google. The agent may share party and broker names with Google so it can say them aloud. Use free keys with sample data.</p>
      <Choice ariaLabel="Live voice" className="max-w-xs" value={(toggle ?? enabled) ? 'on' : 'off'} disabled={busy}
        onChange={(value) => setToggle(value === 'on')} options={[{ value: 'off', label: 'Off' }, { value: 'on', label: 'On' }]} />
      <label className="block max-w-md space-y-1">
        <span className="font-medium">Gemini Live model</span>
        <Choice ariaLabel="Gemini Live model" value={current} disabled={busy} onChange={setChoice} options={[
          { value: noLiveModel, label: 'No model selected' },
          ...options.map((m) => ({ value: liveModelKey(m), label: m.provider_label ? `${m.label} · ${m.provider_label}` : m.label })),
        ]} />
      </label>
      {!connected && <p className="text-muted-foreground">Connect a Google Gemini key to find Live voice models.</p>}
      {connected && models.loading && <p className="text-muted-foreground" role="status">Checking available models…</p>}
      {connected && !models.loading && models.data?.length === 0 && <p className="text-muted-foreground">The connected Gemini keys did not list any Live voice models.</p>}
      {connected && models.error && <ErrorBox>{models.error}</ErrorBox>}
      {error && <ErrorBox>{error}</ErrorBox>}
      <div className="flex flex-wrap gap-2">
        <Button onClick={() => void save()} disabled={busy || (!newModel && (toggle === null || toggle === enabled))}><BusyLabel busy={busy}>Save Live voice</BusyLabel></Button>
        {connected && <Button variant="outline" onClick={() => void models.reload()} disabled={models.loading || busy}>Refresh models</Button>}
      </div>
      <p className="text-muted-foreground">Set token prices for your chosen model under Advanced.</p>
    </div>
  </Section>
}

type AgentPreferences = {
  reply_language: string; live_voice: string; live_listening: string; live_design: string
  languages: { value: string; label: string }[]; voices: { name: string; style: string }[]
  listening: { value: string; label: string; hint: string }[]
  designs: { value: string; label: string; hint: string }[]
}
const googleVoice = 'google-default'

/** How the agent speaks in Chat and Live Talk: one reply language, the voice Live Talk uses and how it listens. */
function AgentVoiceSettings() {
  const q = useApi<AgentPreferences>('/ai/agent-preferences')
  const [language, setLanguage] = useState<string | null>(null)
  const [voice, setVoice] = useState<string | null>(null)
  const [listening, setListening] = useState<string | null>(null)
  const [design, setDesign] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const savedVoice = q.data?.live_voice || googleVoice
  const currentLanguage = language ?? q.data?.reply_language ?? ''
  const currentVoice = voice ?? savedVoice
  const currentListening = listening ?? q.data?.live_listening ?? ''
  const currentDesign = design ?? q.data?.live_design ?? ''
  const changed = !!q.data && (currentLanguage !== q.data.reply_language || currentVoice !== savedVoice || currentListening !== q.data.live_listening
    || currentDesign !== q.data.live_design)
  const save = async () => {
    setBusy(true); setError('')
    try {
      await api('/ai/agent-preferences', { method: 'PUT', body: { reply_language: currentLanguage, live_voice: currentVoice === googleVoice ? '' : currentVoice, live_listening: currentListening, live_design: currentDesign } })
      q.reload(); setLanguage(null); setVoice(null); setListening(null); setDesign(null)
      toast.success('The agent will speak this way from the next message or Talk session')
    } catch (e) { setError((e as Error).message) } finally { setBusy(false) }
  }
  return <Section title="How the agent speaks">
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => <div className="max-w-xl space-y-3 text-sm">
      <p>The agent replies in this language in Chat and Live Talk, whatever language you type or speak in.</p>
      <div className="grid gap-1.5">
        <span className="font-medium">Reply language</span>
        <Choice variant="chips" ariaLabel="Reply language" value={currentLanguage} disabled={busy} onChange={setLanguage}
          options={(q.data?.languages ?? []).map((l) => ({ value: l.value, label: l.label }))} />
      </div>
      <div className="grid gap-1.5">
        <span className="font-medium">Live Talk voice</span>
        <Choice ariaLabel="Live Talk voice" className="max-w-xs" value={currentVoice} disabled={busy} onChange={setVoice} options={[
          { value: googleVoice, label: 'Google default voice' },
          ...(q.data?.voices ?? []).map((v) => ({ value: v.name, label: v.name, hint: v.style })),
        ]} />
      </div>
      <p className="text-muted-foreground">These are Google’s Gemini voices; each speaks Tamil, Tanglish and English. You can listen to them in Google AI Studio. A new voice is used from the next Talk session.</p>
      <div className="grid gap-1.5">
        <span className="font-medium">Live Talk listening</span>
        <Choice variant="chips" ariaLabel="Live Talk listening" value={currentListening} disabled={busy} onChange={setListening}
          options={(q.data?.listening ?? []).map((l) => ({ value: l.value, label: l.label }))} />
        <p className="text-muted-foreground">{q.data?.listening.find((l) => l.value === currentListening)?.hint}
          {' '}While the agent is speaking, the microphone waits until you speak over it for a moment, so it does not hear itself. Used from the next Talk session.</p>
      </div>
      <div className="grid gap-1.5">
        <span className="font-medium">Live Talk design</span>
        <Choice variant="chips" ariaLabel="Live Talk design" value={currentDesign} disabled={busy} onChange={setDesign}
          options={(q.data?.designs ?? []).map((d) => ({ value: d.value, label: d.label }))} />
        <p className="text-muted-foreground">{q.data?.designs.find((d) => d.value === currentDesign)?.hint} Used from the next Talk session.</p>
      </div>
      {error && <ErrorBox>{error}</ErrorBox>}
      <Button onClick={() => void save()} disabled={busy || !changed}><BusyLabel busy={busy}>Save</BusyLabel></Button>
    </div>}</Loadable>
  </Section>
}

export default function AiSettings() {
  const q = useApi<any>('/ai/models')
  const w = useApi<any>('/wallet')
  const u = useApi<any>('/wallet/usage?days=30')
  const [busy, setBusy] = useState(false)
  const [advanced, setAdvanced] = useState(false)
  const pick = async (preset: 'free' | 'quality') => {
    setBusy(true)
    try { await api('/ai/preset', { method: 'PUT', body: { preset } }); toast.success(preset === 'free' ? 'Using the free AI for testing' : 'Using the best-quality AI'); q.reload() }
    catch (e: any) { toast.error(e.message) } finally { setBusy(false) }
  }
  return (
    <Loadable loading={q.loading && !q.data} error={q.error}>{() => {
      const d = q.data
      const prov = Object.fromEntries(d.providers.map((p: any) => [p.key, p]))
      const byId = Object.fromEntries(d.models.map((m: any) => [m.id, m]))
      const chat = d.routes.find((r: any) => r.task === 'agent_chat')
      const voiceRoute = d.routes.find((r: any) => r.task === 'voice_live')
      const documentProviders = [...new Set<string>(d.routes
        .filter((r: any) => ['ocr_document', 'voice_transcribe', 'extract_entities'].includes(r.task))
        .flatMap((r: any) => idsOf(r.model_ids).map((id) => byId[id]?.provider))
        .filter((key: string) => key && prov[key]?.is_active && hasKey(prov[key]))
        .map((key: string) => prov[key].label))]
      const quality = chat?.mode === 'production'
      // Who answers a chat now: the first model in line whose provider has a key (the built-in one needs none).
      const answering = chat ? idsOf(chat.model_ids).map((id) => byId[id]).find((m: any) => m && (m.provider === 'scripted' || hasKey(prov[m.provider]))) : null
      const live = answering && answering.provider !== 'scripted'
      const spent = (u.data?.by_day ?? []).reduce((a: number, x: any) => a + Number(x.inr), 0)
      const calls = (u.data?.by_day ?? []).reduce((a: number, x: any) => a + Number(x.calls), 0)
      return (
        <Page className="max-w-5xl">
          <PageHeader back="/settings" title="AI assistant" sub="Connect an AI, test it, and choose free or best quality. That is all the assistant needs." />

          <div className={cn('flex items-start gap-3 rounded-xl border p-4', live ? 'border-emerald-200 bg-emerald-50' : 'border-amber-200 bg-amber-50')}>
            {live ? <Sparkles className="mt-0.5 h-5 w-5 shrink-0 text-emerald-700" /> : <Bot className="mt-0.5 h-5 w-5 shrink-0 text-amber-700" />}
            <div className="text-sm">
              {live ? <>
                <div className="font-semibold text-emerald-900">The assistant is on: {answering.label} answers first</div>
                <div className="text-emerald-800">If it is busy or out of free quota, the next connected AI answers, so work never stops.</div>
              </> : <>
                <div className="font-semibold text-amber-900">No AI connected yet: the assistant gives built-in test replies</div>
                <div className="text-amber-800">Get a free Google Gemini key (2 minutes, no card needed) and paste it below.</div>
              </>}
            </div>
          </div>

          <Section title={<span className="inline-flex items-center gap-2"><KeyRound className="h-4 w-4" />1. Connect an AI</span>}>
            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
              {PROVIDERS.map((p) => <ProviderCard key={p.key} p={p} provider={prov[p.key]} onSaved={q.reload} />)}
            </div>
            <p className="mt-4 text-xs text-muted-foreground">Keys are encrypted on the server and never shown again. Free keys have a daily limit; paste a second key to add more room.</p>
          </Section>

          <Section title={<span className="inline-flex items-center gap-2"><Sparkles className="h-4 w-4" />2. Choose how it answers</span>}>
            <div className="grid gap-3 md:grid-cols-2">
              <ModeCard active={!quality} busy={busy} onPick={() => pick('free')} icon={Gem} title="Free (testing)"
                sub="Gemini first, Groq as backup. No cost. Free plans may use what you send to improve their AI, so use this with sample data." />
              <ModeCard active={quality} busy={busy} onPick={() => pick('quality')} icon={Crown} title="Best quality (paid)"
                sub="Gemini 3.8 Flash on the paid Google key for chat, bills, slips and voice notes, with Claude as backup when connected. Live Talk keeps its own model and key. Each answer is charged to the AI wallet."
                warn={!hasKey(prov.gemini_paid) ? 'Connect the paid Google Gemini key above first; until then the free Gemini answers.' : undefined} />
            </div>
          </Section>

          <DocumentPrivacySettings providers={documentProviders} />
          <LiveVoiceSettings enabled={d.live_voice_enabled} selected={voiceRoute && byId[idsOf(voiceRoute.model_ids)[0]]}
            connected={d.providers.some((p: any) => p.kind === 'gemini' && p.is_active && hasKey(p))} onSaved={q.reload} />
          <AgentVoiceSettings />

          <Section title={<span className="inline-flex items-center gap-2"><Wallet className="h-4 w-4" />AI wallet</span>}
            actions={<Button asChild variant="outline" size="sm"><Link to="/settings/wallet">Usage details</Link></Button>}>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
              <Stat label="Balance" value={w.data ? inr(w.data.available_inr, 2) : undefined} tone={w.data?.low ? 'warn' : 'good'} hint={w.data?.low ? 'Low: ask Kynetropo to top up' : 'Free AI costs nothing'} />
              <Stat label="Spent, last 30 days" value={u.data ? inr(spent, 2) : undefined} />
              <Stat label="AI answers, last 30 days" value={u.data ? num(calls) : undefined} />
            </div>
          </Section>

          <div>
            <button onClick={() => setAdvanced((a) => !a)} className="inline-flex items-center gap-1.5 text-sm font-medium text-muted-foreground hover:text-foreground" aria-expanded={advanced}>
              <ChevronDown className={cn('h-4 w-4 transition-transform', advanced && 'rotate-180')} />Advanced: AI per task and model prices (for Kynetropo support)
            </button>
            {advanced && <div className="mt-4"><AiAdvanced d={d} reload={q.reload} /></div>}
          </div>
        </Page>
      )
    }}</Loadable>
  )
}
