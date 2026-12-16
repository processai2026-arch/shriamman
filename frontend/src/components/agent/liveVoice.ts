import { api, ApiError } from '@/lib/api'
import { uploadDocument, type Attachment } from '@/components/DocumentUploadDialog'
import type { Card } from './Cards'

const FIFTEEN_MINUTES = 15 * 60 * 1000
const SIXTY_MINUTES = 60 * 60 * 1000
const TWO_MINUTES = 2 * 60 * 1000
const MAX_RECONNECTS = 3
/** A call that stayed connected this long earns its reconnect budget back. */
const STABLE_MS = 60_000
/** With no word from Google that the turn ended, the user's words count as finished after this much quiet. */
const TURN_FALLBACK_MS = 3000
/** The model's reply to an open card waits at most this long for the ERP's decision on the turn. */
const REPLY_HOLD_MS = 1500
/** While the agent is audible, the mic is held back unless the user speaks this long over it (20 ms chunks). */
const BARGE_IN_CHUNKS = 4
const HELD_BACK_CHUNKS = 15
/** If Google neither interrupts nor transcribes speech within this window after a local barge-in, unmute playback (false speaker echo). */
const BARGE_IN_RECOVER_MS = 700
/** Pre-roll (160 ms) and post-speech hangover (320 ms) for the adaptive ambient-noise gate (20 ms chunks). */
const PRE_SPEECH_CHUNKS = 8
const SPEECH_HANGOVER = 16
const SILENCE = btoa(String.fromCharCode(...new Uint8Array(640)))
const CONFIRMATION_IN_PROGRESS_NOTE = 'The ERP is saving the user’s reply to the approval on screen. An [ERP update] with the result follows. Wait silently for the [ERP update].'
type Line = { role: 'user' | 'assistant'; text: string }
type ToolCall = { id: string; name: string; args?: Record<string, unknown> }
type CompletedToolReply = { id: string; name: string; response: Record<string, unknown> }
type VoiceEvent = { event_id: string; seq: number; kind: string; at: string; data: Record<string, unknown> }
type Entry = Line | ({ role: 'tool' } & ToolCall)
type LiveMessage = {
  setupComplete?: object
  usageMetadata?: Record<string, unknown>
  toolCall?: { functionCalls: ToolCall[] }
  toolCallCancellation?: { ids: string[] }
  sessionResumptionUpdate?: { newHandle?: string; resumable?: boolean }
  goAway?: { timeLeft?: string }
  serverContent?: {
    interrupted?: boolean
    turnComplete?: boolean
    inputTranscription?: { text?: string; finished?: boolean }
    outputTranscription?: { text?: string }
    modelTurn?: { parts: { inlineData?: { mimeType: string; data: string } }[] }
  }
}
type Session = {
  token: string; model: string; conversation_id: number; ws_url: string; workflow_card?: Card | null; briefing_card?: Card | null
  durable?: boolean; resumed?: boolean
  expires_at?: string
  /** "hold" when the user holds a button while speaking; "auto" when Google detects turns with the owner's profile. */
  listening?: 'hold' | 'auto' | null
  claim_words?: ClaimLists
  design?: 'direct' | 'hybrid' | 'talker'
  non_blocking_tools?: boolean
}
type ClaimLists = { saved: string[]; changed: string[]; not: string[] }

type VoiceProposal = { id: string; phrase: string; token: string }
type ToolReply = { result: Record<string, unknown>; card?: Card; voice_confirmation: string | null; sequence: number; workflow: boolean; screen?: string | null }
/** The ERP's decision on a spoken turn (POST /agent/live/turn). */
type TurnDecision = { decided: 'confirm' | 'answer' | null; call_id?: string; answer?: string; result?: ApprovalResult; reply?: ToolReply }
type TurnDecisionState = {
  line: Line
  modelTurn: number
  turnId: string
  handledPayload?: Record<string, unknown>
  decided: Promise<boolean>
  /** A card was open: the model's own reply to this turn waits until the ERP says whose turn it is. */
  gated?: boolean
  /** The model turn that is its own reply to these words; 0 once an ERP update prompted the next one instead. */
  replyTurn?: number
  outcome?: 'erp' | 'model'
  /** The model called a tool in that reply: what it says next comes from the tool's answer, so it is spoken. */
  toolSeen?: boolean
  /** After an ERP update went out, late audio of the dropped reply is ignored until then. */
  dropUntil?: number
  held?: { pcm: ArrayBuffer[]; text: string; complete: boolean; timer: number }
}
type ArrivalFollowUp = { load_id: number; stage: 'evidence' | 'planning'; card: Card; say?: string }
type ApprovalResult = {
  /** What to say in the reply language when the answer picked an order instead of saving. */
  say?: string
  /** "Use this purchase order?" was answered: the workflow moved on, and nothing is saved yet. */
  order_selected?: boolean
  text: string; destination?: string | null; card?: Card | null; declined?: boolean; resume_purchase?: boolean; follow_up?: ArrivalFollowUp
  erp_state?: Record<string, unknown>
  /** The attach card for documents uploaded before the arrival: a call of its own, confirmed like any card. */
  attach_call?: ToolReply & { id: string }
  /** A chained confirmation card queued immediately after the answer (e.g. Start milling after immediate plan). */
  next_call?: ToolReply & { id: string; name?: string }
}
/** Uploaded documents waiting for one lorry: Live Talk asks for the attach card itself instead of waiting on the model. */
type AttachSuggestion = { load_id: number; document_ids: number[]; count: number }
type EvidenceReply = {
  documents: { id: number; parent_id: number | null; type: string; status: string; load_id: number | null; match_status: string | null }[]
  arrival_load_id: number | null; attach?: AttachSuggestion; refresh_arrival_draft?: boolean
}
type EvidenceUpload = { attachment: Attachment; id?: number }
export type VoiceState = {
  phase: 'connecting' | 'live' | 'saving' | 'retry'
  seconds: number
  level: number
  /** How loud the agent's own voice is right now, 0 to 1, for the orb. */
  speaking: number
  user: string
  assistant: string
  cards: { id: string; card: Card }[]
  conversationId?: number
  error?: string
  confirmation?: string
  confirmationMessage?: string
  workflowCard?: Card
  answering?: boolean
  /** True while a tool call or spoken turn decision is in flight (disables stale card taps). */
  working?: boolean
  design?: 'direct' | 'hybrid' | 'talker'
  /** True while an ask_erp Thinker call is actively running. */
  thinking?: boolean
  workflowError?: string
  receipt?: { text: string; destination?: string | null }
  followUp?: ArrivalFollowUp
  evidence?: { uploading: boolean; retry: boolean; message: string }
  /** Hold to talk: the user holds a button (or the space bar) while speaking. */
  listening?: 'hold' | 'auto' | null
  holding?: boolean
  /** The agent said something was saved in a turn where nothing was saved. */
  claimWarning?: string
}

// How the agent says work was done, for the claim guard (glossary.json claims).
let claimLists: ClaimLists = { saved: ['saved'], changed: [], not: ['?'] }

/**
 * The sentences of an agent turn that claim work was done: "saved" (needs a saved confirmation in that turn) or
 * "changed" (needs a tool call). The same rule as Meta::claims on the server.
 */
export function claims(text: string, lists: ClaimLists = claimLists) {
  const out = { saved: [] as string[], changed: [] as string[] }
  const conditionals = ['once', 'if you', 'after you', 'when you', 'before']
  for (const sentence of text.split(/(?<=[.!?।\n])\s*/u).filter(Boolean)) {
    if (lists.not.some((w) => w.trim() === '?') && sentence.includes('?')) continue
    for (const segment of sentence.split(/\s+(?:but|however|aana|ana|aanaa|ஆனால்)\s+/iu).filter(Boolean)) {
      let conditional = false
      // Split right after Tamil post-negation particles when another clause follows without punctuation.
      const splitSeg = segment.replace(/(?<![\p{L}\p{N}])(illa|illai|illaye|vendam|venda|இல்லை|இல்ல|வேண்டாம்)(?![\p{L}\p{N}])\s+(?=\S)/giu, '$1, ')
      for (const clause of splitSeg.split(/\s*[,;]\s*/u).filter(Boolean)) {
        if (conditional) continue
        const flat = ` ${clause.toLowerCase().replace(/[^\p{L}\p{N}\p{M}']+/gu, ' ').trim()} `
        if (flat.trim() === '') continue
        if (conditionals.some((c) => flat.includes(` ${c} `))) { conditional = true; continue }
        if (lists.not.some((word) => { const w = word.toLowerCase().trim(); return !!w && w !== '?' && flat.includes(` ${w} `) })) continue
        const kind = (['saved', 'changed'] as const).find((k) => lists[k].some((word) => flat.includes(` ${word.toLowerCase()} `)))
        if (kind) out[kind].push(clause.trim())
      }
    }
  }
  return out
}

function encode(pcm: ArrayBuffer) {
  let raw = ''
  for (const byte of new Uint8Array(pcm)) raw += String.fromCharCode(byte)
  return btoa(raw)
}

function decode(data: string) {
  const raw = atob(data)
  return Uint8Array.from(raw, (byte) => byte.charCodeAt(0)).buffer
}

async function post<T>(endpoint: string, body: unknown, keepalive = false): Promise<T> {
  const signal = endpoint === 'confirm' ? AbortSignal.timeout(15_000) : undefined
  const options = { body, keepalive, signal }
  try {
    return await api<T>(`/agent/live/${endpoint}`, options)
  } catch (e) {
    if (signal?.aborted) throw new Error('The server took too long to confirm. Retry the same card to check whether it saved.')
    if (e instanceof ApiError && e.status < 500) throw e
    try {
      return await api<T>(`/agent/live/${endpoint}`, options)
    } catch (retryError) {
      if (signal?.aborted) throw new Error('The server took too long to confirm. Retry the same card to check whether it saved.')
      throw retryError
    }
  }
}

