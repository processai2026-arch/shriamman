import { createContext, useContext, type ReactNode } from 'react'
import { cn } from '@/lib/utils'
import { useRouteLoading } from '@/lib/routeLoading'

/**
 * A page shown as one tab of a bigger page (Finance → Money in → Receipts): the big page has the
 * title, so the tab's own header keeps only its line of explanation and its buttons.
 */
export const EmbeddedPage = createContext(false)

interface PageHeaderProps {
  title: ReactNode
  subtitle?: ReactNode
  action?: ReactNode
  /** Older pages pass the header controls as `actions`. */
  actions?: ReactNode
  /** A back control placed before the title. */
  backAction?: ReactNode
}

export function PageHeader({ title, subtitle, action, actions, backAction }: PageHeaderProps) {
  const right = action ?? actions
  const embedded = useContext(EmbeddedPage)
  // "0 bills · …" before the bills arrive reads as a fault: a line with numbers in it waits for them.
  const waiting = useRouteLoading() && typeof subtitle === 'string' && /\d/.test(subtitle)
  if (embedded) {
    if (!subtitle && !right) return null
    return (
      <div className="flex items-center justify-between flex-wrap gap-3">
        {subtitle ? <p className="text-sm text-muted-foreground">{subtitle}</p> : <span />}
        {right && <div data-page-actions="" className="flex shrink-0 flex-wrap items-center gap-2">{right}</div>}
      </div>
    )
  }
  return (
    <div className="flex items-center justify-between flex-wrap gap-3">
      <div className="flex min-w-0 items-center gap-3">
        {backAction && <div className="shrink-0">{backAction}</div>}
        <div className="min-w-0">
          <h1 className="text-2xl font-bold text-foreground">{title}</h1>
          {subtitle && (
            <p className={cn('text-sm text-muted-foreground mt-0.5 transition-opacity duration-300', waiting && 'opacity-0')}>{subtitle}</p>
          )}
        </div>
      </div>
      {right && <div data-page-actions="" className="flex shrink-0 flex-wrap items-center gap-2">{right}</div>}
    </div>
  )
}

export default PageHeader
