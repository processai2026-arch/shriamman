import { cn } from '@/lib/utils'

export type Activity = 'thinking' | 'reading' | 'checking' | 'calculating' | 'listening' | 'writing' | 'waiting' | 'routing'

const LABEL: Record<Activity, string> = {
  thinking: 'Thinking',
  reading: 'Reading documents',
  checking: 'Cross-checking',
  calculating: 'Calculating',
  listening: 'Listening',
  writing: 'Writing',
  waiting: 'Waiting for your approval',
  routing: 'Trying another model',
}

function Mark({ kind }: { kind: Activity }) {
  switch (kind) {
    case 'thinking': return <span className="ai-think">{Array.from({ length: 6 }, (_, i) => <i key={i} />)}</span>
    case 'reading': return <span className="ai-read" />
    case 'checking': return <span className="ai-check absolute inset-0"><svg viewBox="0 0 18 18"><circle cx="9" cy="9" r="7" /><path d="M5.6 9.3l2.3 2.2 4.4-4.6" /></svg></span>
    case 'calculating': return <span className="ai-calc"><i /><i /><i /><i /></span>
    case 'listening': return <span className="ai-listen"><i /><i /><i /><i /><i /></span>
    case 'writing': return <span className="ai-write" />
    case 'waiting': return <span className="ai-wait" />
    case 'routing': return <span className="ai-route"><i /><i /></span>
  }
}

/** A small animated mark plus a shimmering label saying what Kynetropo Agent is doing right now. */
export function ActivityLoader({ kind, label, className }: { kind: Activity; label?: string; className?: string }) {
  return (
    <span className={cn('ai-act', className)} role="status" aria-live="polite">
      <span className="ai-act-mark" aria-hidden="true"><Mark kind={kind} /></span>
      <span className="ai-shimmer">{label ?? LABEL[kind]}…</span>
    </span>
  )
}

/** Picks the likely sequence of activities for a message, so the loader changes as the work goes on. */
export function activityPlan(text: string, hasFiles: boolean): Activity[] {
  const t = text.toLowerCase()
  const plan: Activity[] = ['thinking']
  if (hasFiles) plan.push('reading', 'checking')
  else if (/\b[a-z]{2}\s?\d{1,2}\s?[a-z]{0,3}\s?\d{3,4}\b/i.test(text) || /lorry|vandh|arrived|check/.test(t)) plan.push('checking')
  if (/balance|clearance|payable|tds|amount|cost|kanakku|evlo|total|₹|rate/.test(t)) plan.push('calculating')
  if (/draft|purchase|order|deal|ton|ready|book/.test(t)) plan.push('writing')
  else plan.push('writing')
  return plan
}
