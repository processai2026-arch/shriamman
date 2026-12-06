import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { newestValue } from '@/lib/cellSort'
import { useLocation } from 'react-router-dom'
import type { ServerList } from '@/hooks/useServerList'
import { DEFAULT_PAGE_SIZE, PAGE_SIZES, type SortDir } from '@/types/common'

/**
 * A list page's state — search, filters, sort, page, page size — for an
 * endpoint that returns its whole table in one response.
 *
 * It answers with the same shape as `useServerList`, so `ListShell`,
 * `SortableHeader` and `PaginationBar` cannot tell the two apart: a list can
 * move to server paging later by swapping the hook, without its table changing.
 *
 *   const list = useClientList(customers, {
 *     loading,
 *     search: (c) => [c.name, c.phone, c.city],
 *     filters: { type: (c, v) => c.customer_type === v },
 *     sort: { name: (c) => c.name, outstanding: (c) => c.outstanding },
 *     defaultSort: 'name',
 *   })
 */

type Sortable = string | number | boolean | null | undefined

export interface ClientListOptions<T> {
  /** True while the page is fetching its rows. */
  loading?: boolean
  /** The values the search box looks through on each row. */
  search?: (row: T) => Sortable[]
  /** One predicate per filter key; called only when that filter holds a value. */
  filters?: Record<string, (row: T, value: string) => boolean>
  /** Value a filter takes on arrival, e.g. `{ status: 'active' }`. */
  defaultFilters?: Record<string, string>
  /** Filters shown as tabs: picking one is not "filtered" and Clear keeps it. */
  tabKeys?: string[]
  /** Sort keys, each naming the value to compare. */
  sort?: Record<string, (row: T) => Sortable>
  defaultSort?: string
  defaultDir?: SortDir
  /** Re-fetch the rows — called by `reload()` after a create or edit. */
  reload?: () => void
  /** The branch each row belongs to: across all branches the list shows and filters by it. */
  branch?: (row: T) => string | null | undefined
}

export interface ClientList<T> extends ServerList<T> {
  /** Every row matching the search and filters, before paging — for stat cards and tab counts. */
  filtered: T[]
  /** Rows matching the search and every filter EXCEPT the tab keys, so each tab can show its own count. */
  beforeTabs: T[]
}

const SIZE_KEY = 'df_page_size'

function storedSize(): number {
  try {
    const raw = Number(localStorage.getItem(SIZE_KEY))
    return (PAGE_SIZES as readonly number[]).includes(raw) ? raw : DEFAULT_PAGE_SIZE
  } catch {
    return DEFAULT_PAGE_SIZE
  }
}

/** The sort every list opens with: the newest record on top. */
export const NEWEST_FIRST = 'newest'

function compare(a: Sortable, b: Sortable): number {
  const emptyA = a === null || a === undefined || a === ''
  const emptyB = b === null || b === undefined || b === ''
  // Blanks sink to the end in either direction's ascending pass.
  if (emptyA || emptyB) return emptyA === emptyB ? 0 : emptyA ? 1 : -1
  if (typeof a === 'number' && typeof b === 'number') return a - b
  return String(a).localeCompare(String(b), 'en-IN', { numeric: true, sensitivity: 'base' })
}

