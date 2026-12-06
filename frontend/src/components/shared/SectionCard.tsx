import { isValidElement, type ReactNode } from 'react'
import type { LucideIcon } from 'lucide-react'
import { cn } from '@/lib/utils'

interface SectionCardProps {
  title?: ReactNode
  subtitle?: string
  /** A tinted icon chip before the title: an icon component, or a ready element. */
  icon?: LucideIcon | ReactNode
  headerAction?: ReactNode
  /** Older pages pass the header control as `actions`. */
  actions?: ReactNode
  children: ReactNode
  className?: string
  bodyPadding?: string
}

export function SectionCard({
  title,
  subtitle,
  icon,
  headerAction,
  actions,
  children,
  className,
  bodyPadding = 'p-4',
}: SectionCardProps) {
  const rightAction = headerAction ?? actions
  const hasHeader = title || subtitle || rightAction
  const iconNode = !icon ? null : isValidElement(icon) ? icon : (() => {
    const Icon = icon as LucideIcon
    return <Icon className="h-4 w-4" />
  })()

  return (
    // The data-* hooks are what `record-detail.css` / `record-form.css` restyle
    // a panel through. They say what each element IS, so the skin survives this
    // component being rewritten; matching on its Tailwind classes would not.
    <div data-panel="" className={cn('bg-card rounded-xl border shadow-sm', className)}>
      {hasHeader && (
        <div data-panel-head="" className="p-4 border-b flex items-center justify-between gap-3">
          <div className="min-w-0 flex items-center gap-2.5">
            {iconNode && (
              <span data-panel-icon="" className="grid h-7 w-7 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary" aria-hidden="true">
                {iconNode}
              </span>
            )}
            <div className="min-w-0">
              {title && (
                <h2 className="text-base font-semibold text-card-foreground truncate">
                  {title}
                </h2>
              )}
              {subtitle && (
                <p className="text-xs text-muted-foreground mt-0.5">{subtitle}</p>
              )}
            </div>
          </div>
          {rightAction && <div className="shrink-0">{rightAction}</div>}
        </div>
      )}
      {/* A caller that clears bodyPadding is saying its content brings its own
          — a table, a list of rows. The skin has to be told, or it puts the
          padding back and the table sits inside a second frame. */}
      <div data-panel-body="" data-panel-flush={bodyPadding ? undefined : ''} className={bodyPadding}>
        {children}
      </div>
    </div>
  )
}

export default SectionCard
