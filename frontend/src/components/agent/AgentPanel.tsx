import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { useLocation } from 'react-router-dom'
import {
  Sparkles, Plus, History, Maximize2, Minimize2, X, Paperclip, Mic, ArrowUp, ChevronRight, ThumbsUp, ThumbsDown, Copy,
  FileText, CalendarClock, ShieldCheck, MessagesSquare, Wrench, Database, Shuffle, Archive, Check, Layers, Square,
} from 'lucide-react'
import { toast } from 'sonner'
import { api, fileUrl } from '@/lib/api'
import { ago, inr, words } from '@/lib/format'
import { cn } from '@/lib/utils'
import { useAuth } from '@/contexts/Auth'
import { Loader, SectionLoader } from '@/components/ui/loader'
import { ActivityLoader, activityPlan, type Activity } from './ActivityLoader'
import { AgentCard, type Card, type CardActions } from './Cards'

type Step = { kind: string; label: string }
type Msg = { id?: number; role: 'user' | 'assistant'; content: string; cards?: Card[]; steps?: Step[]; feedback?: number | null; files?: string[]; model?: string; charge?: number }
type Conv = { id: number; title: string; updated_at: string; approval_mode: 'auto' | 'manual'; tokens_in_context: number }
type Tab = 'chat' | 'files' | 'jobs' | 'approvals'

const CHIPS = [
  { label: 'What needs me today?', text: 'What needs me today?' },
  { label: 'Open deals', text: 'Show open deals' },
  { label: 'Stock now', text: 'Stock evlo irukku?' },
  { label: 'Party balances', text: 'Show party balances' },
  { label: 'Ref 3777 clearance', text: 'Ref 3777 clearance kanakku sollu' },
  { label: 'Draft a purchase', text: 'Draft a purchase: ' },
  { label: 'Recent lorries', text: 'Show recent lorries' },
  { label: 'Dal cost per kg', text: 'What is our dal cost per kg?' },
]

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

/** Context used, as a small ring. Click to compact. */
function ContextRing({ used, window: win, onCompact, busy }: { used: number; window: number; onCompact: () => void; busy: boolean }) {
  const pct = win > 0 ? Math.min(100, Math.round((used / win) * 100)) : 0
  const r = 7, c = 2 * Math.PI * r
  return (
    <button type="button" onClick={onCompact} disabled={busy} title={`Context ${used.toLocaleString('en-IN')} of ${win.toLocaleString('en-IN')} tokens (${pct}%). Click to compact older messages.`}
      className="inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-[11px] text-muted-foreground hover:bg-muted">
      {busy ? <Loader size="xs" label="Compacting" /> : (
        <svg width="16" height="16" className="ai-ring"><circle cx="8" cy="8" r={r} fill="none" stroke="hsl(var(--border))" strokeWidth="2" />
          <circle cx="8" cy="8" r={r} fill="none" stroke={pct > 70 ? 'hsl(var(--warning))' : 'hsl(var(--primary))'} strokeWidth="2" strokeDasharray={c} strokeDashoffset={c - (c * pct) / 100} strokeLinecap="round" /></svg>
      )}
      {pct}% · Compact
    </button>
  )
}

