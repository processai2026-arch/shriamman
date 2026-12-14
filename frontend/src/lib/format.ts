/** Indian grouping: 1,04,00,000. */
export function inr(v: number | string | null | undefined, decimals = 0): string {
  if (v === null || v === undefined || v === '') return '-'
  const n = Number(v)
  if (!isFinite(n)) return '-'
  return '₹' + n.toLocaleString('en-IN', { minimumFractionDigits: decimals, maximumFractionDigits: decimals })
}
export function num(v: number | string | null | undefined, decimals = 0): string {
  if (v === null || v === undefined || v === '') return '-'
  const n = Number(v)
  return isFinite(n) ? n.toLocaleString('en-IN', { minimumFractionDigits: decimals, maximumFractionDigits: decimals }) : '-'
}
export const kg = (v: number | string | null | undefined) => (v === null || v === undefined || v === '' ? '-' : `${num(v)} kg`)
export const tonnes = (v: number | string | null | undefined) => (v === null || v === undefined || v === '' ? '-' : `${num(Number(v) / 1000, 2)} t`)
export function date(v: string | null | undefined): string {
  if (!v) return '-'
  const d = new Date(v.length === 10 ? v + 'T00:00:00' : v)
  return isNaN(d.getTime()) ? v : d.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' })
}
export function dateTime(v: string | null | undefined): string {
  if (!v) return '-'
  const d = new Date(v)
  return isNaN(d.getTime()) ? v : d.toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: 'numeric', minute: '2-digit' })
}
export function ago(v: string | null | undefined): string {
  if (!v) return ''
  const s = (Date.now() - new Date(v).getTime()) / 1000
  if (s < 60) return 'just now'
  if (s < 3600) return `${Math.floor(s / 60)} min ago`
  if (s < 86400) return `${Math.floor(s / 3600)} h ago`
  return `${Math.floor(s / 86400)} d ago`
}
export const words = (s: string | null | undefined) => (s ?? '').replace(/_/g, ' ')
/** A ledger balance: + is Dr, − is Cr (Tally style). */
export const drCr = (v: number | string | null | undefined) => {
  const n = Number(v ?? 0)
  return n === 0 ? '₹0' : `${inr(Math.abs(n), 2)} ${n < 0 ? 'Cr' : 'Dr'}`
}

/** Plain names for the things that wait for the owner. */
export const ISSUE: Record<string, string> = {
  weight_shortage: 'Weight shortage', rate_difference: 'Rate difference', gps_missing: 'GPS photo', yield: 'Milling yield',
  inactive_deal: 'Quiet deal', quality: 'Quality', bag_count: 'Bag count', document_missing: 'Document missing', duplicate: 'Duplicate',
  processing_wait_due: 'Milling wait due', milling_ready: '48h milling ready',
}
export const issue = (k: string) => ISSUE[k] ?? words(k)

/** Rupees in words, Indian style: "Rupees Four Lakh Ninety Thousand Ninety Eight Only". */
export function inWords(amount: number): string {
  const a = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen']
  const b = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety']
  const two = (n: number) => (n < 20 ? a[n] : `${b[Math.floor(n / 10)]}${n % 10 ? ' ' + a[n % 10] : ''}`)
  const three = (n: number) => (n >= 100 ? `${a[Math.floor(n / 100)]} Hundred${n % 100 ? ' ' + two(n % 100) : ''}` : two(n))
  const n = Math.floor(Math.abs(amount))
  const paise = Math.round((Math.abs(amount) - n) * 100)
  if (n === 0 && paise === 0) return 'Rupees Zero Only'
  const parts: string[] = []
  const crore = Math.floor(n / 10000000), lakh = Math.floor((n / 100000) % 100), thousand = Math.floor((n / 1000) % 100), rest = n % 1000
  if (crore) parts.push(`${crore >= 100 ? three(crore) : two(crore)} Crore`)
  if (lakh) parts.push(`${two(lakh)} Lakh`)
  if (thousand) parts.push(`${two(thousand)} Thousand`)
  if (rest) parts.push(three(rest))
  return `Rupees ${parts.join(' ')}${paise ? ` and ${two(paise)} Paise` : ''} Only`
}

// ── From the Diamond Fencing kit (shared components use these) ──
export type DateInput = string | Date | null | undefined

export const DASH = '—'

export function parseDate(value: DateInput): Date | null {
  if (!value) return null
  const d = value instanceof Date ? value : new Date(value)
  return Number.isNaN(d.getTime()) ? null : d
}

/** 30-09-2026 */
export function formatDate(value: DateInput): string {
  const d = parseDate(value)
  if (!d) return DASH
  return d.toLocaleDateString('en-IN', { day: '2-digit', month: '2-digit', year: 'numeric' }).replace(/\//g, '-')
}

/** 30-09-2026, 02:15 pm */
export function formatDateTime(value: DateInput): string {
  const d = parseDate(value)
  if (!d) return DASH
  return d
    .toLocaleString('en-IN', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: true })
    .replace(/\//g, '-')
}

/**
 * A time the Indian way, 12-hour with am/pm: "14:05", "14:05:00" or "2026-10-18 14:05:00" → "2:05 pm".
 * The server's times are already Indian time; a timestamp with a zone is shown in Indian time.
 */
export function formatTime(value: DateInput): string {
  if (!value) return DASH
  if (typeof value === 'string' && !/(z|[+-]\d{2}:?\d{2})$/i.test(value)) {
    const m = value.match(/^(?:\d{4}-\d{2}-\d{2}[ T])?(\d{1,2}):(\d{2})/)
    if (m) { const h = Number(m[1]); return `${h % 12 || 12}:${m[2]} ${h < 12 ? 'am' : 'pm'}` }
  }
  const d = parseDate(value)
  if (!d) return DASH
  return d.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit', hour12: true, timeZone: 'Asia/Kolkata' })
}

/** A plain date shows as a date; a timestamp keeps its time. */
export function formatWhen(value: DateInput): string {
  if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)) return formatDate(value)
  return formatDateTime(value)
}

export function dash(value: string | number | null | undefined): string {
  return value === null || value === undefined || value === '' ? DASH : String(value)
}

/** `sale_order_created` → "Sale Order Created" */
export function humanise(value: string | null | undefined): string {
  if (!value) return DASH
  return value
    .replace(/[_-]+/g, ' ')
    .trim()
    .replace(/\b\w/g, (c) => c.toUpperCase())
}

/** Today as the yyyy-mm-dd a date input gives, in local time. */
export function todayIso(): string {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}
