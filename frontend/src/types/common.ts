/**
 * List and paging types shared by the record-list components
 * (ListShell, PaginationBar, SortableHeader) and the list hooks.
 */

export type SortDir = 'asc' | 'desc'

export interface PaginationMeta {
  page: number
  per_page: number
  total: number
  total_pages: number
  sort: string
  dir: SortDir
}

/** `{ success, message, data }` — plus `pagination` on paged list endpoints. */
export interface ApiEnvelope<T> {
  success: boolean
  message?: string
  data: T
  pagination?: PaginationMeta
}

/** Rows-per-page choices on a list page. */
export const PAGE_SIZES = [25, 50, 75, 100, 200] as const
export const DEFAULT_PAGE_SIZE = 25

/** A card on a detail page pages in smaller steps than a list does. */
export const CARD_PAGE_SIZES = [5, 10, 25] as const
