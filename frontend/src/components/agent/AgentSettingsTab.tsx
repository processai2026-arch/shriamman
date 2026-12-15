import { useRef, useState, type ReactNode } from 'react'
import { toast } from 'sonner'
import {
  AudioLines,
  Bot,
  Building2,
  Check,
  CheckCircle2,
  ChevronDown,
  CircleAlert,
  Crown,
  ExternalLink,
  Factory,
  FileText,
  Gem,
  Hand,
  Headphones,
  KeyRound,
  RefreshCw,
  Search,
  ShieldCheck,
  Sparkles,
  Trash2,
  Volume2,
  Wallet,
  X,
  Zap,
} from 'lucide-react'
import { api } from '@/lib/api'
import { useApi } from '@/lib/useApi'
import { dateTime, inr, num } from '@/lib/format'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { BusyLabel, SectionLoader } from '@/components/ui/loader'
import { cn } from '@/lib/utils'
import type { ReadingMode } from '@/components/DocumentUploadDialog'

type ProviderMeta = {
  key: string
  name: string
  tag: string
  tagTone: 'free' | 'paid'
  what: string
  link: string
  linkLabel: string
  icon: typeof Gem
}

const PROVIDERS: ProviderMeta[] = [
  {
    key: 'gemini',
    name: 'Google Gemini',
    tag: 'Recommended · free',
    tagTone: 'free',
    icon: Gem,
    what: 'Chat, reading bills and weighment slips, and Tamil or English voice notes.',
    link: 'https://aistudio.google.com/apikey',
    linkLabel: 'Get a free key',
  },
  {
    key: 'groq',
    name: 'Groq',
    tag: 'Backup · free',
    tagTone: 'free',
    icon: Zap,
    what: 'Answers when Gemini is busy. Text only.',
    link: 'https://console.groq.com/keys',
    linkLabel: 'Get a free key',
  },
  {
    key: 'gemini_paid',
    name: 'Google Gemini (paid)',
    tag: 'Paid · for go-live',
    tagTone: 'paid',
    icon: Gem,
    what: 'Gemini 3.8 Flash for chat, bills, slips and voice notes, on a Google Cloud (Vertex AI) or paid AI Studio key. Charged to the AI wallet. Live Talk keeps the free key.',
    link: 'https://console.cloud.google.com/apis/credentials',
    linkLabel: 'Get a key',
  },
  {
    key: 'anthropic',
    name: 'Claude',
    tag: 'Paid · for go-live',
    tagTone: 'paid',
    icon: Crown,
    what: 'The most careful answers for real work. Charged to the AI wallet.',
    link: 'https://console.anthropic.com/settings/keys',
    linkLabel: 'Get a key',
  },
]

type AgentPreferences = {
  reply_language: string
  live_voice: string
  live_listening: string
  live_design: string
  languages: { value: string; label: string }[]
  voices: { name: string; style: string }[]
  listening: { value: string; label: string; hint: string }[]
  designs: { value: string; label: string; hint: string }[]
}

type LiveModel = {
  provider: string
  provider_label?: string
  model_id: string
  label: string
}

type Privacy = {
  mode: ReadingMode
  automatic: boolean
  accepted_name: string | null
  accepted_at: string | null
}

type AiProviderRow = {
  key: string
  label: string
  kind: string
  base_url?: string | null
  is_active: boolean
  keys: number
  server_key?: boolean
}

type AiModelRow = LiveModel & {
  id: number
  provider_id?: number
}

type AiRouteRow = {
  task: string
  mode?: string
  model_ids: string | number[]
}

type AiModelsResponse = {
  live_voice_enabled: boolean
  providers: AiProviderRow[]
  models: AiModelRow[]
  routes: AiRouteRow[]
}

type WalletOverview = {
  available_inr: number | string
  low?: boolean
}

type WalletUsage = {
  by_day?: { day: string; inr: number | string; calls: number | string }[]
}

const NO_LIVE_MODEL = 'none'

const hasKey = (p?: AiProviderRow | null) => Number(p?.keys ?? 0) > 0 || !!p?.server_key

const idsOf = (v: string | number[] | undefined | null) =>
  Array.isArray(v)
    ? v
    : String(v ?? '')
        .replace(/[{}]/g, '')
        .split(',')
        .filter(Boolean)
        .map(Number)

const liveModelKey = (model: LiveModel) => `${model.provider}/${model.model_id}`

function listeningIcon(value: string) {
  switch (value) {
    case 'office':
      return Building2
    case 'mill':
      return Factory
    case 'headset':
      return Headphones
    case 'hold':
      return Hand
    default:
      return Volume2
  }
}

function SettingsCard({
  icon: Icon,
  title,
  subtitle,
  right,
  children,
}: {
  icon: typeof AudioLines
  title: string
  subtitle?: string
  right?: ReactNode
  children: ReactNode
}) {
  return (
    <section className="overflow-hidden rounded-2xl border border-border/80 bg-card text-card-foreground shadow-sm">
      <div className="flex items-center justify-between gap-3 border-b border-border/70 bg-muted/35 px-4 py-3">
        <div className="flex min-w-0 items-center gap-2.5">
          <span className="grid h-8 w-8 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary">
            <Icon className="h-4 w-4" />
          </span>
          <div className="min-w-0">
            <h3 className="truncate text-[14px] font-semibold leading-tight text-foreground">{title}</h3>
            {subtitle && <p className="mt-0.5 truncate text-[11.5px] text-muted-foreground">{subtitle}</p>}
          </div>
        </div>
        {right}
      </div>
      <div className="space-y-4 p-4">{children}</div>
    </section>
  )
}

function InlineError({ message }: { message: string }) {
  return (
    <div
      role="alert"
      className="flex items-start gap-2 rounded-xl border border-destructive/30 bg-destructive/5 px-3 py-2.5 text-xs text-destructive"
    >
      <CircleAlert className="mt-0.5 h-3.5 w-3.5 shrink-0" />
      <span className="min-w-0 break-words">{message}</span>
    </div>
  )
}