export function useClientList<T>(all: T[], options: ClientListOptions<T> = {}): ClientList<T> {
  const {
    loading = false,
    search: searchOf,
    filters: ownPredicates = {},
    defaultFilters = {},
    tabKeys = [],
    sort: sorters = {},
    defaultSort = '',
    defaultDir = 'asc',
    reload,
    branch: branchOf,
  } = options
  // A row's branch is one more filter, unless the page filters by branch itself.
  const ownBranchFilter = 'branch' in ownPredicates
  const predicates: Record<string, (row: T, value: string) => boolean> = branchOf && !ownBranchFilter
    ? { ...ownPredicates, branch: (row, v) => (branchOf(row) ?? '') === v }
    : ownPredicates

  const location = useLocation()
  // `?q=` on arrival is how the header search hands a term to a list page.
  const [search, setSearchState] = useState(() => new URLSearchParams(location.search).get('q') ?? '')
  const [filters, setFilterState] = useState<Record<string, string>>(() => {
    const out: Record<string, string> = {}
    for (const key of Object.keys(predicates)) out[key] = defaultFilters[key] ?? ''
    return out
  })
  // Every list opens newest first; the page's own default is what its header click starts from.
  void defaultSort
  void defaultDir
  const [sort, setSort] = useState(NEWEST_FIRST)
  const [dir, setDir] = useState<SortDir>('desc')
  const columnSorters = useRef<Record<string, (row: T) => Sortable>>({})
  const [page, setPageState] = useState(1)
  const [perPage, setPerPageState] = useState(storedSize)
  const [everLoaded, setEverLoaded] = useState(!loading)

  useEffect(() => {
    if (!loading) setEverLoaded(true)
  }, [loading])

  const matches = useCallback(
    (row: T, skip: string[]) => {
      const q = search.trim().toLowerCase()
      if (q && searchOf) {
        const hit = searchOf(row).some((v) => v !== null && v !== undefined && String(v).toLowerCase().includes(q))
        if (!hit) return false
      }
      for (const [key, value] of Object.entries(filters)) {
        if (!value || value === 'all' || skip.includes(key)) continue
        const test = predicates[key]
        if (test && !test(row, value)) return false
      }
      return true
    },
    // The predicates and the search accessor are literals at every call site.
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [search, filters],
  )

  const beforeTabs = useMemo(() => all.filter((row) => matches(row, tabKeys)), [all, matches, tabKeys.join(',')]) // eslint-disable-line react-hooks/exhaustive-deps

  const filtered = useMemo(() => {
    const rows = all.filter((row) => matches(row, []))
    const by = sorters[sort] ?? columnSorters.current[sort] ?? (sort === NEWEST_FIRST ? newestValue : undefined)
    if (!by) return rows
    const sign = dir === 'desc' ? -1 : 1
    return [...rows].sort((a, b) => sign * compare(by(a), by(b)))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [all, matches, sort, dir])

  const total = filtered.length
  const totalPages = Math.max(1, Math.ceil(total / perPage))
  const safePage = Math.min(page, totalPages)

  // A narrower result set must not leave the pager on a page that no longer exists.
  useEffect(() => {
    if (page > totalPages) setPageState(totalPages)
  }, [page, totalPages])

  const rows = useMemo(() => {
    const start = (safePage - 1) * perPage
    return filtered.slice(start, start + perPage)
  }, [filtered, safePage, perPage])

  // Custom tables share the ERP dispatcher too; no table-specific key handlers.
  useEffect(() => { window.dispatchEvent(new Event('erp-keyboard-list-reset')) }, [search, filters, safePage, perPage, sort, dir])

  const isFiltered =
    !!search.trim() ||
    Object.entries(filters).some(
      ([key, value]) => !tabKeys.includes(key) && value && value !== 'all' && value !== (defaultFilters[key] ?? ''),
    )

  const branchOptions = useMemo(
    () => (branchOf ? Array.from(new Set(all.map((r) => branchOf(r) ?? '').filter(Boolean))).sort() : []),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [all],
  )

  return {
    branchOf,
    branchOptions,
    ownBranchFilter,
    rows,
    filtered,
    beforeTabs,
    pagination: { page: safePage, per_page: perPage, total, total_pages: totalPages, sort, dir },
    summary: null,
    loading,
    initialLoading: loading && !everLoaded,
    search,
    setSearch: (value) => {
      setSearchState(value)
      setPageState(1)
    },
    filters,
    setFilter: (key, value) => {
      setFilterState((prev) => ({ ...prev, [key]: value === 'all' ? '' : value }))
      setPageState(1)
    },
    setFilters: (patch) => {
      setFilterState((prev) => {
        const next = { ...prev }
        for (const [key, value] of Object.entries(patch)) next[key] = value === 'all' ? '' : value
        return next
      })
      setPageState(1)
    },
    sort,
    dir,
    columnSorters,
    toggleSort: (key) => {
      setDir(sort === key && dir === 'asc' ? 'desc' : 'asc')
      setSort(key)
      setPageState(1)
    },
    page: safePage,
    setPage: (p) => setPageState(Math.min(Math.max(1, p), totalPages)),
    perPage,
    setPerPage: (size) => {
      setPerPageState(size)
      setPageState(1)
      try {
        localStorage.setItem(SIZE_KEY, String(size))
      } catch {
        // Not remembering the size is a smaller failure than not setting it.
      }
    },
    reload: () => reload?.(),
    fetchAll: async () => filtered,
    isFiltered,
    clearFilters: () => {
      setSearchState('')
      setFilterState((prev) => {
        const next: Record<string, string> = {}
        for (const key of Object.keys(prev)) next[key] = tabKeys.includes(key) ? prev[key] : (defaultFilters[key] ?? '')
        return next
      })
      setPageState(1)
    },
  }
}

export default useClientList
