import { useSyncExternalStore } from 'react'

/**
 * "This screen is still getting its first data" — from a move to another screen until the reads
 * that screen started have all answered and been put on the page.
 *
 * Stat cards, tab counts, count subtitles and empty-table messages wait on it, so a screen never
 * flashes "0", "₹0.00" or "No records found" in the moment before its figures arrive: they show a
 * soft placeholder of the same size instead (nothing moves), and the figures fade in.
 *
 * A screen whose data is already cached shows at once (two frames); background refreshes, the
 * live-update ping and the phone apps' session ping never count. A read that hangs gives up the
 * placeholders after eight seconds.
 */
const IGNORE = /^\/(sync\/version|employee-app\/session|branch-app\/session|notifications)/

let gen = 0
let pending = 0
let until = 0
let loading = false
let fallback = 0
const subs = new Set<() => void>()

const emit = (v: boolean) => {
  if (loading === v) return
  loading = v
  subs.forEach((f) => f())
}

const afterPaint = (f: () => void) => requestAnimationFrame(() => requestAnimationFrame(f))

/** A new screen is opening: the reads it starts in the next moments decide when its figures show. */
export function beginRoute(): void {
  const g = ++gen
  pending = 0
  until = performance.now() + 600
  emit(true)
  window.clearTimeout(fallback)
  // Nothing to read (or all of it cached): show at once.
  afterPaint(() => { if (g === gen && pending === 0) emit(false) })
  fallback = window.setTimeout(() => { if (g === gen) { pending = 0; emit(false) } }, 8000)
}

/** Wraps one GET; counts it when the screen that started it is still opening. */
export function trackRead<T>(path: string, read: Promise<T>): Promise<T> {
  if (IGNORE.test(path) || (!loading && performance.now() > until)) return read
  const g = gen
  pending++
  emit(true)
  const done = () => {
    if (g !== gen) return
    pending = Math.max(0, pending - 1)
    // After the screen has put the answer on the page: its own `.then` runs after this one.
    if (pending === 0) window.setTimeout(() => afterPaint(() => { if (g === gen && pending === 0) emit(false) }), 0)
  }
  read.then(done, done)
  return read
}

const subscribe = (f: () => void) => { subs.add(f); return () => { subs.delete(f) } }
const snapshot = () => loading

/** True while the screen just opened is still getting its first data. */
export function useRouteLoading(): boolean {
  return useSyncExternalStore(subscribe, snapshot, () => false)
}
