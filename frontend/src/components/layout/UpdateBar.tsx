import { useEffect, useState } from 'react'
import { RefreshCw } from 'lucide-react'

/*
 * A newer version deployed since this screen loaded: the server's index.html names a different
 * script than the one running. Checked when the tab is used (focus, coming back to it, moving
 * between pages) and at most once a minute; nothing is checked while the tab is hidden.
 */
let fresh = false
let last = 0
const listeners = new Set<() => void>()

async function check() {
  if (!import.meta.env.PROD || fresh || Date.now() - last < 60_000 || document.visibilityState !== 'visible') return
  last = Date.now()
  const mine = document.querySelector<HTMLScriptElement>('script[type="module"][src*="/assets/"]')?.getAttribute('src')
  if (!mine) return
  try {
    const res = await fetch('/', { cache: 'no-store' })
    if (res.ok && !(await res.text()).includes(mine)) { fresh = true; listeners.forEach((l) => l()) }
  } catch { /* offline: try next time */ }
}

/** One button at the top once a new version is on the server; a tap loads it. */
export function UpdateBar({ path }: { path: string }) {
  const [ready, setReady] = useState(fresh)
  useEffect(() => {
    const l = () => setReady(true)
    listeners.add(l)
    const poke = () => void check()
    window.addEventListener('focus', poke)
    document.addEventListener('visibilitychange', poke)
    const t = window.setInterval(poke, 120_000)
    return () => { listeners.delete(l); window.removeEventListener('focus', poke); document.removeEventListener('visibilitychange', poke); window.clearInterval(t) }
  }, [])
  useEffect(() => { void check() }, [path])
  if (!ready) return null
  return (
    <button type="button" onClick={() => window.location.reload()}
      className="fixed inset-x-0 top-[max(0.5rem,env(safe-area-inset-top))] z-[100] mx-auto flex w-fit items-center gap-2 rounded-full bg-primary px-4 py-2 text-sm font-medium text-primary-foreground shadow-lg ai-fade-in">
      <RefreshCw className="size-4" />New version ready · Tap to update
    </button>
  )
}
