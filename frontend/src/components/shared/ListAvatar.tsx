import { initialsOf } from '@/lib/initials'
import { cn } from '@/lib/utils'

interface ListAvatarProps {
  name: string | null | undefined
  id?: number
  size?: 'sm' | 'md'
  className?: string
}

/**
 * The tinted disc at the head of a row.
 *
 * Only on a record that has a *name* — a customer, a supplier, a member of
 * staff. A purchase order or a challan has a code, not a name, and a column of
 * identical meaningless discs is worse than no column at all.
 *
 * The colour is taken from the record's id, so the same record is the same
 * colour on every load. It is an index, never a status — status is the pill's
 * job. Inside `RecordListPage` the size and palette come from
 * `record-list.css`; the classes below cover every other place it is used.
 */
export function ListAvatar({ name, id = 0, size = 'md', className }: ListAvatarProps) {
  const slot = String(Math.abs(id) % 6)
  return (
    <span
      data-list-avatar={slot}
      aria-hidden="true"
      className={cn(
        'inline-grid shrink-0 place-items-center rounded-full font-semibold select-none',
        slot === '0' && 'bg-sky-100 text-sky-700 dark:bg-sky-500/20 dark:text-sky-300',
        slot === '1' && 'bg-violet-100 text-violet-700 dark:bg-violet-500/20 dark:text-violet-300',
        slot === '2' && 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300',
        slot === '3' && 'bg-rose-100 text-rose-700 dark:bg-rose-500/20 dark:text-rose-300',
        slot === '4' && 'bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-300',
        slot === '5' && 'bg-purple-100 text-purple-700 dark:bg-purple-500/20 dark:text-purple-300',
        size === 'sm' ? 'h-8 w-8 text-xs' : 'h-10 w-10 text-sm',
        className,
      )}
    >
      {initialsOf(name)}
    </span>
  )
}

export default ListAvatar
