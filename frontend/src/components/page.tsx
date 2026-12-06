import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { ChevronLeft, Sparkles } from 'lucide-react'
import { cn } from '@/lib/utils'
import { PageLoader } from '@/components/ui/loader'
import { EmptyState } from '@/components/ui/empty-state'
import { askAI } from '@/components/layout/AppShell'

export function Page({ children, className }: { children: ReactNode; className?: string }) {
  return <div className={cn('mx-auto w-full max-w-7xl space-y-5 p-4 sm:p-6', className)}>{children}</div>
}

export function PageHeader({ title, sub, back, actions, ask }: { title: ReactNode; sub?: ReactNode; back?: string; actions?: ReactNode; ask?: string }) {
  return (
    <div className="flex flex-wrap items-end justify-between gap-3">
      <div className="min-w-0">
        {back && <Link to={back} className="mb-1 inline-flex items-center gap-0.5 text-xs text-muted-foreground hover:text-foreground"><ChevronLeft className="h-3.5 w-3.5" />Back</Link>}
        <h1 className="truncate text-xl font-semibold tracking-tight">{title}</h1>
        {sub && <p className="mt-0.5 text-sm text-muted-foreground">{sub}</p>}
      </div>
      <div className="flex flex-wrap items-center gap-2">
        {ask && <button onClick={() => askAI(ask)} className="inline-flex h-9 items-center gap-1.5 rounded-md border bg-background px-3 text-sm hover:bg-secondary"><Sparkles className="h-4 w-4 text-primary" />Ask AI</button>}
        {actions}
      </div>
    </div>
  )
}

export function Stat({ label, value, hint, tone }: { label: string; value: ReactNode; hint?: ReactNode; tone?: 'warn' | 'bad' | 'good' }) {
  return (
    <div className="rounded-xl border bg-card p-4 shadow-sm">
      <div className="text-xs font-medium text-muted-foreground">{label}</div>
      <div className={cn('mt-1 text-2xl font-semibold tabular-nums tracking-tight', tone === 'warn' && 'text-warning', tone === 'bad' && 'text-destructive', tone === 'good' && 'text-success')}>{value}</div>
      {hint && <div className="mt-0.5 truncate text-xs text-muted-foreground">{hint}</div>}
    </div>
  )
}

export function Section({ title, actions, children, className, flush }: { title?: ReactNode; actions?: ReactNode; children: ReactNode; className?: string; flush?: boolean }) {
  return (
    <section className={cn('overflow-hidden rounded-xl border bg-card shadow-sm', className)}>
      {(title || actions) && <div className="flex items-center justify-between gap-2 border-b px-4 py-3"><h2 className="text-sm font-semibold">{title}</h2><div className="flex items-center gap-2">{actions}</div></div>}
      <div className={flush ? '' : 'p-4'}>{children}</div>
    </section>
  )
}

const PILL: Record<string, string> = {
  open: 'bg-blue-100 text-blue-800', draft: 'bg-slate-100 text-slate-700', complete: 'bg-emerald-100 text-emerald-800', settled: 'bg-emerald-100 text-emerald-800',
  cancelled: 'bg-slate-100 text-slate-500 line-through', arriving: 'bg-slate-100 text-slate-700', reading: 'bg-sky-100 text-sky-800', needs_you: 'bg-amber-100 text-amber-800',
  accepted: 'bg-emerald-100 text-emerald-800', posted: 'bg-emerald-100 text-emerald-800', rejected: 'bg-red-100 text-red-700', read: 'bg-emerald-100 text-emerald-800',
  queued: 'bg-slate-100 text-slate-700', failed: 'bg-red-100 text-red-700', running: 'bg-sky-100 text-sky-800', done: 'bg-emerald-100 text-emerald-800',
  active: 'bg-emerald-100 text-emerald-800', yes: 'bg-emerald-100 text-emerald-800', no: 'bg-slate-100 text-slate-700', alter: 'bg-violet-100 text-violet-800',
  match: 'bg-emerald-100 text-emerald-800', mismatch: 'bg-red-100 text-red-700', warn: 'bg-amber-100 text-amber-800', missing: 'bg-slate-100 text-slate-600',
  matched: 'bg-emerald-100 text-emerald-800', suggested: 'bg-sky-100 text-sky-800', unmatched: 'bg-amber-100 text-amber-800', ignored: 'bg-slate-100 text-slate-500',
  pending: 'bg-slate-100 text-slate-600', ok: 'bg-emerald-100 text-emerald-800', issue: 'bg-red-100 text-red-700',
}
export function Pill({ s, label }: { s: string; label?: string }) {
  return <span className={cn('inline-flex items-center whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium capitalize', PILL[s] ?? 'bg-muted text-muted-foreground')}>{label ?? s.replace(/_/g, ' ')}</span>
}

export function Table({ head, children, empty }: { head: ReactNode[]; children: ReactNode; empty?: boolean }) {
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead><tr className="border-b bg-muted/40 text-left text-xs text-muted-foreground">{head.map((h, i) => <th key={i} className="whitespace-nowrap px-4 py-2.5 font-medium">{h}</th>)}</tr></thead>
        <tbody className="divide-y">{children}</tbody>
      </table>
      {empty && <EmptyState size="sm" offerCreate={false} />}
    </div>
  )
}
export const td = 'px-4 py-2.5'
export const tdNum = 'px-4 py-2.5 text-right tabular-nums whitespace-nowrap'

/** Load state for a whole page: loader, error, or the page. */
export function Loadable({ loading, error, children }: { loading: boolean; error: string | null; children: () => ReactNode }) {
  if (error) return <Page><div className="rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm text-destructive">{error}</div></Page>
  if (loading) return <PageLoader />
  return <>{children()}</>
}