/** Card 1: Voice & Noise Area (`How the agent speaks`) */
function VoiceAndNoiseCard() {
  const q = useApi<AgentPreferences>('/ai/agent-preferences')
  const [language, setLanguage] = useState<string | null>(null)
  const [voice, setVoice] = useState<string | null>(null)
  const [listening, setListening] = useState<string | null>(null)
  const [design, setDesign] = useState<string | null>(null)
  const [voiceOpen, setVoiceOpen] = useState(false)
  const [voiceQuery, setVoiceQuery] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const voiceSearchRef = useRef<HTMLInputElement>(null)

  const savedVoice = q.data?.live_voice ?? ''
  const currentLanguage = language ?? q.data?.reply_language ?? ''
  const currentVoice = voice ?? savedVoice
  const currentListening = listening ?? q.data?.live_listening ?? ''
  const currentDesign = design ?? q.data?.live_design ?? ''

  const changed = Boolean(
    q.data &&
      (currentLanguage !== q.data.reply_language ||
        currentVoice !== savedVoice ||
        currentListening !== q.data.live_listening ||
        currentDesign !== q.data.live_design),
  )

  const selectedVoiceObj = (q.data?.voices ?? []).find((v) => v.name === currentVoice)
  const normalizedQuery = voiceQuery.trim().toLowerCase()
  const showGoogleDefault = !normalizedQuery || 'google default voice automatic'.includes(normalizedQuery)
  const filteredVoices = (q.data?.voices ?? []).filter((v) => {
    if (!normalizedQuery) return true
    const hay = `${v.name} ${v.style}`.toLowerCase()
    return normalizedQuery.split(/\s+/).every((tok) => hay.includes(tok))
  })

  const toggleVoicePicker = () => {
    setVoiceOpen((prev) => {
      const next = !prev
      if (next) {
        setVoiceQuery('')
        setTimeout(() => voiceSearchRef.current?.focus(), 40)
      }
      return next
    })
  }

  const pickVoice = (value: string) => {
    setVoice(value)
    setVoiceOpen(false)
    setVoiceQuery('')
  }

  const save = async () => {
    setBusy(true)
    setError('')
    try {
      const updated = await api<AgentPreferences>('/ai/agent-preferences', {
        method: 'PUT',
        body: {
          reply_language: currentLanguage,
          live_voice: currentVoice,
          live_listening: currentListening,
          live_design: currentDesign,
        },
      })
      q.setData(updated)
      void q.reload()
      setLanguage(null)
      setVoice(null)
      setListening(null)
      setDesign(null)
      toast.success('Voice & listening settings saved — applies from the next message or Talk session')
    } catch (e) {
      setError((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  const designHint = q.data?.designs.find((d) => d.value === currentDesign)?.hint

  return (
    <SettingsCard
      icon={AudioLines}
      title="How the agent speaks"
      subtitle="Noise area, Live Talk voice & reply language"
    >
      {q.loading && !q.data ? (
        <SectionLoader label="Loading voice settings" className="py-6" />
      ) : q.error && !q.data ? (
        <InlineError message={q.error} />
      ) : (
        <div className="space-y-4 text-sm">
          {/* 1. Noise area / Listening mode */}
          <div className="space-y-2">
            <div className="flex items-center justify-between gap-2">
              <span className="text-[13px] font-semibold text-foreground">Noise area &amp; listening mode</span>
            </div>
            <div role="radiogroup" aria-label="Noise area and listening mode" className="grid grid-cols-2 gap-2">
              {(q.data?.listening ?? []).map((item) => {
                const active = currentListening === item.value
                const Icon = listeningIcon(item.value)
                return (
                  <button
                    key={item.value}
                    type="button"
                    role="radio"
                    aria-checked={active}
                    disabled={busy}
                    onClick={() => setListening(item.value)}
                    className={cn(
                      'flex min-h-[44px] flex-col items-start gap-1.5 rounded-xl border p-3 text-left transition-all disabled:opacity-50',
                      active
                        ? 'border-primary bg-primary/[0.08] ring-1 ring-primary/40'
                        : 'border-border bg-background hover:border-primary/40 hover:bg-muted/40',
                    )}
                  >
                    <span className="flex w-full items-center justify-between gap-2">
                      <span
                        className={cn(
                          'grid h-8 w-8 shrink-0 place-items-center rounded-lg transition-colors',
                          active ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground',
                        )}
                      >
                        <Icon className="h-4 w-4" />
                      </span>
                      <span
                        className={cn(
                          'grid h-4 w-4 shrink-0 place-items-center rounded-full border',
                          active ? 'border-primary bg-primary text-primary-foreground' : 'border-muted-foreground/40',
                        )}
                        aria-hidden="true"
                      >
                        {active && <Check className="h-3 w-3" strokeWidth={3} />}
                      </span>
                    </span>
                    <span className="text-[13px] font-semibold leading-tight text-foreground">{item.label}</span>
                    <span className="text-[11.5px] leading-snug text-muted-foreground">{item.hint}</span>
                  </button>
                )
              })}
            </div>
            <p className="text-xs leading-relaxed text-muted-foreground">
              While the agent speaks, the mic waits until you talk over it so it never hears itself. Applies from the next Talk session.
            </p>
          </div>

          {/* 2. Live Talk voice (expandable + searchable) */}
          <div className="space-y-2">
            <span className="block text-[13px] font-semibold text-foreground">Live Talk voice</span>
            <button
              type="button"
              disabled={busy}
              aria-expanded={voiceOpen}
              onClick={toggleVoicePicker}
              className={cn(
                'flex min-h-[44px] w-full items-center justify-between gap-2.5 rounded-xl border bg-background px-3.5 py-2.5 text-left transition-colors disabled:opacity-50',
                voiceOpen ? 'border-primary ring-1 ring-primary/30' : 'border-border hover:border-primary/40 hover:bg-muted/30',
              )}
            >
              <span className="flex min-w-0 flex-1 items-center gap-2">
                <Volume2 className="h-4 w-4 shrink-0 text-primary" />
                <span className="truncate text-[13.5px] font-semibold text-foreground">
                  {currentVoice ? (selectedVoiceObj?.name ?? currentVoice) : 'Google default voice'}
                </span>
                {currentVoice && selectedVoiceObj?.style ? (
                  <span className="shrink-0 rounded-full bg-primary/10 px-2 py-0.5 text-[11px] font-medium text-primary">
                    {selectedVoiceObj.style}
                  </span>
                ) : !currentVoice ? (
                  <span className="shrink-0 rounded-full bg-muted px-2 py-0.5 text-[11px] font-medium text-muted-foreground">
                    Default
                  </span>
                ) : null}
              </span>
              <ChevronDown
                className={cn('h-4 w-4 shrink-0 text-muted-foreground transition-transform', voiceOpen && 'rotate-180')}
              />
            </button>

            {voiceOpen && (
              <div className="overflow-hidden rounded-xl border border-border bg-background shadow-sm ai-fade-in">
                <div className="flex items-center gap-2 border-b bg-muted/35 px-3 py-2">
                  <Search className="h-4 w-4 shrink-0 text-muted-foreground" />
                  <input
                    ref={voiceSearchRef}
                    type="text"
                    value={voiceQuery}
                    onChange={(e) => setVoiceQuery(e.target.value)}
                    placeholder="Search voice or style (e.g. Kore, Warm)…"
                    aria-label="Search Live Talk voices"
                    className="min-w-0 flex-1 bg-transparent text-base outline-none placeholder:text-muted-foreground sm:text-sm"
                  />
                  {voiceQuery && (
                    <button
                      type="button"
                      aria-label="Clear voice search"
                      onClick={() => setVoiceQuery('')}
                      className="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    >
                      <X className="h-3.5 w-3.5" />
                    </button>
                  )}
                </div>

                <div
                  role="listbox"
                  aria-label="Live Talk voices"
                  className="max-h-60 divide-y divide-border/60 overflow-y-auto ai-scroll"
                >
                  {showGoogleDefault && (
                    <button
                      type="button"
                      role="option"
                      aria-selected={currentVoice === ''}
                      onClick={() => pickVoice('')}
                      className={cn(
                        'flex min-h-[44px] w-full items-center justify-between gap-2.5 px-3 py-2 text-left transition-colors hover:bg-primary/[0.06]',
                        currentVoice === '' && 'bg-primary/[0.08]',
                      )}
                    >
                      <span className="flex min-w-0 flex-1 items-center gap-2">
                        <span className="truncate text-[13.5px] font-medium text-foreground">Google default voice</span>
                        <span className="shrink-0 rounded-full bg-muted px-2 py-0.5 text-[11px] font-medium text-muted-foreground">
                          Automatic
                        </span>
                      </span>
                      {currentVoice === '' && <Check className="h-4 w-4 shrink-0 text-primary" />}
                    </button>
                  )}

                  {filteredVoices.map((v) => {
                    const selected = currentVoice === v.name
                    return (
                      <button
                        key={v.name}
                        type="button"
                        role="option"
                        aria-selected={selected}
                        onClick={() => pickVoice(v.name)}
                        className={cn(
                          'flex min-h-[44px] w-full items-center justify-between gap-2.5 px-3 py-2 text-left transition-colors hover:bg-primary/[0.06]',
                          selected && 'bg-primary/[0.08]',
                        )}
                      >
                        <span className="min-w-0 flex-1 truncate text-[13.5px]">
                          <span className="font-medium text-foreground">{v.name}</span>
                          <span className="text-muted-foreground"> · {v.style}</span>
                        </span>
                        {selected && <Check className="h-4 w-4 shrink-0 text-primary" />}
                      </button>
                    )
                  })}

                  {!showGoogleDefault && filteredVoices.length === 0 && (
                    <p className="px-3 py-4 text-center text-xs text-muted-foreground">
                      No voices match “{voiceQuery.trim()}”.
                    </p>
                  )}
                </div>
              </div>
            )}

            <p className="text-xs leading-relaxed text-muted-foreground">
              Google Gemini voices — each speaks Tamil, Tanglish and English. Applies from the next Talk session.
            </p>
          </div>

          {/* 3. Reply language */}
          <div className="space-y-2">
            <div>
              <span className="block text-[13px] font-semibold text-foreground">Reply language</span>
              <p className="mt-0.5 text-xs text-muted-foreground">
                Used in Chat and Live Talk, whatever language you type or speak.
              </p>
            </div>
            <div role="radiogroup" aria-label="Reply language" className="grid grid-cols-2 gap-2">
              {(q.data?.languages ?? []).map((lang) => {
                const active = currentLanguage === lang.value
                return (
                  <button
                    key={lang.value}
                    type="button"
                    role="radio"
                    aria-checked={active}
                    disabled={busy}
                    onClick={() => setLanguage(lang.value)}
                    className={cn(
                      'flex min-h-[44px] items-center justify-between gap-2 rounded-xl border px-3 py-2 text-left transition-all disabled:opacity-50',
                      active
                        ? 'border-primary bg-primary/[0.08] ring-1 ring-primary/40'
                        : 'border-border bg-background hover:border-primary/40 hover:bg-muted/40',
                    )}
                  >
                    <span className="min-w-0 flex-1 break-words text-[13px] font-medium leading-snug text-foreground">
                      {lang.label}
                    </span>
                    <span
                      className={cn(
                        'grid h-4 w-4 shrink-0 place-items-center rounded-full border',
                        active ? 'border-primary bg-primary text-primary-foreground' : 'border-muted-foreground/40',
                      )}
                      aria-hidden="true"
                    >
                      {active && <Check className="h-3 w-3" strokeWidth={3} />}
                    </span>
                  </button>
                )
              })}
            </div>
          </div>

          {/* 4. Live Talk design */}
          <div className="space-y-2">
            <span className="block text-[13px] font-semibold text-foreground">Live Talk design</span>
            <div role="radiogroup" aria-label="Live Talk design" className="grid grid-cols-1 gap-2 sm:grid-cols-3">
              {(q.data?.designs ?? []).map((item) => {
                const active = currentDesign === item.value
                return (
                  <button
                    key={item.value}
                    type="button"
                    role="radio"
                    aria-checked={active}
                    disabled={busy}
                    onClick={() => setDesign(item.value)}
                    className={cn(
                      'flex min-h-[44px] items-center justify-between gap-2 rounded-xl border px-3 py-2 text-left transition-all disabled:opacity-50',
                      active
                        ? 'border-primary bg-primary/[0.08] ring-1 ring-primary/40'
                        : 'border-border bg-background hover:border-primary/40 hover:bg-muted/40',
                    )}
                  >
                    <span className="min-w-0 flex-1 break-words text-[13px] font-medium leading-snug text-foreground">
                      {item.label}
                    </span>
                    <span
                      className={cn(
                        'grid h-4 w-4 shrink-0 place-items-center rounded-full border',
                        active ? 'border-primary bg-primary text-primary-foreground' : 'border-muted-foreground/40',
                      )}
                      aria-hidden="true"
                    >
                      {active && <Check className="h-3 w-3" strokeWidth={3} />}
                    </span>
                  </button>
                )
              })}
            </div>
            <p className="text-xs leading-relaxed text-muted-foreground">
              {designHint ? `${designHint} ` : ''}Applies from the next Talk session.
            </p>
          </div>

          {error && <InlineError message={error} />}

          <Button
            type="button"
            onClick={() => void save()}
            disabled={busy || !changed}
            className="h-10 w-full rounded-xl sm:w-auto"
          >
            <BusyLabel busy={busy}>Save voice &amp; noise settings</BusyLabel>
          </Button>
        </div>
      )}
    </SettingsCard>
  )
}

/** Card 2: Live Talk & Model (`Live voice`) */
function LiveVoiceCard({
  connected,
  enabled,
  selected,
  metaLoading,
  metaError,
  onSaved,
}: {
  connected: boolean
  enabled: boolean
  selected: LiveModel | undefined
  metaLoading: boolean
  metaError: string | null
  onSaved: () => void
}) {
  const models = useApi<LiveModel[]>(connected ? '/ai/live-voice/models' : null)
  const [toggle, setToggle] = useState<boolean | null>(null)
  const [choice, setChoice] = useState<string | null>(null)
  const [pickerOpen, setPickerOpen] = useState(false)
  const [modelQuery, setModelQuery] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const isEnabled = toggle ?? enabled
  const saved = selected ? liveModelKey(selected) : NO_LIVE_MODEL
  const available = connected ? models.data ?? [] : []
  const options = selected && !available.some((m) => liveModelKey(m) === saved) ? [selected, ...available] : available
  // Preferred default: Gemini 4 Live, offered until another model is saved.
  const preferred = selected ? undefined : available.find((m) => m.model_id.replace(/^models\//, '') === 'gemini-4-live')
  const current = choice ?? (preferred ? liveModelKey(preferred) : saved)
  const newModel = current !== saved
  const hasChanges = newModel || (toggle !== null && toggle !== enabled)

  const selectedModelObj = options.find((m) => liveModelKey(m) === current)
  const currentModelLabel = selectedModelObj
    ? selectedModelObj.provider_label
      ? `${selectedModelObj.label} · ${selectedModelObj.provider_label}`
      : selectedModelObj.label
    : 'No model selected'

  const qNorm = modelQuery.trim().toLowerCase()
  const filteredOptions = options.filter((m) => {
    if (!qNorm) return true
    const hay = `${m.label} ${m.provider_label ?? ''} ${m.model_id}`.toLowerCase()
    return qNorm.split(/\s+/).every((t) => hay.includes(t))
  })

  const save = async () => {
    setBusy(true)
    setError('')
    try {
      const model =
        current === NO_LIVE_MODEL
          ? null
          : available.find((m) => liveModelKey(m) === current) ??
            options.find((m) => liveModelKey(m) === current) ??
            null
      await api('/ai/live-voice', {
        method: 'PUT',
        body: { enabled: isEnabled, ...(newModel && { model }) },
      })
      onSaved()
      setToggle(null)
      setChoice(null)
      toast.success('Live voice settings saved')
    } catch (e) {
      setError((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <SettingsCard
      icon={AudioLines}
      title="Live voice"
      subtitle="Turn Live Talk on or off & pick Gemini Live model"
      right={
        !metaLoading && !metaError ? (
          <span
            className={cn(
              'shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-semibold',
              isEnabled ? 'bg-emerald-50 text-emerald-700' : 'bg-muted text-muted-foreground',
            )}
          >
            {isEnabled ? 'On' : 'Off'}
          </span>
        ) : null
      }
    >
      {metaLoading ? (
        <SectionLoader label="Loading Live voice settings" className="py-5" />
      ) : metaError ? (
        <InlineError message={metaError} />
      ) : (
        <div className="space-y-3.5 text-sm">
          <p className="text-xs leading-relaxed text-muted-foreground">
            Live voice sends conversation audio to Google and may share party and broker names so the agent can say them aloud. Use free keys with sample data.
          </p>

          <div role="radiogroup" aria-label="Live voice" className="grid grid-cols-2 gap-1 rounded-xl border bg-muted/40 p-1">
            {[
              { value: false, label: 'Off' },
              { value: true, label: 'On' },
            ].map((opt) => {
              const active = isEnabled === opt.value
              return (
                <button
                  key={String(opt.value)}
                  type="button"
                  role="radio"
                  aria-checked={active}
                  disabled={busy}
                  onClick={() => setToggle(opt.value)}
                  className={cn(
                    'min-h-[44px] rounded-lg px-3 text-sm font-semibold transition-colors disabled:opacity-50',
                    active ? 'bg-primary text-primary-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
                  )}
                >
                  {opt.label}
                </button>
              )
            })}
          </div>

          <div className="space-y-1.5">
            <span className="block text-[13px] font-semibold text-foreground">Gemini Live model</span>
            <button
              type="button"
              disabled={busy}
              aria-expanded={pickerOpen}
              onClick={() => {
                setPickerOpen((o) => !o)
                setModelQuery('')
              }}
              className={cn(
                'flex min-h-[44px] w-full items-center justify-between gap-2 rounded-xl border bg-background px-3.5 py-2.5 text-left transition-colors disabled:opacity-50',
                pickerOpen ? 'border-primary ring-1 ring-primary/30' : 'border-border hover:border-primary/40 hover:bg-muted/30',
              )}
            >
              <span className={cn('min-w-0 flex-1 truncate text-[13.5px]', selectedModelObj ? 'font-medium text-foreground' : 'text-muted-foreground')}>
                {currentModelLabel}
              </span>
              <ChevronDown
                className={cn('h-4 w-4 shrink-0 text-muted-foreground transition-transform', pickerOpen && 'rotate-180')}
              />
            </button>

            {pickerOpen && (
              <div className="overflow-hidden rounded-xl border border-border bg-background shadow-sm ai-fade-in">
                {options.length > 6 && (
                  <div className="flex items-center gap-2 border-b bg-muted/35 px-3 py-2">
                    <Search className="h-4 w-4 shrink-0 text-muted-foreground" />
                    <input
                      type="text"
                      value={modelQuery}
                      onChange={(e) => setModelQuery(e.target.value)}
                      placeholder="Search Gemini Live models…"
                      aria-label="Search Gemini Live models"
                      className="min-w-0 flex-1 bg-transparent text-base outline-none placeholder:text-muted-foreground sm:text-sm"
                    />
                    {modelQuery && (
                      <button
                        type="button"
                        aria-label="Clear model search"
                        onClick={() => setModelQuery('')}
                        className="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                      >
                        <X className="h-3.5 w-3.5" />
                      </button>
                    )}
                  </div>
                )}

                <div
                  role="listbox"
                  aria-label="Gemini Live models"
                  className="max-h-56 divide-y divide-border/60 overflow-y-auto ai-scroll"
                >
                  {(!qNorm || 'no model selected'.includes(qNorm)) && (
                    <button
                      type="button"
                      role="option"
                      aria-selected={current === NO_LIVE_MODEL}
                      onClick={() => {
                        setChoice(NO_LIVE_MODEL)
                        setPickerOpen(false)
                      }}
                      className={cn(
                        'flex min-h-[44px] w-full items-center justify-between gap-2 px-3 py-2 text-left text-[13.5px] transition-colors hover:bg-primary/[0.06]',
                        current === NO_LIVE_MODEL && 'bg-primary/[0.08]',
                      )}
                    >
                      <span className="text-muted-foreground">No model selected</span>
                      {current === NO_LIVE_MODEL && <Check className="h-4 w-4 shrink-0 text-primary" />}
                    </button>
                  )}

                  {filteredOptions.map((m) => {
                    const key = liveModelKey(m)
                    const active = current === key
                    return (
                      <button
                        key={key}
                        type="button"
                        role="option"
                        aria-selected={active}
                        onClick={() => {
                          setChoice(key)
                          setPickerOpen(false)
                        }}
                        className={cn(
                          'flex min-h-[44px] w-full items-center justify-between gap-2 px-3 py-2 text-left transition-colors hover:bg-primary/[0.06]',
                          active && 'bg-primary/[0.08]',
                        )}
                      >
                        <span className="min-w-0 flex-1 truncate text-[13.5px]">
                          <span className="font-medium text-foreground">{m.label}</span>
                          {m.provider_label && <span className="text-muted-foreground"> · {m.provider_label}</span>}
                        </span>
                        {active && <Check className="h-4 w-4 shrink-0 text-primary" />}
                      </button>
                    )
                  })}
                </div>
              </div>
            )}
          </div>

          {!connected && (
            <p className="text-xs text-muted-foreground">
              Connect a Google Gemini key under AI keys &amp; wallet below to load Live voice models.
            </p>
          )}
          {connected && models.loading && (
            <p className="text-xs text-muted-foreground" role="status">
              Checking available models…
            </p>
          )}
          {connected && !models.loading && models.data?.length === 0 && (
            <p className="text-xs text-muted-foreground">
              The connected Gemini keys did not list any Live voice models.
            </p>
          )}
          {connected && models.error && <InlineError message={models.error} />}
          {error && <InlineError message={error} />}

          <div className="flex flex-wrap gap-2">
            <Button
              type="button"
              onClick={() => void save()}
              disabled={busy || !hasChanges}
              className="h-10 flex-1 rounded-xl sm:flex-none"
            >
              <BusyLabel busy={busy}>Save Live voice</BusyLabel>
            </Button>
            {connected && (
              <Button
                type="button"
                variant="outline"
                onClick={() => void models.reload()}
                disabled={models.loading || busy}
                className="h-10 rounded-xl"
              >
                <RefreshCw className={cn('h-4 w-4', models.loading && 'animate-spin')} />
                Refresh models
              </Button>
            )}
          </div>
        </div>
      )}
    </SettingsCard>
  )
}

/** Card 3: Answer Mode (`Free` vs `Best quality`) */
function AnswerModeCard({
  modelsData,
  loading,
  error,
  onSaved,
}: {
  modelsData: AiModelsResponse | null
  loading: boolean
  error: string | null
  onSaved: () => void
}) {
  const [busy, setBusy] = useState(false)

  const pick = async (preset: 'free' | 'quality') => {
    setBusy(true)
    try {
      await api('/ai/preset', { method: 'PUT', body: { preset } })
      toast.success(preset === 'free' ? 'Using the free AI for testing' : 'Using the best-quality AI')
      onSaved()
    } catch (e) {
      toast.error((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  const prov = Object.fromEntries((modelsData?.providers ?? []).map((p) => [p.key, p]))
  const byId = Object.fromEntries((modelsData?.models ?? []).map((m) => [m.id, m]))
  const chat = modelsData?.routes.find((r) => r.task === 'agent_chat')
  const quality = chat?.mode === 'production'
  const answering = chat
    ? idsOf(chat.model_ids)
        .map((id) => byId[id])
        .find((m) => m && (m.provider === 'scripted' || hasKey(prov[m.provider])))
    : null
  const live = Boolean(answering && answering.provider !== 'scripted')
  const paidConnected = hasKey(prov.gemini_paid)

  return (
    <SettingsCard icon={Sparkles} title="Answer mode" subtitle="Free testing or best quality for real work">
      {loading && !modelsData ? (
        <SectionLoader label="Loading answer mode" className="py-5" />
      ) : error && !modelsData ? (
        <InlineError message={error} />
      ) : (
        <div className="space-y-3">
          <div
            className={cn(
              'flex items-start gap-2.5 rounded-xl border p-3 text-xs',
              live
                ? 'border-emerald-200 bg-emerald-50 text-emerald-950'
                : 'border-amber-200 bg-amber-50 text-amber-950',
            )}
          >
            {live ? (
              <Sparkles className="mt-0.5 h-4 w-4 shrink-0 text-emerald-700" />
            ) : (
              <Bot className="mt-0.5 h-4 w-4 shrink-0 text-amber-700" />
            )}
            <div className="min-w-0">
              {live && answering ? (
                <>
                  <div className="font-semibold text-emerald-900">
                    The assistant is on: {answering.label} answers first
                  </div>
                  <div className="mt-0.5 text-emerald-800">
                    If it is busy or out of free quota, the next connected AI answers, so work never stops.
                  </div>
                </>
              ) : (
                <>
                  <div className="font-semibold text-amber-900">
                    No AI connected yet: built-in test replies only
                  </div>
                  <div className="mt-0.5 text-amber-800">
                    Add a free Google Gemini key under AI keys &amp; wallet below (2 minutes, no card needed).
                  </div>
                </>
              )}
            </div>
          </div>

          <div className="grid gap-2.5">
            <button
              type="button"
              disabled={busy || !quality}
              aria-pressed={!quality}
              onClick={() => void pick('free')}
              className={cn(
                'flex min-h-[44px] w-full items-start gap-3 rounded-xl border p-3.5 text-left transition-all disabled:cursor-default',
                !quality
                  ? 'border-primary bg-primary/[0.08] ring-1 ring-primary/40'
                  : 'border-border bg-background hover:border-primary/40 hover:bg-muted/40 disabled:opacity-60',
              )}
            >
              <span
                className={cn(
                  'mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full border-2',
                  !quality ? 'border-primary' : 'border-muted-foreground/40',
                )}
              >
                {!quality && <span className="h-2.5 w-2.5 rounded-full bg-primary" />}
              </span>
              <span className="min-w-0 flex-1">
                <span className="flex items-center gap-1.5 text-[13.5px] font-semibold text-foreground">
                  <Gem className="h-4 w-4 text-primary" />
                  Free (testing)
                </span>
                <span className="mt-1 block text-xs leading-relaxed text-muted-foreground">
                  Gemini first, Groq as backup. No cost. Free plans may use what you send to improve their AI, so use this with sample data.
                </span>
              </span>
            </button>

            <button
              type="button"
              disabled={busy || quality}
              aria-pressed={quality}
              onClick={() => void pick('quality')}
              className={cn(
                'flex min-h-[44px] w-full items-start gap-3 rounded-xl border p-3.5 text-left transition-all disabled:cursor-default',
                quality
                  ? 'border-primary bg-primary/[0.08] ring-1 ring-primary/40'
                  : 'border-border bg-background hover:border-primary/40 hover:bg-muted/40 disabled:opacity-60',
              )}
            >
              <span
                className={cn(
                  'mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full border-2',
                  quality ? 'border-primary' : 'border-muted-foreground/40',
                )}
              >
                {quality && <span className="h-2.5 w-2.5 rounded-full bg-primary" />}
              </span>
              <span className="min-w-0 flex-1">
                <span className="flex items-center gap-1.5 text-[13.5px] font-semibold text-foreground">
                  <Crown className="h-4 w-4 text-primary" />
                  Best quality (paid)
                </span>
                <span className="mt-1 block text-xs leading-relaxed text-muted-foreground">
                  Gemini 3.8 Flash on the paid Google key for chat, bills, slips and voice notes, with Claude as backup when connected. Live Talk keeps its own model and key. Each answer is charged to the AI wallet.
                </span>
                {!paidConnected && (
                  <span className="mt-2 flex items-start gap-1.5 text-xs text-amber-700">
                    <CircleAlert className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    Connect the paid Google Gemini key under AI keys &amp; wallet below first; until then the free Gemini answers.
                  </span>
                )}
              </span>
            </button>
          </div>
        </div>
      )}
    </SettingsCard>
  )
}

const PRIVACY_MODES: { value: ReadingMode; label: string }[] = [
  { value: 'paid', label: 'Paid AI only' },
  { value: 'any', label: 'Any connected AI (testing)' },
  { value: 'off', label: 'Off' },
]

/** Card 4: Reading Documents with AI (`Document privacy`) */
function DocumentPrivacyCard({ providers }: { providers: string[] }) {
  const q = useApi<Privacy>('/ai/document-privacy')
  const [mode, setMode] = useState<ReadingMode | null>(null)
  const [accept, setAccept] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const activeMode = mode ?? q.data?.mode ?? 'any'
  const canSave = !busy && (accept || (!!mode && (mode !== q.data?.mode || !!q.data?.automatic)))

  const save = async () => {
    setBusy(true)
    setError('')
    try {
      const updated = await api<Privacy>('/ai/document-privacy', {
        method: 'PUT',
        body: { mode: mode ?? undefined, accept },
      })
      q.setData(updated)
      setMode(null)
      setAccept(false)
      toast.success('Document reading settings saved')
    } catch (e) {
      setError((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <SettingsCard
      icon={ShieldCheck}
      title="Reading documents with AI"
      subtitle="Document privacy for bills, weighment slips & voice notes"
    >
      {q.loading && !q.data ? (
        <SectionLoader label="Loading document settings" className="py-5" />
      ) : q.error && !q.data ? (
        <InlineError message={q.error} />
      ) : (
        <div className="space-y-3.5 text-sm">
          <div
            role="radiogroup"
            aria-label="Reading documents with AI"
            className="grid grid-cols-3 gap-1 rounded-xl border bg-muted/40 p-1"
          >
            {PRIVACY_MODES.map((opt) => {
              const active = activeMode === opt.value
              return (
                <button
                  key={opt.value}
                  type="button"
                  role="radio"
                  aria-checked={active}
                  disabled={busy}
                  onClick={() => setMode(opt.value)}
                  className={cn(
                    'flex min-h-[44px] items-center justify-center rounded-lg px-2 py-1.5 text-center text-xs font-semibold leading-tight transition-colors disabled:opacity-50',
                    active ? 'bg-primary text-primary-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
                  )}
                >
                  {opt.label}
                </button>
              )
            })}
          </div>

          {q.data?.automatic && (
            <p className="text-xs text-muted-foreground">
              The default switches to Paid AI only automatically once a paid key is connected.
            </p>
          )}

          <p className="text-xs leading-relaxed text-muted-foreground">
            Photos, PDFs and audio recordings go to the AI service configured for that task
            {providers.length ? ` (${providers.join(', ')})` : ''}. The ERP keeps original files privately and redacts identity and bank numbers in extracted fields.
          </p>

          <p className="text-xs leading-relaxed text-muted-foreground">
            {activeMode === 'paid' &&
              'Paid AI only skips free models. The owner approves each bank file before sending it.'}
            {activeMode === 'any' &&
              'Free plans may use sent documents to improve their AI — use them only with sample data.'}
            {activeMode === 'off' &&
              'With Off, files stay on the server and staff enter bill and slip figures by hand.'}
          </p>

          {q.data?.accepted_at && (
            <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
              <FileText className="h-3.5 w-3.5 shrink-0" />
              Accepted by {q.data.accepted_name ?? 'the owner'} on {dateTime(q.data.accepted_at)}.
            </p>
          )}

          {!q.data?.accepted_at && (
            <label className="flex min-h-[44px] cursor-pointer items-start gap-2.5 rounded-xl border border-border/70 bg-muted/25 p-3 text-xs leading-snug text-foreground">
              <input
                type="checkbox"
                className="mt-0.5 h-4 w-4 shrink-0 rounded accent-primary"
                checked={accept}
                onChange={(e) => setAccept(e.target.checked)}
                disabled={busy}
              />
              <span>I accept how documents and recordings are shared and stored.</span>
            </label>
          )}

          {error && <InlineError message={error} />}

          <Button
            type="button"
            onClick={() => void save()}
            disabled={!canSave}
            className="h-10 w-full rounded-xl sm:w-auto"
          >
            <BusyLabel busy={busy}>Save document settings</BusyLabel>
          </Button>
        </div>
      )}
    </SettingsCard>
  )
}

function ProviderRow({
  p,
  provider,
  onSaved,
}: {
  p: ProviderMeta
  provider: AiProviderRow | undefined
  onSaved: () => void
}) {
  const [key, setKey] = useState('')
  const [busy, setBusy] = useState<'save' | 'test' | 'remove' | null>(null)
  const [confirmRemove, setConfirmRemove] = useState(false)
  const [result, setResult] = useState<{ ok: boolean; text: string } | null>(null)

  const keys = Number(provider?.keys ?? 0)
  const serverKey = !!provider?.server_key
  const connected = keys > 0 || serverKey

  const save = async () => {
    if (!key.trim() || busy) return
    setBusy('save')
    setResult(null)
    setConfirmRemove(false)
    try {
      await api(`/ai/providers/${p.key}/keys`, {
        method: 'PUT',
        body: { keys: [key.trim()], append: true },
      })
      setKey('')
      onSaved()
      const t = await api<any>(`/ai/providers/${p.key}/test`, { method: 'POST', body: {} })
      setResult(
        t.ok
          ? { ok: true, text: `Key saved and working. ${t.model} answered in ${(t.ms / 1000).toFixed(1)} s.` }
          : { ok: false, text: `Key saved, but the test failed: ${t.message}` },
      )
    } catch (e) {
      toast.error((e as Error).message)
    } finally {
      setBusy(null)
    }
  }

  const test = async () => {
    if (busy) return
    setBusy('test')
    setResult(null)
    setConfirmRemove(false)
    try {
      const t = await api<any>(`/ai/providers/${p.key}/test`, { method: 'POST', body: {} })
      setResult(
        t.ok
          ? {
              ok: true,
              text: `Working. ${t.model} answered in ${(t.ms / 1000).toFixed(1)} s${
                t.keys > 1 ? ` (key ${t.key_no} of ${t.keys})` : ''
              }.`,
            }
          : { ok: false, text: t.message },
      )
    } catch (e) {
      toast.error((e as Error).message)
    } finally {
      setBusy(null)
    }
  }

  const remove = async () => {
    if (busy) return
    setBusy('remove')
    setResult(null)
    try {
      await api(`/ai/providers/${p.key}/keys`, { method: 'PUT', body: { keys: [] } })
      setConfirmRemove(false)
      toast.success(`${p.name} key removed`)
      onSaved()
    } catch (e) {
      toast.error((e as Error).message)
    } finally {
      setBusy(null)
    }
  }

  return (
    <div className="space-y-3 rounded-xl border border-border/80 bg-background p-3.5">
      <div className="flex items-start gap-2.5">
        <span className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary">
          <p.icon className="h-4 w-4" />
        </span>
        <div className="min-w-0 flex-1">
          <div className="flex flex-wrap items-center justify-between gap-1.5">
            <span className="text-[13.5px] font-semibold text-foreground">{p.name}</span>
            {connected ? (
              <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-700">
                <CheckCircle2 className="h-3 w-3" />
                Connected{keys > 1 ? ` · ${keys} keys` : !keys ? ' (server key)' : ''}
              </span>
            ) : (
              <span className="rounded-full bg-muted px-2 py-0.5 text-[11px] font-medium text-muted-foreground">
                Not connected
              </span>
            )}
          </div>
          <div className="mt-1">
            <span
              className={cn(
                'inline-block rounded-full px-2 py-0.5 text-[11px] font-medium',
                p.tagTone === 'free' ? 'bg-emerald-50 text-emerald-700' : 'bg-violet-50 text-violet-700',
              )}
            >
              {p.tag}
            </span>
          </div>
        </div>
      </div>

      <p className="text-xs leading-relaxed text-muted-foreground">{p.what}</p>

      <div className="flex items-center gap-2">
        <Input
          type="password"
          autoComplete="off"
          value={key}
          onChange={(e) => setKey(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Enter' && key.trim()) void save()
          }}
          placeholder={keys ? 'Paste another key (optional)' : 'Paste the key here'}
          aria-label={`${p.name} key`}
          className="h-11 min-w-0 flex-1 rounded-xl text-base sm:text-sm"
        />
        <Button
          type="button"
          onClick={() => void save()}
          disabled={!key.trim() || !!busy}
          className="h-11 shrink-0 rounded-xl px-3.5"
        >
          <BusyLabel busy={busy === 'save'}>Save &amp; Test</BusyLabel>
        </Button>
      </div>

      {result && (
        <p
          className={cn(
            'flex items-start gap-1.5 rounded-lg px-3 py-2 text-xs',
            result.ok ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-800',
          )}
        >
          {result.ok ? (
            <CheckCircle2 className="mt-0.5 h-3.5 w-3.5 shrink-0" />
          ) : (
            <CircleAlert className="mt-0.5 h-3.5 w-3.5 shrink-0" />
          )}
          <span className="min-w-0 break-words">{result.text}</span>
        </p>
      )}

      <div className="flex flex-wrap items-center gap-2 pt-0.5 text-xs">
        <a
          href={p.link}
          target="_blank"
          rel="noopener noreferrer"
          className="inline-flex min-h-[36px] items-center gap-1 font-medium text-primary hover:underline"
        >
          {p.linkLabel}
          <ExternalLink className="h-3.5 w-3.5" />
        </a>

        {connected && (
          <>
            <span className="text-muted-foreground">·</span>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => void test()}
              disabled={!!busy}
              className="h-9 rounded-lg px-3 text-xs"
            >
              <BusyLabel busy={busy === 'test'}>Test</BusyLabel>
            </Button>
          </>
        )}

        {keys > 0 && !confirmRemove && (
          <>
            <span className="text-muted-foreground">·</span>
            <Button
              type="button"
              variant="ghost"
              size="sm"
              onClick={() => setConfirmRemove(true)}
              disabled={!!busy}
              className="h-9 rounded-lg px-2.5 text-xs text-muted-foreground hover:text-destructive"
            >
              <Trash2 className="h-3.5 w-3.5" />
              Remove
            </Button>
          </>
        )}

        {keys > 0 && confirmRemove && (
          <div className="flex w-full items-center justify-between gap-2 rounded-lg border border-destructive/30 bg-destructive/5 px-2.5 py-1.5">
            <span className="text-xs text-destructive">
              Remove saved {p.name} key{keys > 1 ? 's' : ''}?
            </span>
            <div className="flex items-center gap-1.5">
              <Button
                type="button"
                size="sm"
                variant="destructive"
                disabled={!!busy}
                onClick={() => void remove()}
                className="h-8 rounded-lg px-2.5 text-xs"
              >
                <BusyLabel busy={busy === 'remove'}>Remove</BusyLabel>
              </Button>
              <Button
                type="button"
                size="sm"
                variant="outline"
                disabled={!!busy}
                onClick={() => setConfirmRemove(false)}
                className="h-8 rounded-lg px-2.5 text-xs"
              >
                Cancel
              </Button>
            </div>
          </div>
        )}
      </div>
    </div>
  )
}

/** Card 5 (Collapsible accordion, collapsed by default): `AI keys & wallet` */
function KeysAndWalletCard({
  modelsData,
  loading,
  error,
  onSaved,
}: {
  modelsData: AiModelsResponse | null
  loading: boolean
  error: string | null
  onSaved: () => void
}) {
  const [open, setOpen] = useState(false)
  const w = useApi<WalletOverview>('/wallet')
  const u = useApi<WalletUsage>('/wallet/usage?days=30')

  const prov = Object.fromEntries((modelsData?.providers ?? []).map((p) => [p.key, p]))
  const connectedCount = PROVIDERS.filter((p) => hasKey(prov[p.key])).length
  const spent = (u.data?.by_day ?? []).reduce((sum, row) => sum + Number(row.inr ?? 0), 0)
  const calls = (u.data?.by_day ?? []).reduce((sum, row) => sum + Number(row.calls ?? 0), 0)

  return (
    <section className="overflow-hidden rounded-2xl border border-border/80 bg-card text-card-foreground shadow-sm">
      <button
        type="button"
        aria-expanded={open}
        onClick={() => setOpen((v) => !v)}
        className="flex min-h-[56px] w-full items-center justify-between gap-3 bg-muted/35 px-4 py-3 text-left transition-colors hover:bg-muted/50"
      >
        <div className="flex min-w-0 items-center gap-2.5">
          <span className="grid h-8 w-8 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary">
            <KeyRound className="h-4 w-4" />
          </span>
          <div className="min-w-0">
            <h3 className="truncate text-[14px] font-semibold leading-tight text-foreground">AI keys &amp; wallet</h3>
            <p className="mt-0.5 truncate text-[11.5px] text-muted-foreground">
              {modelsData ? `${connectedCount} of ${PROVIDERS.length} connected` : 'API keys, connection tests & wallet'}
            </p>
          </div>
        </div>

        <div className="flex shrink-0 items-center gap-2">
          {w.data && (
            <span
              className={cn(
                'inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold tabular-nums',
                w.data.low ? 'bg-amber-50 text-amber-800' : 'bg-background text-foreground ring-1 ring-border',
              )}
            >
              <Wallet className="h-3 w-3" />
              {inr(w.data.available_inr, 0)}
            </span>
          )}
          <ChevronDown
            className={cn('h-4 w-4 shrink-0 text-muted-foreground transition-transform', open && 'rotate-180')}
          />
        </div>
      </button>

      {open && (
        <div className="space-y-4 border-t border-border/70 p-4 ai-fade-in">
          {/* Compact wallet summary strip */}
          <div className="space-y-2 rounded-xl border border-border/80 bg-muted/25 p-3">
            <div className="flex items-center justify-between gap-2">
              <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-foreground">
                <Wallet className="h-3.5 w-3.5 text-primary" />
                AI wallet
              </span>
              <span className={cn('text-[11px]', w.data?.low ? 'font-medium text-amber-700' : 'text-muted-foreground')}>
                {w.data?.low ? 'Low: ask Kynetropo to top up' : 'Free AI costs nothing'}
              </span>
            </div>

            {w.error && !w.data ? (
              <InlineError message={w.error} />
            ) : (
              <div className="grid grid-cols-3 gap-2">
                <div className="rounded-lg border border-border/70 bg-background px-2.5 py-2">
                  <div className="text-[11px] text-muted-foreground">Balance</div>
                  <div
                    className={cn(
                      'mt-0.5 text-sm font-bold tabular-nums',
                      w.data?.low ? 'text-amber-700' : 'text-emerald-700',
                    )}
                  >
                    {w.data ? inr(w.data.available_inr, 2) : w.loading ? '…' : '—'}
                  </div>
                </div>
                <div className="rounded-lg border border-border/70 bg-background px-2.5 py-2">
                  <div className="text-[11px] text-muted-foreground">30d spend</div>
                  <div className="mt-0.5 text-sm font-bold tabular-nums text-foreground">
                    {u.data ? inr(spent, 2) : u.loading ? '…' : '—'}
                  </div>
                </div>
                <div className="rounded-lg border border-border/70 bg-background px-2.5 py-2">
                  <div className="text-[11px] text-muted-foreground">30d answers</div>
                  <div className="mt-0.5 text-sm font-bold tabular-nums text-foreground">
                    {u.data ? num(calls) : u.loading ? '…' : '—'}
                  </div>
                </div>
              </div>
            )}
          </div>

          {/* 4 Providers vertical stack */}
          {loading && !modelsData ? (
            <SectionLoader label="Loading AI providers" className="py-5" />
          ) : error && !modelsData ? (
            <InlineError message={error} />
          ) : (
            <div className="space-y-3">
              {PROVIDERS.map((p) => (
                <ProviderRow key={p.key} p={p} provider={prov[p.key]} onSaved={onSaved} />
              ))}
              <p className="text-xs leading-relaxed text-muted-foreground">
                Keys are encrypted on the server and never shown again. Free keys have a daily limit; paste a second key to add more room.
              </p>
            </div>
          )}
        </div>
      )}
    </section>
  )
}

export function AgentSettingsTab({ standalone }: { standalone?: boolean }) {
  const modelsQuery = useApi<AiModelsResponse>('/ai/models')
  const d = modelsQuery.data

  const prov = Object.fromEntries((d?.providers ?? []).map((p) => [p.key, p]))
  const byId = Object.fromEntries((d?.models ?? []).map((m) => [m.id, m]))
  const voiceRoute = d?.routes.find((r) => r.task === 'voice_live')
  const geminiConnected = (d?.providers ?? []).some((p) => p.kind === 'gemini' && p.is_active && hasKey(p))
  const selectedLiveModel = voiceRoute ? byId[idsOf(voiceRoute.model_ids)[0]] : undefined

  const documentProviders = [
    ...new Set<string>(
      (d?.routes ?? [])
        .filter((r) => ['ocr_document', 'voice_transcribe', 'extract_entities'].includes(r.task))
        .flatMap((r) => idsOf(r.model_ids).map((id) => byId[id]?.provider))
        .filter((key): key is string => Boolean(key && prov[key]?.is_active && hasKey(prov[key])))
        .map((key) => prov[key].label),
    ),
  ]

  return (
    <div className={cn('space-y-4', standalone ? 'px-3.5 py-3 pb-8' : 'p-3.5 pb-6')}>
      <div className="px-0.5">
        <h2 className="text-[15px] font-semibold tracking-tight text-foreground">AI Assistant Settings</h2>
        <p className="mt-0.5 text-xs text-muted-foreground">
          Voice, noise area, answer quality, document privacy and AI keys.
        </p>
      </div>

      {/* Card 1: Voice & Noise Area */}
      <VoiceAndNoiseCard />

      {/* Card 2: Live Talk & Model */}
      <LiveVoiceCard
        connected={geminiConnected}
        enabled={d?.live_voice_enabled ?? false}
        selected={selectedLiveModel}
        metaLoading={modelsQuery.loading && !d}
        metaError={modelsQuery.error}
        onSaved={modelsQuery.reload}
      />

      {/* Card 3: Answer Mode */}
      <AnswerModeCard
        modelsData={d}
        loading={modelsQuery.loading}
        error={modelsQuery.error}
        onSaved={modelsQuery.reload}
      />

      {/* Card 4: Reading Documents with AI */}
      <DocumentPrivacyCard providers={documentProviders} />

      {/* Card 5: AI keys & wallet (collapsed by default) */}
      <KeysAndWalletCard
        modelsData={d}
        loading={modelsQuery.loading}
        error={modelsQuery.error}
        onSaved={modelsQuery.reload}
      />
    </div>
  )
}
