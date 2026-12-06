import { useRef, useState, type KeyboardEvent, type ReactNode } from 'react'
import { Check, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Loader } from '@/components/ui/loader'
import { cn } from '@/lib/utils'

/**
 * Tap-to-choose boxes for a form field with a few fixed answers (salutation, customer type,
 * GST rate, payment mode…): every choice is visible at once and one tap picks it. Long or
 * growing lists (branches, items, states) stay dropdowns.
 *
 * - `ChoiceChips` — pick one (a radio group). Arrow keys move between choices.
 *   Options with a `hint` and `cards` show as cards with the hint under the label.
 * - `MultiChips` — pick any number (each chip is a checkbox).
 */
export type Choice = { value: string | number; label: string; hint?: string | null; icon?: ReactNode; disabled?: boolean }

const chip = (on: boolean) => cn(
  'inline-flex min-h-9 items-center gap-1.5 rounded-lg border px-3 py-1.5 text-sm transition-colors',
  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-1',
  'disabled:cursor-not-allowed disabled:opacity-50',
  on ? 'border-primary bg-primary/10 font-medium text-primary shadow-sm' : 'border-input bg-background text-foreground hover:border-primary/40 hover:bg-muted/60',
)

/** Arrow keys / Home / End move along a row of buttons. */
function moveFocus(e: KeyboardEvent<HTMLDivElement>, pick?: (el: HTMLButtonElement) => void) {
  const keys = ['ArrowRight', 'ArrowDown', 'ArrowLeft', 'ArrowUp', 'Home', 'End']
  if (!keys.includes(e.key)) return
  const all = [...e.currentTarget.querySelectorAll<HTMLButtonElement>('button[data-choice]:not(:disabled)')]
  const at = all.indexOf(document.activeElement as HTMLButtonElement)
  if (!all.length) return
  e.preventDefault()
  const next = e.key === 'Home' ? 0 : e.key === 'End' ? all.length - 1
    : (at + (e.key === 'ArrowRight' || e.key === 'ArrowDown' ? 1 : -1) + all.length) % all.length
  all[next].focus()
  pick?.(all[next])
}

export function ChoiceChips({
  value, onChange, options, ariaLabel, id, disabled, clearable = false, cards = false, columns, className, extra,
}: {
  value: string | number | null | undefined
  onChange: (value: string) => void
  options: ReadonlyArray<Choice>
  ariaLabel?: string
  id?: string
  disabled?: boolean
  /** Tapping the chosen box again empties the field (for optional fields). */
  clearable?: boolean
  /** Cards with the hint under the label, in a grid. */
  cards?: boolean
  /** Cards per row on wider screens (cards only). */
  columns?: 2 | 3 | 4
  className?: string
  /** Something after the choices, e.g. "+ New". */
  extra?: ReactNode
}) {
  const current = value === null || value === undefined ? '' : String(value)
  const hasCurrent = options.some(o => String(o.value) === current)
  const pick = (v: string) => { if (v === current) { if (clearable) onChange('') } else onChange(v) }
  return (
    <div
      id={id}
      role="radiogroup"
      aria-label={ariaLabel}
      aria-disabled={disabled || undefined}
      onKeyDown={e => moveFocus(e, el => onChange(el.dataset.choice!))}
      className={cn(
        cards ? cn('grid gap-2', columns === 4 ? 'sm:grid-cols-4' : columns === 3 ? 'sm:grid-cols-3' : 'sm:grid-cols-2') : 'flex flex-wrap gap-2',
        className,
      )}
    >
      {options.map((o, i) => {
        const v = String(o.value)
        const on = v === current
        // One stop in the tab order: the chosen box, or the first one when nothing is chosen.
        const tabStop = on || (!hasCurrent && i === 0)
        return (
          <button
            key={v}
            type="button"
            role="radio"
            aria-checked={on}
            data-choice={v}
            tabIndex={tabStop ? 0 : -1}
            disabled={disabled || o.disabled}
            onClick={() => pick(v)}
            className={cards ? cn(chip(on), 'h-full flex-col items-start gap-0.5 px-3.5 py-2.5 text-left') : chip(on)}
          >
            {cards ? (
              <>
                <span className="flex w-full items-center gap-2">
                  {o.icon}
                  <span className="flex-1">{o.label}</span>
                  <span className={cn('grid h-4 w-4 shrink-0 place-items-center rounded-full border', on ? 'border-primary bg-primary text-primary-foreground' : 'border-muted-foreground/40')} aria-hidden>
                    {on && <Check className="h-3 w-3" strokeWidth={3} />}
                  </span>
                </span>
                {o.hint && <span className={cn('text-xs font-normal', on ? 'text-primary/80' : 'text-muted-foreground')}>{o.hint}</span>}
              </>
            ) : (
              <>
                {on ? <Check className="h-3.5 w-3.5" strokeWidth={2.5} aria-hidden /> : o.icon}
                {o.label}
              </>
            )}
          </button>
        )
      })}
      {extra}
    </div>
  )
}

