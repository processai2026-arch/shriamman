import { useCallback, useEffect, useMemo, useRef, useState, type MouseEvent, type ReactNode } from 'react'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { refreshAfterAgentSave } from '@/lib/useApi'
import {
  Plus, Maximize2, Minimize2, X, Mic, ArrowUp, ChevronLeft, ChevronRight, ChevronDown, ThumbsUp, ThumbsDown, Copy, Volume2,
  FileText, CalendarClock, ShieldCheck, ShieldOff, Wrench, Database, Shuffle, Archive, Check, Layers, Square, Menu, Search,
  SquarePen, FolderOpen, Zap, MoreHorizontal, Bot, Wallet, ShoppingCart, Truck, BookOpen, Factory, Boxes, Landmark, BellRing, Users, Calculator,
  PanelRightOpen, ScreenShare, Camera, Paperclip, LogOut, Flag, Settings,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, fileUrl } from '@/lib/api'
import { ago, inr, words } from '@/lib/format'
import { setFullErpMode } from '@/lib/mobile'
import { cn } from '@/lib/utils'
import { useAuth } from '@/contexts/Auth'
import { useAudioRecorder } from '@/hooks/useAudioRecorder'
import { AUDIO_FILES, DOCUMENT_FILES, DocumentUploadDialog, isAudioFile, uploadDocument, type Attachment } from '@/components/DocumentUploadDialog'
import { SectionLoader } from '@/components/ui/loader'
import { Button } from '@/components/ui/button'
import { ActivityLoader, activityPlan, type Activity } from './ActivityLoader'
import { AgentCard, WorkflowCard, type Card, type CardActions } from './Cards'
import { VoiceSession, type VoiceState } from './liveVoice'
import { correctionText, useCorrectionFlow } from './CorrectionFlow'
import { MOOD_TEXT, VoiceOrb, VoiceRim, orbMood, setLiveLevels } from './VoiceOrb'
import { AgentMark } from './AgentMark'
import { AgentSettingsTab } from './AgentSettingsTab'

type Step = { kind: string; label: string }
type Msg = { id?: number; at?: string; role: 'user' | 'assistant'; content: string; cards?: Card[]; steps?: Step[]; feedback?: number | null; files?: string[]; model?: string; charge?: number }
type Conv = { id: number; title: string; updated_at: string; approval_mode: 'auto' | 'manual'; tokens_in_context: number }
type View = 'chat' | 'files' | 'skills' | 'jobs' | 'approvals' | 'settings'
const clock = (v: string) => new Date(v).toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' })

const CHIPS = [
  { label: 'What needs me today?', hint: 'Mismatches, approvals and quiet deals', text: 'What needs me today?', icon: BellRing },
  { label: 'Open deals', hint: 'Ordered, received and still to come', text: 'Show open deals', icon: ShoppingCart },
  { label: 'Stock now', hint: 'Raw, in milling and finished', text: 'Stock evlo irukku?', icon: Boxes },
  { label: 'Party balances', hint: 'Who we owe and who owes us', text: 'Show party balances', icon: Users },
  { label: 'Ref 3777 clearance', hint: 'Final balance payable on a deal', text: 'Ref 3777 clearance kanakku sollu', icon: Calculator },
  { label: 'Draft a purchase', hint: 'From a broker call or message', text: 'Draft a purchase: ', icon: SquarePen },
  { label: 'Recent lorries', hint: 'Papers read and checks done', text: 'Show recent lorries', icon: Truck },
  { label: 'Dal cost per kg', hint: 'Raw cost plus running expenses', text: 'What is our dal cost per kg?', icon: Factory },
]

const ROLE_LABEL: Record<string, string> = {
  owner: 'Owner',
  super_admin: 'Owner',
  manager: 'Manager',
  accountant: 'Accountant',
  qc: 'QC',
  mill: 'Mill Operator',
  store: 'Store',
}

/** Bold, bullet and numbered lists, line breaks. Text only: nothing from the model is rendered as HTML. */
function Md({ text }: { text: string }) {
  const blocks = text.split(/\n{2,}/)
  const inline = (s: string, k: number): ReactNode[] =>
    s.split(/(\*\*[^*]+\*\*)/g).map((part, i) => (part.startsWith('**') && part.endsWith('**') ? <strong key={`${k}-${i}`}>{part.slice(2, -2)}</strong> : <span key={`${k}-${i}`}>{part}</span>))
  return (
    <div className="ai-msg text-[13.5px] leading-relaxed">
      {blocks.map((b, bi) => {
        const lines = b.split('\n')
        if (lines.every((l) => /^\s*[-*•]\s+/.test(l))) return <ul key={bi}>{lines.map((l, i) => <li key={i}>{inline(l.replace(/^\s*[-*•]\s+/, ''), i)}</li>)}</ul>
        if (lines.every((l) => /^\s*\d+[.)]\s+/.test(l))) return <ol key={bi}>{lines.map((l, i) => <li key={i}>{inline(l.replace(/^\s*\d+[.)]\s+/, ''), i)}</li>)}</ol>
        return <p key={bi}>{lines.map((l, i) => <span key={i}>{i > 0 && <br />}{inline(l, i)}</span>)}</p>
      })}
    </div>
  )
}

const STEP_ICON: Record<string, ReactNode> = {
  tool: <Wrench className="h-3 w-3" />, route: <Shuffle className="h-3 w-3" />, compact: <Archive className="h-3 w-3" />, read: <Database className="h-3 w-3" />,
}

function Steps({ steps }: { steps: Step[] }) {
  const [open, setOpen] = useState(false)
  if (!steps.length) return null
  return (
    <div className="text-xs">
      <button type="button" onClick={() => setOpen((o) => !o)} className="inline-flex items-center gap-1 rounded-md px-1 py-0.5 text-muted-foreground hover:bg-muted hover:text-foreground">
        <ChevronRight className={cn('h-3.5 w-3.5 transition-transform', open && 'rotate-90')} />
        Worked through {steps.length} step{steps.length > 1 ? 's' : ''}
      </button>
      {open && (
        <ol className="ml-2 mt-1 space-y-1 border-l pl-3 ai-fade-in">
          {steps.map((s, i) => (
            <li key={i} className="flex items-center gap-1.5 text-muted-foreground"><span className="grid h-4 w-4 place-items-center rounded bg-muted text-foreground">{STEP_ICON[s.kind] ?? <Check className="h-3 w-3" />}</span>{s.label}</li>
          ))}
        </ol>
      )}
    </div>
  )
}

// ── Side tabs ────────────────────────────────────────────────────────────────
function FilesTab({ onAsk }: { onAsk: (t: string) => void }) {
  const { seesMoney } = useAuth()
  const [rows, setRows] = useState<any[] | null>(null)
  useEffect(() => { api<any[]>('/documents').then(setRows).catch(() => setRows([])) }, [])
  if (!rows) return <SectionLoader label="Loading files" />
  if (!rows.length) return <p className="p-6 text-center text-sm text-muted-foreground">No files yet. Attach bills, weighbridge slips or lorry photos in the chat.</p>
  return (
    <ul className="divide-y">
      {rows.map((d) => (
        <li key={d.id} className="flex items-center gap-3 px-4 py-2.5">
          <span className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-muted"><FileText className="h-4 w-4 text-primary" /></span>
          <span className="min-w-0 flex-1">
            <a href={fileUrl(d.id)} target="_blank" rel="noreferrer" className="block truncate text-[13px] font-medium hover:underline">{words(d.doc_type)}</a>
            <span className="block truncate text-[11px] text-muted-foreground">{d.vehicle_no ? `${d.vehicle_no} · ` : ''}{d.ref_no ? `Ref ${d.ref_no} · ` : ''}{d.status} · {ago(d.created_at)}</span>
          </span>
          {seesMoney && (d.doc_type === 'purchase_register' || d.upload_category === 'purchase_register') && <Link to={`/purchase/deals/capture/register?document=${d.id}`}
            className="text-xs text-primary hover:underline">Review register</Link>}
          {d.vehicle_no && <button className="text-[11px] font-medium text-primary hover:underline" onClick={() => onAsk(`Check lorry ${d.vehicle_no}`)}>Ask</button>}
        </li>
      ))}
    </ul>
  )
}

function JobsTab() {
  const [data, setData] = useState<any | null>(null)
  const [err, setErr] = useState<string | null>(null)
  useEffect(() => { api('/jobs').then(setData).catch((e) => setErr(e.message)) }, [])
  if (err) return <p className="p-6 text-center text-sm text-muted-foreground">{err}</p>
  if (!data) return <SectionLoader label="Loading jobs" />
  return (
    <div className="space-y-2 p-3">
      <p className="px-1 text-[11px] text-muted-foreground">Kynetropo Agent runs these by itself and tells you only when something needs you.</p>
      {data.automations.map((a: any) => (
        <div key={a.kind} className="rounded-xl border bg-card p-3">
          <div className="flex items-center justify-between gap-2"><span className="text-[13px] font-semibold">{a.title}</span><span className="rounded-full bg-secondary px-2 py-0.5 text-[11px] text-secondary-foreground">{a.when}</span></div>
          <p className="mt-1 text-xs text-muted-foreground">{a.what}</p>
          <p className="mt-1.5 text-[11px] text-muted-foreground">{a.last ? `Last run ${ago(a.last.finished_at ?? a.last.created_at)} · ${a.last.status}` : 'Not run yet'}</p>
        </div>
      ))}
    </div>
  )
}

function ApprovalsTab({ act }: { act: CardActions }) {
  const [card, setCard] = useState<Card | null>(null)
  useEffect(() => { api<any>('/exceptions').then((r) => setCard({ type: 'needs_you', items: r.items, accepted_silently: r.accepted_silently_7d })).catch(() => setCard({ type: 'notice', text: 'Approvals are for the owner and accounts.' })) }, [])
  if (!card) return <SectionLoader label="Loading approvals" />
  return <div className="p-3"><AgentCard card={card} act={act} /></div>
}

