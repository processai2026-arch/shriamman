import type { ReactNode } from 'react'

interface InlineFieldProps {
  label: string
  value?: string | number | boolean | null
  /**
   * What to show instead of `value`. A ReactNode, so a field can carry more
   * than a word — a date with "in 8 days" under it, a status pill, a link.
   */
  display?: ReactNode
  /** Same as `display`, written as children. */
  children?: ReactNode
}

export function InlineField({ label, value, display, children }: InlineFieldProps) {
  let text: ReactNode
  const body = children ?? display
  if (body !== undefined && body !== null) {
    text = body
  } else if (value == null || value === '') {
    text = '—'
  } else if (typeof value === 'boolean') {
    text = value ? 'Yes' : 'No'
  } else {
    text = String(value)
  }

  return (
    // Inside a detail page this becomes a label-beside-value row; everywhere
    // else it stays stacked. See `record-detail.css`.
    <div data-field="">
      <dt className="text-sm text-muted-foreground">{label}</dt>
      <dd className="text-sm text-card-foreground mt-0.5">{text}</dd>
    </div>
  )
}

export default InlineField
