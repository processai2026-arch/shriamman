import type { LucideIcon, LucideProps } from "lucide-react";
import type { ReactNode } from "react";
import { cn } from "@/lib/utils";
import { ACCENTS, type Accent } from "@/lib/accents";
import { useRouteLoading } from "@/lib/routeLoading";

export type StatAccent = Accent;

const TONE_TO_ACCENT: Record<string, Accent> = {
  primary: 'sky', success: 'emerald', warning: 'amber', destructive: 'rose', info: 'teal',
};

interface StatCardProps {
  // New API (required)
  title?: string;
  value?: string | number;
  subtitle?: string;
  icon?: LucideIcon | ReactNode;
  accent?: Accent;
  surface?: "card" | "tint";
  subtitleColor?: "primary" | "muted";
  // Legacy API aliases
  label?: string;
  tone?: string;
  sub?: string;
}

export function StatCard({
  title, label, value, subtitle, sub, icon, accent, surface = "card", tone, subtitleColor = "primary",
}: StatCardProps) {
  const displayTitle = title ?? label ?? '';
  const displayValue = value != null ? String(value) : '—';
  const displaySub = subtitle ?? sub;
  const resolvedAccent: Accent = accent ?? (tone ? (TONE_TO_ACCENT[tone] ?? 'sky') : 'sky');
  const a = ACCENTS[resolvedAccent];
  const tinted = surface === "tint";
  // A screen just opened: no "0" or "₹0.00" before its figures arrive.
  const waiting = useRouteLoading();

  // Resolve icon — accept both component ref and JSX element
  let IconEl: ReactNode = null;
  if (icon) {
    if (typeof icon === 'function' || (typeof icon === 'object' && icon !== null && '$$typeof' in icon && typeof (icon as Record<string, unknown>).$$typeof === 'symbol' && 'displayName' in icon)) {
      const Icon = icon as LucideIcon;
      IconEl = <Icon className={cn(tinted ? "h-6 w-6" : "h-5 w-5", a.icon)} />;
    } else {
      IconEl = icon as ReactNode;
    }
  }
  return (
    <div
      data-stat-card=""
      className={cn(
        "rounded-xl border p-5 shadow-sm transition-shadow hover:shadow-md",
        tinted
          ? cn("flex items-center gap-4", a.tile, a.border)
          : "bg-card",
      )}
    >
      {tinted && IconEl && (
        <div data-stat-icon="" className={cn("grid h-12 w-12 shrink-0 place-items-center rounded-xl bg-card shadow-sm", a.icon)}>
          {IconEl}
        </div>
      )}

      <div className="min-w-0 flex-1">
        {/* The icon sits beside the title, so the number below gets the card's full width. */}
        <div className="flex items-center justify-between gap-3">
          <p data-stat-label="" className="text-sm text-muted-foreground truncate">{displayTitle}</p>
          {!tinted && IconEl && (
            <div data-stat-icon="" className={cn("grid h-10 w-10 shrink-0 place-items-center rounded-xl", a.tile, a.icon)}>
              {IconEl}
            </div>
          )}
        </div>
        {waiting ? (
          // A still, soft bar where the figure will be — no loader in every card; the page has one.
          <span className="mt-1 flex h-8 items-center" aria-hidden><span className="h-5 w-24 rounded-md bg-muted/60" /></span>
        ) : (
          <p className="text-2xl font-bold mt-1 text-card-foreground tabular-nums truncate animate-in fade-in-0 duration-300" title={displayValue}>{displayValue}</p>
        )}
        <p
          className={cn(
            "text-xs mt-1 truncate",
            waiting && "invisible",
            subtitleColor === "muted"
              ? "text-muted-foreground"
              : tinted ? a.icon : "text-primary",
          )}
          title={displaySub}
        >
          {displaySub ?? "\u00A0"}
        </p>
      </div>
    </div>
  );
}

export default StatCard;
