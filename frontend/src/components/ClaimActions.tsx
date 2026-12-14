import { useState } from 'react'
import { Link } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import { date, dateTime, inr } from '@/lib/format'
import { useApi } from '@/lib/useApi'
import { useAuth } from '@/contexts/Auth'
import { DecideButtons } from '@/components/agent/Cards'
import { Button } from '@/components/ui/button'
import { BusyLabel, SectionLoader } from '@/components/ui/loader'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'

const EVENT: Record<string, string> = {
  raised: 'Claim raised', decide: 'Decision recorded', defer: 'Waiting for supplier', reopen: 'Claim reopened',
  supersede: 'Claim superseded', recovery_booked: 'Debit Note booked', recovery_cancelled: 'Debit Note cancelled',
  settlement_adjusted: 'Settlement adjustment booked', letter_drafted: 'Letter drafted', supplier_reply: 'Supplier replied',
}
const DECISION: Record<string, string> = { yes: 'Recover', no: 'Let go', alter: 'Recover an adjusted amount' }
type Event = { id: number; action: string; at: string; note: string | null; actor: string; delivery_status: string | null
  after?: { status?: string; amount?: number; voucher_id?: number; follow_up_on?: string; draft_id?: number; text?: string } }
type History = { events: Event[]; voucher_id: number | null; has_email: boolean; supplier_email?: string | null; follow_up_on: string | null; follow_up_note: string | null }
type Letter = { id: number; text: string; supplier_email?: string | null }
type Mode = 'defer' | 'reopen' | 'reply' | 'letter'
const TITLES: Record<Mode, string> = { defer: 'Defer claim', reopen: 'Reopen claim', reply: 'Record supplier reply', letter: 'Supplier letter' }