export class VoiceSession {
  private state: VoiceState = { phase: 'connecting', seconds: 0, level: 0, speaking: 0, user: '', assistant: '', cards: [] }
  private speakChunks = 0
  private speakQuiet?: number
  private id = crypto.randomUUID()
  private context?: AudioContext
  private mic?: MediaStream
  private capture?: AudioWorkletNode
  private playback?: AudioWorkletNode
  private socket?: WebSocket
  private opening?: Promise<Session>
  private conversationId?: number
  private started = 0
  private hiddenAt = 0
  private timer?: number
  private connectTimeout?: number
  private drainTimeout?: number
  private userTurnTimeout?: number
  private stopping = false
  private saving = false
  private stopped = false
  private error?: string
  private transcript: Entry[] = []
  private usage = new Map<string, Record<string, unknown>>()
  private report = 0
  private requests = new Set<Promise<unknown>>()
  private calls = new Set<string>()
  private cancelled = new Set<string>()
  private completedTools = new Map<string, CompletedToolReply>()
  private inFlightTools = new Map<string, Promise<CompletedToolReply | null>>()
  private proposal?: VoiceProposal
  private confirming = false
  private decidingTurns = 0
  private proposalSequence = 0
  private workflowCardId?: string
  private evidenceUploads: EvidenceUpload[] = []
  private meter = 0
  private durable = false
  private expiresAt = 0
  private renewTimer?: number
  private handle?: string
  private reconnects = 0
  private resuming = false
  private liveSince = 0
  private goAwayTimer?: number
  private goAwayPending = false
  /** The agent's voice is still playing (from the playback worklet, not network arrival). */
  private agentAudible = false
  private heldBack: string[] = []
  private preSpeech: string[] = []
  private speechHangover = 0
  private loudChunks = 0
  private noiseFloor = 0
  private bargedIn = false
  private bargeInResetTimer?: number
  /** A reply from the agent is under way (from its first audio or words to turn complete or interrupted). */
  private modelTurnOpen = false
  private intendedListening?: 'hold' | 'auto' | null
  private listening: 'hold' | 'auto' | null = null
  private holding = false
  private activityOpen = false
  private lastUserWords = 0
  private toolsRunning = 0
  private design: 'direct' | 'hybrid' | 'talker' = 'direct'
  private nonBlockingTools = false
  private thinkingCount = 0
  private updates: { text: string; turnId?: string }[] = []
  private updateTimer?: number
  private updatesAsText = false
  private lastClientContent = 0
  /** What happened since the user's last turn, for the claim guard. */
  private turnSaved = false
  /** The ERP's decision on the latest user turn, and which model turn was current when it was made. */
  private turnDecision?: TurnDecisionState
  private modelTurns = 0
  private turnTool = false
  private eventLog: VoiceEvent[] = []
  private eventTimer?: number
  private eventsSaved = 0
  private eventSeq = 0
  private userTurnsLogged = 0
  private flushChain: Promise<void> = Promise.resolve()
  /** Increments on every WebSocket connect, so tool replies finished across a reconnect recover cleanly. */
  private socketGen = 0
  private audioReady = false
  private setupDone = false
  private initialBriefingCard: Card | null = null

  constructor(private readonly events: {
    state: (state: VoiceState) => void
    done: (id?: number, error?: string, transcript?: string) => void
    savedRecord?: (destination?: string | null) => void
    /** The agent asked to show a screen or record (open_screen). */
    navigate?: (path: string) => void
    /** The screen the agent's current work is on, to follow along. */
    follow?: (path: string) => void
    userTurn?: (text: string, state: VoiceState, conversationId?: number) => void
  }, private readonly purpose: 'talk' | 'correction' = 'talk') {}

