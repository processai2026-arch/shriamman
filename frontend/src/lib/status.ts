import { humanise } from '@/lib/format'

/**
 * The words for every status value the API sends.
 *
 * Shared by StatusBadge, the filter dropdowns and exports, so a status reads
 * the same on a list, on a record page and in a report. The colours live
 * beside the pill in `components/shared/StatusBadge.tsx`.
 */
export const STATUS_LABELS: Record<string, string> = {
  // Order pipeline
  quotation_sent: 'Quotation Sent',
  sale_order_created: 'Sale Order Created',
  sale_done: 'Sale Done',
  production_done: 'Production Done',
  site_visit_done: 'Site Visit Done',
  payment_pending: 'Payment Pending',
  converted_to_so: 'Converted to Sale Order',

  // Payment
  unpaid: 'Unpaid',
  partial: 'Partly Paid',
  paid: 'Paid',
  overdue: 'Overdue',

  // Delivery and stock movements
  in_transit: 'In Transit',
  out_for_delivery: 'Out for Delivery',
  'out-for-delivery': 'Out for Delivery',
  partially_received: 'Partly Received',

  // Attendance
  half_day: 'Half Day',

  // Production & Yard controls
  in_progress: 'In Progress',
  qc_pending: 'QC Pending',
  issues_found: 'Issues Found',
  watchlisted: 'Watchlisted',
  waived: 'Waived',
  approved: 'Approved',
}

/** `sale_done` → "Sale Done"; an unknown value is humanised rather than shown raw. */
export function statusLabel(value: string | null | undefined): string {
  if (!value) return '—'
  return STATUS_LABELS[value] ?? humanise(value)
}
