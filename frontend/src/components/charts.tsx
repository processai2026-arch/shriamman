import type { ReactNode } from "react";
import { Link } from "react-router-dom";
import { cn } from "@/lib/utils";

/**
 * The dashboard's charts, drawn as plain HTML so every bar is a link: the chart
 * shows the picture, a click opens the page with the full list. Thin bars with
 * a rounded end, the number printed beside each (so colour is never the only
 * cue), and the series colours come from --viz-1 / --viz-2 (validated pair).
 */

export interface BarDatum { key: string; label: string; value: number; to?: string; hint?: string }

/** One series, one bar per row — "how many garments at each step". */
export function HBarList({ data, empty, format = String }: { data: BarDatum[]; empty: string; format?: (n: number) => string }) {
  const max = Math.max(1, ...data.map((d) => d.value));
  if (data.every((d) => d.value === 0)) return <p className="py-8 text-center text-sm text-muted-foreground">{empty}</p>;
  return (
    <ul className="space-y-1">
      {data.map((d) => (
        <li key={d.key}>
          <Row to={d.to} title={d.hint ?? `${d.label}: ${format(d.value)}`}>
            <span className="w-36 shrink-0 truncate text-sm text-muted-foreground">{d.label}</span>
            <span className="relative h-3 flex-1">
              <span className="absolute inset-y-0 left-0 rounded-r-[4px]" style={{ width: `${(d.value / max) * 100}%`, minWidth: d.value ? 4 : 0, background: "var(--viz-1)" }} />
            </span>
            <span className="min-w-16 shrink-0 whitespace-nowrap text-right text-sm font-semibold tabular-nums">{format(d.value)}</span>
          </Row>
        </li>
      ))}
    </ul>
  );
}

export interface StackDatum { key: string; label: string; a: number; b: number; to?: string }

/** Two series stacked per row (assigned + stitching per tailor), with a legend. */
export function HStackList({ data, labels, empty }: { data: StackDatum[]; labels: [string, string]; empty: string }) {
  const max = Math.max(1, ...data.map((d) => d.a + d.b));
  if (data.length === 0) return <p className="py-8 text-center text-sm text-muted-foreground">{empty}</p>;
  return (
    <div className="space-y-3">
      <Legend items={[[labels[0], "var(--viz-1)"], [labels[1], "var(--viz-2)"]]} />
      <ul className="space-y-1">
        {data.map((d) => (
          <li key={d.key}>
            <Row to={d.to} title={`${d.label}: ${d.a} ${labels[0].toLowerCase()}, ${d.b} ${labels[1].toLowerCase()}`}>
              <span className="w-36 shrink-0 truncate text-sm text-muted-foreground">{d.label}</span>
              <span className="flex h-3 flex-1 gap-[2px]">
                {d.a > 0 && <span className="h-full" style={{ width: `${(d.a / max) * 100}%`, background: "var(--viz-1)", borderRadius: d.b ? 0 : "0 4px 4px 0" }} />}
                {d.b > 0 && <span className="h-full rounded-r-[4px]" style={{ width: `${(d.b / max) * 100}%`, background: "var(--viz-2)" }} />}
              </span>
              <span className="w-16 shrink-0 text-right text-sm tabular-nums"><b>{d.a}</b> · <b>{d.b}</b></span>
            </Row>
          </li>
        ))}
      </ul>
    </div>
  );
}

export interface ColumnDatum { key: string; label: string; sub?: string; value: number; to?: string; tone?: "danger" }

/** Upright columns for a run of days, the number above each and the day below. */
export function Columns({ data, format = String, height = 140 }: { data: ColumnDatum[]; format?: (n: number) => string; height?: number }) {
  const max = Math.max(1, ...data.map((d) => d.value));
  return (
    <div className="flex items-end gap-2" style={{ height: height + 44 }}>
      {data.map((d) => {
        const col = (
          <>
            <span className={cn("text-xs font-semibold tabular-nums", d.tone === "danger" && "text-destructive")}>{d.value ? format(d.value) : ""}</span>
            <span className="flex w-full items-end justify-center" style={{ height }}>
              <span className="w-full max-w-10 rounded-t-[4px]" style={{ height: `${(d.value / max) * 100}%`, minHeight: d.value ? 4 : 0, background: d.tone === "danger" ? "hsl(var(--destructive))" : "var(--viz-1)" }} />
            </span>
            <span className="mt-1 border-t pt-1 text-center text-[11px] leading-tight text-muted-foreground">
              <span className={cn("block font-medium", d.tone === "danger" ? "text-destructive" : "text-foreground")}>{d.label}</span>
              {d.sub}
            </span>
          </>
        );
        const look = "flex min-w-0 flex-1 flex-col items-center rounded-md px-0.5 pt-1 transition-colors hover:bg-muted/60";
        const title = `${d.label}${d.sub ? ` ${d.sub}` : ""}: ${format(d.value)}`;
        return d.to ? <Link key={d.key} to={d.to} title={title} className={look}>{col}</Link> : <div key={d.key} title={title} className={look}>{col}</div>;
      })}
    </div>
  );
}

function Legend({ items }: { items: [string, string][] }) {
  return (
    <div className="flex flex-wrap gap-4 text-xs text-muted-foreground">
      {items.map(([label, color]) => (
        <span key={label} className="inline-flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm" style={{ background: color }} />{label}</span>
      ))}
    </div>
  );
}

function Row({ to, title, children }: { to?: string; title: string; children: ReactNode }) {
  const look = "flex items-center gap-3 rounded-md px-2 py-1.5 transition-colors";
  return to
    ? <Link to={to} title={title} className={cn(look, "hover:bg-muted/60")}>{children}</Link>
    : <div title={title} className={look}>{children}</div>;
}
