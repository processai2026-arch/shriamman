import { createContext, useCallback, useContext, useEffect, useRef, useState, type ReactNode } from 'react'
import { ExternalLink, Mic, Square } from 'lucide-react'
import { toast } from 'sonner'
import { useAuth } from '@/contexts/Auth'
import { api } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/textarea'
import { VoiceSession, type VoiceState } from './liveVoice'

type Report = {
  source: 'chat' | 'live_talk'
  observed: string
  screen: string
  conversation_id?: number | null
  diagnostics: { visible_cards: number; chat_messages: number; voice_state?: string }
  waitForVoice?: boolean
  stopVoice?: () => void
}
type Note = { id: number; kind: 'question' | 'answer'; body: string }
type Correction = {
  id: number
  kind: 'fix' | 'capability'
  title: string | null
  observed: string
  expected: string | null
  status: 'queued' | 'working' | 'needs_input' | 'staged' | 'failed'
  summary: string | null
  staging_url: string | null
  release_id: string | null
  notes: Note[]
}

/**
 * Tell the owner once about each step of a correction or capability request: Codex started, it is on staging, or it was
 * not deployed (with the reason), including one that finished while they were away. The first visit on a browser only
 * remembers the current state.
 */
function announce(list: Correction[], userId: number, open: () => void) {
  const key = `amman.corrections.seen.${userId}`
  let seen: Record<string, string> | null = null
  try { seen = JSON.parse(localStorage.getItem(key) ?? 'null') } catch { seen = null }
  const next: Record<string, string> = {}
  for (const row of list) {
    next[row.id] = row.status
    if (!seen || seen[row.id] === row.status) continue
    const name = row.kind === 'capability' && row.title ? row.title : 'Your correction'
    const options = { id: `correction-${row.id}`, duration: 20_000, description: row.summary?.slice(0, 180) ?? undefined, action: { label: 'Open', onClick: open } }
    // Every outcome is announced: started, changed and deployed, or not deployed with the reason. Questions open their own dialog.
    if (row.status === 'working') toast(`Codex is working on ${name.charAt(0).toLowerCase() + name.slice(1)}`, { ...options, description: 'You will see here when it is on staging or if it could not be done.', duration: 8_000 })
    else if (row.status === 'staged') toast.success(`${name} is ready on staging`, options)
    else if (row.status === 'failed') toast.error(`${name} was not deployed`, { ...options, description: row.summary?.slice(0, 220) ?? 'Open Corrections for the reason, or retry it.' })
  }
  try { localStorage.setItem(key, JSON.stringify(next)) } catch { /* Private mode: announce again next time. */ }
}

const STATUS: Record<Correction['status'], string> = {
  queued: 'Waiting for local Codex', working: 'Being checked', needs_input: 'Waiting for your answer',
  staged: 'Available on staging', failed: 'Needs attention',
}
type Flow = { report: (draft: Report) => void; inbox: () => void; fillVoiceReport: (observed: string) => boolean }
const Context = createContext<Flow | null>(null)
export const useCorrectionFlow = () => useContext(Context)

export function correctionText(text: string, spoken: boolean): string | null {
  const prefix = spoken
    ? /^(?:please[\s,]+)?(?:(?:(?:slash|open|start|begin)\s+|\/)\s*(?:the\s+)?)?(?:correction[\s\-–—]+flow\b|report\s+(?:a|this)\s+problem\b|கரெக்ஷன்\s+(?:ஃப்ளோ|ப்ளோ|ஃப்லோ))[\s.,:;!\-–—]*/i
    : /^\/(?:correction|corrretion)-flow(?=\s|:|$)[\s:]*/i
  const command = text.trim().match(prefix)
  return command ? text.trim().slice(command[0].length).trim() : null
}

