import { useEffect, useRef, useState, type ReactNode } from 'react'
import { Plus, X } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { cn } from '@/lib/utils'

/**
 * What a list or panel shows when it has nothing: a page with a magnifier on a soft blob in the
 * theme's colours (the magnifier drifts as if searching; still under reduced motion), a line of
 * text and, when it helps, a button.
 *
 * - kind "empty": nothing recorded yet. Inside a list page it offers that page's own create
 *   button ("+ New challan", "Add employee"…) — found in the page header, so it follows the
 *   user's rights.
 * - kind "no-match": a search or filter left nothing; the magnifier shows a cross and
 *   `onClear` gives a "Clear filters" button.
 */
export function EmptyIllustration({ kind = 'empty', className }: { kind?: 'empty' | 'no-match'; className?: string }) {
  return (
    <svg viewBox="0 0 200 160" className={cn('df-empty-art text-primary', className)} aria-hidden="true">
      <path className="df-empty-blob" fill="currentColor" fillOpacity="0.26"
        d="M60 28c20-14 52-12 70 2 14 11 12 26 28 38 17 13 22 38 6 54-17 17-46 14-72 17-27 3-56-1-68-23-11-21-2-41 4-57 6-15 15-23 32-31z" />
      {/* the page, with its rolled ends */}
      <path fill="hsl(var(--muted))" d="M122 24h12a7 7 0 0 1 0 14h-12z" />
      <rect x="62" y="24" width="68" height="104" rx="6" fill="hsl(var(--card))" stroke="hsl(var(--border))" strokeWidth="2" />
      <path fill="hsl(var(--muted))" stroke="hsl(var(--border))" strokeWidth="2" d="M50 120h74v8a10 10 0 0 1-10 10H60a10 10 0 0 1-10-10z" />
      <g stroke="currentColor" strokeWidth="3.5" strokeLinecap="round">
        <path d="M76 48h40" opacity="0.9" />
        <path d="M76 62h40" opacity="0.7" />
        <path d="M76 76h22" opacity="0.55" />
        <path d="M76 92h16" opacity="0.45" />
      </g>
      {/* the magnifier */}
      <g className="df-empty-glass">
        <path d="M120 82l15 15" stroke="currentColor" strokeWidth="7" strokeLinecap="round" />
        <circle cx="108" cy="70" r="17" fill="hsl(var(--card))" stroke="currentColor" strokeWidth="4" />
        <circle cx="108" cy="70" r="12" fill="currentColor" fillOpacity="0.08" />
        {kind === 'no-match'
          ? <path d="M102 64l12 12M114 64l-12 12" stroke="currentColor" strokeWidth="3.5" strokeLinecap="round" />
          : <path d="M100 65a9 9 0 0 1 7-5" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" opacity="0.6" />}
      </g>
    </svg>
  )
}

const CREATE_WORD = /^\s*(\+\s*)?(new|add|create|log|generate|give|record)\b/i

/** The create button of the page this sits in, if it has one: its label and a way to press it. */
function usePageCreate(enabled: boolean) {
  const ref = useRef<HTMLDivElement>(null)
  const [found, setFound] = useState<{ label: string; press: () => void } | null>(null)
  useEffect(() => {
    if (!enabled || !ref.current) { setFound(null); return }
    const look = () => {
      // The nearest page header above this list (an embedded list has its own).
      let el: HTMLElement | null = ref.current?.parentElement ?? null
      let actions: HTMLElement | null = null
      while (el && !actions) { actions = el.querySelector<HTMLElement>('[data-page-actions]'); el = el.parentElement }
      const btn = actions && [...actions.querySelectorAll<HTMLElement>('button:not(:disabled), a[href]')]
        .find(b => CREATE_WORD.test(b.textContent ?? ''))
      setFound(btn ? { label: (btn.textContent ?? '').replace(/^\s*\+\s*/, '').trim(), press: () => btn.click() } : null)
    }
    look()
    // The header's buttons can arrive a moment later (rights, lookups).
    const t = window.setTimeout(look, 700)
    return () => window.clearTimeout(t)
  }, [enabled])
  return { ref, found }
}

export function EmptyState({
  kind = 'empty', title, hint, action, onClear, size = 'md', offerCreate = true, className,
}: {
  kind?: 'empty' | 'no-match'
  title?: ReactNode
  hint?: ReactNode
  /** Your own button; otherwise the page's create button is offered (kind "empty"). */
  action?: ReactNode
  /** kind "no-match": shows "Clear filters". */
  onClear?: () => void
  /** sm for a panel or a table inside a record page. */
  size?: 'sm' | 'md'
  offerCreate?: boolean
  className?: string
}) {
  const { ref, found } = usePageCreate(kind === 'empty' && !action && offerCreate && size === 'md')
  const text = title ?? (kind === 'no-match' ? 'No matching records' : 'No records found')
  return (
    <div ref={ref} role="status" className={cn('flex flex-col items-center justify-center text-center', size === 'md' ? 'gap-3 px-6 py-10' : 'gap-1.5 px-4 py-5', className)}>
      <EmptyIllustration kind={kind} className={size === 'md' ? 'h-36 w-44' : 'h-16 w-20'} />
      <p className={cn('font-medium text-foreground', size === 'md' ? 'text-base' : 'text-sm')}>{text}</p>
      {hint && <p className="max-w-sm text-sm text-muted-foreground">{hint}</p>}
      {kind === 'no-match' && onClear && (
        <Button variant="outline" size="sm" className="mt-1" onClick={onClear}><X className="h-4 w-4" /> Clear filters</Button>
      )}
      {action ?? (found && (
        <Button className="mt-1" onClick={found.press}><Plus className="h-4 w-4" /> {found.label}</Button>
      ))}
    </div>
  )
}

/** A table body with nothing in it: one row across every column holding the empty state. */
export function EmptyRow({ colSpan, ...props }: { colSpan: number } & Parameters<typeof EmptyState>[0]) {
  return (
    <tr className="hover:bg-transparent">
      <td colSpan={colSpan} className="p-0"><EmptyState {...props} /></td>
    </tr>
  )
}

export default EmptyState
