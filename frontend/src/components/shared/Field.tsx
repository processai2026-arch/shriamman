import type { ReactNode } from 'react'
import { Label } from '@/components/ui/label'
import { RecordCombobox, type ComboOption } from '@/components/shared/RecordCombobox'
import { ChoiceChips } from '@/components/shared/ChoiceChips'
import { cn } from '@/lib/utils'

/**
 * Label + control + error or hint: the field wrapper for forms.
 *
 * Given `value` and no children it reads as a label/value pair instead, which
 * is how older detail dialogs use it.
 */
export function Field({
  label,
  htmlFor,
  error,
  hint,
  required,
  className,
  value,
  children,
}: {
  label: string
  htmlFor?: string
  error?: string | null
  hint?: ReactNode
  required?: boolean
  className?: string
  value?: ReactNode
  children?: ReactNode
}) {
  if (children === undefined || children === null) {
    return (
      <div className={cn('min-w-0', className)}>
        <p className="text-xs text-muted-foreground">{label}</p>
        <p className="text-sm text-card-foreground mt-0.5 break-words">{value ?? '—'}</p>
      </div>
    )
  }
  return (
    <div data-keyboard-column={label} className={cn('space-y-1.5', className)}>
      <Label htmlFor={htmlFor} className="text-sm text-muted-foreground">
        {label} {required && <span className="text-destructive">*</span>}
      </Label>
      {children}
      {error ? <p className="text-xs text-destructive">{error}</p> : hint ? <p className="text-xs text-muted-foreground">{hint}</p> : null}
    </div>
  )
}

/** Read-only label/value pair for detail cards. */
export function Info({ label, children, className }: { label: string; children: ReactNode; className?: string }) {
  return (
    <div className={cn('min-w-0', className)}>
      <dt className="text-xs text-muted-foreground">{label}</dt>
      <dd className="text-sm text-card-foreground mt-0.5 break-words">{children ?? '—'}</dd>
    </div>
  )
}

/**
 * The app's dropdown for a fixed list of choices: the same searchable pop-up
 * as the record pickers, not the browser's own list. A list of six or fewer
 * opens without a search box.
 */
export function NativeSelect({
  value,
  onChange,
  options,
  placeholder,
  id,
  disabled,
  className,
  variant = 'dropdown',
  columns,
  ariaLabel,
}: {
  value: string | number | null | undefined
  onChange: (value: string) => void
  options: ReadonlyArray<{ value: string | number; label: string; hint?: string | null; meta?: string | null }>
  placeholder?: string
  id?: string
  disabled?: boolean
  className?: string
  /**
   * `chips`: every choice shown as a tap-to-choose box (a few fixed answers);
   * `cards`: the same as cards with each option's hint under it. A placeholder makes the
   * field optional — tapping the chosen box again empties it.
   */
  variant?: 'dropdown' | 'chips' | 'cards'
  columns?: 2 | 3 | 4
  ariaLabel?: string
}) {
  if (variant !== 'dropdown') {
    return (
      <ChoiceChips id={id} value={value} onChange={onChange} options={options} disabled={disabled} className={className}
        clearable={placeholder !== undefined} cards={variant === 'cards'} columns={columns} ariaLabel={ariaLabel ?? placeholder} />
    )
  }
  const current = value === null || value === undefined ? '' : String(value)
  const items: ComboOption[] = [
    // The placeholder row takes the choice back to empty.
    ...(placeholder !== undefined && current !== '' ? [{ value: '', label: placeholder }] : []),
    ...options.map((o) => ({ value: String(o.value), label: o.label, hint: o.hint, meta: o.meta })),
  ]
  return (
    <RecordCombobox
      id={id}
      value={current}
      options={items}
      placeholder={placeholder ?? 'Choose…'}
      disabled={disabled}
      className={className}
      onChange={onChange}
      searchable={options.length > 6}
      searchPlaceholder="Type to search…"
    />
  )
}

export default Field