  async start(conversationId: number | null, approvalMode: string) {
    this.update({})
    try {
      if (!navigator.mediaDevices?.getUserMedia || !window.AudioWorkletNode) throw new Error('Live voice needs microphone access in a recent browser over HTTPS.')
      const context = this.context = new AudioContext()
      // Resume in the Talk click handler so browsers allow assistant audio playback.
      void context.resume().catch(() => {})
      document.addEventListener('visibilitychange', this.visibility)
      window.addEventListener('pagehide', this.leave)
      this.connectTimeout = window.setTimeout(() => this.stop('Live voice took too long to connect. Tap Talk to try again.'), 60_000)
      this.started = Date.now()
      this.visibility()
      // Start token minting, AudioWorklet loading, and microphone setup in parallel to cut startup latency.
      const sessionPromise = this.opening = api<Session>('/agent/live/session', { body: {
        session_id: this.id, conversation_id: conversationId, approval_mode: approvalMode, purpose: this.purpose,
      } })
      const workletPromise = context.audioWorklet.addModule(`${import.meta.env.BASE_URL}live-voice-audio.js`)
      const micPromise = navigator.mediaDevices.getUserMedia({ audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true } })
      // Prevent unhandled rejections if one leg fails before Promise.all awaits the others.
      void workletPromise.catch(() => {})
      void micPromise.catch(() => {})

      const session = await sessionPromise
      this.conversationId = session.conversation_id
      this.durable = !!session.durable
      if (session.claim_words) claimLists = session.claim_words
      this.intendedListening = this.listening = session.listening ?? null
      this.design = session.design ?? 'direct'
      this.nonBlockingTools = !!session.non_blocking_tools
      this.initialBriefingCard = session.briefing_card ?? null
      if (this.stopping) {
        void micPromise.then((m) => m.getTracks().forEach((t) => t.stop()), () => {})
        return
      }
      this.update({ conversationId: this.conversationId, workflowCard: session.workflow_card ?? undefined, listening: this.listening, design: this.design })
      // Open the WebSocket immediately so Google's setupComplete runs in parallel with mic/worklet setup.
      this.connect(session)
      this.applySession(session)

      const [, mic] = await Promise.all([workletPromise, micPromise])
      if (this.stopping) { mic.getTracks().forEach((track) => track.stop()); return }
      // Mobile WebViews can suspend AudioContext while getUserMedia acquires hardware mic focus.
      void context.resume().catch(() => {})
      this.mic = mic
      if (this.purpose === 'talk') {
        this.playback = new AudioWorkletNode(context, 'voice-playback', { numberOfInputs: 0, outputChannelCount: [1] })
        this.playback.connect(context.destination)
        // The worklet says when the agent's voice starts and stops actually playing.
        this.playback.port.onmessage = ({ data }: MessageEvent<{ playing: boolean }>) => this.audible(data.playing)
      }
      this.capture = new AudioWorkletNode(context, 'voice-capture', { channelCount: 1, channelCountMode: 'explicit', outputChannelCount: [1] })
      context.createMediaStreamSource(mic).connect(this.capture)
      this.capture.connect(context.destination) // The capture worklet outputs silence.
      for (const track of mic.getAudioTracks()) track.onended = () => this.stop('The microphone disconnected. Reconnect it and tap Talk.')
      this.capture.port.onmessage = ({ data }: MessageEvent<{ pcm: ArrayBuffer; level: number }>) => {
        if (this.state.phase !== 'live' || this.stopping) return
        if (++this.meter % 5 === 0) this.update({ level: Math.min(1, data.level * 4) })
        if (this.socket && this.socket.bufferedAmount > 128_000) {
          this.stop('The connection is too slow for Live voice. Tap Talk to reconnect.')
          return
        }
        this.microphone(encode(data.pcm), data.level)
      }
      this.audioReady = true
      this.maybeGoLive()
    } catch (e) {
      if (this.stopping) return
      let message = 'Live voice could not start. Check your microphone and try again.'
      if (e instanceof ApiError) message = e.message
      else if (e instanceof DOMException && e.name === 'NotAllowedError') message = 'Allow microphone access in your browser, then tap Talk again.'
      else if (!this.context && e instanceof Error) message = e.message
      this.stop(message)
    }
  }

  /** Only expose the live microphone & cards once BOTH audio capture and Google setupComplete are ready to respond. */
  private maybeGoLive() {
    if (this.stopping || !this.audioReady || !this.setupDone || this.state.phase === 'live') return
    if (this.context && (this.context as { state?: string }).state === 'suspended') void this.context.resume().catch(() => {})
    window.clearTimeout(this.connectTimeout)
    const firstGoLive = !this.timer
    if (firstGoLive) {
      this.started = Date.now()
      this.timer = window.setInterval(this.tick, 1000)
    } else if (this.purpose === 'correction') {
      this.started = Date.now()
    }
    this.liveSince = Date.now()
    const seedBriefing = this.initialBriefingCard && !this.state.workflowCard && this.state.cards.length === 0
      ? [{ id: 'initial-briefing', card: this.initialBriefingCard }]
      : null
    this.initialBriefingCard = null
    this.update({ phase: 'live', ...(this.state.seconds === 0 ? { seconds: 0 } : {}), ...(seedBriefing ? { cards: seedBriefing } : {}) })
    if (firstGoLive) this.playReadyChime()
    this.flushUpdates()
  }

  /** Soft 90ms audio cue so the user hears the exact moment the agent is ready to listen and respond. */
  private playReadyChime() {
    if (this.purpose !== 'talk' || !this.context || typeof this.context.createOscillator !== 'function') return
    try {
      const ctx = this.context
      const now = ctx.currentTime
      const osc = ctx.createOscillator()
      const gain = ctx.createGain()
      osc.type = 'sine'
      osc.frequency.setValueAtTime(660, now)
      osc.frequency.exponentialRampToValueAtTime(880, now + 0.07)
      gain.gain.setValueAtTime(0.001, now)
      gain.gain.linearRampToValueAtTime(0.05, now + 0.015)
      gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.09)
      osc.connect(gain).connect(ctx.destination)
      osc.start(now)
      osc.stop(now + 0.095)
    } catch { /* ignore in headless or restricted audio contexts */ }
  }

  private renewPending = false

  private applySession(session: Session) {
    window.clearTimeout(this.renewTimer)
    this.renewTimer = undefined
    this.renewPending = false
    if (!session.expires_at || this.purpose !== 'talk') return
    const parsed = Date.parse(session.expires_at)
    if (!Number.isFinite(parsed)) return
    this.expiresAt = parsed
    const ttl = parsed - Date.now()
    if (ttl <= 0) {
      if (!this.durable) this.stop('Live voice session expired. Tap Talk to start a new session.')
      return
    }
    const lead = ttl > TWO_MINUTES * 2 ? TWO_MINUTES : Math.max(20, Math.floor(ttl * 0.3))
    const delay = Math.max(20, ttl - lead)
    this.renewTimer = window.setTimeout(() => {
      if (this.stopping) return
      if (!this.durable) {
        if (Date.now() >= this.expiresAt) this.stop('Live voice session expired. Tap Talk to start a new session.')
        return
      }
      if (!this.handle) {
        this.renewPending = true
        return
      }
      this.renewNow()
    }, delay)
  }

  private renewNow() {
    if (this.stopping || this.purpose !== 'talk' || !this.handle) return
    if (this.holding || this.agentAudible || this.toolsRunning > 0 || this.confirming || this.decidingTurns > 0) {
      this.goAwayPending = true
      return
    }
    this.resume(true)
  }

  private connect(session: Session) {
    const url = new URL(session.ws_url)
    url.searchParams.set('access_token', session.token)
    const socket = this.socket = new WebSocket(url)
    this.socketGen++
    this.setupDone = false
    this.activityOpen = false
    this.speechHangover = 0
    this.preSpeech = []
    if (this.holding) {
      this.holding = false
      this.update({ holding: false })
    }
    socket.binaryType = 'arraybuffer'
    this.lastClientContent = 0 // A refusal is only blamed on content sent over this connection.
    socket.onopen = () => this.send({ setup: { model: session.model } })
    socket.onmessage = ({ data }: MessageEvent<string | ArrayBuffer>) => {
      try { this.receive(JSON.parse(typeof data === 'string' ? data : new TextDecoder().decode(data))) }
      catch { this.stop('The Live voice connection sent an unreadable reply. Tap Talk to reconnect.') }
    }
    socket.onerror = () => {
      if (!this.resume()) this.stop('Could not reach Google for Live voice. Check the connection and try again.')
    }
    socket.onclose = ({ code, reason }: CloseEvent) => {
      // A model that refuses mid-call content closes the call: send ERP news as plain text after reconnecting.
      if (code === 1007 && Date.now() - this.lastClientContent < 3000) this.updatesAsText = true
      if (!this.stopping) this.log('error', { close_code: code, reason: String(reason ?? '').slice(0, 200) })
      if (this.stopping) void this.finish()
      else if (!this.resume()) this.stop('The Live voice connection ended. Tap Talk to reconnect.')
    }
  }

  /** Reconnect a dropped call with Google's resumption handle: same conversation, draft and history. */
  private resume(proactive = false) {
    // A call that stayed up a while has its reconnect budget back, so a long call survives several drops.
    if (this.liveSince && Date.now() - this.liveSince >= STABLE_MS) this.reconnects = 0
    if (this.stopping || this.purpose !== 'talk' || !this.handle || (!proactive && this.reconnects >= MAX_RECONNECTS)) return false
    if (this.resuming) return true
    this.resuming = true
    if (!proactive) this.reconnects++
    this.log('reconnect', { attempt: this.reconnects, proactive })
    this.liveSince = 0
    this.goAwayPending = false
    this.modelTurnOpen = false
    this.bargedIn = false
    window.clearTimeout(this.bargeInResetTimer)
    this.bargeInResetTimer = undefined
    this.activityOpen = false
    if (this.holding) {
      this.holding = false
      this.update({ holding: false })
    }
    window.clearTimeout(this.goAwayTimer)
    window.clearTimeout(this.renewTimer)
    this.renewTimer = undefined
    this.renewPending = false
    this.audible(false)
    this.playback?.port.postMessage('clear')
    const old = this.socket
    if (old) {
      old.onopen = old.onmessage = old.onclose = old.onerror = null
      try { old.close() } catch { /* already closed */ }
    }
    this.update({ phase: 'connecting' })
    window.clearTimeout(this.connectTimeout)
    this.connectTimeout = window.setTimeout(() => this.stop('Live voice could not reconnect. Tap Talk to start again.'), 30_000)
    this.track(api<Session>('/agent/live/session', { body: { session_id: this.id, conversation_id: this.conversationId, resume_handle: this.handle } })
      .then((session) => {
        this.resuming = false
        if (this.stopping) return
        const nextListening = session.listening ?? null
        if (this.intendedListening === 'hold' && nextListening !== 'hold') {
          this.stop('Hold-to-talk could not be enabled on reconnect. Tap Talk to start again.')
          return
        }
        this.listening = nextListening
        if (this.listening !== 'hold') this.holding = false
        this.design = session.design ?? 'direct'
        this.nonBlockingTools = !!session.non_blocking_tools
        this.update({ workflowCard: session.workflow_card ?? this.state.workflowCard, listening: this.listening, holding: this.holding, design: this.design })
        this.connect(session)
        this.applySession(session)
      })
      .catch((e) => {
        this.resuming = false
        this.stop(e instanceof ApiError ? e.message : 'Live voice could not reconnect. Tap Talk to start again.')
      }))
    return true
  }

  stop(message?: string, leaving = false) {
    if (this.stopping) {
      if (leaving) void this.finish(true)
      return
    }
    this.stopping = true
    this.error = message
    if (message) this.log('error', { message })
    this.mic?.getTracks().forEach((track) => track.stop())
    this.playback?.port.postMessage('clear')
    this.playback?.disconnect()
    this.capture?.disconnect()
    void this.context?.close().catch(() => {})
    window.clearInterval(this.timer)
    window.clearTimeout(this.connectTimeout)
    window.clearTimeout(this.userTurnTimeout)
    window.clearTimeout(this.speakQuiet)
    window.clearTimeout(this.goAwayTimer)
    window.clearTimeout(this.renewTimer)
    window.clearTimeout(this.updateTimer)
    window.clearTimeout(this.bargeInResetTimer)
    this.bargeInResetTimer = undefined
    document.removeEventListener('visibilitychange', this.visibility)
    this.thinkingCount = 0
    const wasLive = this.state.phase === 'live'
    this.update({ phase: 'saving', level: 0, speaking: 0, thinking: false })
    if (!leaving && !message && wasLive && this.socket?.readyState === WebSocket.OPEN) {
      this.send({ realtimeInput: { audioStreamEnd: true } })
      this.drainTimeout = window.setTimeout(() => void this.finish(), this.purpose === 'correction' ? 4500 : 1500)
    } else {
      void this.finish(leaving)
    }
  }

  retry() { void this.save() }

  attachEvidence(attachments: Attachment[]) {
    if (this.purpose !== 'talk' || this.stopping || this.state.phase !== 'live') throw new Error('Start Live Talk before attaching evidence.')
    if (this.state.evidence?.uploading) throw new Error('Wait for the current upload to finish.')
    if (attachments.length > 12) throw new Error('Choose up to 12 files at a time.')
    if (attachments.some(({ category }) => category !== 'general' && category !== 'rc' && category !== 'store_only')) {
      throw new Error('Choose a supplier or lorry photo or PDF for Live Talk.')
    }
    this.evidenceUploads = attachments.map((attachment) => ({ attachment }))
    this.retryEvidence()
  }

  retryEvidence() {
    if (this.stopping || this.state.phase !== 'live' || this.state.evidence?.uploading || !this.evidenceUploads.length) return
    this.track(this.uploadEvidence())
  }

  private async uploadEvidence() {
    const uploads = [...this.evidenceUploads]
    this.update({ evidence: { uploading: true, retry: false, message: 'Uploading evidence…' } })
    const errors = new Map<EvidenceUpload, string>()
    for (const upload of uploads) {
      if (this.stopping) break
      if (upload.id !== undefined) continue
      try {
        const doc = await uploadDocument(upload.attachment, { source: 'agent', session_id: this.id, conversation_id: String(this.conversationId) })
        upload.id = doc.id
      } catch (e) {
        errors.set(upload, e instanceof ApiError && e.status < 500 ? e.message : 'The file could not be uploaded.')
      }
    }
    const uploaded = uploads.filter((upload) => upload.id !== undefined)
    let status = ''
    if (uploaded.length) {
      try {
        const result = await post<EvidenceReply>('documents', this.body({ document_ids: uploaded.map(({ id }) => id) }))
        const roots = new Map(result.documents.filter((doc) => doc.parent_id === null).map((doc) => [doc.id, doc]))
        const received = [...roots.values()]
        const read = received.filter((doc) => doc.status === 'read').length
        const failed = received.filter((doc) => doc.status === 'failed').length
        const linked = received.filter((doc) => doc.load_id !== null || result.documents.some((page) => page.parent_id === doc.id && page.load_id !== null)).length
        status = [`${received.length} attached to Talk`, read ? `${read} read` : '', linked ? `${linked} linked to a lorry` : '',
          failed ? `${failed} could not be read` : '', received.length > read + failed ? `${received.length - read - failed} awaiting reading` : '',
        ].filter(Boolean).join(' · ')
        this.evidenceUploads = uploads.filter((upload) => {
          if (upload.id === undefined) return true
          if (roots.get(upload.id)?.status !== 'failed') return false
          upload.id = undefined // Retry the reading via the deduplicated upload.
          return true
        })
        if (result.attach && !this.stopping) {
          this.erpUpdate(`Evidence status: ${JSON.stringify(result)}`)
          this.track(this.proposeAttach(result.attach))
        } else if (result.refresh_arrival_draft && !this.stopping) {
          this.track(this.refreshArrivalDraft(result))
        } else if (!this.stopping) {
          this.erpUpdate(`Evidence status: ${JSON.stringify(result)}`)
        }
      } catch (e) {
        status = e instanceof ApiError && e.status < 500 ? e.message : 'Could not attach the uploaded files. Retry to register them.'
      }
    }
    this.update({ evidence: { uploading: false, retry: this.evidenceUploads.length > 0,
      message: [status, ...new Set(errors.values())].filter(Boolean).join(' · '),
    } })
  }

  private async finish(leaving = false) {
    if (this.stopped) return
    this.stopped = true
    window.clearTimeout(this.drainTimeout)
    window.removeEventListener('pagehide', this.leave)
    // Log any in-progress spoken line before flushing events so the server event log has the full call.
    if (this.lastLine.user && this.lastLine.user !== this.lastUserTurn) {
      const turnId = this.purpose === 'talk' ? crypto.randomUUID() : undefined
      this.log('user_turn', { text: this.lastLine.user.text, ...(turnId ? { turn_id: turnId } : {}) })
      if (this.purpose === 'talk') this.userTurnsLogged++
      this.lastUserTurn = this.lastLine.user
    }
    if (this.lastLine.assistant) {
      this.log('agent_turn', { text: this.lastLine.assistant.text })
      delete this.lastLine.assistant
    }
    if (this.socket) {
      this.socket.onopen = this.socket.onmessage = this.socket.onclose = this.socket.onerror = null
      this.socket.close()
    }
    if (!leaving) {
      await this.opening?.catch(() => {})
      await Promise.allSettled([...this.requests])
    }
    await this.flushEvents(leaving)
    await this.save(leaving)
  }

  private async save(leaving = false) {
    if (this.saving) return
    this.saving = true
    this.update({ phase: 'saving', error: undefined })
    try {
      if (this.conversationId) {
        await this.flushEvents(leaving)
        const body = this.body({
          transcript: this.purpose === 'correction' ? [] : this.transcript,
          from_events: this.purpose === 'talk' && this.eventsSaved > 0 && this.eventLog.length === 0,
          event_seq: this.eventSeq,
          expected_turns: this.userTurnsLogged,
        })
        const keepalive = leaving && new Blob([JSON.stringify(body)]).size < 60_000
        const saved = await Promise.allSettled([
          post('end', body, keepalive),
          ...[...this.usage].map(([id, metadata]) => this.bill(id, metadata)),
        ])
        if (saved.some((result) => result.status === 'rejected')) throw new Error('Could not save Live voice. Reconnect and tap Retry to save the transcript and usage.')
      }
      this.events.done(this.conversationId, this.error, this.purpose === 'correction' ? this.state.user : undefined)
    } catch (e) {
      this.update({ phase: 'retry', error: (e as Error).message })
    } finally { this.saving = false }
  }

  private update(change: Partial<VoiceState>) {
    this.state = { ...this.state, ...change }
    this.events.state(this.state)
  }

  private tick = () => {
    const now = Date.now()
    const limit = this.purpose === 'correction' ? TWO_MINUTES : this.durable ? SIXTY_MINUTES : FIFTEEN_MINUTES
    if (now - this.started >= limit || (this.hiddenAt && now - this.hiddenAt >= TWO_MINUTES)) this.stop()
    else if (this.purpose === 'talk' && this.expiresAt > 0 && now >= this.expiresAt && !this.resuming) {
      if (this.durable && this.handle) this.renewNow()
      else this.stop('Live voice session expired. Tap Talk to start again.')
    } else this.update({ seconds: Math.floor((now - this.started) / 1000) })
  }

  private visibility = () => {
    // Catch the deadline on return as well, since background tabs can throttle timers.
    this.tick()
    this.hiddenAt = document.hidden ? Date.now() : 0
  }

  private leave = () => this.stop(undefined, true)

  private send(message: unknown): boolean {
    if (this.socket?.readyState !== WebSocket.OPEN) return false
    try {
      this.socket.send(JSON.stringify(message))
      return true
    } catch {
      return false
    }
  }

  /** Records what happens in the call (turns, updates, interruptions, claims, errors) on the server as it happens. */
  private log(kind: string, data: Record<string, unknown> = {}) {
    if (this.purpose !== 'talk' || !this.conversationId) return
    const seq = ++this.eventSeq
    this.eventLog.push({ event_id: `${this.id}-${seq}`, seq, kind, at: new Date().toISOString(), data })
    if (this.eventLog.length >= 40) void this.flushEvents()
    else if (!this.eventTimer) this.eventTimer = window.setTimeout(() => void this.flushEvents(), 1500)
  }

  private flushEvents(keepalive = false): Promise<void> {
    window.clearTimeout(this.eventTimer)
    this.eventTimer = undefined
    const run = this.flushChain.then(() => this.drainEvents(keepalive))
    this.flushChain = run.catch(() => {})
    this.track(run)
    return run
  }

  private async drainEvents(keepalive: boolean) {
    if (!this.eventLog.length || !this.conversationId) return
    while (this.eventLog.length) {
      const batch = this.eventLog.slice(0, 60)
      const maxRetries = keepalive ? 0 : 1
      let sent = false
      for (let attempt = 0; attempt <= maxRetries; attempt++) {
        try {
          const res = await post<{ saved?: number; acknowledged?: number }>('events', this.body({ events: batch, client_now: new Date().toISOString() }), keepalive)
          const acked = res?.acknowledged ?? res?.saved
          if (acked === undefined || acked >= batch.length) {
            this.eventLog.splice(0, batch.length)
            this.eventsSaved += typeof res?.saved === 'number' ? res.saved : batch.length
            sent = true
            break
          }
        } catch {
          // Keep batch in eventLog so a retry or /end fallback preserves all speech.
        }
        if (attempt < maxRetries) await new Promise((r) => window.setTimeout(r, 100))
      }
      if (!sent) {
        if (!this.stopping && !this.eventTimer) this.eventTimer = window.setTimeout(() => void this.flushEvents(), 3000)
        break
      }
    }
  }

  /**
   * ERP news for the model, marked so it is never taken as the user's words or approval. It waits until nobody is
   * speaking and no ERP work is running, then goes as one merged turn, so it never cuts across the user.
   */
  private erpUpdate(text: string, turnId?: string) {
    if (this.stopping) return
    this.updates.push({ text, turnId })
    this.flushUpdates()
  }

  private cancelTurnUpdates(turnId: string) {
    const remaining = this.updates.filter((u) => u.turnId !== turnId)
    if (remaining.length === this.updates.length) return
    this.updates = remaining
    if (!this.updates.length) {
      window.clearTimeout(this.updateTimer)
      this.updateTimer = undefined
    }
  }

  private flushUpdates = () => {
    window.clearTimeout(this.updateTimer)
    this.updateTimer = undefined
    if (this.stopping || !this.updates.length) return
    const userSpeaking = this.holding || !!this.lastLine.user || Date.now() - this.lastUserWords < 1200
    if (this.state.phase !== 'live' || this.socket?.readyState !== WebSocket.OPEN || this.agentAudible || userSpeaking || this.toolsRunning > 0 || this.confirming || this.decidingTurns > 0 || this.resuming) {
      this.updateTimer = window.setTimeout(this.flushUpdates, 400)
      return
    }
    const joined = this.updates.map((u) => `[ERP update] ${u.text}`).join('\n')
    const text = joined.slice(0, 12000)
    let ok = false
    if (this.updatesAsText) {
      ok = this.send({ realtimeInput: { text } })
    } else {
      this.lastClientContent = Date.now()
      ok = this.send({ clientContent: { turns: [{ role: 'user', parts: [{ text }] }], turnComplete: true } })
    }
    if (!ok) {
      this.updateTimer = window.setTimeout(this.flushUpdates, 400)
      return
    }
    // The model now answers this news, not the user's words: that reply is always spoken.
    const decided = this.turnDecision
    if (decided && decided.replyTurn === undefined) decided.replyTurn = 0
    else if (decided?.outcome === 'erp' && decided.replyTurn === this.modelTurns && this.modelTurnOpen) decided.dropUntil = Date.now() + 1500
    if (joined.length <= 12000) {
      this.updates = []
    } else {
      let rest = joined.slice(12000)
      if (rest.startsWith('\n')) rest = rest.slice(1)
      this.updates = [{ text: rest }]
      this.updateTimer = window.setTimeout(this.flushUpdates, 200)
    }
    this.log('update', { text: text.slice(0, 1500) })
  }

  /** The agent's voice started or stopped playing. */
  private audible(playing: boolean) {
    if (playing === this.agentAudible) return
    this.agentAudible = playing
    if (!playing) {
      if (this.loudChunks > 0 && this.heldBack.length > 0 && this.listening !== 'hold') {
        const tail = this.heldBack.splice(-Math.min(this.heldBack.length, this.loudChunks + 2))
        for (const chunk of tail) this.send({ realtimeInput: { audio: { mimeType: 'audio/pcm;rate=16000', data: chunk } } })
      }
      this.loudChunks = 0
      this.heldBack = []
      window.clearTimeout(this.speakQuiet)
      this.update({ speaking: 0 })
      this.flushUpdates()
      if (this.goAwayPending) this.reconnectNow()
    }
  }

  /**
   * One 20 ms microphone chunk. Hold to talk sends only while held. Otherwise:
   * - While the agent is quiet, an adaptive noise gate sends clean SILENCE during steady phone/AGC ambient hum (keeping
   *   a 160 ms pre-roll so the first syllable is never clipped and a 320 ms hangover so trailing Tamil syllables finish)
   *   so Google's VAD triggers in ~1 s instead of stalling 6–15 s on room noise.
   * - While the agent's voice plays, the mic is held back (silence is sent) so the agent never hears itself or the room;
   *   speaking over it for a moment barges in: playback stops and the held-back audio is sent first.
   */
  private microphone(pcm: string, level: number) {
    const send = (data: string) => this.send({ realtimeInput: { audio: { mimeType: 'audio/pcm;rate=16000', data } } })
    if (this.listening === 'hold') {
      if (this.holding) send(pcm)
      return
    }
    if (!this.agentAudible || this.bargedIn) {
      if (!this.agentAudible) {
        const capped = Math.min(level, 0.022)
        if (!this.noiseFloor) {
          this.noiseFloor = level < 0.008 ? level : 0.004
        } else if (capped < this.noiseFloor) {
          this.noiseFloor = this.noiseFloor * 0.88 + capped * 0.12
        } else if (this.speechHangover === 0) {
          this.noiseFloor = this.noiseFloor * 0.96 + capped * 0.04
        } else if (level <= 0.022) {
          // Gentle upward tracking lets a fan-noise room settle even if noise started above the initial floor, without clipping speech.
          this.noiseFloor = this.noiseFloor * 0.994 + capped * 0.006
        }
      }
      const openThreshold = Math.min(0.045, Math.max(0.008, this.noiseFloor * 2.2))
      const keepThreshold = Math.min(0.032, Math.max(0.0055, this.noiseFloor * 1.6))
      if (this.speechHangover > 0) {
        if (level >= keepThreshold) this.speechHangover = SPEECH_HANGOVER
        else this.speechHangover--
        send(pcm)
        return
      }
      if (level >= openThreshold) {
        this.speechHangover = SPEECH_HANGOVER
        for (const pre of this.preSpeech.splice(0)) send(pre)
        send(pcm)
        return
      }
      this.preSpeech.push(pcm)
      if (this.preSpeech.length > PRE_SPEECH_CHUNKS) this.preSpeech.shift()
      send(SILENCE)
      return
    }
    this.heldBack.push(pcm)
    if (this.heldBack.length > HELD_BACK_CHUNKS) this.heldBack.shift()
    this.loudChunks = level > Math.max(0.05, this.noiseFloor * 4.0) ? this.loudChunks + 1 : Math.max(0, this.loudChunks - 1)
    if (this.loudChunks < BARGE_IN_CHUNKS) {
      send(SILENCE)
      return
    }
    this.bargedIn = true
    window.clearTimeout(this.bargeInResetTimer)
    this.bargeInResetTimer = window.setTimeout(() => {
      this.bargeInResetTimer = undefined
      if (this.bargedIn && this.modelTurnOpen && !this.lastLine.user) {
        this.bargedIn = false
      }
    }, BARGE_IN_RECOVER_MS)
    this.speechHangover = SPEECH_HANGOVER
    this.preSpeech = []
    this.log('barge_in')
    this.playback?.port.postMessage('clear')
    this.update({ speaking: 0 })
    for (const chunk of this.heldBack.splice(0)) send(chunk)
  }

  /** Hold to talk: the user started speaking (button or space bar held). */
  holdStart() {
    if (this.listening !== 'hold' || this.holding || this.state.phase !== 'live' || this.socket?.readyState !== WebSocket.OPEN) return
    if (!this.send({ realtimeInput: { activityStart: {} } })) return
    this.activityOpen = true
    this.holding = true
    this.playback?.port.postMessage('clear')
    this.audible(false)
    this.update({ holding: true })
  }

  /** Hold to talk: the user let go; Google answers now. */
  holdEnd() {
    if (!this.holding) return
    this.holding = false
    if (this.activityOpen) {
      this.send({ realtimeInput: { activityEnd: {} } })
      this.activityOpen = false
    }
    this.update({ holding: false })
    // The last words can arrive just after the release; wait for endUserTurn/decideTurn before any GoAway reconnect.
    window.clearTimeout(this.userTurnTimeout)
    this.userTurnTimeout = window.setTimeout(() => this.endUserTurn(), 900)
  }

  /** Google is ending this connection: reconnect with the resumption handle at a quiet moment, before it closes. */
  private goingAway(timeLeft?: string) {
    if (this.goAwayPending || !this.handle) return
    this.goAwayPending = true
    this.log('go_away', { time_left: timeLeft ?? null })
    const left = Math.max(0, (parseFloat(timeLeft ?? '') || 10) * 1000 - 1500)
    this.goAwayTimer = window.setTimeout(() => this.reconnectNow(true), left)
    if (!this.agentAudible && !this.holding && this.toolsRunning === 0 && !this.confirming && this.decidingTurns === 0) this.reconnectNow()
  }

  private reconnectNow(force = false) {
    if (!this.goAwayPending || this.stopping) return
    if (!force && (this.agentAudible || this.holding || this.toolsRunning > 0 || this.confirming || this.decidingTurns > 0)) return
    this.resume()
  }

  /** The user's last few lines plus any live in-flight transcript so a fast toolCall never misses the current utterance. */
  private recentWords() {
    const lines = this.transcript.filter((entry): entry is Line => entry.role === 'user').slice(-5).map((line) => line.text.trim()).filter(Boolean)
    const live = (this.state.user ?? '').trim()
    if (live && lines.at(-1) !== live) lines.push(live)
    return lines.join('\n').slice(-4000)
  }

  answer(text: string, step?: string) {
    if (this.state.phase !== 'live') return
    if (!/^[a-z_ ]+:\s/i.test(text) && !/^skip (?:all optional|\d+ steps?)$/i.test(text.trim())) {
      const clean = text.replace(/\[\s*(?:erp\s+update|erp|system)\s*[^\]]*\]/gi, '').trim()
      if (clean) this.send({ realtimeInput: { text: clean } })
      return
    }
    if (!this.state.answering) this.track(this.answerQuestion(text, step))
  }

  /** Never interpolate raw private field values (phone, address, PAN, GSTIN, email, bank) into Google [ERP update] strings. */
  private safeUpdateAnswer(rawText: string, how: 'on screen' | 'aloud', explicitField?: string | null): string {
    const candidates = [explicitField, this.state.workflowCard?.field, this.state.workflowCard?.reply_label, rawText.split(':')[0]]
      .map((v) => (v ?? '').trim())
      .filter(Boolean)
    const privateRe = /^(?:phone|mobile|gstin|pan|email|e-mail|postal\s+address|address|state(?:_name)?|bank|account(?:\s+(?:no|number))?|ifsc|aadhaar)$/i
    const privateMatch = candidates.find((c) => privateRe.test(c))
    const looksPrivate = /[A-Z]{5}\d{4}[A-Z]|\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]|[^\s@]+@[^\s@]+\.[^\s@]+|(?:\+?\d[\d\s-]{6,}\d)/i.test(rawText)
    if (privateMatch || looksPrivate) {
      return `The user answered the ${privateMatch || candidates[0] || 'details'} question ${how}`
    }
    return `The user answered ${how}: "${rawText}"`
  }

  private async answerQuestion(text: string, step?: string, spoken = false) {
    const id = `answer-${crypto.randomUUID()}`
    const name = 'purchase_answer'
    if (!spoken) this.transcript.push({ role: 'user', text })
    this.transcript.push({ role: 'tool', id, name })
    this.update({ answering: true, workflowError: undefined })
    try {
      const prevField = this.state.workflowCard?.field ?? this.state.workflowCard?.reply_label ?? null
      const response = await post<ToolReply>('tool', this.body({ id, name, user_words: text, question_step: step, client_seq: this.eventSeq }))
      const summary = this.safeUpdateAnswer(text, spoken ? 'aloud' : 'on screen', prevField)
      this.showTool(id, response)
      this.erpUpdate(`${summary}. ${response.result.phone_confirmation_pending
        ? 'Ask the user to check the number shown on the card and say yes or no.' : 'A draft update does not save a record.'} ${JSON.stringify(response.result)}`)
    } catch (e) {
      if (e instanceof ApiError && e.status === 410) {
        this.stop(e.message || 'Live voice session expired. Tap Talk to start again.')
        return
      }
      const message = e instanceof ApiError && e.status < 500 ? e.message : 'Could not save that answer. Try again.'
      this.update({ workflowError: message })
    } finally {
      this.update({ answering: false })
    }
  }

  approvalResult(token: string, result: ApprovalResult) {
    const entry = this.state.cards.find(({ card }) => card.token === token)
    if (!entry && this.state.workflowCard?.token !== token) return false
    this.showApproval(entry?.id ?? 'resumed-workflow', result)
    return true
  }

  async executeCard(token: string, decline: boolean) {
    const entry = this.state.cards.find(({ id, card }) => id === this.workflowCardId && card.token === token)
    if (!entry) return false
    if (this.confirming) throw new Error('Your confirmation is being saved.')
    this.confirming = true
    const request = post<ApprovalResult>('confirm', this.body({ id: entry.id, spoken: decline ? 'no' : 'yes', token, client_seq: this.eventSeq }))
    this.track(request)
    try {
      this.showApproval(entry.id, await request)
      return true
    } finally { this.confirming = false }
  }

  private body<T extends object>(data: T) {
    return { ...data, session_id: this.id, conversation_id: this.conversationId }
  }

  private track(request: Promise<unknown>) {
    this.requests.add(request)
    void request.then(() => this.requests.delete(request), () => this.requests.delete(request))
  }

  private receive(message: LiveMessage) {
    if (message.setupComplete && !this.stopping) {
      this.setupDone = true
      this.maybeGoLive()
    }
    const content = message.serverContent
    if (content?.interrupted) {
      window.clearTimeout(this.bargeInResetTimer)
      this.bargeInResetTimer = undefined
      this.playback?.port.postMessage('clear')
      this.audible(false)
      this.log('interrupted', { text: this.lastLine.assistant?.text.slice(0, 500) ?? '' })
    }
    if (content?.inputTranscription?.text) {
      window.clearTimeout(this.bargeInResetTimer)
      this.bargeInResetTimer = undefined
    }
    this.caption('user', content?.inputTranscription?.text)
    // A new reply from the agent is Google's sign that the user's turn ended (its voice detection, not a browser
    // timer). Late words or audio of a reply the user talked over are not a new reply and are not played.
    const output = !!(content?.outputTranscription?.text || content?.modelTurn?.parts?.length)
    if (output && !this.modelTurnOpen && !content?.interrupted) {
      this.modelTurnOpen = true
      this.modelTurns++
      this.bargedIn = false
      window.clearTimeout(this.bargeInResetTimer)
      this.bargeInResetTimer = undefined
      if (this.lastLine.user) this.endUserTurn()
      this.claimReplyTurn()
    }
    if (content?.turnComplete || content?.interrupted) {
      this.modelTurnOpen = false
      if (content?.turnComplete) {
        this.bargedIn = false
        window.clearTimeout(this.bargeInResetTimer)
        this.bargeInResetTimer = undefined
      }
    }
    const gate = this.replyGate()
    if (content?.interrupted && this.turnDecision?.held) this.dropHeld(this.turnDecision)
    const pcm = this.playback && !this.stopping && !content?.interrupted && !this.bargedIn && !this.holding
      ? (content?.modelTurn?.parts ?? []).flatMap((part) => part.inlineData?.mimeType.startsWith('audio/pcm') ? [decode(part.inlineData.data)] : []) : []
    if (gate === 'wait' && !content?.interrupted) this.holdReply(content?.outputTranscription?.text, pcm, !!content?.turnComplete)
    else if (gate === 'say') this.say(content?.outputTranscription?.text, pcm)
    // Interruption stops assistant playback. The user's approval transcript can
    // still be arriving, including in the same frame as the interruption.
    if (content?.inputTranscription?.finished || content?.turnComplete) this.endUserTurn()
    if (content?.turnComplete && this.lastLine.assistant) this.agentTurn(this.lastLine.assistant.text)
    if (content?.turnComplete || content?.interrupted) delete this.lastLine.assistant
    if (content?.interrupted && this.state.speaking) this.update({ speaking: 0 })
    if (content?.turnComplete) this.reconnectNow()
    for (const id of message.toolCallCancellation?.ids ?? []) this.cancelled.add(id)
    const update = message.sessionResumptionUpdate
    if (update?.resumable && update.newHandle) {
      this.handle = update.newHandle
      if (this.renewPending) {
        this.renewPending = false
        this.renewNow()
      }
    }
    // Google closes the connection soon after goAway: reconnect first, at a quiet moment.
    if (message.goAway && this.purpose === 'talk') this.goingAway(message.goAway.timeLeft)
    if (message.toolCall) {
      this.bargedIn = false
      window.clearTimeout(this.bargeInResetTimer)
      this.bargeInResetTimer = undefined
      if (!this.modelTurnOpen) {
        this.modelTurnOpen = true
        this.modelTurns++
        if (this.lastLine.user) this.endUserTurn()
        this.claimReplyTurn()
      }
      if (this.turnDecision?.replyTurn === this.modelTurns) this.turnDecision.toolSeen = true
    }
    if (message.toolCall && !this.stopping && this.purpose === 'talk') this.track(this.tools(message.toolCall.functionCalls))
    if (message.usageMetadata) {
      const id = String(++this.report)
      const metadata = message.usageMetadata
      this.usage.set(id, metadata)
      this.track(this.bill(id, metadata).catch(() => {
        if (!this.stopping) this.stop('Could not report Live voice usage. Check the connection and try again.')
      }))
    }
  }

  /** The model's words, on screen and aloud. */
  private say(text: string | undefined, audio: ArrayBuffer[]) {
    if (this.purpose === 'talk') this.caption('assistant', text)
    for (const pcm of audio) {
      this.speakLevel(pcm)
      this.playback?.port.postMessage(pcm, [pcm])
    }
  }

  /** The first model turn after the user's words is its own reply to them. */
  private claimReplyTurn() {
    if (this.turnDecision && this.turnDecision.replyTurn === undefined) this.turnDecision.replyTurn = this.modelTurns
  }

  /**
   * Whether the model's words are spoken now. With a card open, "Confirm" or "skip" is the ERP's to settle, and the
   * voice model, not knowing that yet, used to announce a result of its own. Its reply waits for the decision (about
   * 0.2 s): dropped when the ERP handled the turn, whose result is spoken instead, and said as usual when it did not.
   */
  private replyGate(): 'say' | 'wait' | 'drop' {
    const d = this.turnDecision
    if (!d?.gated || d.toolSeen || d.replyTurn !== this.modelTurns) return 'say'
    if (d.outcome === 'erp') return d.dropUntil !== undefined && Date.now() > d.dropUntil ? 'say' : 'drop'
    return d.outcome === 'model' ? 'say' : 'wait'
  }

  private holdReply(text: string | undefined, pcm: ArrayBuffer[], complete: boolean) {
    const d = this.turnDecision!
    d.held ??= { pcm: [], text: '', complete: false, timer: window.setTimeout(() => this.settleReply(d, false), REPLY_HOLD_MS) }
    d.held.text += text ?? ''
    d.held.pcm.push(...pcm)
    d.held.complete ||= complete
  }

  private dropHeld(d: TurnDecisionState) {
    window.clearTimeout(d.held?.timer)
    d.held = undefined
  }

  private settleReply(d: TurnDecisionState, erp: boolean) {
    if (d.outcome) return
    d.outcome = erp ? 'erp' : 'model'
    const held = d.held
    this.dropHeld(d)
    if (!held || erp || this.stopping) return
    this.say(held.text, this.bargedIn || this.holding ? [] : held.pcm)
    if (held.complete && this.lastLine.assistant) {
      this.agentTurn(this.lastLine.assistant.text)
      delete this.lastLine.assistant
    }
  }

  private lastLine: Partial<Record<Line['role'], Line>> = {}
  private lastUserTurn?: NonNullable<typeof this.lastLine.user>

  /**
   * The agent finished a turn. If it said something was saved and nothing was saved since the user last spoke, the
   * screen says "Not saved yet" and the agent is told to correct itself; a draft change claimed with no tool call is
   * only recorded. Audio cannot be unsaid, so this backs up the design rather than replacing it.
   */
  private agentTurn(text: string) {
    this.log('agent_turn', { text })
    const found = claims(text)
    if (found.saved.length && !this.turnSaved) {
      this.log('claim', { kind: 'saved', claims: found.saved })
      this.update({ claimWarning: 'Not saved yet. The agent said it was saved, but the ERP has saved nothing in this turn.' })
      this.erpUpdate(`You said: "${found.saved.join(' ')}" But the ERP saved nothing in this turn. Correct it now: tell the user it is not saved yet and what is still needed.`)
    } else if (found.changed.length && !this.turnTool && !this.turnSaved) {
      this.log('claim', { kind: 'changed', claims: found.changed })
    }
  }

  /** The user's turn ended: act on it once, then start a new line for the next words. */
  private endUserTurn() {
    const line = this.lastLine.user
    this.completeUserTurn()
    if (this.lastLine.user === line) delete this.lastLine.user
    if (this.goAwayPending) this.reconnectNow()
  }

  private completeUserTurn() {
    window.clearTimeout(this.userTurnTimeout)
    const line = this.lastLine.user
    if (!line || this.stopping || line === this.lastUserTurn) return
    const turnId = this.purpose === 'talk' ? crypto.randomUUID() : undefined
    this.log('user_turn', { text: line.text, ...(turnId ? { turn_id: turnId } : {}) })
    if (this.purpose === 'talk') this.userTurnsLogged++
    this.turnSaved = this.turnTool = false
    if (this.state.claimWarning) this.update({ claimWarning: undefined })
    this.lastUserTurn = line
    if (this.purpose !== 'talk') {
      this.events.userTurn?.(line.text, this.state, this.conversationId)
      return
    }
    // The server decides, once, whether these words answer the card on screen (Yes/No, a phone number, skip,
    // "don't know"). The model's tool calls for this turn wait for that decision.
    const decision: TurnDecisionState = {
      line,
      modelTurn: this.modelTurns,
      turnId: turnId!,
      decided: Promise.resolve(false),
      gated: ['confirm', 'purchase_question'].includes(String(this.state.workflowCard?.type)),
    }
    if (this.turnDecision?.held) this.settleReply(this.turnDecision, false)
    decision.decided = this.decideTurn(line, decision).then((erp) => {
      this.settleReply(decision, erp)
      return erp
    })
    this.turnDecision = decision
    this.track(decision.decided)
  }

  private syncWorking() {
    const working = this.toolsRunning > 0 || this.decidingTurns > 0
    const thinking = this.thinkingCount > 0
    if (!!this.state.working !== working || !!this.state.thinking !== thinking) this.update({ working, thinking })
  }

  /** Builds the direct blocking toolResponse payload when /turn confirms or declines an approval card. */
  private buildConfirmHandledPayload(result: ApprovalResult): Record<string, unknown> {
    const payload: Record<string, unknown> = {
      confirmation_status: result.declined ? 'declined' : result.order_selected ? 'order_selected' : 'saved',
      record_saved: !result.declined && !result.order_selected,
      text: result.text,
      say: result.follow_up?.say ?? result.say ?? result.text,
      erp_state: result.erp_state ?? null,
    }
    if (result.resume_purchase) payload.resume_purchase = result.resume_purchase
    if (result.follow_up !== undefined) payload.follow_up = result.follow_up
    return payload
  }

  /** Builds the direct blocking toolResponse payload when /turn answers an open workflow question. */
  private buildAnswerHandledPayload(reply: ToolReply): Record<string, unknown> {
    const r = reply.result
    const payload: Record<string, unknown> = {}
    for (const key of [
      'say',
      'reply_language',
      'question',
      'erp_state',
      'voice_confirmation',
      'check_values',
      'record_saved',
      'draft_updated',
      'confirmation_required',
      'phone_confirmation_pending',
      'rules',
    ] as const) {
      if (r[key] !== undefined) payload[key] = r[key]
    }
    if (r.status !== undefined) payload.erp_status = r.status
    if ((typeof payload.say !== 'string' || !payload.say.trim()) && typeof reply.card?.text === 'string' && reply.card.text.trim()) {
      payload.say = reply.card.text
    }
    if (payload.voice_confirmation == null && reply.voice_confirmation) {
      payload.voice_confirmation = reply.voice_confirmation
    }
    return payload
  }

  /** Sends a finished user turn to the ERP's decider; true when the ERP handled it (the model must not act on it). */
  private async decideTurn(line: Line, decisionState: TurnDecisionState): Promise<boolean> {
    const card = this.state.workflowCard
    const approval = card?.type === 'confirm'
    this.decidingTurns++
    this.syncWorking()
    try {
      const decision = await post<TurnDecision>('turn', this.body({
        turn_id: decisionState.turnId,
        text: line.text,
        card_token: card?.token ?? null,
        question_step: card?.step_id ?? null,
        client_seq: this.eventSeq,
      }))
      if (decision.decided === 'confirm' && decision.result) {
        if (this.proposal?.id === decision.call_id) this.proposal = undefined
        decisionState.handledPayload = this.buildConfirmHandledPayload(decision.result)
        this.showApproval(decision.call_id!, decision.result, decisionState.turnId)
        return true
      }
      if (decision.decided === 'answer' && decision.reply) {
        const prevField = decision.answer?.split(':')[0]?.trim() || card?.field || card?.reply_label || null
        this.transcript.push({ role: 'tool', id: decision.call_id!, name: 'purchase_answer' })
        const summary = this.safeUpdateAnswer(line.text, 'aloud', prevField)
        decisionState.handledPayload = this.buildAnswerHandledPayload(decision.reply)
        this.showTool(decision.call_id!, decision.reply)
        this.turnTool = true
        this.erpUpdate(`${summary}. ${decision.reply.result.phone_confirmation_pending
          ? 'Ask the user to check the number shown on the card and say yes or no.' : 'A draft update does not save a record.'} ${JSON.stringify(decision.reply.result)}`, decisionState.turnId)
        return true
      }
    } catch (e) {
      if (e instanceof ApiError && e.status === 410) {
        this.stop(e.message || 'Live voice session expired. Tap Talk to start again.')
        return true
      }
      // A refused answer to the card on screen (it changed, it expired) is still the ERP's to report, not the model's.
      if (e instanceof ApiError && e.status < 500) {
        this.update(approval ? { confirmation: this.proposal?.phrase ?? undefined, confirmationMessage: e.message } : { workflowError: e.message })
        this.erpUpdate(`The user's reply could not be applied: ${e.message} Nothing was saved. Tell the user.`)
        return true
      }
    } finally {
      this.decidingTurns--
      this.syncWorking()
      this.flushUpdates()
      if (this.goAwayPending) this.reconnectNow()
    }
    this.events.userTurn?.(line.text, this.state, this.conversationId)
    return false
  }

  private caption(role: Line['role'], text?: string) {
    if (!text) return
    let line = this.lastLine[role]
    if (!line) {
      line = { role, text: '' }
      this.transcript.push(line)
      this.lastLine[role] = line
    }
    line.text += text
    this.update({ [role]: this.purpose === 'correction'
      ? this.transcript.flatMap((entry) => entry.role === 'user' ? [entry.text.trim()] : []).join(' ')
      : line.text })
    if (role === 'user') this.lastUserWords = Date.now()
    if (role === 'user' && this.events.userTurn && !this.stopping && !this.holding) {
      // The turn ends when Google says so (finished, turn complete, or the agent answering). This only covers a
      // session that never says so; it is longer than any listening profile's pause, so it never cuts the user off.
      window.clearTimeout(this.userTurnTimeout)
      this.userTurnTimeout = window.setTimeout(() => {
        if (this.lastLine.user !== line) return
        this.log('turn_fallback')
        this.endUserTurn()
      }, TURN_FALLBACK_MS)
    }
  }

  private deliveredToolResponses = new Set<string>()

  private async tools(calls: ToolCall[]) {
    // Capture the socket generation before any await so a reconnect during /turn or tool execution
    // never sends an orphaned toolResponse onto a newer socket.
    const callSocketGen = this.socketGen
    this.toolsRunning++
    this.syncWorking()
    const replies: (CompletedToolReply | null)[] = []
    try {
      // A tool call means the user's turn is over: let the ERP decide it first.
      if (this.lastLine.user) this.endUserTurn()
      const userLine = this.lastUserTurn
      const decision = this.turnDecision
      // The model's reply to a turn the ERP already handled (an approval, a skip) must not act on it again.
      const matchTurn = !!decision && decision.line === this.lastUserTurn && this.modelTurns <= decision.modelTurn + 1
      const erpDecided = matchTurn ? await decision.decided : false
      const saving = this.confirming || erpDecided
      // One at a time, in Google's order: two drafts in parallel would race for the same card.
      for (const { id, name, args } of calls) {
        if (this.cancelled.has(id)) {
          replies.push(null)
          continue
        }
        const stored = this.completedTools.get(id)
        if (stored) {
          replies.push(stored)
          continue
        }
        const inFlight = this.inFlightTools.get(id)
        if (inFlight) {
          replies.push(await inFlight)
          continue
        }
        if (this.calls.has(id)) {
          replies.push(null)
          continue
        }
        this.calls.add(id)
        const task = (async (): Promise<CompletedToolReply | null> => {
          if (saving) {
            const handled = { id, name, response: this.buildSavingToolResponse(erpDecided, decision) }
            this.completedTools.set(id, handled)
            return handled
          }
          this.transcript.push({ role: 'tool', id, name, args })
          delete this.lastLine.assistant
          let response: Record<string, unknown>
          try {
            // A tool call may arrive just before the last fragment of the supplier's dictated details.
            if (['draft_vendor', 'draft_purchase_order', 'read_data', 'find_records'].includes(name) && (!userLine || userLine !== this.lastUserTurn)) {
              await new Promise<void>((resolve) => window.setTimeout(resolve, 300))
            }
            if (this.confirming) {
              return { id, name, response: { status: 'confirmation_in_progress', note: CONFIRMATION_IN_PROGRESS_NOTE } }
            }
            const isAskErp = name === 'ask_erp'
            let reply: ToolReply
            if (isAskErp) {
              this.thinkingCount++
              this.syncWorking()
            }
            try {
              reply = await post<ToolReply>('tool', this.body({ id, name, args: args ?? {}, user_words: this.recentWords(), client_seq: this.eventSeq }))
            } finally {
              if (isAskErp) {
                this.thinkingCount = Math.max(0, this.thinkingCount - 1)
                this.syncWorking()
              }
            }
            if (reply.screen && reply.card?.type !== 'open_screen') this.events.follow?.(reply.screen)
            this.showTool(id, reply)
            if (!['read_data', 'find_records', 'open_screen'].includes(name)) this.turnTool = true
            response = reply.result
            // Google cancelled the call, but the ERP already put a card on screen: the model must still know about it.
            if (this.cancelled.has(id) && reply.card) {
              this.erpUpdate(`A card from a request you cancelled is on screen: ${String(reply.card.title ?? reply.card.text ?? reply.card.type)}. Ask the user about it, or say it is not needed. Nothing was saved.`)
            }
          } catch (e) {
            if (e instanceof ApiError && e.status === 410) {
              this.stop(e.message || 'Live voice session expired. Tap Talk to start again.')
              return null
            }
            const message = e instanceof ApiError && e.status < 500 ? e.message : 'Could not finish that action. Try again in the ERP.'
            // Every failure goes back to the model with a status and the words to say, so it never reports success.
            response = { status: 'failed', error: message, record_saved: false, say: `Tell the user: ${message} Nothing was saved.` }
            this.update({ workflowError: message })
          }
          if (this.cancelled.has(id)) return null
          const out = { id, name, response }
          this.completedTools.set(id, out)
          return out
        })()
        this.inFlightTools.set(id, task)
        try {
          replies.push(await task)
        } finally {
          this.inFlightTools.delete(id)
        }
      }
    } finally {
      this.toolsRunning--
      this.syncWorking()
    }
    const functionResponses = replies.filter((r): r is CompletedToolReply => !!r)
    if (!this.stopping && functionResponses.length) {
      const payload = functionResponses.map((r) => (
        this.nonBlockingTools && r.name === 'ask_erp'
          ? {
              ...r,
              scheduling: r.response.status === 'handled_by_erp' || r.response.status === 'confirmation_in_progress'
                ? 'SILENT' as const
                : 'WHEN_IDLE' as const,
            }
          : r
      ))
      if (this.socketGen === callSocketGen && this.send({ toolResponse: { functionResponses: payload } })) {
        this.bargedIn = false
        window.clearTimeout(this.bargeInResetTimer)
        this.bargeInResetTimer = undefined
        for (const r of functionResponses) this.deliveredToolResponses.add(r.id)
      } else {
        // The socket dropped or reconnected while this tool call was in flight: sending an orphaned toolResponse on a
        // new socket can close it (1007), so deliver the finished outcome as an [ERP update] once the new socket is live.
        for (const r of functionResponses) {
          if (!this.deliveredToolResponses.has(r.id)) {
            this.erpUpdate(`Completed ${r.name} while reconnecting (${String(r.response.status ?? 'done')}): ${JSON.stringify(r.response)}`)
          }
        }
      }
    }
    this.flushUpdates()
    this.reconnectNow()
  }

  private buildSavingToolResponse(erpDecided: boolean, decision?: TurnDecisionState): Record<string, unknown> {
    if (this.confirming) {
      return { status: 'confirmation_in_progress', note: CONFIRMATION_IN_PROGRESS_NOTE }
    }
    if (erpDecided && decision?.handledPayload && !this.nonBlockingTools) {
      this.cancelTurnUpdates(decision.turnId)
      return {
        ...decision.handledPayload,
        status: 'handled_by_erp',
        note: 'Already applied by the ERP. Speak the result or say text once concisely in the Reply language — do not add filler.',
      }
    }
    return {
      status: 'handled_by_erp',
      note: 'The ERP applied the user’s reply to the card on screen itself. An [ERP update] with the result follows. Do not repeat it or claim it yourself.',
    }
  }

  /** Loudness of the agent's audio as it arrives (16-bit PCM), eased back to silence when it stops. */
  private speakLevel(pcm: ArrayBuffer) {
    if (++this.speakChunks % 2 === 0) {
      const samples = new Int16Array(pcm)
      let sum = 0
      for (let i = 0; i < samples.length; i += 8) sum += (samples[i] / 32768) ** 2
      const rms = Math.sqrt(sum / Math.max(1, samples.length / 8))
      this.update({ speaking: Math.min(1, rms * 5) })
    }
    window.clearTimeout(this.speakQuiet)
    // The orb settles when the playback worklet says the voice has finished playing (audible). This only covers a
    // worklet that never says so.
    this.speakQuiet = window.setTimeout(() => this.audible(false), 15_000)
  }

  private showTool(id: string, { card, voice_confirmation, sequence, workflow }: ToolReply) {
    if (card?.type === 'open_screen') {
      if (typeof card.path === 'string') this.events.navigate?.(card.path)
      return
    }
    if (workflow && sequence > this.proposalSequence) {
      this.proposalSequence = sequence
      const cards = this.state.cards.filter((entry) => entry.id !== this.workflowCardId)
      this.workflowCardId = card ? id : undefined
      if (card) cards.push({ id, card })
      // Gemini can cancel its reply after the ERP has already prepared the card.
      // The ERP still checks that this card is current before saving.
      const phrase = voice_confirmation
      this.proposal = card?.token && phrase ? { id, phrase, token: card.token } : undefined
      this.update({ cards, workflowCard: card, confirmation: phrase ?? undefined, confirmationMessage: undefined, workflowError: undefined })
    } else if (!workflow && card) {
      // A redrawn chart (same view_id) replaces the one on screen instead of stacking a copy.
      const others = card.view_id ? this.state.cards.filter((entry) => entry.card.view_id !== card.view_id) : this.state.cards
      this.update({ cards: [...others, { id, card }] })
    }
  }

  private showApproval(id: string, result: ApprovalResult, turnId?: string) {
    // A marker the server checks against its own record of the call, for the end-of-call claim check.
    this.transcript.push({ role: 'tool', id: `confirm-${id}`, name: 'confirm' })
    if (!result.declined && !result.order_selected) this.turnSaved = true
    this.turnTool = true
    const cards = this.state.cards.filter((entry) => entry.id !== id)
    if (result.card) cards.push({ id, card: result.card })
    if (this.proposal?.id === id) this.proposal = undefined
    const workflowCard = result.follow_up?.card ?? (result.card?.type === 'purchase_question' || result.card?.type === 'confirm' ? result.card : undefined)
    this.update({ cards, workflowCard, confirmation: this.proposal?.phrase ?? undefined, confirmationMessage: undefined,
      followUp: result.follow_up, workflowError: undefined, receipt: { text: result.text, destination: result.destination } })
    if (!result.declined) this.events.savedRecord?.(result.destination)
    const followUp = result.resume_purchase
      ? (this.design === 'talker'
        ? ' Continue the pending purchase by calling ask_erp with "continue the pending purchase order".'
        : ' Continue the pending purchase by calling draft_purchase_order with no new terms.')
      : ''
    const followText = result.follow_up?.say || result.follow_up?.card.text || ''
    const question = result.follow_up ? ` Next ERP question for lorry ${result.follow_up.load_id}: ${followText}`
      : result.order_selected && result.say && !result.next_call ? ` Next ERP question: ${result.say}` : ''
    const outcome = result.declined ? 'declined, nothing saved' : result.order_selected ? 'order selected, nothing saved yet' : 'saved'
    this.erpUpdate(`Confirmation result (${outcome}): ${result.text}${followUp}${question} ${JSON.stringify({ erp_state: result.erp_state ?? null })}`, turnId)
    if (result.attach_call && !result.declined && !this.stopping) {
      // Documents uploaded before this arrival: their attach card is now the card to answer, by tap or by voice.
      const { id: attachId, ...reply } = result.attach_call
      this.transcript.push({ role: 'tool', id: attachId, name: 'draft_attach_lorry_documents' })
      this.calls.add(attachId)
      this.showTool(attachId, reply)
      this.erpUpdate('An attach card for the documents uploaded earlier is on screen. Ask the user to confirm it with yes; '
        + 'do not say they are attached until the ERP confirms. ' + JSON.stringify(reply.result))
    }
    if (result.next_call && !result.declined && !this.stopping) {
      const { id: nextId, name: nextName = 'start_milling', ...reply } = result.next_call
      this.transcript.push({ role: 'tool', id: nextId, name: nextName })
      this.calls.add(nextId)
      this.showTool(nextId, reply)
      this.erpUpdate((nextName === 'start_milling'
        ? 'A start milling confirmation card is now on screen. Ask the user to confirm it with yes; do not say milling started until the ERP confirms. '
        : 'The change is now on a confirmation card on screen. Read back its review and ask the user to confirm it with yes; do not say it is saved until the ERP confirms. ')
        + JSON.stringify(reply.result))
    }
  }

  /** Re-run the open lorry arrival draft after document upload so OCR-read lorry/proforma/weight populate without voice dictation. */
  private async refreshArrivalDraft(evidence: EvidenceReply) {
    const id = `arrival-doc-${crypto.randomUUID()}`
    const name = 'draft_lorry_arrival'
    this.transcript.push({ role: 'tool', id, name })
    try {
      const reply = await post<ToolReply>('tool', this.body({
        id, name, args: {}, user_words: this.recentWords(), client_seq: this.eventSeq,
      }))
      this.showTool(id, reply)
      if (reply.voice_confirmation) {
        this.erpUpdate('Lorry arrival details were read from the uploaded document and a confirmation card is now on screen. '
          + 'Read back the review and ask the user to confirm with yes; do not say it is saved until the ERP confirms. '
          + JSON.stringify(reply.result))
      } else {
        this.erpUpdate('Lorry arrival draft updated from the uploaded document. Ask the next question on screen. '
          + JSON.stringify(reply.result))
      }
    } catch (e) {
      this.erpUpdate(`Evidence status: ${JSON.stringify(evidence)}`)
      this.update({ workflowError: e instanceof ApiError && e.status < 500 ? e.message : 'Could not update the arrival draft from the uploaded document.' })
    }
  }

  /** Ask the ERP for the card that attaches waiting uploads to the lorry; it is confirmed like any card, by tap or by voice. */
  private async proposeAttach(attach: AttachSuggestion) {
    const id = `attach-${crypto.randomUUID()}`
    const name = 'draft_attach_lorry_documents'
    this.transcript.push({ role: 'tool', id, name })
    try {
      const reply = await post<ToolReply>('tool', this.body({ id, name, args: { load_id: attach.load_id, document_ids: attach.document_ids },
        user_words: this.recentWords(), client_seq: this.eventSeq }))
      this.showTool(id, reply)
      this.erpUpdate(`An attach card for ${attach.count} uploaded documents is on screen for lorry ${attach.load_id}. `
        + 'Ask the user to confirm it with yes; do not say they are attached until the ERP confirms. ' + JSON.stringify(reply.result))
    } catch (e) {
      this.update({ workflowError: e instanceof ApiError && e.status < 500 ? e.message : 'Could not prepare the attach card. Ask the agent to attach the documents.' })
    }
  }

  private async bill(id: string, usageMetadata: Record<string, unknown>) {
    const result = await post<{ can_continue: boolean }>('usage', this.body({ report_id: id, usageMetadata }), true)
    this.usage.delete(id)
    if (!result.can_continue && !this.stopping) this.stop('The AI wallet is empty. Top up before starting another Live voice session.')
  }
}
