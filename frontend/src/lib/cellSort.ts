import { isValidElement, type ReactNode } from 'react'

export type SortValue = string | number | boolean | null | undefined

/** The words a rendered cell shows, read from the element tree without rendering it. */
export function cellText(node: ReactNode, depth = 0): string {
  if (node === null || node === undefined || typeof node === 'boolean' || depth > 8) return ''
  if (typeof node === 'string' || typeof node === 'number') return String(node)
  if (Array.isArray(node)) return node.map(n => cellText(n, depth + 1)).filter(Boolean).join(' ')
  if (isValidElement(node)) {
    const p = node.props as Record<string, unknown>
    // The props shared cells put their text in (StackedCell, IconCell, StatusBadge, …), first one first.
    return ['primary', 'value', 'label', 'children', 'secondary', 'title', 'text']
      .map(k => (k in p ? cellText(p[k] as ReactNode, depth + 1) : ''))
      .filter(Boolean)
      .join(' ')
  }
  return ''
}

/** A value that sorts the way the cell reads: amounts and weights as numbers, dd-mm-yyyy as dates. */
export function sortableText(text: string): SortValue {
  const t = text.trim()
  if (!t || t === '—' || t === '-') return null
  const date = /^(\d{2})[-/](\d{2})[-/](\d{4})/.exec(t)
  if (date) return `${date[3]}${date[2]}${date[1]}${t.slice(10)}`
  const num = /^[₹\s+-]*([\d,]+(?:\.\d+)?)\s*(?:kg|t|%|pcs|nos|rolls?|units?|bags?)?\b/i.exec(t)
  if (num && /^[₹\s+-]*[\d,]+(?:\.\d+)?\s*[a-z%]*$/i.test(t)) {
    const n = Number(num[1].replace(/,/g, ''))
    return t.replace(/[₹\s]/g, '').startsWith('-') ? -n : n
  }
  return t.toLowerCase()
}

/** Newest first: the highest id, or the latest date where a row has no id. */
export function newestValue(row: unknown): SortValue {
  const r = row as Record<string, unknown>
  const id = Number(r?.id)
  if (r?.id !== undefined && r?.id !== null && r?.id !== '' && Number.isFinite(id)) return id
  return (r?.created_at ?? r?.date ?? null) as SortValue
}