// ── Panel ────────────────────────────────────────────────────────────────────
export function AgentPanel({ open, onClose, full, onToggleFull, question, talkRequest = 0, onTalking, onOpen, onExitFull, standalone = false }: {
  open: boolean; onClose: () => void; full: boolean; onToggleFull: () => void; question: { text: string } | null
  /** Each new number starts Live voice, with the panel open or closed. */
  talkRequest?: number
  onTalking?: (phase: 'idle' | 'connecting' | 'live') => void
  onOpen?: () => void
  onExitFull?: () => void
  /** Dedicated mobile-first full-viewport layout (/agent). */
  standalone?: boolean
}) {
  const { me, isOwner, logout } = useAuth()
  const correction = useCorrectionFlow()
  const reportCorrection = correction?.report
  const location = useLocation()
  const navigate = useNavigate()
  const showSavedRecord = useCallback((destination?: string | null) => {
    if (!destination) return
    if (!standalone && destination !== window.location.pathname + window.location.search) navigate(destination)
    refreshAfterAgentSave()
  }, [navigate, standalone])
  const shell = useRef({ onClose, onExitFull, open })
  shell.current = { onClose, onExitFull, open }
  /** The agent showed a screen (open_screen): move there and keep it visible beside the panel. */
  const goTo = useCallback((path: string) => {
    if (standalone) {
      if (voiceRef.current) {
        toast('Screen ready in Full ERP', {
          action: {
            label: 'Open',
            onClick: () => {
              setFullErpMode(true)
              navigate(path)
            },
          },
        })
      }
      return
    }
    if (path !== window.location.pathname + window.location.search) navigate(path)
    shell.current.onExitFull?.()
    // On a phone the panel covers the page: during Live voice it steps aside to the small voice dock.
    if (window.innerWidth < 768 && voiceRef.current) shell.current.onClose()
  }, [navigate, standalone])
  /** Follow the agent's work to its screen (the switch is kept in this browser). An explicit "open X" always moves. */
  const [followScreens, setFollowScreens] = useState(() => localStorage.getItem('amman_ai_follow') !== '0')
  const followRef = useRef(followScreens)
  followRef.current = followScreens
  useEffect(() => { localStorage.setItem('amman_ai_follow', followScreens ? '1' : '0') }, [followScreens])
  const follow = useCallback((path: string) => {
    if (standalone || !followRef.current) return
    const here = window.location.pathname
    // Never pull the user out of a form they are filling in.
    if (/\/(new|capture)(\/|$)/.test(here)) return
    const target = path.split('?')[0]
    // Already on this list's record, or on the very screen: stay.
    if (here === target && !path.includes('?')) return
    if (!path.includes('?') && here.startsWith(target + '/') && target !== '/') return
    goTo(path)
  }, [goTo, standalone])
  const followChip = (
    <button type="button" onClick={() => setFollowScreens((f) => !f)} aria-pressed={followScreens}
      title={followScreens ? 'Follow: the screen moves to whatever the agent is working on. Click to stay on this screen.' : 'Follow is off: the screen stays where you are. Click to follow the agent.'}
      className={cn('inline-flex h-8 items-center gap-1.5 rounded-full border px-2.5 text-xs font-medium', followScreens ? 'border-primary/30 bg-primary/10 text-primary' : 'text-muted-foreground hover:bg-muted')}>
      <ScreenShare className="h-3.5 w-3.5" />Follow
    </button>
  )
  const [showEarlier, setShowEarlier] = useState(false)
  const [view, setView] = useState<View>('chat')
  const [menu, setMenu] = useState(false)
  const [speaking, setSpeaking] = useState<number | null>(null)
  const [convs, setConvs] = useState<Conv[]>([])
  const [cid, setCid] = useState<number | null>(null)
  const [msgs, setMsgs] = useState<Msg[]>([])
  const [chatWorkflow, setChatWorkflow] = useState<Card | null>(null)
  const [chatReceipt, setChatReceipt] = useState<{ text: string; destination?: string } | null>(null)
  const [loadingConv, setLoadingConv] = useState(false)
  const [text, setText] = useState('')
  const [files, setFiles] = useState<Attachment[]>([])
  const [chooseFiles, setChooseFiles] = useState(false)
  const [chooseLiveEvidence, setChooseLiveEvidence] = useState<VoiceSession | null>(null)
  const [pending, setPending] = useState<Activity[] | null>(null)
  const [phase, setPhase] = useState(0)
  const [approval, setApproval] = useState<'manual' | 'auto'>('manual')
  const [ctx, setCtx] = useState({ tokens: 0, window: 272_000 })
  const [compacting, setCompacting] = useState(false)
  const [wallet, setWallet] = useState<number | null>(null)
  const [pickMany, setPickMany] = useState(false)
  const [picked, setPicked] = useState<string[]>([])
  const [approvalCount, setApprovalCount] = useState<number | null>(null)
  const [voice, setVoice] = useState<VoiceState | null>(null)
  const [voiceError, setVoiceError] = useState('')
  const voiceRef = useRef<VoiceSession | null>(null)
  const lastTalk = useRef(0)
  const scrollRef = useRef<HTMLDivElement>(null)
  const prevLiveScrollRef = useRef({ cardIds: '', workflowKey: '' })
  const inputRef = useRef<HTMLTextAreaElement>(null)
  const livePhotoInputRef = useRef<HTMLInputElement>(null)
  const chatPhotoInputRef = useRef<HTMLInputElement>(null)
  const openingConv = useRef(false)
  const convGen = useRef(0)
  const handledQuestion = useRef<typeof question>(null)

  const loadConvs = useCallback(() => api<Conv[]>('/agent/conversations').then(setConvs).catch(() => {}), [])
  useEffect(() => { if (open) { void loadConvs(); if (isOwner) api<any>('/wallet').then((w) => setWallet(w.available_inr)).catch(() => {}) ; api<any>('/exceptions').then((r) => setApprovalCount(r.count)).catch(() => {}) } }, [open, loadConvs, isOwner])

  // An activity loader that moves through the likely steps while we wait.
  useEffect(() => {
    if (!pending) return
    setPhase(0)
    const t = window.setInterval(() => setPhase((p) => Math.min(p + 1, pending.length - 1)), 1900)
    return () => window.clearInterval(t)
  }, [pending])

  useEffect(() => { if (!voiceRef.current) scrollRef.current?.scrollTo({ top: scrollRef.current.scrollHeight, behavior: 'smooth' }) }, [msgs, pending])
  useEffect(() => { if (view !== 'chat') scrollRef.current?.scrollTo({ top: 0 }) }, [view])

  // Closing the panel keeps a Live voice session running in the small dock; leaving the app ends it.
  useEffect(() => () => {
    voiceRef.current?.stop()
    voiceRef.current = null
    lastTalk.current = 0
  }, [])
  const talkPhase: 'idle' | 'connecting' | 'live' = !voice ? 'idle' : voice.phase === 'live' ? 'live' : 'connecting'
  useEffect(() => { onTalking?.(talkPhase); if (talkPhase !== 'idle') setShowEarlier(false) }, [talkPhase]) // eslint-disable-line react-hooks/exhaustive-deps
  // Share the voice levels with the header's Talk orb, which lives outside this panel.
  useEffect(() => { setLiveLevels(voice?.level ?? 0, voice?.speaking ?? 0) }, [voice?.level, voice?.speaking])
  // Hold to talk: the space bar works like the button, except while typing in a field.
  const holdToTalk = voice?.listening === 'hold' && voice.phase === 'live'
  useEffect(() => {
    if (!holdToTalk) return
    const typing = (e: KeyboardEvent) => e.target instanceof HTMLElement && !!e.target.closest('input, textarea, select, [contenteditable="true"]')
    const down = (e: KeyboardEvent) => { if (e.code === 'Space' && !e.repeat && !typing(e)) { e.preventDefault(); voiceRef.current?.holdStart() } }
    const up = (e: KeyboardEvent) => { if (e.code === 'Space' && !typing(e)) { e.preventDefault(); voiceRef.current?.holdEnd() } }
    const release = () => voiceRef.current?.holdEnd()
    window.addEventListener('keydown', down)
    window.addEventListener('keyup', up)
    window.addEventListener('blur', release)
    return () => { window.removeEventListener('keydown', down); window.removeEventListener('keyup', up); window.removeEventListener('blur', release); release() }
  }, [holdToTalk])

  const openConv = async (id: number) => {
    const gen = ++convGen.current
    openingConv.current = true
    setView('chat'); setLoadingConv(true); setCid(id)
    setMsgs([]); setChatWorkflow(null); setChatReceipt(null)
    try {
      const r = await api<any>(`/agent/conversations/${id}`)
      if (convGen.current !== gen) return
      setMsgs(r.messages.map((m: any) => ({ id: m.id, at: m.created_at, role: m.role, content: m.content ?? '', cards: m.cards, steps: m.steps, feedback: m.feedback })))
      setChatWorkflow(r.workflow_card ?? null)
      setChatReceipt(null)
      setApproval(r.conversation.approval_mode ?? 'manual')
      setCtx((c) => ({ ...c, tokens: r.conversation.tokens_in_context ?? 0 }))
    } catch (e: any) {
      if (convGen.current !== gen) return
      setCid(null)
      if (e.status === 404) localStorage.removeItem('amman_ai_conv'); else toast.error(e.message)
    } finally {
      if (convGen.current === gen) {
        openingConv.current = false
        setLoadingConv(false)
      }
    }
  }
  // Reopen the last chat after a reload.
  useEffect(() => {
    const saved = Number(localStorage.getItem('amman_ai_conv') || 0)
    if (open && !cid && saved && msgs.length === 0 && !openingConv.current) void openConv(saved)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open])
  useEffect(() => { if (cid) localStorage.setItem('amman_ai_conv', String(cid)) }, [cid])
  const newChat = () => {
    if (voiceRef.current) return
    convGen.current++
    openingConv.current = false
    setLoadingConv(false)
    localStorage.removeItem('amman_ai_conv'); setCid(null); setMsgs([]); setChatWorkflow(null); setChatReceipt(null); setVoiceError(''); setView('chat'); setCtx({ tokens: 0, window: 272_000 }); setTimeout(() => inputRef.current?.focus(), 50)
  }

  const send = useCallback(async (raw?: string, recorded?: File, questionStep?: string) => {
    const body = (raw ?? text).trim()
    const issue = recorded ? null : correctionText(body, false)
    if (issue !== null) {
      if (!reportCorrection) { toast.error('Ask the owner to submit a correction.'); return }
      setText('')
      reportCorrection({ source: 'chat', observed: issue, screen: location.pathname, conversation_id: cid,
        diagnostics: { visible_cards: msgs.at(-1)?.cards?.length ?? 0, chat_messages: msgs.length } })
      return
    }
    const sending = recorded ? [...files, { file: recorded }] : files
    if ((!body && !sending.length) || pending || voiceRef.current || loadingConv || openingConv.current) return
    const sendGen = convGen.current
    const targetCid = cid
    const cardToken = chatWorkflow?.type === 'confirm' && typeof chatWorkflow.token === 'string' ? chatWorkflow.token : null
    setText(''); setFiles([]); setPicked([]); setPickMany(false); setView('chat')
    setMsgs((m) => [...m, { role: 'user', at: new Date().toISOString(), content: body || (sending.every(({ file }) => isAudioFile(file)) ? 'Voice note' : 'Read these documents'), files: sending.map(({ file }) => file.name) }])
    const hasAudio = sending.some(({ file }) => isAudioFile(file))
    setPending(hasAudio ? ['listening', 'thinking', 'writing'] : activityPlan(body, sending.length > 0))
    try {
      const ids: number[] = []
      const heard: string[] = []
      for (const attachment of sending) {
        const d = await uploadDocument(attachment, {
          source: 'agent',
          ...(targetCid ? { conversation_id: String(targetCid) } : {}),
          ...(approval === 'manual' ? { manual_mode: '1' } : {}),
        })
        if (convGen.current !== sendGen) return
        if (d.status !== 'read' || d.error) {
          setMsgs((m) => [...m, { role: 'assistant', content: d.error ?? 'The file was stored on the server.' }])
          continue
        }
        ids.push(d.id)
        if (d.doc_type === 'voice_note') {
          if (d.fields?.transcript) heard.push(`Voice note (${attachment.file.name}):\n${d.fields.transcript}${d.fields.deal ? `\nDeal heard: ${d.fields.deal}` : ''}`)
        }
      }
      if (!body && !ids.length) return
      if (heard.length) setMsgs((m) => [...m, { role: 'assistant', content: heard.join('\n\n'), cards: [{ type: 'notice', text: 'Transcribed. Working on it now.' }] }])
      const screen = location.pathname
      const fallback = heard.length ? 'Here is a voice note. If it has a purchase deal, draft it.' : 'I attached documents. Read them and tell me what you found.'
      const text = [body || fallback, ...heard].join('\n\n')
      const r = await api<any>('/agent/message', { body: { text, conversation_id: targetCid, attachments: ids, screen, question_step: questionStep, card_token: cardToken } })
      if (!targetCid) void loadConvs()
      if (convGen.current !== sendGen) return
      if (!targetCid) setCid(r.conversation_id)
      setChatWorkflow(r.workflow_card ?? r.message.cards?.find((card: Card) => card.type === 'purchase_question') ?? null)
      setMsgs((m) => [...m, { id: r.message.id, at: new Date().toISOString(), role: 'assistant', content: r.message.content, cards: r.message.cards, steps: r.message.steps, model: r.model?.label, charge: r.charge_inr }])
      if (r.context?.window) setCtx({ tokens: r.context.tokens, window: r.context.window })
      if (r.wallet) setWallet(r.wallet.available_inr)
      if (r.destination) setChatReceipt({ text: r.message.content, destination: r.destination })
      showSavedRecord(r.destination)
      const opened = (r.message.cards as Card[] | undefined)?.filter((card) => card.type === 'open_screen').at(-1)
      if (opened && typeof opened.path === 'string') goTo(opened.path)
      else if (typeof r.screen === 'string' && !r.destination) follow(r.screen)
    } catch (e: any) {
      if (convGen.current !== sendGen) return
      setMsgs((m) => [...m, { role: 'assistant', content: e.message, cards: [{ type: 'notice', tone: 'warn', text: e.status === 402 ? 'The AI wallet is empty. Top up to continue with paid models.' : 'That did not go through. Try again in a moment.' }] }])
      if (targetCid && e.status === 409) {
        const current = await api<{ workflow_card: Card | null }>(`/agent/conversations/${targetCid}`).catch(() => null)
        if (current && convGen.current === sendGen) setChatWorkflow(current.workflow_card)
      }
    } finally { setPending(null) }
  }, [text, files, pending, cid, loadingConv, chatWorkflow, approval, location.pathname, loadConvs, msgs, reportCorrection, showSavedRecord, goTo, follow])

  // The shell can receive a question before this panel has loaded or restored the saved chat.
  useEffect(() => {
    if (!open || !question || handledQuestion.current === question || openingConv.current || loadingConv || voice) return
    handledQuestion.current = question
    void send(question.text)
  }, [open, question, loadingConv, send, voice])

  const act: CardActions = useMemo(() => ({
    execute: async (token, edits) => {
      if (loadingConv || openingConv.current) return
      const execGen = convGen.current
      setPending(['waiting', 'writing'])
      try {
        if (await voiceRef.current?.executeCard(token, edits?.decline === true)) return
        const r = await api<any>('/agent/execute', { body: { token, edits: edits ?? {} } })
        if (voiceRef.current?.approvalResult(token, r)) return
        if (convGen.current !== execGen) return
        setMsgs((m) => [...m, { role: 'assistant', content: r.text, cards: r.card ? [r.card] : r.load ? [{ type: 'lorry', load: r.load }] : [] }])
        if (r.declined) toast('Declined')
        else {
          showSavedRecord(r.destination)
          if (r.destination) setChatReceipt({ text: r.text, destination: r.destination })
        }
        setChatWorkflow(r.workflow_card ?? (r.card?.type === 'purchase_question' ? r.card : null))
      } finally { setPending(null) }
    },
    decide: async (id, decision, amount) => {
      try {
        await api(`/exceptions/${id}/decide`, { body: { decision, alter: decision === 'alter' ? { amount } : null } })
        setApprovalCount((c) => (c ? c - 1 : c))
        showSavedRecord(`/needs-you?claim=${id}`)
      } catch (e: any) { toast.error(e.message); throw e }
    },
    ask: (t) => {
      if (voiceRef.current) voiceRef.current.answer(t)
      else void send(t)
    },
    answer: (t, step) => {
      if (voiceRef.current) voiceRef.current.answer(t, step)
      else void send(t, undefined, step)
    },
    busy: !!pending || loadingConv || !!voice?.answering || !!voice?.working || (!!voice && voice.phase !== 'live'),
  }), [send, showSavedRecord, pending, loadingConv, voice?.answering, voice?.working, voice?.phase])
  const currentWorkflow = voice ? voice.workflowCard ?? voice.followUp?.card : chatWorkflow
  // Close the pinned step to move on: the server sets the draft aside (asking resumes it) or returns a lorry follow-up to the checklist.
  const closeWorkflow = useCallback(async () => {
    if (!cid) { setChatWorkflow(null); return }
    try {
      const r = await api<{ closed: string | null; workflow_card: Card | null }>(`/agent/conversations/${cid}/set-aside`, { method: 'POST' })
      setChatWorkflow(r.workflow_card ?? null)
      if (r.closed) toast(`${r.closed} set aside. Ask to continue it any time.`)
    } catch (e: any) { toast.error(e.message) }
  }, [cid])
  const receipt = voice ? voice.receipt : chatReceipt

  const setMode = async (mode: 'manual' | 'auto') => {
    setApproval(mode)
    if (cid) await api(`/agent/conversations/${cid}`, { method: 'PUT', body: { approval_mode: mode } }).catch(() => {})
  }
  const compact = async () => {
    if (!cid) { toast('Nothing to compact yet'); return }
    setCompacting(true)
    try {
      const r = await api<any>(`/agent/conversations/${cid}/compact`, { method: 'POST' })
      toast.success(r.steps?.[0]?.label ?? 'Compacted')
      setCtx((c) => ({ ...c, tokens: Math.round(c.tokens * 0.35) }))
    } catch (e: any) { toast.error(e.message) } finally { setCompacting(false) }
  }
  const feedback = async (i: number, v: 1 | -1) => {
    const m = msgs[i]
    if (!m.id) return
    setMsgs((all) => all.map((x, j) => (j === i ? { ...x, feedback: v } : x)))
    await api(`/agent/messages/${m.id}/feedback`, { body: { value: v } }).catch(() => {})
  }
  const { recording: listening, starting: micStarting, seconds: recSecs, toggle: toggleMic } = useAudioRecorder((file) => {
    if (pending) setFiles((current) => [...current, { file }])
    else void send(undefined, file)
  })
  const talk = () => {
    if (voiceRef.current || pending || listening || micStarting || loadingConv) return
    if (!globalThis.crypto?.randomUUID) { setVoiceError('Live voice needs a recent browser over HTTPS.'); return }
    window.speechSynthesis?.cancel()
    setSpeaking(null)
    setVoiceError('')
    setView('chat')
    setMenu(false)
    const session = new VoiceSession({ state: setVoice, savedRecord: showSavedRecord, navigate: goTo, follow, userTurn: (spoken, state, conversationId) => {
      const issue = correctionText(spoken, true)
      if (!correction) return
      if (issue !== null) {
        correction.report({ source: 'live_talk', observed: issue, screen: location.pathname, conversation_id: conversationId ?? cid,
          diagnostics: { visible_cards: state.cards.length, chat_messages: msgs.length, voice_state: state.phase },
          waitForVoice: !issue, stopVoice: () => session.stop() })
        if (issue) session.stop()
      } else if (correction.fillVoiceReport(spoken)) session.stop()
    }, done: (id, error) => {
      if (voiceRef.current !== session) return
      setChooseLiveEvidence(null)
      if (id) {
        setCid(id)
        void openConv(id)
      }
      voiceRef.current = null
      setVoice(null)
      if (error) setVoiceError(error)
      // Started from the header or the ask bar with the panel closed: say why it stopped there too.
      if (error && !shell.current.open) toast.error(error)
      void loadConvs()
      if (isOwner) void api<any>('/wallet').then((w) => setWallet(w.available_inr)).catch(() => {})
    } })
    voiceRef.current = session
    void session.start(cid, approval)
  }
  const reportLiveProblem = () => {
    if (!correction) return
    correction.report({
      source: 'live_talk', observed: '', conversation_id: voice?.conversationId ?? cid, screen: location.pathname,
      diagnostics: { visible_cards: voice?.cards.length ?? 0, chat_messages: msgs.length, voice_state: voice?.phase ?? 'ended' },
    })
    voiceRef.current?.stop()
  }
  const reportProblem = () => {
    if (!correction) return
    if (voice) { reportLiveProblem(); return }
    correction.report({
      source: 'chat', observed: '', conversation_id: cid, screen: location.pathname,
      diagnostics: { visible_cards: currentWorkflow ? 1 : 0, chat_messages: msgs.length },
    })
  }
  useEffect(() => {
    if (!talkRequest || talkRequest === lastTalk.current || loadingConv || openingConv.current) return
    lastTalk.current = talkRequest
    talk()
  }, [talkRequest, loadingConv]) // eslint-disable-line react-hooks/exhaustive-deps

  /** Read a reply aloud in the browser (Tamil voice when the reply is in Tamil script). */
  const speak = (i: number) => {
    const synth = window.speechSynthesis
    if (!synth) { toast('Reading aloud needs a recent browser.'); return }
    synth.cancel()
    if (speaking === i) { setSpeaking(null); return }
    const u = new SpeechSynthesisUtterance(msgs[i].content.replace(/\*\*/g, ''))
    u.lang = /[\u0B80-\u0BFF]/.test(msgs[i].content) ? 'ta-IN' : 'en-IN'
    u.onend = u.onerror = () => setSpeaking(null)
    setSpeaking(i); synth.speak(u)
  }
  useEffect(() => () => window.speechSynthesis?.cancel(), [])
  const renderMsg = (m: Msg, i: number) => m.role === 'user' ? (
                    <div key={i} className="flex justify-end ai-fade-in">
                      <div className="max-w-[85%] space-y-1">
                        {m.files?.length ? <div className="flex flex-wrap justify-end gap-1">{m.files.map((f) => <span key={f} className="inline-flex items-center gap-1 rounded-md border bg-card px-1.5 py-0.5 text-[11px]"><FileText className="h-3 w-3" />{f}</span>)}</div> : null}
                        <div className="ai-bubble-user whitespace-pre-wrap rounded-2xl rounded-br-md px-3.5 py-2 text-[13.5px]">{m.content}</div>
                        {m.at && <div className="text-right text-[10.5px] text-muted-foreground">{clock(m.at)}</div>}
                      </div>
                    </div>
                  ) : (
                    <div key={i} className="space-y-2 ai-fade-in">
                      {m.steps && m.steps.length > 0 && <Steps steps={m.steps} />}
                      {m.content && <Md text={m.content} />}
                      {m.cards?.filter((c) => c.type !== 'purchase_question' && (c.type !== 'confirm'
                        || (!c.workflow && !voice && !currentWorkflow && m === msgs.at(-1))))
                        .map((c, j) => <AgentCard key={j} card={c} act={act} />)}
                      <div className="flex flex-wrap items-center gap-0.5 text-muted-foreground">
                        <button className="rounded p-1 hover:bg-muted hover:text-foreground" title="Copy" aria-label="Copy reply" onClick={() => { void navigator.clipboard.writeText(m.content); toast('Copied') }}><Copy className="h-3.5 w-3.5" /></button>
                        <button className={cn('rounded p-1 hover:bg-muted hover:text-foreground', speaking === i && 'text-primary')} title={speaking === i ? 'Stop reading' : 'Read aloud'} aria-label={speaking === i ? 'Stop reading' : 'Read reply aloud'} onClick={() => speak(i)}><Volume2 className="h-3.5 w-3.5" /></button>
                        <button className={cn('rounded p-1 hover:bg-muted hover:text-foreground', m.feedback === 1 && 'text-success')} title="Good answer" aria-label="Good answer" onClick={() => feedback(i, 1)}><ThumbsUp className="h-3.5 w-3.5" /></button>
                        <button className={cn('rounded p-1 hover:bg-muted hover:text-foreground', m.feedback === -1 && 'text-destructive')} title="Not right" aria-label="Not right" onClick={() => feedback(i, -1)}><ThumbsDown className="h-3.5 w-3.5" /></button>
                        {m.at && <span className="ml-1 text-[10.5px]">{clock(m.at)}</span>}
                        {m.model && <span className="ml-1 text-[10.5px]">· {m.model}{m.charge ? ` · ${inr(m.charge, 2)}` : ' · free'}</span>}
                      </div>
                    </div>
                  )
  const voiceReady = voice?.phase === 'live'
  const voiceConnecting = voice?.phase === 'connecting'
  const mood = orbMood(voice)
  const voiceClock = voiceReady ? `${Math.floor(voice.seconds / 60)}:${String(voice.seconds % 60).padStart(2, '0')}` : ''
  const voiceStatus = voice?.phase === 'retry' ? 'Live voice ended' : MOOD_TEXT[mood]
  const renderVoiceModeBadge = (compact = false) => !voiceConnecting && (voice?.thinking || voice?.design === 'hybrid' || voice?.design === 'talker') ? (
    <span
      className={cn(
        'inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-0.5 text-[11px] font-medium transition-colors',
        !compact && 'mt-1',
        voice?.thinking ? 'bg-primary/10 text-primary' : 'border border-border/70 bg-muted/40 text-muted-foreground',
      )}
    >
      {voice?.thinking && <span aria-hidden className="h-1.5 w-1.5 animate-pulse rounded-full bg-primary motion-reduce:animate-none" />}
      {voice?.thinking ? (compact ? 'Thinking…' : 'Thinking · Checking ERP…') : voice?.design === 'hybrid' ? 'Smart Router' : 'Talker + Thinker'}
    </span>
  ) : null
  const earlierChatBlock = msgs.length > 0 && (
    <>
      <div className="flex justify-center">
        <button type="button" onClick={() => setShowEarlier((v) => !v)}
          className="inline-flex items-center gap-1 rounded-full border bg-card px-3 py-1 text-xs text-muted-foreground shadow-sm hover:text-foreground">
          <ChevronDown className={cn('h-3.5 w-3.5 transition-transform', showEarlier && 'rotate-180')} />
          {showEarlier ? 'Hide earlier chat' : `Earlier chat (${msgs.length})`}
        </button>
      </div>
      {showEarlier && <div className="space-y-5 border-b pb-4 opacity-80">{msgs.map(renderMsg)}</div>}
    </>
  )
  const liveShownCards = voice
    ? voice.cards.filter(({ id, card }) => card !== currentWorkflow && card.type !== 'purchase_question' && id !== 'initial-briefing')
    : []
  const liveEngaged = !!voice && !voiceConnecting && (
    !!currentWorkflow || liveShownCards.length > 0 || !!receipt || !!voice.user || !!voice.assistant
  )
  const voiceActive = !!voice
  const liveCardIds = liveShownCards.map((c) => c.id).join(',')
  const liveCardCount = liveShownCards.length
  const liveWorkflowKey = currentWorkflow
    ? `${currentWorkflow.type ?? ''}:${currentWorkflow.step_id ?? ''}:${currentWorkflow.token ?? ''}:${currentWorkflow.field ?? ''}:${currentWorkflow.title ?? ''}`
    : ''
  useEffect(() => {
    if (!voiceActive) {
      prevLiveScrollRef.current = { cardIds: '', workflowKey: '' }
      return
    }
    const prev = prevLiveScrollRef.current
    prevLiveScrollRef.current = { cardIds: liveCardIds, workflowKey: liveWorkflowKey }
    if (liveCardIds !== prev.cardIds && liveCardCount > 1) {
      scrollRef.current?.scrollTo({ top: scrollRef.current.scrollHeight, behavior: 'smooth' })
    } else if (liveWorkflowKey !== prev.workflowKey && liveWorkflowKey !== '' && liveCardCount === 0) {
      scrollRef.current?.scrollTo({ top: 0, behavior: 'smooth' })
    }
  }, [voiceActive, liveCardIds, liveCardCount, liveWorkflowKey])
  const canEvidence = voiceReady && (isOwner || ['manager', 'accountant', 'mill', 'store'].includes(me?.role ?? ''))
  const stopButton = voice && (voice.phase === 'retry'
    ? <Button size={standalone ? 'default' : 'sm'} className={standalone ? 'h-11 rounded-full px-5' : undefined} onClick={() => voiceRef.current?.retry()}>Retry</Button>
    : standalone
      ? <button type="button" onClick={() => voiceRef.current?.stop()} disabled={voice.phase === 'saving'} aria-label="End Live Talk" title="End Live Talk"
          className="inline-flex h-11 shrink-0 items-center justify-center gap-1.5 rounded-full border bg-muted/90 px-4 text-sm font-medium text-foreground shadow-sm hover:bg-muted disabled:opacity-50">
          <X className="h-4 w-4" />End
        </button>
      : <button type="button" onClick={() => voiceRef.current?.stop()} disabled={voice.phase === 'saving'} aria-label="Stop Live voice" title="Stop Live voice"
          className="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-destructive text-white shadow-md transition-transform hover:scale-105 disabled:opacity-50">
          <Square className="h-4 w-4 fill-current" />
        </button>)
  const holdButton = holdToTalk && <button type="button" aria-pressed={!!voice?.holding}
      onPointerDown={(e) => { e.currentTarget.setPointerCapture(e.pointerId); voiceRef.current?.holdStart() }}
      onPointerUp={() => voiceRef.current?.holdEnd()} onPointerCancel={() => voiceRef.current?.holdEnd()}
      onContextMenu={(e) => e.preventDefault()}
      title="Hold while you speak (or hold the space bar); the agent answers when you let go"
      className={cn('inline-flex items-center justify-center select-none touch-none rounded-full text-sm font-semibold shadow-md transition-colors',
        standalone ? 'h-11 min-w-0 flex-1 whitespace-nowrap px-3' : 'h-11 shrink-0 px-4',
        voice?.holding ? 'bg-primary text-primary-foreground' : 'bg-muted text-foreground hover:bg-muted/80')}>
      <Mic className="mr-1.5 inline h-4 w-4" />{voice?.holding ? 'Listening…' : 'Hold to talk'}
    </button>
  const mobileAttachPair = (onDoc: () => void, onPhoto: () => void, disabled?: boolean) => (
    <>
      <button
        type="button"
        disabled={disabled}
        onClick={onDoc}
        title="Attach document"
        aria-label="Attach document"
        className="grid h-11 w-11 shrink-0 place-items-center rounded-full border bg-background text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-50"
      >
        <Paperclip className="h-5 w-5" />
      </button>
      <button
        type="button"
        disabled={disabled}
        onClick={onPhoto}
        title="Take photo"
        aria-label="Take photo"
        className="grid h-11 w-11 shrink-0 place-items-center rounded-full border bg-background text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-50"
      >
        <Camera className="h-5 w-5" />
      </button>
    </>
  )
  const confirmPrompt = voice?.confirmation
    ? <p className="text-sm">Say <strong>“Yes”</strong> or <strong>“{voice.confirmation}”</strong> to confirm, or <strong>“No”</strong> to decline.</p>
    : voice?.confirmationMessage ? <p role="status" className="text-sm">{voice.confirmationMessage}</p> : null
  // The agent said "saved" when nothing was saved: the screen says so, whatever was spoken.
  const confirmHint = voice?.claimWarning
    ? <>{confirmPrompt}<p role="alert" className="flex items-start gap-1.5 text-sm font-medium text-destructive"><ShieldOff className="mt-0.5 h-4 w-4 shrink-0" />{voice.claimWarning}</p></>
    : confirmPrompt
  const liveEvidenceDialog = chooseLiveEvidence && <DocumentUploadDialog title="Attach evidence in Live Talk" accept={DOCUMENT_FILES} multiple submitLabel="Upload evidence"
    allowedCategories={['general', 'rc', 'store_only']}
    onClose={() => setChooseLiveEvidence(null)} onSubmit={(attachments) => chooseLiveEvidence.attachEvidence(attachments)} />

  // Panel closed during Live voice: a small dock with the orb, the latest words and any card waiting for a decision.
  if (!open) {
    if (!voice) return null
    // Only expose interactive cards and mic prompts once the agent is genuinely ready to respond (phase === 'live').
    const dockCards = voice.cards.filter(({ id }) => id !== 'initial-briefing')
    const latestVoiceCard = dockCards.at(-1)?.card
    const dockCard = !voiceReady ? null
      : (latestVoiceCard?.briefing ? latestVoiceCard
        : (currentWorkflow ?? dockCards.filter(({ card }) => card.type === 'confirm').at(-1)?.card
          ?? dockCards.filter(({ card }) => !['purchase_question', 'open_screen', 'notice'].includes(String(card.type))).at(-1)?.card))
    return (
      <div className="pointer-events-none fixed inset-x-0 bottom-4 z-40 flex justify-center px-3 print:hidden" aria-label="Live voice">
        <div className="vo-dock pointer-events-auto w-full max-w-xl space-y-2">
          {dockCard && <div className="max-h-[45vh] overflow-y-auto rounded-2xl border bg-card p-3 shadow-xl">
            {dockCard === currentWorkflow ? <WorkflowCard card={dockCard} act={act} /> : <AgentCard card={dockCard} act={act} />}
          </div>}
          {(confirmHint || voice.error || voice.workflowError || voice.evidence) && <div className="space-y-1 rounded-xl border bg-card px-3 py-2 shadow-lg">
            {confirmHint}
            {voice.evidence && <p role="status" className="text-sm text-muted-foreground">{voice.evidence.message}</p>}
            {(voice.error || voice.workflowError) && <p role="alert" className="text-sm text-destructive">{voice.error ?? voice.workflowError}</p>}
          </div>}
          <VoiceRim level={voice.level} speaking={voice.speaking} className="rounded-full shadow-2xl shadow-slate-900/15">
          <div className="flex items-center gap-3 rounded-full bg-card p-1.5 pr-2">
            <VoiceOrb size={56} level={voice.level} speaking={voice.speaking} mood={mood} />
            <div className="min-w-0 flex-1" aria-live="polite">
              <p role="status" className="text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">{voiceStatus}{voiceClock ? <> · <span className="tabular-nums">{voiceClock}</span></> : null}</p>
              <p className="line-clamp-2 text-sm">{voiceConnecting
                ? 'Preparing Kynetropo Agent… Please wait until Ready.'
                : (voice.assistant || voice.user || 'Ready — speak now. Ask to open a screen, check a lorry or draft a purchase.')}</p>
            </div>
            {canEvidence && <button type="button" onClick={() => setChooseLiveEvidence(voiceRef.current)} disabled={voice.evidence?.uploading}
              className="grid h-9 w-9 shrink-0 place-items-center rounded-full text-muted-foreground hover:bg-muted hover:text-foreground" title="Attach evidence" aria-label="Attach evidence"><Plus className="h-4 w-4" /></button>}
            <button type="button" onClick={onOpen} className="grid h-9 w-9 shrink-0 place-items-center rounded-full text-muted-foreground hover:bg-muted hover:text-foreground"
              title="Open Kynetropo Agent" aria-label="Open Kynetropo Agent"><PanelRightOpen className="h-4 w-4" /></button>
            {holdButton}
            {stopButton}
          </div>
          </VoiceRim>
        </div>
        {liveEvidenceDialog}
      </div>
    )
  }
  const first = me?.name?.split(' ')[0] ?? ''
  const activity: Activity | null = listening ? 'listening' : pending ? pending[phase] : null
  const current = convs.find((c) => c.id === cid)
  const roleLabel = ROLE_LABEL[me?.role ?? ''] ?? (me?.role ? me.role.replace(/_/g, ' ') : 'Agent')
  const modeLabel = voice
    ? (voiceReady ? 'Live Talk' : voice.phase === 'retry' ? 'Talk ended' : 'Connecting…')
    : (approval === 'auto' ? 'Auto OK' : 'Manual OK')
  const hasSession = msgs.length > 0 || cid !== null || !!chatWorkflow
  const canResumeLive = view === 'chat' && !voice && hasSession
  const liveDisabled = !!pending || listening || micStarting || loadingConv
  const handleStandaloneLogout = () => {
    setMenu(false)
    voiceRef.current?.stop()
    voiceRef.current = null
    setFullErpMode(false)
    localStorage.removeItem('amman_ai_conv')
    logout()
  }
  const handleStandaloneLinkCapture = (e: MouseEvent<HTMLElement>) => {
    if (!standalone) return
    const anchor = (e.target as HTMLElement | null)?.closest('a[href]')
    if (!anchor || anchor.getAttribute('target')) return
    const href = anchor.getAttribute('href') ?? ''
    if (href.startsWith('/') && !href.startsWith('/agent')) setFullErpMode(true)
  }
  const go = (v: View) => {
    if (v === 'settings' && !isOwner) return
    if (!voiceRef.current) setView(v)
    setMenu(false)
  }
  const nav = (
    <AgentNav view={view} convs={convs} cid={cid} approvals={approvalCount} wallet={wallet} ctx={ctx} compacting={compacting}
      standalone={standalone} onLogout={handleStandaloneLogout}
      onView={go} onNew={() => { newChat(); setMenu(false) }} onOpen={(id) => { if (!voiceRef.current) void openConv(id); setMenu(false) }}
      onCompact={() => { if (!voiceRef.current) void compact() }}
      onArchive={async () => { if (!cid || voiceRef.current) return; await api(`/agent/conversations/${cid}`, { method: 'PUT', body: { archived: true } }).catch(() => {}); newChat(); void loadConvs(); toast('Chat archived') }} />
  )

  return (
    <aside
      onClickCapture={handleStandaloneLinkCapture}
      className={standalone
        ? 'relative flex h-[100dvh] w-full flex-col overflow-hidden bg-background pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)]'
        : cn('flex h-full border-l bg-background', full ? 'fixed inset-0 z-50 border-l-0' : 'ai-panel-in relative w-[420px] shrink-0 max-md:fixed max-md:inset-0 max-md:z-50 max-md:w-full')}
      aria-label="Kynetropo Agent"
    >
      {full && !standalone && <div className="hidden w-72 shrink-0 border-r bg-muted/30 md:flex md:flex-col">{nav}</div>}
      {menu && (
        <div className={cn('absolute inset-0 z-20 flex', full && !standalone && 'md:hidden')}>
          <div className={cn('flex w-72 max-w-[85%] flex-col border-r bg-background shadow-xl ai-fade-in', standalone && 'pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)]')}>{nav}</div>
          <button type="button" aria-label="Close menu" className="flex-1 bg-foreground/20" onClick={() => setMenu(false)} />
        </div>
      )}
      <div className="flex min-h-0 flex-1 flex-col">
        {/* header */}
        {standalone ? (
          <div className="flex h-14 shrink-0 items-center gap-1.5 border-b px-2">
            {view !== 'chat' ? (
              <button type="button" className="grid h-11 w-11 shrink-0 place-items-center rounded-xl text-muted-foreground hover:bg-muted hover:text-foreground" title="Back to chat" aria-label="Back to chat" onClick={() => setView('chat')}><ChevronLeft className="h-5 w-5" /></button>
            ) : (
              <button type="button" className="grid h-11 w-11 shrink-0 place-items-center rounded-xl text-muted-foreground hover:bg-muted hover:text-foreground" title="Menu" aria-label="Open agent menu" onClick={() => setMenu(true)}><Menu className="h-5 w-5" /></button>
            )}
            <AgentMark size={32} />
            <div className="min-w-0 flex-1 leading-tight">
              <div className="truncate text-sm font-semibold">{view === 'chat' ? (current?.title ?? 'Kynetropo Agent') : VIEW_TITLE[view]}</div>
              <div className="truncate text-[11px] text-muted-foreground">{roleLabel} · {modeLabel}</div>
            </div>
            {canResumeLive && (
              <button
                type="button"
                onClick={talk}
                disabled={liveDisabled}
                title="Continue Live Talk"
                aria-label="Continue Live Talk"
                className="inline-flex h-9 shrink-0 items-center gap-1.5 rounded-full border border-primary/30 bg-primary/10 pl-1.5 pr-3 text-xs font-semibold text-primary shadow-sm transition-colors hover:bg-primary/15 active:scale-[0.98] disabled:opacity-50"
              >
                <VoiceOrb size={22} mood="idle" />
                <span>Live</span>
              </button>
            )}
            <button type="button" className="grid h-10 w-10 shrink-0 place-items-center rounded-xl text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-50" title="New chat" aria-label="New chat" onClick={newChat} disabled={!!voice}><SquarePen className="h-4 w-4" /></button>
            {isOwner && correction && (
              <Button type="button" size="sm" variant="outline" className="h-9 shrink-0 rounded-full px-2.5 text-xs font-medium"
                title="Report a problem" aria-label="Report a problem" onClick={reportProblem}>
                <Flag className="h-3.5 w-3.5" />
                Report
              </Button>
            )}
          </div>
        ) : (
          <div className="flex h-14 shrink-0 items-center gap-1.5 border-b px-2.5">
            <button className={cn('rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground', full && 'md:hidden')} title="Menu" aria-label="Open agent menu" onClick={() => setMenu(true)}><Menu className="h-4 w-4" /></button>
            {view !== 'chat' && (
              <button
                type="button"
                className={cn(
                  'inline-flex shrink-0 items-center gap-1 rounded-md text-xs font-medium text-muted-foreground hover:bg-muted hover:text-foreground',
                  full ? 'p-1.5 md:px-2 md:py-1' : 'p-1.5',
                )}
                title="Back to chat"
                aria-label="Back to chat"
                onClick={() => setView('chat')}
              >
                <ChevronLeft className="h-4 w-4" />
                {full && <span className="hidden md:inline">Back to chat</span>}
              </button>
            )}
            <AgentMark size={32} />
            <div className="min-w-0 flex-1 leading-tight">
              <div className="truncate text-sm font-semibold">{view === 'chat' ? (current?.title ?? 'Kynetropo Agent') : VIEW_TITLE[view]}</div>
              <div className="truncate text-[11px] text-muted-foreground">{view === 'chat' && current ? 'Kynetropo Agent' : 'Personal Secretary'}</div>
            </div>
            <button className="rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-50" title="New chat" aria-label="New chat" onClick={newChat} disabled={!!voice}><SquarePen className="h-4 w-4" /></button>
            {correction && <button className="rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground"
              title="Corrections" aria-label="Open corrections" onClick={correction.inbox}><Wrench className="h-4 w-4" /></button>}
            <button className="rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground max-md:hidden" title={full ? 'Exit full screen' : 'Full screen'} aria-label={full ? 'Exit full screen' : 'Full screen'} onClick={onToggleFull}>{full ? <Minimize2 className="h-4 w-4" /> : <Maximize2 className="h-4 w-4" />}</button>
            <button className="rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground" title="Close" aria-label="Close agent" onClick={onClose}><X className="h-4 w-4" /></button>
          </div>
        )}

        <div ref={scrollRef} className="ai-scroll min-h-0 flex-1 overflow-y-auto overscroll-y-contain">
          <div className={cn('flex flex-col', !liveEngaged && 'min-h-full', standalone ? 'mx-auto w-full max-w-2xl' : full && 'mx-auto w-full max-w-3xl')}>
            {view === 'files' ? <FilesTab onAsk={(t) => { setView('chat'); void send(t) }} />
              : view === 'skills' ? <SkillsTab onTry={(t) => { setView('chat'); if (t.endsWith(': ')) { setText(t); inputRef.current?.focus() } else void send(t) }} />
              : view === 'jobs' ? <JobsTab />
              : view === 'approvals' ? <ApprovalsTab act={act} />
              : view === 'settings' ? (isOwner ? <AgentSettingsTab standalone={standalone} /> : null)
              : loadingConv ? <SectionLoader label="Opening chat" />
              : voice ? (
                liveEngaged ? (
                  <div className={cn('flex flex-col', standalone ? 'px-3.5 pb-6 pt-2' : 'px-4 pb-6 pt-2')}>
                    <div className="sticky top-0 z-20 -mx-1 bg-gradient-to-b from-background via-background/95 to-transparent px-1 pb-2.5 pt-1">
                      <div className="vo-dock-bar flex items-center gap-3 rounded-2xl border border-border/80 bg-card/95 px-3 py-2 shadow-sm backdrop-blur-sm">
                        <VoiceOrb size={44} level={voice.level} speaking={voice.speaking} mood={mood} />
                        <div className="min-w-0 flex-1">
                          <div className="flex items-baseline gap-2">
                            <p role="status" className="truncate text-[13.5px] font-semibold text-foreground">{voiceStatus}</p>
                            {voiceClock && <span className="shrink-0 text-xs tabular-nums text-muted-foreground">{voiceClock}</span>}
                          </div>
                        </div>
                        {renderVoiceModeBadge(true)}
                      </div>
                    </div>

                    <div className="mt-1 space-y-3">
                      {earlierChatBlock}
                      {voice.error && <p role="alert" className="rounded-xl border border-destructive/30 bg-destructive/10 px-3.5 py-2.5 text-sm text-destructive ai-stage-enter">{voice.error}</p>}
                      {voice.workflowError && <p role="alert" className="rounded-xl border border-destructive/30 bg-destructive/10 px-3.5 py-2.5 text-sm text-destructive ai-stage-enter">{voice.workflowError}</p>}
                      {receipt && (
                        <div role="status" className="flex items-start gap-2 rounded-xl border border-success/30 bg-success/[0.08] px-3.5 py-2.5 text-sm ai-stage-enter">
                          <Check className="mt-0.5 h-4 w-4 shrink-0 text-success" />
                          <span className="min-w-0 flex-1">
                            <span className="font-medium text-foreground">{receipt.text}</span>
                            {receipt.destination && (
                              <Link
                                to={receipt.destination}
                                onClick={() => { if (standalone) setFullErpMode(true) }}
                                className="ml-2 font-medium text-primary hover:underline"
                              >
                                Open record
                              </Link>
                            )}
                          </span>
                        </div>
                      )}
                      {currentWorkflow && (
                        <div className="ai-stage-enter">
                          <WorkflowCard card={currentWorkflow} act={act} stage />
                        </div>
                      )}
                      {liveShownCards.map(({ id, card }, i) => (
                        i === liveShownCards.length - 1 || card.type === 'confirm'
                          ? <div key={id} className="ai-stage-enter"><AgentCard card={card} act={act} /></div>
                          : <details key={id} className="rounded-xl border border-border/80 bg-card px-3.5 py-2.5 text-sm shadow-sm ai-stage-enter">
                              <summary className="cursor-pointer font-medium text-muted-foreground hover:text-foreground">{String(card.title ?? card.text ?? 'Earlier result')}</summary>
                              <div className="mt-2.5"><AgentCard card={card} act={act} /></div>
                            </details>
                      ))}
                      {voiceReady && !currentWorkflow && liveShownCards.length === 0 && !receipt && (
                        <div className="space-y-2 ai-stage-enter">
                          <p className="px-0.5 text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">Quick actions</p>
                          <div className={cn('grid gap-2', standalone ? 'grid-cols-1' : full ? 'grid-cols-3' : 'grid-cols-1')}>
                            {[
                              { label: 'Show pending tasks', hint: 'Open today’s briefing list', prompt: 'Show pending tasks', icon: BellRing },
                              { label: 'Create a purchase order', hint: 'Start a guided PO draft', prompt: 'Create a purchase order', icon: ShoppingCart },
                              { label: 'Lorry arrived', hint: 'Record arrival & check papers', prompt: 'Record a lorry arrival', icon: Truck },
                            ].map((item) => (
                              <button
                                key={item.label}
                                type="button"
                                disabled={act.busy}
                                onClick={() => act.ask(item.prompt)}
                                className="group flex min-h-[52px] items-center gap-3 rounded-2xl border border-border/80 bg-card px-3.5 py-2.5 text-left shadow-sm transition-all hover:border-primary/50 hover:bg-primary/[0.04] active:scale-[0.99] disabled:opacity-50"
                              >
                                <span className="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary transition-colors group-hover:bg-primary/15">
                                  <item.icon className="h-4 w-4" />
                                </span>
                                <span className="min-w-0 flex-1">
                                  <span className="block text-[13.5px] font-semibold text-foreground">{item.label}</span>
                                  <span className="block truncate text-[11.5px] text-muted-foreground">{item.hint}</span>
                                </span>
                                <ChevronRight className="h-4 w-4 shrink-0 text-muted-foreground/60 transition-transform group-hover:translate-x-0.5 group-hover:text-primary" />
                              </button>
                            ))}
                          </div>
                        </div>
                      )}
                      {activity && !listening && <ActivityLoader kind={activity} />}
                    </div>
                  </div>
                ) : (
                  <div className={cn('flex min-h-full flex-col', standalone ? 'px-3.5 py-3' : 'p-4')}>
                    <div className="space-y-3">{earlierChatBlock}</div>
                    <div className="my-auto flex flex-col items-center gap-1.5 py-4 text-center">
                      <VoiceOrb size={standalone ? 160 : full ? 200 : 164} level={voice.level} speaking={voice.speaking} mood={mood} />
                      <p role="status" className="mt-2.5 text-base font-semibold">{voiceStatus}</p>
                      <p className="text-xs tabular-nums text-muted-foreground">{voiceConnecting ? 'Connecting microphone and AI agent…' : voiceClock}</p>
                      {renderVoiceModeBadge()}
                      {voiceConnecting ? (
                        <p className="mt-2 max-w-xs rounded-full border border-dashed bg-muted/30 px-3.5 py-1.5 text-xs text-muted-foreground" role="status">
                          Preparing Kynetropo Agent… You can speak as soon as it shows <strong>Ready · Listening…</strong>
                        </p>
                      ) : (
                        <p className="mt-2 rounded-full border border-border/60 bg-muted/35 px-3.5 py-1 text-xs text-muted-foreground">
                          Say Hi — view pending tasks or start a new task
                        </p>
                      )}
                      {voice.error && <p role="alert" className="mt-2 text-sm text-destructive">{voice.error}</p>}
                      {voice.workflowError && <p role="alert" className="mt-2 text-sm text-destructive">{voice.workflowError}</p>}
                    </div>
                  </div>
                )
              )
              : msgs.length === 0 ? (
                standalone ? (
                  <div className="flex flex-1 flex-col items-center justify-center gap-5 px-6 py-8 text-center">
                    <div>
                      <div className="text-2xl font-semibold tracking-tight">Vanakkam{first ? `, ${first}` : ''}.</div>
                      <p className="mt-1 text-xs text-muted-foreground">Nothing is posted to the books without your OK.</p>
                    </div>
                    <VoiceOrb size={168} mood="idle" onClick={talk} label="Tap to talk to Kynetropo Agent" />
                    <div>
                      <p className="text-base font-semibold tracking-tight">Tap to talk</p>
                      <p className="mt-0.5 text-xs text-muted-foreground">Speak in Tamil, Tanglish or English</p>
                    </div>
                  </div>
                ) : (
                <div className="flex min-h-[calc(100vh-15rem)] flex-col justify-end gap-5 p-4">
                  <div>
                    <div className="text-2xl font-semibold tracking-tight">Vanakkam{first ? `, ${first}` : ''}.</div>
                    <p className="mt-1.5 text-sm text-muted-foreground">How can I help today? Ask in Tamil, Tanglish or English. Forward a lorry's papers and I'll check all of them against the deal. Nothing is posted without your OK.</p>
                  </div>
                  <div className="flex items-center justify-between">
                    <span className="text-xs font-semibold text-foreground">Quick actions</span>
                    <button onClick={() => { setPickMany((p) => !p); setPicked([]) }} aria-pressed={pickMany}
                      className={cn('inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs text-muted-foreground hover:bg-muted', pickMany && 'bg-secondary text-secondary-foreground')}>
                      <Layers className="h-3.5 w-3.5" />Pick several
                    </button>
                  </div>
                  <div className={cn('grid gap-2', full ? 'sm:grid-cols-2' : 'grid-cols-1')}>
                    {CHIPS.map((c) => {
                      const on = picked.includes(c.text)
                      return (
                        <button key={c.label} aria-pressed={pickMany ? on : undefined}
                          onClick={() => {
                            if (pickMany) setPicked((p) => (on ? p.filter((x) => x !== c.text) : [...p, c.text]))
                            else if (c.text.endsWith(': ')) { setText(c.text); inputRef.current?.focus() }
                            else void send(c.text)
                          }}
                          className={cn('flex items-center gap-3 rounded-xl border bg-card px-3 py-2.5 text-left text-[13px] shadow-sm transition-colors hover:border-primary/40 hover:bg-secondary/60', on && 'border-primary bg-secondary')}>
                          <span className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary">{pickMany ? (on ? <Check className="h-4 w-4" /> : <Square className="h-4 w-4" />) : <c.icon className="h-4 w-4" />}</span>
                          <span className="min-w-0 flex-1"><span className="block font-medium">{c.label}</span><span className="block truncate text-[11px] text-muted-foreground">{c.hint}</span></span>
                        </button>
                      )
                    })}
                  </div>
                  {pickMany && picked.length > 0 && (
                    <button onClick={() => void send(picked.join('. Also: '))} className="self-start rounded-lg bg-primary px-3 py-1.5 text-xs font-medium text-primary-foreground">Ask {picked.length} together</button>
                  )}
                </div>
                )
              ) : (
                <div className="space-y-5 p-4">
                  {msgs.map(renderMsg)}
                  {activity && !listening && <ActivityLoader kind={activity} />}
                </div>
              )}
          </div>
        </div>

        {/* composer */}
        {(!standalone || view === 'chat' || !!voice) && (
        <div className={cn('shrink-0 p-3 pt-2', standalone ? 'mx-auto w-full max-w-2xl px-3 pb-2.5 pt-1.5' : full && 'mx-auto w-full max-w-3xl')}>
          {!voice && view === 'chat' && (chatWorkflow || chatReceipt) && <div className="mb-2 space-y-2">
            {chatReceipt && <div role="status" className="flex items-start gap-2 rounded-lg border bg-muted/40 px-3 py-2 text-sm">
              <span className="min-w-0 flex-1">
                <span>{chatReceipt.text}</span>
                {chatReceipt.destination && (
                  <Link
                    to={chatReceipt.destination}
                    onClick={() => { if (standalone) setFullErpMode(true) }}
                    className="ml-2 font-medium text-primary hover:underline"
                  >
                    Open record
                  </Link>
                )}
              </span>
              <button type="button" onClick={() => setChatReceipt(null)} aria-label="Close this note" title="Close"
                className="shrink-0 rounded p-0.5 text-muted-foreground hover:bg-muted hover:text-foreground"><X className="h-3.5 w-3.5" /></button>
            </div>}
            {chatWorkflow && <WorkflowCard card={chatWorkflow} act={act} onClose={() => void closeWorkflow()} />}
          </div>}
          {voiceError && !voice && <div className="mb-2 space-y-2 rounded-lg border border-destructive/30 p-3 text-sm">
            <p role="alert">{voiceError}</p>
            {correction && <Button size="sm" variant="outline" onClick={reportLiveProblem}>Report a problem</Button>}
          </div>}
          {voice && (standalone ? (
            <div className="space-y-2.5 rounded-2xl border bg-card p-3 shadow-sm">
              {confirmHint}
              {voice.evidence && (
                <div className="flex items-center justify-between gap-2">
                  <p role="status" className="text-sm text-muted-foreground">{voice.evidence.message}</p>
                  {voice.evidence.retry && (
                    <Button type="button" variant="outline" size="sm" className="h-9 shrink-0 rounded-full px-3 text-xs" onClick={() => voiceRef.current?.retryEvidence()}>
                      Retry evidence
                    </Button>
                  )}
                </div>
              )}
              <div className="flex items-center gap-2">
                {canEvidence && mobileAttachPair(
                  () => setChooseLiveEvidence(voiceRef.current),
                  () => livePhotoInputRef.current?.click(),
                  voice.evidence?.uploading,
                )}
                {holdToTalk ? holdButton : <div className="flex-1" />}
                {stopButton}
              </div>
            </div>
          ) : (
            <div className="space-y-2 rounded-2xl border bg-card p-2.5 shadow-sm">
              {confirmHint}
              {voice.evidence && <p role="status" className="text-sm text-muted-foreground">{voice.evidence.message}</p>}
              <div className="flex flex-wrap items-center gap-2">
                {canEvidence && <Button size="sm" variant="outline" disabled={voice.evidence?.uploading} onClick={() => setChooseLiveEvidence(voiceRef.current)}>
                  <Plus className="h-4 w-4" />Attach evidence
                </Button>}
                {voice.evidence?.retry && <Button size="sm" variant="outline" onClick={() => voiceRef.current?.retryEvidence()}>Retry evidence</Button>}
                {followChip}
                {correction && <Button size="sm" variant="ghost" onClick={reportLiveProblem}>Report a problem</Button>}
                <div className="flex-1" />
                {holdButton}
                {stopButton}
              </div>
            </div>
          ))}
          {!voice && <>
          {listening && <div className="mb-2 flex items-center justify-between"><ActivityLoader kind="listening" label={`Recording ${Math.floor(recSecs / 60)}:${String(recSecs % 60).padStart(2, '0')} · ${recSecs >= 55 * 60 ? 'stops at 60 minutes' : 'tap the mic to send'}`} /></div>}
          {standalone && canResumeLive && (
            <div className="mb-2 flex justify-center">
              <button
                type="button"
                onClick={talk}
                disabled={liveDisabled}
                className="inline-flex h-10 items-center gap-2 rounded-full border border-primary/30 bg-primary/[0.08] pl-2 pr-4 text-[13px] font-semibold text-primary shadow-sm transition-all hover:bg-primary/15 active:scale-[0.99] disabled:opacity-50"
              >
                <VoiceOrb size={24} mood="idle" />
                <span>Continue Live Talk</span>
              </button>
            </div>
          )}
          <div className="rounded-2xl border bg-card shadow-sm focus-within:ring-2 focus-within:ring-ring">
            {files.length > 0 && (
              <div className="flex flex-wrap gap-1 px-3 pt-2">
                {files.map(({ file: f }, i) => (
                  <span key={i} className="inline-flex items-center gap-1 rounded-md border bg-muted/50 px-1.5 py-0.5 text-[11px]"><FileText className="h-3 w-3" />{f.name}
                    <button onClick={() => setFiles((fs) => fs.filter((_, j) => j !== i))} title="Remove" aria-label={`Remove ${f.name}`}><X className="h-3 w-3" /></button></span>
                ))}
              </div>
            )}
            <textarea ref={inputRef} rows={1} value={text} onChange={(e) => setText(e.target.value)} aria-label="Message Kynetropo Agent"
              onKeyDown={(e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); void send() } }}
              placeholder={msgs.length ? 'Continue the conversation…' : 'Ask Kynetropo Agent anything…'}
              className={cn('block max-h-40 min-h-[48px] w-full resize-none bg-transparent px-3.5 pt-3 outline-none placeholder:text-muted-foreground',
                standalone ? 'text-[16px] leading-snug' : 'text-[13.5px]')}
              style={{ height: Math.min(160, 48 + Math.max(0, text.split('\n').length - 1) * 20) }} />
            <div className={cn('flex items-center px-2 pb-2', standalone ? 'gap-1.5' : 'gap-1')}>
              {standalone ? mobileAttachPair(
                () => setChooseFiles(true),
                () => chatPhotoInputRef.current?.click(),
              ) : (
                <button
                  type="button"
                  className="grid h-8 w-8 shrink-0 place-items-center rounded-full border text-muted-foreground hover:bg-muted hover:text-foreground"
                  title="Attach bills, slips, photos or voice notes"
                  aria-label="Attach files"
                  onClick={() => setChooseFiles(true)}
                >
                  <Plus className="h-4 w-4" />
                </button>
              )}
              <button type="button" onClick={() => setMode(approval === 'manual' ? 'auto' : 'manual')} aria-pressed={approval === 'auto'}
                title={approval === 'manual' ? 'Manual: every change waits for your OK. Click for Auto.' : 'Auto: lorries that pass every check are accepted by themselves. Click for Manual.'}
                className={cn('inline-flex shrink-0 items-center gap-1.5 rounded-full border text-xs font-medium',
                  standalone ? 'h-11 px-3' : 'h-8 px-2.5',
                  approval === 'auto' ? 'border-amber-300 bg-amber-50 text-amber-700' : 'text-muted-foreground hover:bg-muted')}>
                {approval === 'auto' ? <ShieldOff className="h-3.5 w-3.5" /> : <ShieldCheck className="h-3.5 w-3.5" />}{approval === 'auto' ? 'Auto' : 'Manual'}
              </button>
              {!standalone && followChip}
              <div className="flex-1" />
              <button
                type="button"
                className={cn('grid shrink-0 place-items-center rounded-full text-muted-foreground hover:bg-muted hover:text-foreground',
                  standalone ? 'h-11 w-11' : 'h-8 w-8',
                  listening && 'bg-destructive/10 text-destructive')}
                title={listening ? 'Stop and send' : 'Record a voice note'}
                aria-label={listening ? 'Stop and send voice note' : 'Record a voice note'}
                onClick={() => void toggleMic()}
                disabled={micStarting || loadingConv || (!listening && !!pending)}
              >
                <Mic className={standalone ? 'h-5 w-5' : 'h-4 w-4'} />
              </button>
              {!standalone && (
                <Button
                  type="button"
                  size="sm"
                  variant="outline"
                  className="h-8 rounded-full"
                  onClick={talk}
                  disabled={liveDisabled}
                  title={hasSession ? 'Continue Live Talk' : 'Start Live Talk'}
                  aria-label={hasSession ? 'Continue Live Talk' : 'Talk'}
                >
                  {hasSession ? 'Continue Live' : 'Talk'}
                </Button>
              )}
              <button
                type="button"
                onClick={() => void send()}
                disabled={(!text.trim() && !files.length) || !!pending || loadingConv}
                aria-label="Send"
                className={cn('grid shrink-0 place-items-center rounded-full bg-primary text-primary-foreground transition-opacity disabled:opacity-40', standalone ? 'h-11 w-11' : 'h-8 w-8')}
                title="Send"
              >
                <ArrowUp className={standalone ? 'h-5 w-5' : 'h-4 w-4'} />
              </button>
            </div>
          </div>
          <p className={cn('text-center text-muted-foreground', standalone ? 'mt-1.5 text-[10.5px]' : 'mt-2 text-[11px]')}>AI can make mistakes. Double-check replies.</p>
          </>}
        </div>
        )}
      </div>
      {chooseFiles && <DocumentUploadDialog title="Attach files" accept={`${DOCUMENT_FILES},${AUDIO_FILES}`} multiple submitLabel="Attach files"
        onClose={() => setChooseFiles(false)} onSubmit={(attachments) => { setFiles((current) => [...current, ...attachments]) }} />}
      {liveEvidenceDialog}
      {standalone && (
        <>
          <input
            ref={livePhotoInputRef}
            type="file"
            accept="image/*"
            capture="environment"
            className="hidden"
            onChange={(e) => {
              const file = e.target.files?.[0]
              e.target.value = ''
              if (!file) return
              try {
                if (!voiceRef.current) throw new Error('Live Talk ended before the photo was attached.')
                voiceRef.current.attachEvidence([{ file, category: 'general' }])
              } catch (err: any) {
                toast.error(err?.message ?? 'Could not attach photo')
              }
            }}
          />
          <input
            ref={chatPhotoInputRef}
            type="file"
            accept="image/*"
            capture="environment"
            className="hidden"
            onChange={(e) => {
              const file = e.target.files?.[0]
              e.target.value = ''
              if (!file) return
              setFiles((current) => [...current, { file, category: 'general' }])
            }}
          />
        </>
      )}
    </aside>
  )
}

