import { Link } from 'react-router-dom'
import { ArrowUpRight } from 'lucide-react'
import { Columns } from '@/components/charts'
import { inr, num } from '@/lib/format'
import type { Card } from './Cards'

/**
 * A chart the ERP built for the agent (read_data with show). Every figure was computed and formatted on the server;
 * this only draws it, in the dashboard's chart style and its validated --viz-1 / --viz-2 pair. Each chart also opens
 * as a plain table, and every mark has a hover title with its value.
 */
type Row = { key: string; label: string; v: number; v2?: number; display: string; display2?: string; highlight?: boolean }

const shell = 'overflow-hidden rounded-xl border bg-card'

/** The same formatting as the server: one scale per chart (card.scale "t" puts every weight in tonnes). */
function formatter(unit: string, tonnes: boolean) {
  const t = (n: number) => `${num(n / 1000, 2).replace(/\.?0+$/, '')} t`
  return (n: number) => unit === 'inr' ? inr(n) : unit === 'kg' ? (tonnes ? t(n) : `${num(n)} kg`) : num(n)
}

export function ViewCard({ c }: { c: Card }) {
  const rows: Row[] = c.rows ?? []
  const format = formatter(String(c.unit), c.scale === 't')
  const asOf = c.as_of ? new Date(c.as_of).toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' }) : ''
  const empty = 'No figures for this choice.'
  const chart = (() => {
    switch (c.kind) {
      case 'columns': return <Columns data={rows.map((r) => ({ key: r.key, label: shortDay(r.label), value: r.v }))} format={format} height={110} />
      case 'line': return <Line rows={rows} format={format} />
      case 'compare': return <Compare rows={rows} labels={[String(c.measure), String(c.compare)]} />
      case 'kpis': return <Tiles c={c} rows={rows} />
      case 'table': return <Table rows={rows} c={c} />
      default: return <Bars rows={rows} />
    }
  })()
  return (
    <figure className={shell} aria-label={String(c.title)}>
      <figcaption className="flex items-start justify-between gap-2 border-b px-3 py-2">
        <span className="min-w-0">
          <span className="block text-sm font-semibold">{c.title}</span>
          <span className="block text-[11px] text-muted-foreground">From the ERP{asOf ? ` at ${asOf}` : ''} · total {c.total}</span>
        </span>
        {c.link && <Link to={String(c.link)} className="flex shrink-0 items-center gap-0.5 text-xs font-medium text-primary hover:underline">Open<ArrowUpRight className="h-3 w-3" /></Link>}
      </figcaption>
      <div className="px-3 py-3">{rows.length ? chart : <p className="py-6 text-center text-sm text-muted-foreground">{empty}</p>}</div>
      {c.facts?.[0] && <p className="border-t px-3 py-2 text-xs text-muted-foreground">{c.facts[0]}</p>}
      {c.kind !== 'table' && rows.length > 0 && <details className="border-t px-3 py-1.5 text-xs">
        <summary className="cursor-pointer text-muted-foreground">Table view</summary>
        <div className="mt-2"><Table rows={rows} c={c} /></div>
      </details>}
    </figure>
  )
}

function shortDay(label: string) {
  return /^\d{4}-\d{2}-\d{2}$/.test(label) ? new Date(label).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }) : label
}

/** Change over days: a 2px line with 8px markers, each with its value on hover, the latest value labelled. */
function Line({ rows, format }: { rows: Row[]; format: (n: number) => string }) {
  const w = 300, h = 110, pad = 6
  const values = rows.map((r) => r.v)
  const min = Math.min(0, ...values), max = Math.max(1, ...values)
  const x = (i: number) => pad + (rows.length === 1 ? (w - 2 * pad) / 2 : (i * (w - 2 * pad)) / (rows.length - 1))
  const y = (v: number) => h - pad - ((v - min) / (max - min || 1)) * (h - 2 * pad)
  const last = rows[rows.length - 1]
  return (
    <div>
      <svg viewBox={`0 0 ${w} ${h}`} className="h-28 w-full overflow-visible" role="img" aria-label={`Line from ${rows[0]?.label} to ${last?.label}`}>
        {min < 0 && <line x1={0} x2={w} y1={y(0)} y2={y(0)} stroke="hsl(var(--border))" strokeWidth={1} />}
        <line x1={0} x2={w} y1={h - pad} y2={h - pad} stroke="hsl(var(--border))" strokeWidth={1} />
        <polyline fill="none" stroke="var(--viz-1)" strokeWidth={2} strokeLinejoin="round" points={rows.map((r, i) => `${x(i)},${y(r.v)}`).join(' ')} />
        {rows.map((r, i) => (
          <g key={r.key}>
            <circle cx={x(i)} cy={y(r.v)} r={8} fill="transparent"><title>{`${shortDay(r.label)}: ${r.display}`}</title></circle>
            <circle cx={x(i)} cy={y(r.v)} r={r.highlight ? 5 : 4} fill="var(--viz-1)" stroke="hsl(var(--card))" strokeWidth={2} pointerEvents="none" />
          </g>
        ))}
      </svg>
      <div className="mt-1 flex justify-between text-[11px] text-muted-foreground">
        <span>{shortDay(rows[0]?.label ?? '')}</span>
        <span className="font-semibold text-foreground">{last ? `${shortDay(last.label)}: ${format(last.v)}` : ''}</span>
      </div>
    </div>
  )
}