export function MultiChips({
  value, onChange, options, ariaLabel, id, disabled, className, extra,
}: {
  value: ReadonlyArray<string>
  onChange: (value: string[]) => void
  options: ReadonlyArray<Choice>
  ariaLabel?: string
  id?: string
  disabled?: boolean
  className?: string
  /** Something after the choices, e.g. "+ New". */
  extra?: ReactNode
}) {
  const chosen = new Set(value.map(String))
  const flip = (v: string) => onChange(chosen.has(v) ? value.filter(x => String(x) !== v) : [...value, v])
  return (
    <div id={id} role="group" aria-label={ariaLabel} onKeyDown={e => moveFocus(e)} className={cn('flex flex-wrap gap-2', className)}>
      {options.map(o => {
        const v = String(o.value)
        const on = chosen.has(v)
        return (
          <button key={v} type="button" role="checkbox" aria-checked={on} data-choice={v} disabled={disabled || o.disabled} onClick={() => flip(v)} className={chip(on)}>
            <span className={cn('grid h-4 w-4 shrink-0 place-items-center rounded border', on ? 'border-primary bg-primary text-primary-foreground' : 'border-muted-foreground/40')} aria-hidden>
              {on && <Check className="h-3 w-3" strokeWidth={3} />}
            </span>
            {o.icon}
            {o.label}
          </button>
        )
      })}
      {extra}
    </div>
  )
}

/** "+ New" at the end of a chip row: a small box to type a new choice and save it for everyone. */
export function AddChoiceChip({ noun, placeholder, onAdd, disabled }: { noun: string; placeholder?: string; onAdd: (label: string) => Promise<boolean>; disabled?: boolean }) {
  const [open, setOpen] = useState(false)
  const [text, setText] = useState('')
  const [saving, setSaving] = useState(false)
  const box = useRef<HTMLInputElement>(null)
  const save = async () => {
    const label = text.trim()
    if (!label || saving) return
    setSaving(true)
    try { if (await onAdd(label)) { setText(''); setOpen(false) } } finally { setSaving(false) }
  }
  if (!open) {
    return (
      <button type="button" disabled={disabled} onClick={() => { setOpen(true); setTimeout(() => box.current?.focus(), 0) }}
        className={cn(chip(false), 'border-dashed text-muted-foreground')}>
        <Plus className="h-3.5 w-3.5" aria-hidden /> New {noun}
      </button>
    )
  }
  return (
    <span className="inline-flex items-center gap-1.5">
      <Input ref={box} value={text} onChange={e => setText(e.target.value)} placeholder={placeholder ?? `New ${noun}`} aria-label={`New ${noun}`}
        className="h-9 w-44" disabled={saving}
        onKeyDown={e => { if (e.key === 'Enter') { e.preventDefault(); void save() } if (e.key === 'Escape') { e.stopPropagation(); setOpen(false) } }} />
      <Button type="button" size="sm" onClick={() => void save()} disabled={!text.trim() || saving}>{saving ? <Loader label="Adding" /> : <Plus className="h-4 w-4" />} Add</Button>
      <Button type="button" size="sm" variant="ghost" onClick={() => setOpen(false)} disabled={saving}>Cancel</Button>
    </span>
  )
}