function CorrectionRecorder({ disabled, conversationId, onTranscript, onActive }: {
  disabled: boolean
  conversationId: number | null
  onTranscript: (text: string) => void
  onActive: (active: boolean) => void
}) {
  const session = useRef<VoiceSession | null>(null)
  const [voice, setVoice] = useState<VoiceState | null>(null)
  const [error, setError] = useState('')
  const active = voice !== null
  useEffect(() => {
    onActive(active)
    return () => onActive(false)
  }, [active, onActive])
  useEffect(() => () => {
    const recording = session.current
    session.current = null
    recording?.stop()
  }, [])

  const toggle = () => {
    if (session.current) {
      if (voice?.phase === 'retry') session.current.retry()
      else session.current.stop()
      return
    }
    if (!globalThis.crypto?.randomUUID) { setError('Recording needs a recent browser over HTTPS.'); return }
    setError('')
    const recording = new VoiceSession({
      state: (state) => { if (session.current === recording) setVoice(state) },
      done: (_id, reason, text) => {
        if (session.current !== recording) return
        session.current = null
        setVoice(null)
        if (text?.trim()) onTranscript(text)
        setError(reason ?? (text?.trim() ? '' : 'No speech was heard. Try again or type the issue below.'))
      },
    }, 'correction')
    session.current = recording
    void recording.start(conversationId, 'manual')
  }

  const finishing = voice?.phase === 'saving'
  const connecting = voice?.phase === 'connecting'
  return (
    <div className="space-y-2">
      <div className="flex flex-wrap items-center gap-2">
        <Button type="button" variant="outline" size="sm" disabled={disabled || connecting || finishing} onClick={toggle}>
          {voice?.phase === 'live' ? <Square className="h-4 w-4" /> : <Mic className="h-4 w-4" />}
          {connecting ? 'Connecting…' : finishing ? 'Finishing transcript…'
            : voice?.phase === 'retry' ? 'Retry saving session' : voice?.phase === 'live' ? 'Stop recording' : 'Record issue'}
        </Button>
        {voice?.phase === 'live' && <span className="text-xs text-muted-foreground" role="status">Listening · {voice.seconds}s</span>}
      </div>
      {voice?.user && <p className="max-h-32 overflow-y-auto whitespace-pre-wrap break-words rounded-md border p-2 text-sm">{voice.user}</p>}
      {(voice?.error || error) && <p className="text-xs text-destructive" role="alert">{voice?.error || error}</p>}
    </div>
  )
}

