import { ListFilter, type LucideIcon } from 'lucide-react'

import { cn } from '@/lib/utils'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/shared/SearchSelect'

/**
 * One filter on a list page: an icon, the current choice, and a chevron.
 *
 * The icon is what makes a row of these readable. Five dropdowns that all say
 * "All …" are five identical grey pills until each one carries the mark of what
 * it filters, and then the row can be scanned rather than read.
 *
 * `all` is the value meaning "no filter". It is a real option rather than an
 * empty string because the trigger has to be able to say "All branches" when
 * nothing is chosen, and because clearing a filter should be one click in the
 * same list rather than a separate × somewhere else.
 */
export interface FilterSelectOption {
  value: string
  label: string
}

export interface FilterSelectProps {
  icon?: LucideIcon
  value: string | undefined
  onChange?: (value: string) => void
  /** Older pages pass the handler as `onValueChange`. */
  onValueChange?: (value: string) => void
  /** What the "no filter" choice reads as — "All branches", "All statuses". */
  allLabel?: string
  /** Older pages name the "no filter" choice `placeholder`. */
  placeholder?: string
  options: FilterSelectOption[]
  className?: string
  /** Older pages pass a width class. */
  width?: string
  ariaLabel?: string
}

export function FilterSelect({
  icon: Icon = ListFilter,
  value,
  onChange,
  onValueChange,
  allLabel,
  placeholder,
  options,
  className,
  width,
  ariaLabel,
}: FilterSelectProps) {
  const all = allLabel ?? placeholder ?? 'All'
  const handle = onChange ?? onValueChange
  return (
    <Select value={value || 'all'} onValueChange={(v) => handle?.(v)}>
      <SelectTrigger
        aria-label={ariaLabel ?? all}
        className={cn(
          'h-10 w-auto min-w-[9.5rem] gap-2 rounded-lg border-input bg-card px-3 text-sm font-normal',
          width,
          className,
        )}
      >
        <Icon className="h-4 w-4 shrink-0 text-muted-foreground" />
        <SelectValue placeholder={all} />
      </SelectTrigger>
      <SelectContent className="max-h-72" searchPlaceholder={`Search ${all.replace(/^All /, '')}…`}>
        <SelectItem value="all">{all}</SelectItem>
        {options.map((option) => (
          <SelectItem key={option.value} value={option.value}>
            {option.label}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  )
}

export default FilterSelect
