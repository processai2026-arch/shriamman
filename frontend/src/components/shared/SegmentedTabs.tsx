import { cn } from '@/lib/utils'

/**
 * The one segmented switch.
 *
 * The active tab takes the brand fill everywhere. That is the same signal the
 * sidebar gives its open item and the tab strip gives its open page, so "this
 * is the one you are looking at" means one thing across the whole app.
 *
 * Decorative, not semantic: a switch between two views is not good or bad.
 */
export interface SegmentedTab<T extends string = string> {
  /** The tab's value. Older pages name it `key`. */
  value?: T
  key?: T
  label: string
  /** Optional count shown after the label, e.g. a row total. */
  count?: number
}

export function SegmentedTabs<T extends string = string>({
  tabs,
  value,
  active,
  onChange,
  size = 'md',
  className,
}: {
  tabs: ReadonlyArray<SegmentedTab<T>>
  value?: T
  /** Older pages pass the current tab as `active`. */
  active?: T
  onChange: (value: T) => void
  /** `sm` for a switch sitting inside a card header. */
  size?: 'sm' | 'md'
  className?: string
}) {
  const current = value ?? active
  return (
    // A tinted trough behind the row, so the unselected tabs read as one
    // control rather than as loose buttons floating on the page.
    <div role="tablist" data-segmented="" className={cn('inline-flex w-fit items-center gap-1 rounded-lg bg-muted p-1', className)}>
      {tabs.map((tab) => {
        const id = (tab.value ?? tab.key) as T
        const isActive = id === current
        return (
          <button
            key={id}
            type="button"
            role="tab"
            aria-selected={isActive}
            onClick={() => onChange(id)}
            className={cn(
              'rounded-md font-medium transition-colors',
              size === 'sm' ? 'px-3 py-1 text-xs' : 'px-4 py-1.5 text-sm',
              isActive
                ? 'bg-primary text-primary-foreground shadow-sm'
                : 'text-muted-foreground hover:bg-card/70 hover:text-foreground',
            )}
          >
            {tab.label}
            {tab.count !== undefined && (
              <span className={cn('ml-1.5 tabular-nums', isActive ? 'text-primary-foreground/75' : 'text-muted-foreground/70')}>
                {tab.count}
              </span>
            )}
          </button>
        )
      })}
    </div>
  )
}

export default SegmentedTabs
