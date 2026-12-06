import type { ReactNode } from 'react'
import type { LucideIcon } from 'lucide-react'
import { cn } from '@/lib/utils'
import { FilterSelect } from '@/components/shared/FilterSelect'
import { SearchInput } from '@/components/shared/SearchInput'

interface FilterOption {
  key: string
  placeholder: string
  value: string
  onChange: (value: string) => void
  options: { value: string; label: string }[]
  icon?: LucideIcon
  width?: string
}

interface FilterBarProps {
  children?: ReactNode
  className?: string
  /** The search box. Omit both to render only the children. */
  search?: string
  onSearch?: (value: string) => void
  searchPlaceholder?: string
  /** Dropdown filters placed before the search box. */
  filters?: FilterOption[]
}

/**
 * The strip of controls at the head of a list card: dropdown filters, the
 * search box, then anything the page adds. Inside `RecordListPage` the controls
 * are sized and typed by `record-list.css`.
 */
export function FilterBar({ children, className, search, onSearch, searchPlaceholder, filters }: FilterBarProps) {
  return (
    <div data-list-filters="" className={cn('flex flex-wrap items-center gap-3', className)}>
      {filters?.map((f) => (
        <FilterSelect
          key={f.key}
          icon={f.icon}
          allLabel={f.placeholder}
          value={f.value}
          onChange={f.onChange}
          options={f.options}
          className={f.width}
        />
      ))}
      {search !== undefined && onSearch && (
        <SearchInput
          placeholder={searchPlaceholder ?? 'Search…'}
          value={search}
          onChange={(e) => onSearch(e.target.value)}
          containerClassName="w-full sm:w-auto sm:min-w-[15rem] sm:flex-1"
        />
      )}
      {children}
    </div>
  )
}

export default FilterBar
