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
