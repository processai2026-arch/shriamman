import { createContext, useContext, type ReactNode } from 'react'
import type { LucideIcon } from 'lucide-react'
import { Label } from '@/components/ui/label'
import { FormSectionCard, type FormTone } from '@/components/shared/RecordFormPage'
import { cn } from '@/lib/utils'

/**
 * Set by RecordFormPage: a headed section on a full page is drawn as that page's
 * section card, so a form moved out of a popup onto a page matches the other pages.
 */
export const FormSectionOnPage = createContext(false)

const PAGE_TONE: Record<string, FormTone> = { rose: 'amber', slate: 'blue' }

/**
 * One group of fields on a record form.
 *
 * ## Two looks, one component
 *
 * Passing only `title` keeps the plain treatment — a rule, a small heading,
 * the fields. Passing `icon` switches to the headed treatment: a tinted glyph,
 * the heading, and a line under it saying what the group is for.
 *
 * A long form is scrolled past far more often than it is read. Identical bold
 * headings give the eye nothing to aim at; a tinted mark per group is what
 * makes that scroll navigable. `tone` is that mark's colour — decorative, not
 * semantic, so pick tones that differ down a form.
 */
const TONES = {
  blue:   'bg-blue-500/10 text-blue-600',
  violet: 'bg-violet-500/10 text-violet-700',
  indigo: 'bg-indigo-500/10 text-indigo-600',
  cyan:   'bg-cyan-500/10 text-cyan-700',
  green:  'bg-emerald-500/10 text-emerald-700',
  amber:  'bg-amber-500/10 text-amber-700',
  rose:   'bg-rose-500/10 text-rose-600',
  slate:  'bg-slate-500/10 text-slate-600',
} as const

export type FormSectionTone = keyof typeof TONES

interface FormSectionProps {
  title?: string
  children: ReactNode
  className?: string
  /** Switches on the headed treatment. Without it the section stays plain. */
  icon?: LucideIcon
  /** One line under the heading. Say what the group is for, not what it contains. */
  description?: string
  /** Decorative tint for the icon. Defaults to the brand blue. */
  tone?: FormSectionTone
  /** Sits opposite the heading — a count, an "Add row" button. */
  action?: ReactNode
  /** Older pages pass the heading control as `actions`. */
  actions?: ReactNode
  /** Columns the fields are laid out in. */
  cols?: 1 | 2 | 3
  /** Skip the field grid: the children lay themselves out. */
  bare?: boolean
}

const GRID: Record<number, string> = {
  1: 'grid grid-cols-1 gap-4',
  2: 'grid grid-cols-1 md:grid-cols-2 gap-4',
  3: 'grid grid-cols-1 md:grid-cols-3 gap-4',
}

export function FormSection({
  title,
  children,
  className,
  icon: Icon,
  description,
  tone = 'blue',
  action,
  actions,
  cols = 2,
  bare = false,
}: FormSectionProps) {
  const onPage = useContext(FormSectionOnPage)
  const right = action ?? actions
  const body = bare ? children : <div className={GRID[cols]}>{children}</div>

  if (onPage && Icon) {
    return (
      <FormSectionCard icon={Icon} tone={PAGE_TONE[tone] ?? (tone as FormTone)} title={title} description={description} action={right} className={className}>
        {body}
      </FormSectionCard>
    )
  }

  if (!Icon) {
    return (
      <section className={cn('space-y-3 border-t pt-4 first:border-t-0 first:pt-0', className)}>
        {(title || right) && (
          <div className="flex items-start justify-between gap-4">
            <div>
              {title && <h3 className="text-sm font-semibold text-foreground">{title}</h3>}
              {description && <p className="text-xs text-muted-foreground mt-0.5">{description}</p>}
            </div>
            {right && <div className="flex items-center gap-2">{right}</div>}
          </div>
        )}
        {body}
      </section>
    )
  }

  return (
    <section className={cn('rounded-xl border bg-card/40 p-4 md:p-5 space-y-4', className)}>
      <div className="flex items-start justify-between gap-3">
        <div className="flex min-w-0 items-start gap-3">
          <span className={cn('grid h-10 w-10 shrink-0 place-items-center rounded-xl', TONES[tone])} aria-hidden="true">
            <Icon className="h-5 w-5" />
          </span>
          <div className="min-w-0">
            <h3 className="text-base font-semibold text-card-foreground leading-5">{title}</h3>
            {description && (
              <p className="mt-0.5 text-[0.8125rem] leading-5 text-muted-foreground">{description}</p>
            )}
          </div>
        </div>
        {right && <div className="shrink-0">{right}</div>}
      </div>
      {body}
    </section>
  )
}

interface FormRowProps {
  label: string
  htmlFor?: string
  required?: boolean
  error?: string | null
  hint?: ReactNode
  /** Span every column of the section's grid. */
  fullWidth?: boolean
  className?: string
  children: ReactNode
}

/** Label + control + error or hint: one field of a form. */
export function FormRow({ label, htmlFor, required = false, error, hint, fullWidth = false, className, children }: FormRowProps) {
  return (
    <div className={cn('space-y-1.5', fullWidth && 'md:col-span-full', className)}>
      <Label htmlFor={htmlFor} className="text-sm text-muted-foreground">
        {label}
        {required && <span className="ml-0.5 text-destructive">*</span>}
      </Label>
      {children}
      {error ? <p className="text-xs text-destructive">{error}</p>
             : hint ? <p className="text-xs text-muted-foreground">{hint}</p> : null}
    </div>
  )
}

export default FormSection