// ── Navigation (menu drawer, or the left column in full screen) ─────────────
const VIEW_TITLE: Record<View, string> = { chat: 'Chat', files: 'Files', skills: 'Skills', jobs: 'Jobs', approvals: 'Approvals', settings: 'AI settings' }

function AgentNav({ view, convs, cid, approvals, wallet, ctx, compacting, standalone, onLogout, onView, onNew, onOpen, onCompact, onArchive }: {
  view: View; convs: Conv[]; cid: number | null; approvals: number | null; wallet: number | null; ctx: { tokens: number; window: number }; compacting: boolean
  standalone?: boolean; onLogout?: () => void
  onView: (v: View) => void; onNew: () => void; onOpen: (id: number) => void; onCompact: () => void; onArchive: () => void
}) {
  const { me, isOwner } = useAuth()
  const [q, setQ] = useState('')
  const [searching, setSearching] = useState(false)
  const [chatsOpen, setChatsOpen] = useState(true)
  const [more, setMore] = useState(false)
  const shown = convs.filter((c) => !q.trim() || c.title.toLowerCase().includes(q.trim().toLowerCase()))
  const item = (active: boolean) => cn(
    'flex w-full items-center gap-2.5 rounded-lg px-2.5 text-left text-[13px] font-medium text-foreground/80 hover:bg-muted hover:text-foreground',
    standalone ? 'min-h-[44px] py-2.5' : 'py-2',
    active && 'bg-secondary text-secondary-foreground',
  )
  return (
    <div className="flex h-full min-h-0 flex-col">
      <div className="flex h-14 shrink-0 items-center gap-2 border-b px-3">
        <AgentMark size={32} />
        <span className="text-sm font-semibold">Kynetropo Agent</span>
      </div>
      <nav aria-label="Agent" className="space-y-0.5 p-2">
        {searching
          ? <div className="relative"><Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
              <input autoFocus value={q} onChange={(e) => setQ(e.target.value)} onKeyDown={(e) => e.key === 'Escape' && (setSearching(false), setQ(''))} placeholder="Search chats" aria-label="Search chats"
                className={cn('h-9 w-full rounded-lg border bg-card pl-8 pr-8 outline-none focus:ring-2 focus:ring-ring', standalone ? 'text-[16px]' : 'text-[13px]')} />
              <button className="absolute right-2 top-1/2 -translate-y-1/2 text-muted-foreground" aria-label="Close search" onClick={() => { setSearching(false); setQ('') }}><X className="h-3.5 w-3.5" /></button></div>
          : <button className={item(false)} onClick={() => { setSearching(true); setChatsOpen(true) }}><Search className="h-4 w-4" />Search chats</button>}
        <button className={item(false)} onClick={onNew}><SquarePen className="h-4 w-4" />New chat</button>
        <button className={item(view === 'files')} onClick={() => onView('files')}><FolderOpen className="h-4 w-4" />Files</button>
        <button className={item(view === 'skills')} onClick={() => onView('skills')}><Zap className="h-4 w-4" />Skills</button>
        <button className={item(view === 'jobs')} onClick={() => onView('jobs')}><CalendarClock className="h-4 w-4" />Jobs</button>
        <button className={item(view === 'approvals')} onClick={() => onView('approvals')}><ShieldCheck className="h-4 w-4" /><span className="flex-1">Approvals</span>
          {approvals ? <span className="rounded-full bg-destructive px-1.5 text-[10px] font-semibold leading-4 text-white">{approvals}</span> : null}</button>
        {isOwner && (
          <button type="button" className={item(view === 'settings')} onClick={() => onView('settings')}>
            <Settings className="h-4 w-4 shrink-0" />
            <span className="flex-1">AI settings</span>
            {wallet !== null && (
              <span className={cn('text-[11px]', wallet < 200 ? 'text-warning' : 'text-muted-foreground')}>{inr(wallet, 0)}</span>
            )}
          </button>
        )}
        <button className={item(more)} onClick={() => setMore((m) => !m)} aria-expanded={more}><MoreHorizontal className="h-4 w-4" /><span className="flex-1">More</span><ChevronDown className={cn('h-3.5 w-3.5 transition-transform', more && 'rotate-180')} /></button>
        {more && (
          <div className="ml-4 space-y-0.5 border-l pl-2 ai-fade-in">
            <button className={item(false)} onClick={onCompact} disabled={compacting}><Archive className="h-4 w-4" />{compacting ? 'Compacting…' : `Compact chat (${ctx.window ? Math.min(100, Math.round((ctx.tokens / ctx.window) * 100)) : 0}% used)`}</button>
            {cid && <button className={item(false)} onClick={onArchive}><Archive className="h-4 w-4" />Archive this chat</button>}
            {!standalone && isOwner && (
              <>
                <Link className={item(false)} to="/settings/ai"><Bot className="h-4 w-4" />AI models</Link>
                {wallet !== null && <Link className={item(false)} to="/settings/wallet"><Wallet className="h-4 w-4" /><span className="flex-1">AI wallet</span><span className={cn('text-[11px]', wallet < 200 ? 'text-warning' : 'text-muted-foreground')}>{inr(wallet, 0)}</span></Link>}
              </>
            )}
          </div>
        )}
      </nav>
      <div className="min-h-0 flex-1 overflow-y-auto border-t p-2">
        <button className="flex w-full items-center gap-1 px-2.5 py-1.5 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground hover:text-foreground" onClick={() => setChatsOpen((o) => !o)} aria-expanded={chatsOpen}>
          <ChevronRight className={cn('h-3.5 w-3.5 transition-transform', chatsOpen && 'rotate-90')} />Chats
        </button>
        {chatsOpen && (shown.length === 0
          ? <p className="px-2.5 py-3 text-[13px] text-muted-foreground">{q ? 'No chat matches.' : 'No chats yet.'}</p>
          : shown.map((c) => (
            <button key={c.id} onClick={() => onOpen(c.id)} className={cn('flex w-full flex-col rounded-lg px-2.5 text-left hover:bg-muted', standalone ? 'py-2.5' : 'py-2', c.id === cid && view === 'chat' && 'bg-secondary')}>
              <span className="truncate text-[13px]">{c.title}</span><span className="text-[11px] text-muted-foreground">{ago(c.updated_at)}</span>
            </button>
          )))}
      </div>
      {standalone && (
        <div className="flex shrink-0 items-center justify-between gap-2 border-t bg-muted/20 p-3">
          <div className="min-w-0 flex-1 px-1">
            <div className="truncate text-sm font-semibold">{me?.name || 'Signed in'}</div>
            {me?.role && <div className="truncate text-xs text-muted-foreground">{ROLE_LABEL[me.role] ?? me.role.replace(/_/g, ' ')}</div>}
          </div>
          {onLogout && (
            <Button type="button" variant="outline" size="sm" className="h-10 shrink-0 justify-center gap-1.5 px-3 text-xs text-destructive hover:bg-destructive/10 hover:text-destructive" onClick={onLogout}>
              <LogOut className="h-3.5 w-3.5" />
              Sign out
            </Button>
          )}
        </div>
      )}
    </div>
  )
}

