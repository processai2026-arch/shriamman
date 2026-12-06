import type { ReactNode } from 'react'
import { cn } from '@/lib/utils'

export interface TotalRow {
  label: ReactNode
  value: ReactNode
  /** The figure that matters (the grand total): bold, with a rule above it. */
  strong?: boolean
  /** A shaded row, for what is still owed. */
  highlight?: boolean
  tone?: 'success' | 'destructive' | 'primary'
  hidden?: boolean
}

const TONE = { success: 'text-success', destructive: 'text-destructive', primary: 'text-primary' }

/** A table's totals as one box in the bottom-right corner under it, like a printed bill. */
export function TotalsBox({ rows }: { rows: TotalRow[] }) {
  const shown = rows.filter(r => !r.hidden)
  return (
    <div data-totals="" className="flex justify-end border-t p-4">
      <dl className="w-full max-w-xs space-y-1.5 text-sm">
        {shown.map((r, i) => (
          <div
            key={i}
            className={cn(
              'flex justify-between gap-6',
              r.strong && 'font-semibold',
              r.highlight ? 'rounded-md bg-muted/50 px-2 py-1.5' : r.strong && i > 0 && 'border-t pt-1.5',
            )}
          >
            <dt className={r.strong || r.highlight ? undefined : 'text-muted-foreground'}>{r.label}</dt>
            <dd className={cn('tabular-nums', r.tone && TONE[r.tone])}>{r.value}</dd>
          </div>
        ))}
      </dl>
    </div>
  )
}
