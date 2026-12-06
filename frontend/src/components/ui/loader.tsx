import { useEffect, useLayoutEffect, useRef, useState, useSyncExternalStore, type ReactNode } from 'react'
import { cn } from '@/lib/utils'

/*
 * One moving loader per screen. A loader that is not inside a button (page, section, table,
 * skeleton, refresh) counts as a screen loader while any of it is in view. While one is in view,
 * every loader inside a button holds still and dim (`.df-loader-still`), so a Save button does
 * not spin along with the page loading above it. The button stays disabled by its own flag.
 */
let loaderSeq = 0
let inView = new Set<number>()
const loaderSubs = new Set<() => void>()
const emitLoaders = () => loaderSubs.forEach((f) => f())
const subscribeLoaders = (f: () => void) => { loaderSubs.add(f); return () => { loaderSubs.delete(f) } }
const setInView = (id: number, on: boolean) => {
  if (inView.has(id) === on) return
  const next = new Set(inView)
  if (on) next.add(id); else next.delete(id)
  inView = next
  emitLoaders()
}
const screenLoaderShown = () => inView.size > 0

function useHoldStill(ref: React.RefObject<HTMLSpanElement>): boolean {
  const [id] = useState(() => ++loaderSeq)
  const [inButton, setInButton] = useState(false)
  useLayoutEffect(() => {
    setInButton(!!ref.current?.closest('button, [role="button"]'))
  }, [ref])
  useEffect(() => {
    const el = ref.current
    if (!el || inButton) return
    if (typeof IntersectionObserver === 'undefined') { setInView(id, true); return () => setInView(id, false) }
    const io = new IntersectionObserver(([e]) => setInView(id, !!e?.isIntersecting))
    io.observe(el)
    return () => { io.disconnect(); setInView(id, false) }
  }, [id, inButton, ref])
  const screenBusy = useSyncExternalStore(subscribeLoaders, screenLoaderShown, () => false)
  return inButton && screenBusy
}

/**
 * The one loading indicator used everywhere (styles in index.css, `.df-loader`). On the ERP screens
 * (`data-ui="enterprise"`) it is three dots jumping corner to corner round a triangle; in the phone
 * apps and on the sign-in page it is three dots in a row that stay put while the light passes along
 * them. On a solid primary/destructive button it takes the button's text colour so it stays visible.
 * Inside a button it holds still while a page/section loader is in view (one moving loader per
 * screen). Calms to a gentle fade under reduced motion.
 *
 * Show it only while the matching request is pending — render it from that request's own
 * flag (or key), so one request finishing never hides another's loader.
 */
const SIZE = { xs: 'h-3.5 w-3.5', sm: 'h-4 w-4', md: 'h-5 w-5', lg: 'h-8 w-8', xl: 'h-10 w-10' } as const
export type LoaderSize = keyof typeof SIZE

export interface LoaderProps {
  /** xs 14px · sm 16px (icon/button size, default) · md 20px · lg 32px · xl 40px */
  size?: LoaderSize
  /** Read out to screen readers. */
  label?: string
  /** Hide from screen readers when visible text beside it already says what is happening. */
  decorative?: boolean
  className?: string
}

export function Loader({ size = 'sm', label = 'Loading', decorative = false, className }: LoaderProps) {
  const ref = useRef<HTMLSpanElement>(null)
  const still = useHoldStill(ref)
  return (
    <span
      ref={ref}
      className={cn('df-loader', SIZE[size], still && 'df-loader-still', className)}
      {...(decorative ? { 'aria-hidden': true } : { role: 'status', 'aria-live': 'polite' as const })}
    >
      <span aria-hidden="true" /><span aria-hidden="true" /><span aria-hidden="true" />
      {!decorative && <span className="sr-only">{label}</span>}
    </span>
  )
}

/** A whole screen is waiting: the loader in the middle of the page (or of the viewport with `fullScreen`). */
export function PageLoader({ label = 'Loading', text, fullScreen = false, className }: { label?: string; text?: ReactNode; fullScreen?: boolean; className?: string }) {
  return (
    <div className={cn('flex w-full flex-col items-center justify-center gap-3', fullScreen ? 'h-screen bg-background' : 'min-h-[50vh]', className)}>
      <Loader size="xl" label={label} decorative={!!text} />
      {text && <p className="text-sm text-muted-foreground" role="status">{text}</p>}
    </div>
  )
}

/** One panel or section is waiting: the loader centred inside it. `className` sets its height. */
export function SectionLoader({ label = 'Loading', text, className }: { label?: string; text?: ReactNode; className?: string }) {
  return (
    <div className={cn('flex w-full flex-col items-center justify-center gap-2 py-10', className)}>
      <Loader size="lg" label={label} decorative={!!text} />
      {text && <p className="text-sm text-muted-foreground" role="status">{text}</p>}
    </div>
  )
}

/** A table body that is waiting: one row across every column with the loader in the middle. */
export function TableLoaderRow({ colSpan, label = 'Loading', className }: { colSpan: number; label?: string; className?: string }) {
  return (
    <tr className="hover:bg-transparent">
      <td colSpan={colSpan} className={cn('py-8', className)}>
        <div className="flex justify-center"><Loader size="lg" label={label} /></div>
      </td>
    </tr>
  )
}

/** Inside a table cell or a small box: the loader centred with a little room round it. */
export function CellLoader({ label = 'Loading' }: { label?: string }) {
  return <div className="flex justify-center py-4"><Loader size="lg" label={label} /></div>
}

/**
 * Data already on screen is being refreshed: a small loader in the panel's corner, the content
 * stays as it is. Put it inside a `relative` container.
 */
export function RefreshLoader({ show, label = 'Refreshing', className }: { show: boolean; label?: string; className?: string }) {
  if (!show) return null
  return <LateRefresh label={label} className={className} />
}

/** Shows only when a refresh takes over a second: the regular live updates answer sooner and show nothing. */
function LateRefresh({ label, className }: { label: string; className?: string }) {
  const [late, setLate] = useState(false)
  useEffect(() => { const t = window.setTimeout(() => setLate(true), 1000); return () => window.clearTimeout(t) }, [])
  if (!late) return null
  return <span className={cn('pointer-events-none absolute right-2 top-2 z-10', className)}><Loader size="sm" label={label} /></span>
}

/**
 * A button label that switches to the loader while busy without changing the button's size:
 * both states sit in the same grid cell and the hidden one keeps its width.
 */
export function BusyLabel({ busy, children, busyText, label = 'Working' }: { busy: boolean; children: ReactNode; busyText?: ReactNode; label?: string }) {
  return (
    <span className="inline-grid items-center justify-items-center [&>*]:col-start-1 [&>*]:row-start-1">
      <span className={cn('inline-flex items-center gap-2', busy && 'invisible')} aria-hidden={busy || undefined}>{children}</span>
      <span className={cn('inline-flex items-center gap-2', !busy && 'invisible')} aria-hidden={!busy || undefined}>
        {busy && <Loader label={typeof busyText === 'string' ? busyText : label} decorative={!!busyText} />}
        {!busy && <span className="h-4 w-4" />}
        {busyText}
      </span>
    </span>
  )
}

export default Loader
