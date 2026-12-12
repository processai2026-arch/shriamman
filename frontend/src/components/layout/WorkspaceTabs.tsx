import { useEffect, useLayoutEffect, useRef, useState } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { ChevronLeft, ChevronRight, Pin, X } from 'lucide-react'
import { cn } from '@/lib/utils'
import { routeIcon, routeTitle } from './nav'

type Tab = { url: string; title: string; pinned?: boolean; visitedAt?: number }

/** Unpinned pages kept open at once; the least recently visited goes first. */
const MAX_TABS = 6
const KEY = 'amman_workspace_tabs'

function read(): Tab[] {
  try {
    const raw = JSON.parse(sessionStorage.getItem(KEY) ?? '[]')
    return Array.isArray(raw) ? raw.filter((t) => typeof t?.url === 'string' && typeof t?.title === 'string') : []
  } catch { return [] }
}

function open(tabs: Tab[], url: string, title: string): Tab[] {
  const now = Date.now()
  if (tabs.some((t) => t.url === url)) return tabs.map((t) => (t.url === url ? { ...t, title, visitedAt: now } : t))
  const next = [...tabs, { url, title, visitedAt: now }]
  // Evict the oldest unpinned tab, never the page on screen or a pinned one.
  while (next.filter((t) => !t.pinned).length > MAX_TABS) {
    const victims = next.filter((t) => !t.pinned && t.url !== url)
    if (!victims.length) break
    const oldest = victims.reduce((a, b) => ((a.visitedAt ?? 0) <= (b.visitedAt ?? 0) ? a : b))
    next.splice(next.indexOf(oldest), 1)
  }
  return [...next.filter((t) => t.pinned), ...next.filter((t) => !t.pinned)]
}

/**
 * The strip of open pages under the header (as in Diamond Fencing): every page visited leaves a tab, so getting back
 * to a half-done page is one click. Right-click pins a tab; Clear all keeps the page on screen and the pinned ones.
 */
export function WorkspaceTabs() {
  const { pathname: path } = useLocation()
  const navigate = useNavigate()
  const [tabs, setTabs] = useState<Tab[]>(read)
  const activeRef = useRef<HTMLDivElement>(null)
  const scroller = useRef<HTMLDivElement>(null)
  const [overflowing, setOverflowing] = useState(false)

  useLayoutEffect(() => { setTabs((prev) => open(prev, path, routeTitle(path))) }, [path])
  useEffect(() => { try { sessionStorage.setItem(KEY, JSON.stringify(tabs)) } catch { /* storage full or off */ } }, [tabs])
  useEffect(() => { activeRef.current?.scrollIntoView({ block: 'nearest', inline: 'nearest' }) }, [path, tabs.length])
  useEffect(() => {
    const el = scroller.current
    if (!el) return
    const check = () => setOverflowing(el.scrollWidth > el.clientWidth + 2)
    check()
    const ro = new ResizeObserver(check)
    ro.observe(el)
    return () => ro.disconnect()
  }, [tabs.length])

  const close = (url: string) => {
    const i = tabs.findIndex((t) => t.url === url)
    const goTo = url === path ? (tabs[i + 1] ?? tabs[i - 1])?.url ?? '/' : null
    setTabs((prev) => prev.filter((t) => t.url !== url))
    if (goTo) navigate(goTo)
  }
  const pin = (e: React.MouseEvent, url: string) => {
    e.preventDefault()
    setTabs((prev) => {
      const flipped = prev.map((t) => (t.url === url ? { ...t, pinned: !t.pinned } : t))
      return [...flipped.filter((t) => t.pinned), ...flipped.filter((t) => !t.pinned)]
    })
  }
  const jump = (dir: -1 | 1) => scroller.current?.scrollBy({ left: dir * (scroller.current.clientWidth * 0.8), behavior: 'smooth' })

  return (
    <div className="flex h-10 items-stretch border-t border-border bg-muted/40 print:hidden">
      {overflowing && <button type="button" onClick={() => jump(-1)} aria-label="Scroll tabs left"
        className="flex shrink-0 items-center border-r px-1.5 text-muted-foreground hover:bg-card hover:text-foreground"><ChevronLeft className="h-4 w-4" /></button>}
      <div ref={scroller} className="ws-tabstrip flex flex-1 items-stretch overflow-x-auto pl-2 md:pl-4">
        {tabs.map((tab, i) => {
          const active = tab.url === path
          const prevActive = i > 0 && tabs[i - 1].url === path
          const Icon = routeIcon(tab.url)
          return (
            <div key={tab.url} ref={active ? activeRef : undefined} onContextMenu={(e) => pin(e, tab.url)}
              title={tab.pinned ? 'Pinned. Right-click to unpin.' : 'Right-click to pin'}
              className={cn('group relative flex shrink-0 items-center text-xs transition-colors',
                active ? 'bg-card font-semibold text-foreground' : 'text-muted-foreground hover:bg-card/60 hover:text-foreground')}>
              {i > 0 && !active && !prevActive && <span aria-hidden className="absolute left-0 top-1/2 h-4 w-px -translate-y-1/2 bg-border" />}
              {active && <span aria-hidden className="absolute inset-x-0 bottom-0 h-0.5 bg-primary" />}
              <button type="button" onClick={() => navigate(tab.url)} className="flex items-center gap-1.5 py-2 pl-3 pr-1.5" title={tab.title}>
                <Icon className={cn('h-3.5 w-3.5 shrink-0', active && 'text-primary')} />
                <span className="block max-w-[11rem] truncate">{tab.title}</span>
              </button>
              {tab.pinned
                ? <span aria-label={`${tab.title} is pinned`} className="mr-2 p-0.5 text-primary"><Pin className="h-3 w-3 rotate-45 fill-current" /></span>
                : <button type="button" onClick={() => close(tab.url)} aria-label={`Close ${tab.title}`} title={`Close ${tab.title}`}
                    className={cn('mr-2 rounded p-0.5 transition-colors hover:bg-destructive/10 hover:text-destructive', active ? 'opacity-70' : 'opacity-0 group-hover:opacity-70')}>
                    <X className="h-3 w-3" />
                  </button>}
            </div>
          )
        })}
      </div>
      {overflowing && <button type="button" onClick={() => jump(1)} aria-label="Scroll tabs right"
        className="flex shrink-0 items-center border-l px-1.5 text-muted-foreground hover:bg-card hover:text-foreground"><ChevronRight className="h-4 w-4" /></button>}
      <div className="flex shrink-0 items-center border-l border-border/70 px-2 md:pr-4">
        <button type="button" onClick={() => setTabs((prev) => prev.filter((t) => t.url === path || t.pinned))}
          title="Close every tab except the page you are on and the pinned ones"
          className="rounded-md px-2 py-1 text-xs font-medium text-muted-foreground transition-colors hover:bg-destructive/10 hover:text-destructive">
          Clear all
        </button>
      </div>
    </div>
  )
}