export function CorrectionFlowProvider({ children }: { children: ReactNode }) {
  const { me, isOwner } = useAuth()
  const [rows, setRows] = useState<Correction[]>([])
  const [mode, setMode] = useState<'report' | 'inbox' | null>(null)
  const [draft, setDraft] = useState<Report | null>(null)
  const [observed, setObserved] = useState('')
  const [expected, setExpected] = useState('')
  const [answer, setAnswer] = useState('')
  const [expandedQuestion, setExpandedQuestion] = useState<number | null>(null)
  const [dismissed, setDismissed] = useState<number[]>([])
  const [busy, setBusy] = useState(false)
  const [recording, setRecording] = useState(false)
  const [error, setError] = useState('')
  const requestId = useRef<string | null>(null)
  const pendingVoice = useRef(false)

  const refresh = useCallback(async () => {
    const ticketList = await api<Correction[]>('/agent/corrections')
    setRows(ticketList)
    return ticketList
  }, [])

  useEffect(() => {
    if (!isOwner) return
    let active = true
    let running = false
    const poll = async () => {
      if (!active || running || document.hidden) return
      running = true
      try {
        const ticketList = await api<Correction[]>('/agent/corrections')
        if (active) {
          setRows(ticketList)
          if (me?.id) announce(ticketList, me.id, () => setMode('inbox'))
        }
      } catch { /* The queue can be read again when the connection returns. */ }
      finally { running = false }
    }
    void poll()
    const handle = window.setInterval(() => void poll(), 8000)
    document.addEventListener('visibilitychange', poll)
    return () => {
      active = false
      window.clearInterval(handle)
      document.removeEventListener('visibilitychange', poll)
    }
  }, [isOwner, me?.id])

  const report = useCallback((input: Report) => {
    requestId.current = null
    pendingVoice.current = !!input.waitForVoice
    setDraft(input)
    setObserved(input.observed.slice(0, 4000))
    setExpected('')
    setError('')
    setMode('report')
  }, [])

  const fillVoiceReport = useCallback((text: string) => {
    if (!pendingVoice.current || !text.trim()) return false
    pendingVoice.current = false
    setDraft((input) => input ? { ...input, waitForVoice: false } : null)
    setObserved((previous) => [previous.trim(), text.trim()].filter(Boolean).join('\n').slice(0, 4000))
    return true
  }, [])

  const inbox = useCallback(() => {
    pendingVoice.current = false
    setError('')
    setMode('inbox')
    void refresh().catch((e: Error) => setError(e.message))
  }, [refresh])

  const pending = rows.flatMap((row) => {
    const note = row.status === 'needs_input' ? row.notes.at(-1) : null
    return note?.kind === 'question' ? [{ row, note }] : []
  })
  const prompt = mode === 'report' ? undefined
    : pending.find(({ note }) => note.id === expandedQuestion)
      ?? (mode ? undefined : pending.find(({ note }) => !dismissed.includes(note.id)))

  const close = () => {
    if (busy) return
    if (prompt) setDismissed((ids) => [...ids, prompt.note.id])
    setExpandedQuestion(null)
    setMode(null)
    setDraft(null)
    pendingVoice.current = false
    setAnswer('')
    setError('')
  }

  const submitReport = async () => {
    if (!draft || !observed.trim() || recording) return
    setBusy(true)
    setError('')
    try {
      const { waitForVoice: _waiting, stopVoice: _stopLiveVoice, ...input } = draft
      const ticket = await api<Correction>('/agent/corrections', {
        body: { ...input, request_id: (requestId.current ??= crypto.randomUUID()), observed: observed.trim(), expected: expected.trim() },
      })
      setRows((list) => [ticket, ...list.filter((row) => row.id !== ticket.id)])
      pendingVoice.current = false
      setDraft(null)
      setMode('inbox')
      toast.success('Correction saved. The local worker can pick it up.')
    } catch (e) { setError((e as Error).message) }
    finally { setBusy(false) }
  }

  const addTranscript = useCallback((text: string) => {
    setObserved((previous) => [previous.trim(), text.trim()].filter(Boolean).join('\n').slice(0, 4000))
  }, [])

  const submitAnswer = async () => {
    if (!prompt || !answer.trim()) return
    setBusy(true)
    setError('')
    try {
      const ticket = await api<Correction>('/agent/corrections/' + prompt.row.id + '/answer', {
        body: { question_id: prompt.note.id, answer: answer.trim() },
      })
      setRows((list) => list.map((row) => row.id === ticket.id ? ticket : row))
      setAnswer('')
      setExpandedQuestion(null)
      setMode('inbox')
    } catch (e) { setError((e as Error).message) }
    finally { setBusy(false) }
  }

  const retry = async (id: number) => {
    setBusy(true)
    setError('')
    try {
      const ticket = await api<Correction>('/agent/corrections/' + id + '/retry', { body: {} })
      setRows((list) => list.map((row) => row.id === ticket.id ? ticket : row))
    } catch (e) { setError((e as Error).message) }
    finally { setBusy(false) }
  }

  return (
    <Context.Provider value={isOwner ? { report, inbox, fillVoiceReport } : null}>
      {children}
      {isOwner && <Dialog open={!!mode || !!prompt} onOpenChange={(open) => { if (!open) close() }}>
        <DialogContent className="max-h-[85dvh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>{mode === 'report' ? 'Report an Agent problem' : prompt ? 'A correction needs your input' : 'Corrections'}</DialogTitle>
            <DialogDescription>
              {mode === 'report' ? 'Describe what happened so the local worker can reproduce it. Use sample values for private details.'
                : prompt ? 'Your answer goes back to the worker so it can continue the correction.' : 'Follow reports from chat and Live Talk through staging.'}
            </DialogDescription>
          </DialogHeader>
          {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
          {mode === 'report' ? (
            <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void submitReport() }}>
              {draft?.waitForVoice && <div className="flex flex-wrap items-center gap-2">
                <p role="status" className="text-sm text-muted-foreground">Say what went wrong in Live Talk.</p>
                <Button type="button" variant="outline" size="sm" onClick={() => {
                  pendingVoice.current = false
                  draft.stopVoice?.()
                  setDraft({ ...draft, waitForVoice: false })
                }}>Record separately</Button>
              </div>}
              {!draft?.waitForVoice && <CorrectionRecorder disabled={busy} conversationId={draft?.conversation_id ?? null}
                onTranscript={addTranscript} onActive={setRecording} />}
              <label className="block space-y-1.5 text-sm"><span>What happened?</span>
                <Textarea required maxLength={4000} className="text-base" value={observed} onChange={(e) => setObserved(e.target.value)} />
              </label>
              <label className="block space-y-1.5 text-sm"><span>What should have happened?</span>
                <Textarea maxLength={3000} className="text-base" value={expected} onChange={(e) => setExpected(e.target.value)} />
              </label>
              <DialogFooter className="flex-row justify-between gap-2 sm:justify-between">
                <Button type="button" variant="ghost" size="sm" disabled={busy || recording} onClick={inbox}>Past reports</Button>
                <Button type="submit" disabled={busy || recording || !observed.trim()}>{busy ? 'Saving…' : 'Save correction'}</Button>
              </DialogFooter>
            </form>
          ) : prompt ? (
            <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void submitAnswer() }}>
              <div className="rounded-lg border bg-muted/30 p-3 text-sm">
                <p className="line-clamp-3 text-muted-foreground">{prompt.row.observed}</p>
                <p className="mt-2 whitespace-pre-wrap font-medium">{prompt.note.body}</p>
              </div>
              <label className="block space-y-1.5 text-sm"><span>Your answer</span>
                <Textarea required maxLength={4000} className="text-base" value={answer} onChange={(e) => setAnswer(e.target.value)} />
              </label>
              <DialogFooter><Button type="submit" disabled={busy || !answer.trim()}>{busy ? 'Sending…' : 'Send answer'}</Button></DialogFooter>
            </form>
          ) : (
            <div className="space-y-2">
              {!rows.length && <p className="text-sm text-muted-foreground">No corrections yet. Type /correction-flow in chat or say “correction flow” in Live Talk. When the agent cannot do something, ask it to note a capability request.</p>}
              {rows.map((row) => (
                <article key={row.id} className="space-y-1.5 rounded-lg border p-3 text-sm">
                  <p className="text-xs font-semibold text-muted-foreground">{row.kind === 'capability' ? 'Agent capability · ' : ''}{STATUS[row.status]}</p>
                  {row.kind === 'capability' && row.title && <p className="font-semibold">{row.title}</p>}
                  <p className="whitespace-pre-wrap break-words font-medium">{row.observed}</p>
                  {row.expected && <p className="whitespace-pre-wrap break-words text-muted-foreground">{row.kind === 'capability' ? 'How it should work' : 'Expected'} · {row.expected}</p>}
                  {row.summary && <p className="whitespace-pre-wrap break-words">{row.summary}</p>}
                  {row.staging_url && <a className="inline-flex items-center gap-1 text-primary underline" href={row.staging_url} target="_blank" rel="noreferrer">
                    Open staging <ExternalLink className="h-3.5 w-3.5" />
                  </a>}
                  {row.status === 'needs_input' && <Button variant="outline" size="sm" onClick={() => { setAnswer(''); setError(''); setExpandedQuestion(pending.find(({ row: r }) => r.id === row.id)?.note.id ?? null) }}>Answer</Button>}
                  {row.status === 'failed' && <Button variant="outline" size="sm" disabled={busy} onClick={() => void retry(row.id)}>Retry</Button>}
                </article>
              ))}
            </div>
          )}
        </DialogContent>
      </Dialog>}
    </Context.Provider>
  )
}
