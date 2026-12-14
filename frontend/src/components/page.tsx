import type { ReactNode } from 'react'
import { Sparkles } from 'lucide-react'
import { cn } from '@/lib/utils'
import { Button } from '@/components/ui/button'
import { PageLoader } from '@/components/ui/loader'
import { EmptyState } from '@/components/ui/empty-state'
import { ScrollableX } from '@/components/ui/scrollable-x'
import { askAI } from '@/lib/askAI'
import { PageHeader as DfPageHeader } from '@/components/shared/PageHeader'
import { Panel } from '@/components/shared/Panel'
import { StatCard } from '@/components/shared/StatCard'
import { StatusBadge, STATUS_STYLES } from '@/components/shared/StatusBadge'
import { BackButton } from '@/components/shared/BackButton'
import '@/styles/record-list.css'

/*
 * The page kit every Amman screen is written against. It is the Diamond Fencing kit underneath
 * (PageHeader, Panel, StatCard, StatusBadge, the record-list skin), so the mill's screens share
 * its sizes, spacing, boxes and colours without each page being rewritten.
 */

export function Page({ children, className }: { children: ReactNode; className?: string }) {
  return <div className={cn('record-list space-y-6', className)}>{children}</div>
}

export function PageHeader({ title, sub, back, actions, ask }: { title: ReactNode; sub?: ReactNode; back?: string; actions?: ReactNode; ask?: string }) {
  const right = (ask || actions) ? (
    <>
      {ask && <Button variant="outline" onClick={() => askAI(ask)}><Sparkles className="h-4 w-4 text-primary" />Ask AI</Button>}
      {actions}
    </>
  ) : undefined
  return (
    <div className="space-y-1">
      {back && <BackButton fallback={back} />}
      <DfPageHeader title={title} subtitle={sub} actions={right} />
    </div>
  )
}

const ACCENT = { warn: 'amber', bad: 'rose', good: 'emerald' } as const

export function Stat({ label, value, hint, tone, icon }: { label: string; value: ReactNode; hint?: ReactNode; tone?: 'warn' | 'bad' | 'good'; icon?: any }) {
  if (typeof value === 'string' || typeof value === 'number' || value == null) {
    return <StatCard title={label} value={value ?? undefined} subtitle={typeof hint === 'string' ? hint : undefined} icon={icon} accent={tone ? ACCENT[tone] : 'sky'} subtitleColor="muted" />
  }
  return (
    <div data-stat-card="" className="rounded-xl border bg-card p-5 shadow-sm">
      <p data-stat-label="" className="truncate text-sm text-muted-foreground">{label}</p>
      <div className="mt-1 text-2xl font-bold tabular-nums">{value}</div>
      <p className="mt-1 truncate text-xs text-muted-foreground">{hint ?? ' '}</p>
    </div>
  )
}

export function Section({ title, actions, children, className, flush }: { title?: ReactNode; actions?: ReactNode; children: ReactNode; className?: string; flush?: boolean }) {
  return <Panel title={title} actions={actions} flush={flush} className={className}>{children}</Panel>
}

/* The mill's own statuses, coloured the Diamond Fencing way (tag colour = what it means). */
const GOOD = 'bg-emerald-50 text-emerald-700 border-emerald-200'
const INFO = 'bg-sky-50 text-sky-600 border-sky-200'
const WARN = 'bg-amber-50 text-amber-600 border-amber-200'
const BAD = 'bg-red-50 text-red-600 border-red-200'
const GREY = 'bg-gray-100 text-gray-500 border-gray-200'
const MILL_STYLES: Record<string, string> = {
  ...STATUS_STYLES,
  complete: GOOD, settled: GOOD, accepted: GOOD, read: GOOD, done: GOOD, yes: GOOD, match: GOOD, matched: GOOD, ok: GOOD, verified: GOOD, approved: GOOD,
  arriving: GREY, queued: GREY, no: GREY, missing: GREY, ignored: GREY, pending: GREY,
  reading: INFO, suggested: INFO, waived: INFO,
  needs_you: WARN, warn: WARN, unmatched: WARN, review: WARN,
  failed: BAD, mismatch: BAD, issue: BAD, issues_found: BAD, watchlisted: BAD,
  alter: 'bg-violet-50 text-violet-600 border-violet-200',
}
export function Pill({ s, label }: { s: string; label?: string }) {
  return <StatusBadge value={s} label={label} styleMap={MILL_STYLES} />
}

export function Table({ head, children, empty }: { head: ReactNode[]; children: ReactNode; empty?: boolean }) {
  return (
    <div className="relative">
      <ScrollableX>
        <table className="w-full text-sm">
          <thead><tr className="border-b bg-muted/50 text-left">{head.map((h, i) => <th key={i} className="whitespace-nowrap px-4 py-3 text-xs font-medium uppercase tracking-wider text-muted-foreground">{h}</th>)}</tr></thead>
          <tbody>{children}</tbody>
        </table>
      </ScrollableX>
      {empty && <EmptyState size="sm" offerCreate={false} />}
    </div>
  )
}
export const td = 'px-4 py-3 border-b'
export const tdNum = 'px-4 py-3 border-b text-right tabular-nums whitespace-nowrap'

export function ErrorBox({ children }: { children: ReactNode }) {
  return <div className="rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm text-destructive">{children}</div>
}

/** The Diamond Fencing dropdown (searchable once there are more than six choices). */
export { NativeSelect as Choice } from '@/components/shared/Field'
export { Field } from '@/components/shared/Field'

/** From – to date pair, sized like the list filters. */
export function DateRange({ from, to, onChange }: { from: string; to: string; onChange: (from: string, to: string) => void }) {
  const box = 'h-10 rounded-lg border border-input bg-card px-3 text-sm'
  return (
    <div className="flex items-center gap-2 text-sm">
      <input type="date" aria-label="From date" className={box} value={from} onChange={(e) => onChange(e.target.value, to)} />
      <span className="text-muted-foreground">to</span>
      <input type="date" aria-label="To date" className={box} value={to} onChange={(e) => onChange(from, e.target.value)} />
    </div>
  )
}

/** Load state for a whole page: loader, error, or the page. */
export function Loadable({ loading, error, children }: { loading: boolean; error: string | null; children: () => ReactNode }) {
  if (error) return <Page><div className="rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm text-destructive">{error}</div></Page>
  if (loading) return <PageLoader />
  return <>{children()}</>
}
