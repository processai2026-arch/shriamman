import { useEffect, useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Search, Sparkles } from 'lucide-react'
import { CommandDialog, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from '@/components/ui/command'
import { useAuth } from '@/contexts/Auth'
import { api } from '@/lib/api'
import { askAI } from '@/lib/askAI'
import { pagesFor } from './nav'

type Group = { kind: string; title: string; records: { id: number; name: string; detail: string | null; link: string }[] }

const PLACEHOLDER = 'Lorry number, Ref no, party or voucher…'

/**
 * Header search (Ctrl K): a lorry number, Ref no, party, item or voucher finds the record through /search, with the
 * same role rules as its screen; every page the user may open is listed under "Go to"; "Ask Kynetropo Agent" sends
 * the words to the agent.
 */
export function GlobalSearch({ compact = false }: { compact?: boolean }) {
  const { me, seesMoney, isOwner } = useAuth()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const [query, setQuery] = useState('')
  const [groups, setGroups] = useState<Group[]>([])
  const [loading, setLoading] = useState(false)
  const pages = useMemo(() => pagesFor(me?.role ?? '', seesMoney, isOwner), [me?.role, seesMoney, isOwner])

  useEffect(() => {
    // Both the wide box and the phone icon are mounted; only the visible one answers Ctrl K.
    const onOpen = () => { if (window.matchMedia('(min-width: 640px)').matches !== compact) setOpen((v) => !v) }
    window.addEventListener('amman-search', onOpen)
    return () => window.removeEventListener('amman-search', onOpen)
  }, [compact])

  useEffect(() => { if (!open) { setQuery(''); setGroups([]) } }, [open])

  const typed = query.trim()
  useEffect(() => {
    if (typed.length < 2) { setGroups([]); return }
    let cancelled = false
    setLoading(true)
    const t = window.setTimeout(() => {
      api<Group[]>(`/search?q=${encodeURIComponent(typed)}`)
        .then((g) => { if (!cancelled) setGroups(g) })
        .catch(() => { if (!cancelled) setGroups([]) })
        .finally(() => { if (!cancelled) setLoading(false) })
    }, 250)
    return () => { cancelled = true; window.clearTimeout(t) }
  }, [typed])

  const go = (url: string) => { setOpen(false); navigate(url) }
  const q = typed.toLowerCase()
  const shownPages = q ? pages.filter((p) => `${p.group} ${p.label}`.toLowerCase().includes(q)) : pages

  return (
    <>
      {compact ? (
        <button type="button" onClick={() => setOpen(true)} title="Search (Ctrl K)" aria-label="Search everything"
          className="grid h-9 w-9 place-items-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground">
          <Search className="h-5 w-5" />
        </button>
      ) : (
        <button type="button" onClick={() => setOpen(true)} title="Search (Ctrl K)" aria-label="Search everything"
          className="flex w-full items-center gap-2 rounded-lg border border-input bg-card px-3 py-2 text-sm text-muted-foreground transition-colors hover:border-primary/40 hover:text-foreground">
          <Search className="h-4 w-4 shrink-0" />
          <span className="flex-1 truncate text-left">{PLACEHOLDER}</span>
          <kbd className="hidden shrink-0 rounded border bg-muted px-1.5 py-0.5 text-[10px] font-medium md:inline">Ctrl K</kbd>
        </button>
      )}

      <CommandDialog open={open} onOpenChange={setOpen}>
        <CommandInput placeholder={PLACEHOLDER} value={query} onValueChange={setQuery} />
        <CommandList>
          {loading && <div className="px-4 py-3 text-sm text-muted-foreground">Searching…</div>}
          {!loading && <CommandEmpty>{typed.length === 1 ? 'Type at least 2 characters.' : 'Nothing matches that.'}</CommandEmpty>}
          {groups.map((g) => (
            <CommandGroup key={g.kind} heading={g.title}>
              {g.records.map((r) => (
                // The typed words are part of the value: the server already matched the row, so the list keeps it.
                <CommandItem key={`${g.kind}-${r.id}`} value={`${g.kind} ${r.id} ${r.name} ${typed}`} onSelect={() => go(r.link)}>
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-medium">{r.name}</p>
                    {r.detail && <p className="truncate text-xs text-muted-foreground">{r.detail}</p>}
                  </div>
                </CommandItem>
              ))}
            </CommandGroup>
          ))}
          {typed.length >= 2 && me?.role !== 'sales' && (
            <CommandGroup heading="Kynetropo Agent">
              <CommandItem value={`ask agent ${typed}`} onSelect={() => { setOpen(false); askAI(typed) }}>
                <Sparkles className="mr-2 h-4 w-4 shrink-0 text-primary" />Ask Kynetropo Agent: “{typed}”
              </CommandItem>
            </CommandGroup>
          )}
          {[...new Set(shownPages.map((p) => p.group))].map((group) => (
            <CommandGroup key={group} heading={`Go to · ${group}`}>
              {shownPages.filter((p) => p.group === group).map((p) => (
                <CommandItem key={p.to} value={`go ${group} ${p.label} ${typed}`} onSelect={() => go(p.to)}>
                  <p.icon className="mr-2 h-4 w-4 shrink-0" /><span>{p.label}</span>
                </CommandItem>
              ))}
            </CommandGroup>
          ))}
        </CommandList>
      </CommandDialog>
    </>
  )
}