// ── Side tabs ────────────────────────────────────────────────────────────────
function FilesTab({ onAsk }: { onAsk: (t: string) => void }) {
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
export function AgentPanel({ open, onClose, full, onToggleFull }: { open: boolean; onClose: () => void; full: boolean; onToggleFull: () => void }) {
  const { me, isOwner } = useAuth()
  const location = useLocation()
  const [tab, setTab] = useState<Tab>('chat')
  const [convs, setConvs] = useState<Conv[]>([])
  const [showHistory, setShowHistory] = useState(false)
  const [cid, setCid] = useState<number | null>(null)
  const [msgs, setMsgs] = useState<Msg[]>([])
  const [loadingConv, setLoadingConv] = useState(false)
  const [text, setText] = useState('')
  const [files, setFiles] = useState<File[]>([])
  const [pending, setPending] = useState<Activity[] | null>(null)
  const [phase, setPhase] = useState(0)
  const [approval, setApproval] = useState<'manual' | 'auto'>('manual')
  const [ctx, setCtx] = useState({ tokens: 0, window: 1_000_000 })
  const [compacting, setCompacting] = useState(false)
  const [wallet, setWallet] = useState<number | null>(null)
  const [pickMany, setPickMany] = useState(false)
  const [picked, setPicked] = useState<string[]>([])
  const [listening, setListening] = useState(false)
  const [approvalCount, setApprovalCount] = useState<number | null>(null)
  const scrollRef = useRef<HTMLDivElement>(null)
  const inputRef = useRef<HTMLTextAreaElement>(null)
  const fileRef = useRef<HTMLInputElement>(null)
  const recRef = useRef<any>(null)

  const loadConvs = useCallback(() => api<Conv[]>('/agent/conversations').then(setConvs).catch(() => {}), [])
  useEffect(() => { if (open) { void loadConvs(); if (isOwner) api<any>('/wallet').then((w) => setWallet(w.available_inr)).catch(() => {}) ; api<any>('/exceptions').then((r) => setApprovalCount(r.count)).catch(() => {}) } }, [open, loadConvs, isOwner])

  // An activity loader that moves through the likely steps while we wait.
  useEffect(() => {
    if (!pending) return
    setPhase(0)
    const t = window.setInterval(() => setPhase((p) => Math.min(p + 1, pending.length - 1)), 1900)
    return () => window.clearInterval(t)
  }, [pending])

  useEffect(() => { scrollRef.current?.scrollTo({ top: scrollRef.current.scrollHeight, behavior: 'smooth' }) }, [msgs, pending])

  const openConv = async (id: number) => {
    setShowHistory(false); setTab('chat'); setLoadingConv(true); setCid(id)
    try {
      const r = await api<any>(`/agent/conversations/${id}`)
      setMsgs(r.messages.map((m: any) => ({ id: m.id, role: m.role, content: m.content ?? '', cards: m.cards, steps: m.steps, feedback: m.feedback })))
      setApproval(r.conversation.approval_mode ?? 'manual')
      setCtx((c) => ({ ...c, tokens: r.conversation.tokens_in_context ?? 0 }))
    } catch (e: any) { setCid(null); if (e.status !== 404) toast.error(e.message) } finally { setLoadingConv(false) }
  }
  // Reopen the last chat after a reload.
  useEffect(() => {
    const saved = Number(localStorage.getItem('amman_ai_conv') || 0)
    if (open && !cid && saved && msgs.length === 0) void openConv(saved)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open])
  useEffect(() => { if (cid) localStorage.setItem('amman_ai_conv', String(cid)) }, [cid])
  const newChat = () => { localStorage.removeItem('amman_ai_conv'); setCid(null); setMsgs([]); setShowHistory(false); setTab('chat'); setCtx({ tokens: 0, window: 1_000_000 }); setTimeout(() => inputRef.current?.focus(), 50) }

  const send = useCallback(async (raw?: string) => {
    const body = (raw ?? text).trim()
    if ((!body && !files.length) || pending) return
    const sending = files
    setText(''); setFiles([]); setPicked([]); setPickMany(false); setTab('chat')
    setMsgs((m) => [...m, { role: 'user', content: body || (sending.every((f) => f.type.startsWith('audio/')) ? 'Voice note' : 'Read these documents'), files: sending.map((f) => f.name) }])
    const hasAudio = sending.some((f) => f.type.startsWith('audio/') || /\.(ogg|opus|m4a|mp3|wav|webm)$/i.test(f.name))
    setPending(hasAudio ? ['listening', 'thinking', 'writing'] : activityPlan(body, sending.length > 0))
    try {
      const ids: number[] = []
      const heard: string[] = []
      for (const f of sending) {
        const fd = new FormData(); fd.append('file', f); fd.append('source', 'agent')
        const d = await api<any>('/documents', { form: fd })
        ids.push(d.id)
        if (d.doc_type === 'voice_note') {
          if (d.fields?.transcript) heard.push(`Voice note (${f.name}):\n${d.fields.transcript}${d.fields.deal ? `\nDeal heard: ${d.fields.deal}` : ''}`)
          continue
        }
        if (d.status !== 'read') { try { await api(`/documents/${d.id}/read`, { method: 'POST' }) } catch { /* reading reported by the agent */ } }
      }
      if (heard.length) setMsgs((m) => [...m, { role: 'assistant', content: heard.join('\n\n'), cards: [{ type: 'notice', text: 'Transcribed. Working on it now.' }] }])
      const screen = location.pathname
      const fallback = heard.length ? 'Here is a voice note. If it has a purchase deal, draft it.' : 'I attached documents. Read them and tell me what you found.'
      const text = [body || fallback, ...heard].join('\n\n')
      const r = await api<any>('/agent/message', { body: { text, conversation_id: cid, attachments: ids, screen } })
      if (!cid) { setCid(r.conversation_id); void loadConvs() }
      setMsgs((m) => [...m, { id: r.message.id, role: 'assistant', content: r.message.content, cards: r.message.cards, steps: r.message.steps, model: r.model?.label, charge: r.charge_inr }])
      if (r.context?.window) setCtx({ tokens: r.context.tokens, window: r.context.window })
      if (r.wallet) setWallet(r.wallet.available_inr)
    } catch (e: any) {
      setMsgs((m) => [...m, { role: 'assistant', content: e.message, cards: [{ type: 'notice', tone: 'warn', text: e.status === 402 ? 'The AI wallet is empty. Top up to continue with paid models.' : 'That did not go through. Try again in a moment.' }] }])
    } finally { setPending(null) }
  }, [text, files, pending, cid, location.pathname, loadConvs])

  // Pages can open the panel with a question: window.dispatchEvent(new CustomEvent('amman-ai', { detail: { text } }))
  useEffect(() => {
    const h = (e: Event) => { const t = (e as CustomEvent).detail?.text; if (t) void send(t) }
    window.addEventListener('amman-ai-send', h)
    return () => window.removeEventListener('amman-ai-send', h)
  }, [send])

  const act: CardActions = useMemo(() => ({
    execute: async (token, edits) => {
      setPending(['waiting', 'writing'])
      try {
        const r = await api<any>('/agent/execute', { body: { token, edits: edits ?? {} } })
        setMsgs((m) => [...m, { role: 'assistant', content: r.text, cards: r.card ? [r.card] : r.load ? [{ type: 'lorry', load: r.load }] : [] }])
        toast.success('Done')
      } finally { setPending(null) }
    },
    decide: async (id, decision, amount) => {
      try {
        await api(`/exceptions/${id}/decide`, { body: { decision, alter: decision === 'alter' ? { amount } : null } })
        setApprovalCount((c) => (c ? c - 1 : c))
      } catch (e: any) { toast.error(e.message); throw e }
    },
    ask: (t) => void send(t),
  }), [send])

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
  /** Mic: record a voice note in the browser; Gemini transcribes it (Tamil, Tanglish or English). */
  const [recSecs, setRecSecs] = useState(0)
  const toggleMic = async () => {
    if (listening) { recRef.current?.stop(); return }
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') { toast('Recording needs a recent Chrome, Edge or the phone app. You can attach a voice note instead.'); return }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true })
      const type = MediaRecorder.isTypeSupported('audio/webm;codecs=opus') ? 'audio/webm;codecs=opus' : ''
      const rec = new MediaRecorder(stream, type ? { mimeType: type } : undefined)
      const chunks: Blob[] = []
      const started = Date.now()
      const tick = window.setInterval(() => setRecSecs(Math.round((Date.now() - started) / 1000)), 500)
      rec.ondataavailable = (e) => { if (e.data.size) chunks.push(e.data) }
      rec.onstop = () => {
        window.clearInterval(tick); stream.getTracks().forEach((t) => t.stop()); setListening(false); setRecSecs(0)
        if (Date.now() - started < 800 || !chunks.length) return
        const file = new File(chunks, `voice-note-${new Date().toTimeString().slice(0, 5).replace(':', '')}.webm`, { type: 'audio/webm' })
        setFiles((fs) => [...fs, file])
        setTimeout(() => sendRef.current?.(), 50)
      }
      recRef.current = rec; rec.start(); setListening(true)
      window.setTimeout(() => { if (rec.state === 'recording') rec.stop() }, 5 * 60 * 1000)
    } catch { toast('Microphone permission was not given.') }
  }
  const sendRef = useRef<(() => void) | null>(null)
  useEffect(() => { sendRef.current = () => void send() }, [send])

  if (!open) return null
  const first = me?.name?.split(' ')[0] ?? ''
  const activity: Activity | null = listening ? 'listening' : pending ? pending[phase] : null

  return (
    <aside className={cn('flex h-full flex-col border-l bg-background', full ? 'fixed inset-0 z-50 border-l-0' : 'w-[420px] shrink-0 max-md:fixed max-md:inset-0 max-md:z-50 max-md:w-full')} aria-label="Kynetropo Agent">
      {/* header */}
      <div className="flex h-14 shrink-0 items-center gap-2 border-b px-3">
        <span className="grid h-8 w-8 place-items-center rounded-lg bg-gradient-to-br from-sky to-sky-dark text-white"><Sparkles className="h-4 w-4" /></span>
        <div className="min-w-0 flex-1 leading-tight">
          <div className="truncate text-sm font-semibold">Kynetropo Agent</div>
          <div className="truncate text-[11px] text-muted-foreground">Personal Secretary</div>
        </div>
        <button className="rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground" title="New chat" onClick={newChat}><Plus className="h-4 w-4" /></button>
        <button className={cn('rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground', showHistory && 'bg-muted text-foreground')} title="Chats" onClick={() => setShowHistory((s) => !s)}><History className="h-4 w-4" /></button>
        <button className="rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground max-md:hidden" title={full ? 'Exit full screen' : 'Full screen'} onClick={onToggleFull}>{full ? <Minimize2 className="h-4 w-4" /> : <Maximize2 className="h-4 w-4" />}</button>
        <button className="rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground" title="Close" onClick={onClose}><X className="h-4 w-4" /></button>
      </div>

      {/* tabs */}
      <div className="flex shrink-0 gap-1 border-b px-2 py-1.5">
        {([['chat', 'Chat', MessagesSquare], ['files', 'Files', FileText], ['jobs', 'Jobs', CalendarClock], ['approvals', 'Approvals', ShieldCheck]] as const).map(([k, label, Icon]) => (
          <button key={k} onClick={() => { setTab(k); setShowHistory(false) }}
            className={cn('inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-xs font-medium text-muted-foreground hover:bg-muted', tab === k && !showHistory && 'bg-secondary text-secondary-foreground')}>
            <Icon className="h-3.5 w-3.5" />{label}
            {k === 'approvals' && approvalCount ? <span className="rounded-full bg-destructive px-1.5 text-[10px] leading-4 text-white">{approvalCount}</span> : null}
          </button>
        ))}
      </div>

      <div ref={scrollRef} className={cn('ai-scroll min-h-0 flex-1 overflow-y-auto', full && 'mx-auto w-full max-w-3xl')}>
        {showHistory ? (
          <div className="p-2">
            <div className="px-2 pb-1 pt-1 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">Chats</div>
            {convs.length === 0 && <p className="px-2 py-4 text-sm text-muted-foreground">No chats yet.</p>}
            {convs.map((c) => (
              <button key={c.id} onClick={() => openConv(c.id)} className={cn('flex w-full items-center gap-2 rounded-lg px-2 py-2 text-left hover:bg-muted', c.id === cid && 'bg-secondary')}>
                <MessagesSquare className="h-4 w-4 shrink-0 text-muted-foreground" />
                <span className="min-w-0 flex-1"><span className="block truncate text-[13px]">{c.title}</span><span className="text-[11px] text-muted-foreground">{ago(c.updated_at)}</span></span>
              </button>
            ))}
          </div>
        ) : tab === 'files' ? <FilesTab onAsk={(t) => void send(t)} />
          : tab === 'jobs' ? <JobsTab />
          : tab === 'approvals' ? <ApprovalsTab act={act} />
          : loadingConv ? <SectionLoader label="Opening chat" />
          : msgs.length === 0 ? (
            <div className="flex min-h-full flex-col justify-end gap-4 p-4">
              <div>
                <div className="text-lg font-semibold">Vanakkam{first ? `, ${first}` : ''}.</div>
                <p className="mt-1 text-sm text-muted-foreground">Ask in Tamil, Tanglish or English. Forward a lorry's papers and I'll check all of them against the deal. I never post anything without your OK.</p>
              </div>
              <div className="flex items-center justify-between">
                <span className="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Try</span>
                <button onClick={() => { setPickMany((p) => !p); setPicked([]) }} className={cn('inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-[11px] text-muted-foreground hover:bg-muted', pickMany && 'bg-secondary text-secondary-foreground')}>
                  <Layers className="h-3 w-3" />Pick several
                </button>
              </div>
              <div className="flex flex-wrap gap-1.5">
                {CHIPS.map((c) => {
                  const on = picked.includes(c.text)
                  return (
                    <button key={c.label}
                      onClick={() => {
                        if (pickMany) setPicked((p) => (on ? p.filter((x) => x !== c.text) : [...p, c.text]))
                        else if (c.text.endsWith(': ')) { setText(c.text); inputRef.current?.focus() }
                        else void send(c.text)
                      }}
                      className={cn('inline-flex items-center gap-1 rounded-full border bg-card px-3 py-1.5 text-xs hover:border-primary/50 hover:bg-secondary', on && 'border-primary bg-secondary text-secondary-foreground')}>
                      {pickMany && (on ? <Check className="h-3 w-3" /> : <Square className="h-3 w-3 text-muted-foreground" />)}{c.label}
                    </button>
                  )
                })}
              </div>
              {pickMany && picked.length > 0 && (
                <button onClick={() => void send(picked.join('. Also: '))} className="self-start rounded-lg bg-primary px-3 py-1.5 text-xs font-medium text-primary-foreground">Ask {picked.length} together</button>
              )}
            </div>
          ) : (
            <div className="space-y-5 p-4">
              {msgs.map((m, i) => m.role === 'user' ? (
                <div key={i} className="flex justify-end ai-fade-in">
                  <div className="max-w-[85%] space-y-1">
                    {m.files?.length ? <div className="flex flex-wrap justify-end gap-1">{m.files.map((f) => <span key={f} className="inline-flex items-center gap-1 rounded-md border bg-card px-1.5 py-0.5 text-[11px]"><FileText className="h-3 w-3" />{f}</span>)}</div> : null}
                    <div className="ai-bubble-user whitespace-pre-wrap rounded-2xl rounded-br-md px-3.5 py-2 text-[13.5px]">{m.content}</div>
                  </div>
                </div>
              ) : (
                <div key={i} className="space-y-2 ai-fade-in">
                  {m.steps && m.steps.length > 0 && <Steps steps={m.steps} />}
                  {m.content && <Md text={m.content} />}
                  {m.cards?.map((c, j) => <AgentCard key={j} card={c} act={act} />)}
                  <div className="flex items-center gap-0.5 text-muted-foreground">
                    <button className={cn('rounded p-1 hover:bg-muted', m.feedback === 1 && 'text-success')} title="Good answer" onClick={() => feedback(i, 1)}><ThumbsUp className="h-3.5 w-3.5" /></button>
                    <button className={cn('rounded p-1 hover:bg-muted', m.feedback === -1 && 'text-destructive')} title="Not right" onClick={() => feedback(i, -1)}><ThumbsDown className="h-3.5 w-3.5" /></button>
                    <button className="rounded p-1 hover:bg-muted" title="Copy" onClick={() => { void navigator.clipboard.writeText(m.content); toast('Copied') }}><Copy className="h-3.5 w-3.5" /></button>
                    {m.model && <span className="ml-1 text-[10.5px]">{m.model}{m.charge ? ` · ${inr(m.charge, 2)}` : ' · free'}</span>}
                  </div>
                </div>
              ))}
              {activity && !listening && <ActivityLoader kind={activity} />}
            </div>
          )}
      </div>

      {/* composer */}
      <div className={cn('shrink-0 border-t p-3', full && 'mx-auto w-full max-w-3xl border-t-0')}>
        {listening && <div className="mb-2 flex items-center justify-between"><ActivityLoader kind="listening" label={`Recording ${Math.floor(recSecs / 60)}:${String(recSecs % 60).padStart(2, '0')} · tap the mic to send`} /></div>}
        <div className="rounded-2xl border bg-card shadow-sm focus-within:ring-2 focus-within:ring-ring">
          {files.length > 0 && (
            <div className="flex flex-wrap gap-1 px-3 pt-2">
              {files.map((f, i) => (
                <span key={i} className="inline-flex items-center gap-1 rounded-md border bg-muted/50 px-1.5 py-0.5 text-[11px]"><FileText className="h-3 w-3" />{f.name}
                  <button onClick={() => setFiles((fs) => fs.filter((_, j) => j !== i))} title="Remove"><X className="h-3 w-3" /></button></span>
              ))}
            </div>
          )}
          <textarea ref={inputRef} rows={1} value={text} onChange={(e) => setText(e.target.value)}
            onKeyDown={(e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); void send() } }}
            placeholder="Ask Kynetropo Agent…"
            className="block max-h-40 min-h-[44px] w-full resize-none bg-transparent px-3.5 pt-3 text-[13.5px] outline-none placeholder:text-muted-foreground"
            style={{ height: Math.min(160, 44 + Math.max(0, text.split('\n').length - 1) * 20) }} />
          <div className="flex items-center gap-1 px-2 pb-2">
            <input ref={fileRef} type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf,audio/*,.ogg,.opus,.m4a" className="hidden"
              onChange={(e) => { setFiles((fs) => [...fs, ...Array.from(e.target.files ?? [])]); e.target.value = '' }} />
            <button className="rounded-lg p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground" title="Attach bills, slips, photos or voice notes" onClick={() => fileRef.current?.click()}><Paperclip className="h-4 w-4" /></button>
            <button className={cn('rounded-lg p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground', listening && 'bg-destructive/10 text-destructive')} title={listening ? 'Stop and send' : 'Record a voice note'} onClick={toggleMic}><Mic className="h-4 w-4" /></button>
            <div className="ml-1 inline-flex rounded-lg bg-muted p-0.5 text-[11px]" title="Manual: every change waits for your OK. Auto: lorries that pass every check are accepted by themselves.">
              {(['manual', 'auto'] as const).map((m) => (
                <button key={m} onClick={() => setMode(m)} className={cn('rounded-md px-2 py-0.5 capitalize text-muted-foreground', approval === m && 'bg-card text-foreground shadow-sm')}>{m}</button>
              ))}
            </div>
            <div className="flex-1" />
            <button onClick={() => void send()} disabled={(!text.trim() && !files.length) || !!pending}
              className="grid h-8 w-8 place-items-center rounded-full bg-primary text-primary-foreground transition-opacity disabled:opacity-40" title="Send">
              <ArrowUp className="h-4 w-4" />
            </button>
          </div>
        </div>
        <div className="mt-2 flex items-center justify-between gap-2">
          <ContextRing used={ctx.tokens} window={ctx.window} onCompact={compact} busy={compacting} />
          {wallet !== null && <span className={cn('rounded-full border px-2 py-0.5 text-[11px]', wallet < 200 ? 'border-warning/50 text-warning' : 'text-muted-foreground')} title="AI wallet balance">AI wallet {inr(wallet, 0)}</span>}
        </div>
      </div>
    </aside>
  )
}