/** What the agent can do, each with an example to try. */
const SKILLS: { icon: any; title: string; what: string; example: string }[] = [
  { icon: ShoppingCart, title: 'Draft a purchase deal', what: 'Turns a broker call, WhatsApp message or voice note into a draft deal for you to check.', example: 'Draft a purchase: ' },
  { icon: Truck, title: 'Check a lorry', what: 'Reads the bill, weighbridge slip, LR and GPS photo and checks each against the deal.', example: 'Show recent lorries' },
  { icon: ShieldCheck, title: 'Decide a mismatch', what: 'Shortage, rate difference or a wrong photo: you say yes, no or alter, it books the rest.', example: 'What needs me today?' },
  { icon: BookOpen, title: 'Post to the books', what: 'Posts an accepted lorry: purchase voucher, stock in, TDS 194Q and freight, once.', example: 'Which lorries are ready to post?' },
  { icon: Factory, title: 'Milling', what: 'Starts a batch from raw stock and compares the outturn with the yield standard.', example: 'How did the last milling batch yield?' },
  { icon: Boxes, title: 'Stock and cost', what: 'Bags and kg by godown, cost per kg of dal including running expenses.', example: 'What is our dal cost per kg?' },
  { icon: Wallet, title: 'Balances and dues', what: 'What each supplier is owed, what each buyer owes, and how old the bills are.', example: 'Show party balances' },
  { icon: Landmark, title: 'Bank and books', what: 'Bank lines not yet in the books, this year\'s purchases, sales, profit and TDS.', example: 'Give me the books summary for this year' },
]
function SkillsTab({ onTry }: { onTry: (t: string) => void }) {
  return (
    <div className="space-y-2 p-3">
      <p className="px-1 text-[12px] text-muted-foreground">What Kynetropo Agent can do for the mill. Changes always wait for your OK unless you switch a chat to Auto.</p>
      {SKILLS.map((s) => (
        <div key={s.title} className="flex gap-3 rounded-xl border bg-card p-3">
          <span className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><s.icon className="h-4 w-4" /></span>
          <div className="min-w-0 flex-1">
            <div className="text-[13px] font-semibold">{s.title}</div>
            <p className="mt-0.5 text-xs text-muted-foreground">{s.what}</p>
            <button className="mt-1.5 text-xs font-medium text-primary hover:underline" onClick={() => onTry(s.example)}>Try it</button>
          </div>
        </div>
      ))}
    </div>
  )
}
