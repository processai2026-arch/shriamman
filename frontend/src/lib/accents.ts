/**
 * The one place a colour is chosen.
 *
 * Colour was being picked per page: nine different tint families across the
 * pages, a separate map in ModulesDialog, another set of hardcoded tile colours
 * on the Inventory dashboard. The same subject came out a different colour
 * depending on which screen you were looking at, which is exactly what stops a
 * palette from becoming a system.
 *
 * Everything decorative now resolves through here. Semantic colour — a status,
 * an overdue balance, a destructive action — is deliberately NOT in this file:
 * it lives on the semantic tokens, so the two systems can never start
 * contradicting each other about what red means.
 */

export type Accent = "sky" | "violet" | "amber" | "emerald" | "rose" | "teal" | "indigo" | "slate" | "orange";

export interface AccentClasses {
  /** Tinted surface, for an icon chip or a tile background. */
  tile: string;
  /** Icon / text on that tint. */
  icon: string;
  /** Border to pair with `tile`. */
  border: string;
}

export const ACCENTS: Record<Accent, AccentClasses> = {
  sky: {
    tile: "bg-sky-50 dark:bg-sky-500/10",
    icon: "text-sky-600 dark:text-sky-400",
    border: "border-sky-200 dark:border-sky-500/20",
  },
  violet: {
    tile: "bg-violet-50 dark:bg-violet-500/10",
    icon: "text-violet-600 dark:text-violet-400",
    border: "border-violet-200 dark:border-violet-500/20",
  },
  amber: {
    tile: "bg-amber-50 dark:bg-amber-500/10",
    icon: "text-amber-600 dark:text-amber-400",
    border: "border-amber-200 dark:border-amber-500/20",
  },
  emerald: {
    tile: "bg-emerald-50 dark:bg-emerald-500/10",
    icon: "text-emerald-600 dark:text-emerald-400",
    border: "border-emerald-200 dark:border-emerald-500/20",
  },
  rose: {
    tile: "bg-rose-50 dark:bg-rose-500/10",
    icon: "text-rose-600 dark:text-rose-400",
    border: "border-rose-200 dark:border-rose-500/20",
  },
  // Added for the Purchase module. The other eight were all spoken for, and
  // two modules sharing a colour in the launcher is two modules that look like
  // one — the launcher lists them side by side.
  orange: {
    tile: "bg-orange-50 dark:bg-orange-500/10",
    icon: "text-orange-600 dark:text-orange-400",
    border: "border-orange-200 dark:border-orange-500/20",
  },
  teal: {
    tile: "bg-teal-50 dark:bg-teal-500/10",
    icon: "text-teal-600 dark:text-teal-400",
    border: "border-teal-200 dark:border-teal-500/20",
  },
  indigo: {
    tile: "bg-indigo-50 dark:bg-indigo-500/10",
    icon: "text-indigo-600 dark:text-indigo-400",
    border: "border-indigo-200 dark:border-indigo-500/20",
  },
  slate: {
    tile: "bg-slate-100 dark:bg-slate-500/10",
    icon: "text-slate-600 dark:text-slate-400",
    border: "border-slate-200 dark:border-slate-500/20",
  },
};

/**
 * What each kind of figure is coloured as, everywhere it appears.
 *
 * Read this as the vocabulary: a number about money coming in is emerald on the
 * Dashboard, on P&L, on Sales Billing and on GST, so the direction registers
 * before the label is read.
 */
export const SUBJECT: Record<string, Accent> = {
  /** Money the business receives. */
  revenue: "emerald",
  /** Money the business pays out. */
  cost: "rose",
  /** Goods held. */
  stock: "teal",
  /** Sales activity. */
  orders: "sky",
  /** People — customers, staff, dealers. */
  people: "violet",
  /** Something owed, or waiting on a decision. */
  pending: "amber",
  /** Anything derived rather than measured — a net, a ratio, a projection. */
  derived: "violet",
  /** Reference data with no business direction of its own. */
  neutral: "slate",
  /** Manufacturing output and production runs. */
  production: "teal",
  /** Stones and breakage tracking. */
  stones: "amber",
};

export const MODULE: Record<string, Accent> = {
  Overview: "sky",
  Inventory: "teal",
  Production: "teal",
  Sales: "sky",
  Delivery: "sky",
  CRM: "violet",
  Finance: "amber",
  HR: "indigo",
  Reports: "rose",
  Branch: "orange",
  Admin: "orange",
  Account: "slate",
  System: "slate",
};

export const accentOf = (a: Accent): AccentClasses => ACCENTS[a];