export function ClaimActions({ id, status, amount, canLetter, initialHistory = false, followUp, followUpNote, onChange }: {
  id: number; status: string; amount?: number | string | null; canLetter: boolean; initialHistory?: boolean
  followUp?: string | null; followUpNote?: string | null; onChange: () => void
}) {
  const { isOwner } = useAuth()
  const path = `/exceptions/${id}`
  const [expanded, setExpanded] = useState(initialHistory)
  const [mode, setMode] = useState<Mode | null>(null)
  const [busy, setBusy] = useState(false)
  const [day, setDay] = useState('')
  const [note, setNote] = useState('')
  const [letter, setLetter] = useState<Letter | null>(null)
  const [letterText, setLetterText] = useState('')
  const history = useApi<History>(expanded || mode ? `${path}/history` : null)
  const canDecide = status === 'open' || status === 'deferred'
  const canReopen = ['deferred', 'yes', 'no', 'alter'].includes(status) && isOwner

  const run = async (fn: () => Promise<void>, message: string, close = true) => {
    setBusy(true)
    try {
      await fn()
      if (close) setMode(null)
      if (expanded || mode) void history.reload()
      onChange()
      toast.success(message)
    } catch (e: any) {
      toast.error(e.message)
      if (!mode) throw e
    } finally { setBusy(false) }
  }
  const numericAmount = amount == null ? null : Number(amount)
  const hasPositiveAmount = numericAmount !== null && Number.isFinite(numericAmount) && numericAmount > 0
  const [alterMode, setAlterMode] = useState(false)
  const [alterAmount, setAlterAmount] = useState('')
  const act = {
    execute: async () => {}, ask: () => {},
    decide: async (_id: number, decision: 'yes' | 'no' | 'alter', newAmount?: number) => {
      if (decision === 'yes' && !hasPositiveAmount) {
        toast.error('Enter an agreed positive amount via Alter before marking as recovered.')
        return
      }
      if (decision === 'alter' && !(newAmount != null && newAmount > 0)) {
        toast.error('Enter a positive recovery amount greater than zero.')
        return
      }
      return run(async () => {
        await api(`${path}/decide`, { body: { decision, alter: decision === 'alter' ? { amount: newAmount } : null } })
        setAlterMode(false); setAlterAmount('')
      }, 'Decision saved')
    },
  }
  const openAction = async (next: Mode) => {
    setNote(next === 'defer' ? followUpNote ?? history.data?.follow_up_note ?? '' : '')
    setDay(followUp ?? history.data?.follow_up_on ?? '')
    setMode(next)
    if (next !== 'letter') return
    setLetter(null); setLetterText(''); setBusy(true)
    try {
      const draft = await api<Letter>(`${path}/letter/draft`, { method: 'POST' })
      setLetter(draft); setLetterText(draft.text)
      if (expanded) void history.reload()
    } catch (e: any) { toast.error(e.message); setMode(null) } finally { setBusy(false) }
  }
  const persistLetter = async () => {
    if (!letter) return null
    if (letter.text === letterText.trim()) return letter
    const draft = await api<Letter>(`${path}/letter/draft`, { method: 'PUT', body: { text: letterText } })
    setLetter(draft); setLetterText(draft.text)
    void history.reload()
    return draft
  }
  const send = () => run(async () => {
    const draft = await persistLetter()
    const recipient = draft?.supplier_email ?? history.data?.supplier_email ?? undefined
    if (draft) await api(`${path}/letter/send`, { body: { draft_id: draft.id, ...(recipient ? { expected_supplier_email: recipient } : {}) } })
  }, 'Letter queued for email')
  const print = () => {
    const page = window.open('', '_blank')
    if (!page) { toast.error('Allow pop-ups to print this letter.'); return }
    page.opener = null
    page.document.title = 'Supplier claim letter'
    const body = page.document.createElement('div')
    body.textContent = letterText
    body.style.cssText = 'white-space:pre-wrap;margin:32px;font:15px/1.5 Arial,sans-serif'
    page.document.body.append(body)
    page.print()
  }
  const downloadLetter = () => {
    const url = URL.createObjectURL(new Blob([letterText], { type: 'text/plain;charset=utf-8' }))
    const link = document.createElement('a')
    link.href = url
    link.download = `supplier-claim-${id}.txt`
    link.click()
    window.setTimeout(() => URL.revokeObjectURL(url), 1000)
  }
  const submit = () => {
    if (mode === 'defer') return run(async () => { await api(`${path}/defer`, { body: { follow_up_on: day, note } }) }, 'Follow-up saved')
    if (mode === 'reopen') return run(async () => { await api(`${path}/reopen`, { body: { reason: note } }) }, 'Claim reopened')
    return run(async () => { await api(`${path}/note`, { body: { note } }) }, 'Reply saved')
  }
  const alreadyQueued = history.data?.events.some((e) => e.action === 'letter_sent' && Number(e.after?.draft_id) === Number(letter?.id)) && letter?.text === letterText.trim()
  const events = history.data?.events
  return (
    <div className="space-y-2">
      <div className="flex flex-wrap items-center gap-1.5">
        {canDecide && hasPositiveAmount && <DecideButtons key={status} id={id} amount={numericAmount} act={act} />}
        {canDecide && !hasPositiveAmount && (
          <>
            <Button size="sm" variant="default" disabled={busy} onClick={() => setAlterMode(!alterMode)}>Set amount & recover</Button>
            <Button size="sm" variant="outline" disabled={busy} onClick={() => void act.decide(id, 'no')}>Let go</Button>
          </>
        )}
        {canDecide && <Button size="sm" variant="outline" onClick={() => openAction('defer')}>{status === 'deferred' ? 'Change follow-up' : 'Defer'}</Button>}
        {canReopen && <Button size="sm" variant="outline" onClick={() => openAction('reopen')}>Reopen</Button>}
        {canLetter && <Button size="sm" variant="outline" onClick={() => openAction('letter')}>Supplier letter</Button>}
        <Button size="sm" variant="outline" onClick={() => openAction('reply')}>Record reply</Button>
        <Button size="sm" variant="ghost" aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>{expanded ? 'Hide history' : 'History'}</Button>
      </div>
      {canDecide && !hasPositiveAmount && alterMode && (
        <div className="flex flex-wrap items-center gap-2 rounded-md border bg-muted/20 p-2 text-sm">
          <span className="text-xs text-muted-foreground">Agreed recovery amount (₹):</span>
          <Input className="h-8 w-36" inputMode="decimal" value={alterAmount} onChange={(e) => setAlterAmount(e.target.value)} placeholder="Positive ₹ amount" />
          <Button size="sm" disabled={busy || !(Number(alterAmount) > 0)} onClick={() => void act.decide(id, 'alter', Number(alterAmount))}><BusyLabel busy={busy}>Save recovery</BusyLabel></Button>
          <Button size="sm" variant="ghost" disabled={busy} onClick={() => setAlterMode(false)}>Cancel</Button>
        </div>
      )}
      {expanded && <div className="rounded-lg border bg-muted/20 px-3 py-2 text-sm">
        {!history.data && !history.error && <SectionLoader label="Loading claim history" />}
        {history.error && <p className="text-destructive">{history.error}</p>}
        {!followUp && history.data?.follow_up_on && <p>Follow up on {date(history.data.follow_up_on)}{history.data.follow_up_note && ` · ${history.data.follow_up_note}`}</p>}
        {events?.length === 0 && <p className="text-muted-foreground">No history has been recorded for this claim.</p>}
        {events && events.length > 0 && <ol className="divide-y">
          {events.map((e) => <li key={e.id} className="space-y-0.5 py-1.5">
            <div className="font-medium">{e.action === 'letter_sent' ? (e.delivery_status === 'sent' ? 'Letter sent' : e.delivery_status === 'failed' ? 'Letter delivery failed' : 'Letter queued') : EVENT[e.action]}
              {e.action === 'decide' && e.after?.status && ` · ${DECISION[e.after.status]}`}</div>
            <div className="text-xs text-muted-foreground">{dateTime(e.at)} · {e.actor}</div>
            {e.after?.follow_up_on && e.action === 'defer' && <p>Follow up on {date(e.after.follow_up_on)}</p>}
            {e.action === 'decide' && e.after?.amount && e.after.status !== 'no' ? <p>{inr(e.after.amount, 2)}</p> : null}
            {e.note && <p className="whitespace-pre-wrap">{e.note}</p>}
            {['recovery_booked', 'settlement_adjusted'].includes(e.action) && e.after?.voucher_id && <Link to={`/vouchers/${e.after.voucher_id}`} className="text-primary hover:underline">View voucher</Link>}
          </li>)}
        </ol>}
        {history.data?.voucher_id && !events?.some((e) => e.action === 'recovery_booked' && e.after?.voucher_id === history.data?.voucher_id) &&
          <Link to={`/vouchers/${history.data.voucher_id}`} className="text-primary hover:underline">View Debit Note</Link>}
      </div>}
      {mode && <Dialog open onOpenChange={(open) => { if (!open && !busy) setMode(null) }}>
        <DialogContent className={mode === 'letter' ? 'max-w-2xl' : 'max-w-md'}>
          <DialogHeader><DialogTitle>{TITLES[mode]}</DialogTitle>
            {mode === 'reopen' && <DialogDescription>Reopening returns the claim to Needs you and cancels its Debit Note if one was booked.</DialogDescription>}
          </DialogHeader>
          {mode === 'letter' ? (
            !letter ? <SectionLoader label="Preparing supplier letter" /> : <>
              {history.data && !history.data.has_email && <p className="text-sm text-muted-foreground">The supplier has no email address. Print this letter or add the address to the supplier ledger.</p>}
              <Textarea className="max-h-[55vh] min-h-60" aria-label="Supplier letter" value={letterText}
                readOnly={!isOwner} onChange={(e) => setLetterText(e.target.value)} maxLength={12000} />
            </>
          ) : <div className="space-y-3">
            {mode === 'defer' && <label className="block space-y-1.5 text-sm"><span>Follow-up date</span><Input type="date" value={day} onChange={(e) => setDay(e.target.value)} /></label>}
            <label className="block space-y-1.5 text-sm"><span>{mode === 'reopen' ? 'Reason' : mode === 'reply' ? 'Supplier reply' : 'Follow-up note'}</span>
              <Textarea value={note} onChange={(e) => setNote(e.target.value)} maxLength={mode === 'reply' ? 3000 : 500} />
            </label>
          </div>}
          <DialogFooter>
            {mode === 'letter' ? <>
              <Button variant="outline" disabled={busy || !letterText.trim()} onClick={print}>Print</Button>
              <Button variant="outline" disabled={busy || !letterText.trim()} onClick={downloadLetter}>Download</Button>
              {isOwner && <>
                <Button variant="outline" disabled={busy || !letterText.trim() || letter?.text === letterText.trim()} onClick={() => run(async () => { await persistLetter() }, 'Letter saved', false)}>Save draft</Button>
                <Button disabled={busy || !letterText.trim() || !!alreadyQueued} onClick={send}><BusyLabel busy={busy}>{alreadyQueued ? 'Already queued' : 'Approve and send'}</BusyLabel></Button>
              </>}
            </> : <>
              <Button variant="outline" disabled={busy} onClick={() => setMode(null)}>Cancel</Button>
              <Button disabled={busy || !note.trim() || (mode === 'defer' && !day)} onClick={submit}><BusyLabel busy={busy}>{mode === 'reopen' ? 'Reopen claim' : 'Save'}</BusyLabel></Button>
            </>}
          </DialogFooter>
        </DialogContent>
      </Dialog>}
    </div>
  )
}