/** Ranked names: the full name above a thin bar, its value at the end, so a long party name is never cut short in the chat. */
function Bars({ rows }: { rows: Row[] }) {
  const max = Math.max(1, ...rows.map((r) => r.v))
  return (
    <ul className="space-y-2">
      {rows.map((r) => (
        <li key={r.key} className={r.highlight ? 'rounded-md bg-muted/60 px-1' : undefined} title={`${r.label}: ${r.display}`}>
          <span className={r.highlight ? 'block text-xs font-semibold text-foreground' : 'block text-xs text-muted-foreground'}>{r.label}</span>
          <span className="mt-[2px] flex items-center gap-2">
            <span className="relative h-2.5 flex-1"><span className="absolute inset-y-0 left-0 rounded-r-[4px]" style={{ width: `${(Math.max(0, r.v) / max) * 100}%`, minWidth: r.v > 0 ? 4 : 0, background: 'var(--viz-1)' }} /></span>
            <span className="w-20 shrink-0 text-right text-xs font-semibold tabular-nums">{r.display}</span>
          </span>
        </li>
      ))}
    </ul>
  )
}

/** Two measures in the same unit, a thin bar each per row, 2px apart, with a legend. */
function Compare({ rows, labels }: { rows: Row[]; labels: [string, string] }) {
  const max = Math.max(1, ...rows.flatMap((r) => [r.v, r.v2 ?? 0]))
  return (
    <div className="space-y-2">
      <div className="flex gap-4 text-xs text-muted-foreground">
        {labels.map((l, i) => <span key={l} className="flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm" style={{ background: i ? 'var(--viz-2)' : 'var(--viz-1)' }} />{l}</span>)}
      </div>
      <ul className="space-y-2">
        {rows.map((r) => (
          <li key={r.key} className={r.highlight ? 'rounded-md bg-muted/60 px-1' : undefined}>
            <span className="block truncate text-xs text-muted-foreground">{r.label}</span>
            {[[r.v, r.display, 'var(--viz-1)', labels[0]], [r.v2 ?? 0, r.display2 ?? '', 'var(--viz-2)', labels[1]]].map(([v, d, color, name]) => (
              <span key={String(name)} className="mt-[2px] flex items-center gap-2" title={`${r.label}, ${name}: ${d}`}>
                <span className="relative h-2.5 flex-1"><span className="absolute inset-y-0 left-0 rounded-r-[4px]" style={{ width: `${(Math.max(0, Number(v)) / max) * 100}%`, minWidth: Number(v) ? 4 : 0, background: String(color) }} /></span>
                <span className="w-20 shrink-0 text-right text-xs font-semibold tabular-nums">{d}</span>
              </span>
            ))}
          </li>
        ))}
      </ul>
    </div>
  )
}

/** Headline figures: the total, the top row and how many rows. */
function Tiles({ c, rows }: { c: Card; rows: Row[] }) {
  const top = rows.find((r) => r.key !== 'other')
  const tiles: [string, string, string?][] = [[`Total ${String(c.measure).toLowerCase()}`, String(c.total)], ['Rows', String(rows.filter((r) => r.key !== 'other').length)]]
  if (top) tiles.splice(1, 0, ['Top', top.display, top.label])
  return (
    <div className="grid grid-cols-3 gap-2">
      {tiles.map(([label, value, sub]) => (
        <div key={label} className="rounded-lg border bg-background px-2.5 py-2">
          <div className="text-[11px] text-muted-foreground">{label}</div>
          <div className="text-base font-semibold tabular-nums">{value}</div>
          {sub && <div className="truncate text-[11px] text-muted-foreground" title={sub}>{sub}</div>}
        </div>
      ))}
    </div>
  )
}

function Table({ rows, c }: { rows: Row[]; c: Card }) {
  return (
    <table className="w-full text-xs">
      <thead><tr className="text-muted-foreground"><th className="py-1 text-left font-medium">Name</th><th className="py-1 text-right font-medium">{c.measure}</th>
        {c.compare && <th className="py-1 text-right font-medium">{c.compare}</th>}</tr></thead>
      <tbody>{rows.map((r) => (
        <tr key={r.key} className={r.highlight ? 'bg-muted/60 font-semibold' : undefined}>
          <td className="py-1 pr-2">{shortDay(r.label)}</td><td className="py-1 text-right tabular-nums">{r.display}</td>
          {c.compare && <td className="py-1 text-right tabular-nums">{r.display2}</td>}
        </tr>
      ))}</tbody>
    </table>
  )
}
