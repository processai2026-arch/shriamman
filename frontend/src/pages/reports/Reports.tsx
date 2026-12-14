import { useState } from 'react'
import { useNavigate, Link } from 'react-router-dom'
import { Award, LayoutGrid, Star } from 'lucide-react'
import { Page, PageHeader } from '@/components/page'
import { SearchInput } from '@/components/shared/SearchInput'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/contexts/Auth'
import { cn } from '@/lib/utils'
import { CATEGORIES, REPORTS, type ReportDef } from './catalog'

const FAV_KEY = 'amman_report_favourites'
const PERIOD: Record<string, string> = { range: 'By date range', asof: 'As on a date', month: 'By month', fy: 'By financial year', none: 'As of now' }

function loadFavourites(): string[] {
  try { const v = JSON.parse(localStorage.getItem(FAV_KEY) ?? '[]'); return Array.isArray(v) ? v.filter((x) => typeof x === 'string') : [] } catch { return [] }
}

/**
 * The report centre, laid out like Diamond Fencing's: categories down the left (with All and Favourites),
 * the reports on the right with what each covers and its period, and a search across all of them.
 */
export default function Reports() {
  const nav = useNavigate()
  const { me, seesMoney, isOwner } = useAuth()
  const [search, setSearch] = useState('')
  const [cat, setCat] = useState('all')
  const [favs, setFavs] = useState<string[]>(loadFavourites)
  const needle = search.trim().toLowerCase()
  const mine = REPORTS.filter((r) => !r.money || seesMoney)

  const toggleFav = (key: string) => {
    const next = favs.includes(key) ? favs.filter((k) => k !== key) : [...favs, key]
    setFavs(next)
    try { localStorage.setItem(FAV_KEY, JSON.stringify(next)) } catch { /* private window: lasts this visit only */ }
  }

  const counts: Record<string, number> = { all: mine.length, favourites: mine.filter((r) => favs.includes(r.key)).length }
  for (const c of CATEGORIES) counts[c.key] = mine.filter((r) => r.category === c.key).length
  const visible = mine
    .filter((r) => cat === 'all' || (cat === 'favourites' ? favs.includes(r.key) : r.category === cat))
    .filter((r) => !needle || `${r.title} ${r.description}`.toLowerCase().includes(needle))
  const sections = CATEGORIES.map((c) => ({ ...c, rows: visible.filter((r) => r.category === c.key) })).filter((s) => s.rows.length)
  const menu = [{ key: 'all', title: 'All reports', icon: LayoutGrid }, { key: 'favourites', title: 'Favourites', icon: Star }, ...CATEGORIES.filter((c) => counts[c.key])]

  return (
    <Page>
      <PageHeader title="Reports" sub="Pick a report, choose the period, then print it or save it to Excel"
        actions={<div className="flex flex-wrap items-center gap-2">
          {(isOwner || me?.role === 'manager') && <Button asChild variant="outline"><Link to="/reports/staff-kpi"><Award className="h-4 w-4 text-primary" />Staff KPI & Batta</Link></Button>}
          <SearchInput value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search reports…" containerClassName="w-full sm:w-64" />
        </div>} />
      <div className="grid gap-5 lg:grid-cols-[240px_minmax(0,1fr)]">
        <nav aria-label="Report categories" className="flex gap-1 overflow-x-auto rounded-xl border bg-card p-2 shadow-sm lg:flex-col lg:self-start">
          {menu.map((n) => (
            <button key={n.key} type="button" onClick={() => setCat(n.key)}
              className={cn('flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 text-left text-sm transition-colors',
                cat === n.key ? 'bg-primary/10 font-semibold text-primary' : 'text-muted-foreground hover:bg-muted hover:text-foreground')}>
              <n.icon className="h-4 w-4 shrink-0" />
              <span className="flex-1 whitespace-nowrap">{n.title}</span>
              <span className="shrink-0 pl-2 text-xs tabular-nums">{counts[n.key] ?? 0}</span>
            </button>
          ))}
        </nav>
        <div className="min-w-0 space-y-5">
          {!sections.length ? (
            <p className="rounded-xl border bg-card py-12 text-center text-sm text-muted-foreground">
              {cat === 'favourites' && !needle ? 'No favourites yet. Tap the star beside a report to keep it here.' : `Nothing matches “${search.trim()}”.`}
            </p>
          ) : sections.map((s) => (
            <section key={s.key} className="overflow-hidden rounded-xl border bg-card shadow-sm">
              <h2 className="border-b bg-muted/40 px-4 py-2.5 text-sm font-semibold text-foreground">{s.title}</h2>
              <ul className="divide-y">
                {s.rows.map((r) => <ReportRow key={r.key} report={r} fav={favs.includes(r.key)} onFav={() => toggleFav(r.key)} onOpen={() => nav(`/reports/${r.key}`)} />)}
              </ul>
            </section>
          ))}
        </div>
      </div>
    </Page>
  )
}

function ReportRow({ report, fav, onFav, onOpen }: { report: ReportDef; fav: boolean; onFav: () => void; onOpen: () => void }) {
  const Icon = report.icon
  return (
    <li className="group flex items-center gap-3 px-4 py-3 hover:bg-muted/30">
      <button type="button" onClick={onFav} aria-pressed={fav} aria-label={fav ? `Remove ${report.title} from favourites` : `Add ${report.title} to favourites`}
        className="rounded p-1 text-muted-foreground hover:text-amber-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
        <Star className={cn('h-4 w-4', fav && 'fill-amber-400 text-amber-500')} />
      </button>
      <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary/10"><Icon className="h-4 w-4 text-primary" /></span>
      <button type="button" onClick={onOpen} className="min-w-0 flex-1 rounded text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
        <span className="block font-medium text-primary group-hover:underline">{report.title}</span>
        <span className="block truncate text-xs text-muted-foreground">{report.description}</span>
      </button>
      <span className="hidden shrink-0 rounded-md border bg-muted px-2 py-0.5 text-xs text-muted-foreground sm:inline">{PERIOD[report.period]}</span>
    </li>
  )
}
