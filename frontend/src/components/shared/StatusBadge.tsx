import { Badge } from '@/components/ui/badge'
import { cn } from '@/lib/utils'
import { statusLabel } from '@/lib/status'

/**
 * The status pill: one colour per value, from this map only.
 *
 *   <StatusBadge value={order.status} />          // "Sale Done"
 *   <StatusBadge value={invoice.payment_status} /> // "Partly Paid"
 *
 * Labels come from `lib/status.ts`. A value missing from the map falls back to
 * muted — add it here rather than inventing a colour at the call site.
 */
export const STATUS_STYLES: Record<string, string> = {
  // ── Order pipeline ──
  quotation_sent:      'bg-blue-50 text-blue-700 border-blue-200',
  sale_order_created:  'bg-indigo-50 text-indigo-700 border-indigo-200',
  production_done:     'bg-cyan-50 text-cyan-600 border-cyan-200',
  sale_done:           'bg-emerald-100 text-emerald-800 border-emerald-300',
  site_visit_done:     'bg-violet-50 text-violet-600 border-violet-200',
  payment_pending:     'bg-amber-50 text-amber-600 border-amber-200',
  converted_to_so:     'bg-emerald-50 text-emerald-700 border-emerald-200',
  booked:              'bg-blue-50 text-blue-700 border-blue-200',
  in_process:          'bg-sky-50 text-sky-600 border-sky-200',
  ready:               'bg-emerald-100 text-emerald-800 border-emerald-300',
  partially_delivered: 'bg-amber-50 text-amber-600 border-amber-200',

  // ── Inquiry pipeline ──
  new:                 'bg-blue-50 text-blue-600 border-blue-200',
  open:                'bg-blue-50 text-blue-600 border-blue-200',
  contacted:           'bg-cyan-50 text-cyan-600 border-cyan-200',
  interested:          'bg-sky-50 text-sky-600 border-sky-200',
  site_visit:          'bg-violet-50 text-violet-600 border-violet-200',
  negotiation:         'bg-amber-50 text-amber-600 border-amber-200',
  quoted:              'bg-indigo-50 text-indigo-700 border-indigo-200',
  converted:           'bg-emerald-50 text-emerald-700 border-emerald-200',
  won:                 'bg-emerald-50 text-emerald-700 border-emerald-200',
  lost:                'bg-red-50 text-red-600 border-red-200',
  follow_up:           'bg-amber-50 text-amber-600 border-amber-200',

  // ── Priority ──
  low:                 'bg-gray-100 text-gray-500 border-gray-200',
  normal:              'bg-blue-50 text-blue-600 border-blue-200',
  medium:              'bg-amber-50 text-amber-600 border-amber-200',
  high:                'bg-red-50 text-red-600 border-red-200',
  urgent:              'bg-red-50 text-red-600 border-red-200',

  // ── Payment ──
  not_billed:          'bg-gray-100 text-gray-500 border-gray-200',
  unpaid:              'bg-red-50 text-red-600 border-red-200',
  partial:             'bg-amber-50 text-amber-600 border-amber-200',
  paid:                'bg-emerald-50 text-emerald-700 border-emerald-200',
  overdue:             'bg-red-50 text-red-600 border-red-200',
  reimbursed:          'bg-blue-50 text-blue-600 border-blue-200',

  // ── Documents ──
  draft:               'bg-gray-100 text-gray-500 border-gray-200',
  sent:                'bg-blue-50 text-blue-600 border-blue-200',
  pending:             'bg-amber-50 text-amber-600 border-amber-200',
  approved:            'bg-emerald-50 text-emerald-700 border-emerald-200',
  rejected:            'bg-red-50 text-red-600 border-red-200',
  posted:              'bg-indigo-50 text-indigo-700 border-indigo-200',
  issued:              'bg-blue-50 text-blue-600 border-blue-200',
  closed:              'bg-slate-100 text-slate-600 border-slate-200',
  void:                'bg-gray-100 text-gray-500 border-gray-200',
  valid:               'bg-emerald-50 text-emerald-700 border-emerald-200',
  expired:             'bg-red-50 text-red-600 border-red-200',

  // ── Delivery and stock movements ──
  delivered:           'bg-emerald-50 text-emerald-700 border-emerald-200',
  processing:          'bg-sky-50 text-sky-600 border-sky-200',
  shipped:             'bg-blue-50 text-blue-600 border-blue-200',
  dispatched:          'bg-blue-50 text-blue-600 border-blue-200',
  confirmed:           'bg-emerald-50 text-emerald-700 border-emerald-200',
  'out-for-delivery':  'bg-cyan-50 text-cyan-600 border-cyan-200',
  out_for_delivery:    'bg-cyan-50 text-cyan-600 border-cyan-200',
  in_transit:          'bg-orange-50 text-orange-600 border-orange-200',
  partially_received:  'bg-amber-50 text-amber-600 border-amber-200',
  received:            'bg-emerald-50 text-emerald-700 border-emerald-200',
  cancelled:           'bg-red-50 text-red-600 border-red-200',
  returned:            'bg-orange-50 text-orange-600 border-orange-200',

  // ── Production ──
  planned:             'bg-blue-50 text-blue-600 border-blue-200',
  in_progress:         'bg-sky-50 text-sky-600 border-sky-200',
  running:             'bg-sky-50 text-sky-600 border-sky-200',
  qc_pending:          'bg-amber-50 text-amber-600 border-amber-200',
  completed:           'bg-emerald-50 text-emerald-700 border-emerald-200',
  paused:              'bg-amber-50 text-amber-600 border-amber-200',
  hold:                'bg-gray-100 text-gray-500 border-gray-200',

  // ── Stock ──
  available:           'bg-emerald-50 text-emerald-700 border-emerald-200',
  in_stock:            'bg-emerald-50 text-emerald-700 border-emerald-200',
  low_stock:           'bg-amber-50 text-amber-600 border-amber-200',
  out_of_stock:        'bg-red-50 text-red-600 border-red-200',
  reserved:            'bg-amber-50 text-amber-600 border-amber-200',
  sold:                'bg-violet-50 text-violet-600 border-violet-200',

  // ── Attendance ──
  present:             'bg-emerald-50 text-emerald-700 border-emerald-200',
  absent:              'bg-red-50 text-red-600 border-red-200',
  half_day:            'bg-amber-50 text-amber-600 border-amber-200',
  leave:               'bg-purple-50 text-purple-600 border-purple-200',
  // Teal, not purple: a permission is not a smaller leave — the person was in that day.
  permission:          'bg-teal-50 text-teal-700 border-teal-200',

  // ── Payment modes (told apart by hue — no mode is "better") ──
  cash:                'bg-emerald-50 text-emerald-700 border-emerald-200',
  upi:                 'bg-violet-50 text-violet-600 border-violet-200',
  bank_transfer:       'bg-sky-50 text-sky-600 border-sky-200',
  cheque:              'bg-amber-50 text-amber-600 border-amber-200',

  // ── Generic ──
  active:              'bg-emerald-50 text-emerald-700 border-emerald-200',
  inactive:            'bg-gray-100 text-gray-500 border-gray-200',
  blocked:             'bg-red-50 text-red-600 border-red-200',
}

const FALLBACK = 'bg-muted text-muted-foreground border-border'

interface StatusBadgeProps {
  value?: string | null
  /** Older pages pass the value as `status`. */
  status?: string | null
  /** Override the text (the colour still follows the value). */
  label?: string
  styleMap?: Record<string, string>
  className?: string
}

export function StatusBadge({ value, status, label, styleMap = STATUS_STYLES, className }: StatusBadgeProps) {
  const key = value ?? status ?? ''
  return (
    <Badge
      data-list-status=""
      variant="outline"
      className={cn('border whitespace-nowrap', styleMap[key] ?? styleMap[key.toLowerCase()] ?? FALLBACK, className)}
    >
      {label ?? statusLabel(key)}
    </Badge>
  )
}

export default StatusBadge
