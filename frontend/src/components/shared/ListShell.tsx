import { useState, type KeyboardEvent, type ReactNode } from "react";
import { useNavigate } from "react-router-dom";
import { Building2, Check, Pencil, X } from "lucide-react";
import { FilterSelect } from "@/components/shared/FilterSelect";
import { ScrollableX } from "@/components/ui/scrollable-x";
import { SortableHeader } from "@/components/shared/SortableHeader";
import { TableSkeleton } from "@/components/shared/TableSkeleton";
import { EmptyTableRow } from "@/components/shared/EmptyTableRow";
import { PaginationBar } from "@/components/shared/PaginationBar";
import { RowActionsMenu } from "@/components/shared/RowActionsMenu";
import { SearchInput } from "@/components/shared/SearchInput";
import { NativeSelect } from "@/components/shared/Field";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ROW_OPEN_CLASS, rowOpenProps } from "@/lib/rowNav";
import { cellText, sortableText, type SortValue } from "@/lib/cellSort";
import type { ServerList } from "@/hooks/useServerList";
import { cn } from "@/lib/utils";
import { Loader, RefreshLoader } from '@/components/ui/loader'

/** One value a row can change in place. */
export interface CellEdit<T> {
  /** The field sent to the API. */
  field: string;
  value: (row: T) => string | number | null | undefined;
  type?: "text" | "number" | "date" | "datetime-local" | "select";
  options?: ReadonlyArray<{ value: string | number; label: string }>;
  placeholder?: string;
  /** Names the input for screen readers; defaults to the column label. */
  label?: string;
  required?: boolean;
}

export type RowChanges = Record<string, string | number | null>;

export interface Column<T> {
  key: string;
  label: string;
  sortKey?: string;
  /** What the column sorts by when the page has no sort of its own; defaults to the text the cell shows. */
  sortValue?: (row: T) => SortValue;
  /** False for a column that makes no sense to sort (a button, a thumbnail). */
  sortable?: boolean;
  align?: "left" | "right" | "center";
  className?: string;
  render: (row: T) => ReactNode;
  /** The value(s) this column lets a row edit in place. */
  edit?: CellEdit<T> | CellEdit<T>[];
}

const editsOf = <T,>(c: Column<T>): CellEdit<T>[] => (!c.edit ? [] : Array.isArray(c.edit) ? c.edit : [c.edit]);
const str = (v: unknown) => (v === null || v === undefined ? "" : String(v));

/**
 * The list-page register: one card holding the
 * filter bar, a ScrollableX table with sortable headers, 5 skeleton rows, the
 * empty row, rows that open the record, an optional ⋮ actions column, and the
 * pager. Put it inside `RecordListPage` so `record-list.css` gives it the
 * register's row height, type scale, discs and pills.
 *
 * With `onSaveRow`, each row gets a pencil: the columns that have an `edit`
 * turn into inputs in place, Enter (or ✓) saves only what changed, Esc (or ✕)
 * puts the row back.
 */
export function ListShell<T extends { id?: number | string }>({
  list,
  columns: pageColumns,
  searchPlaceholder,
  filters,
  rowHref,
  onRowClick,
  rowActions,
  rowLabel,
  empty = "No records found",
  itemLabel = "records",
  toolbar,
  rowClassName,
  onEditRow,
  onSaveRow,
  canEditRow,
}: {
  list: ServerList<T>;
  columns: Column<T>[];
  searchPlaceholder?: string;
  filters?: ReactNode;
  rowHref?: (row: T) => string | null;
  /** For records with no page of their own: the row opens a preview instead. */
  onRowClick?: (row: T) => void;
  /** Menu items (DropdownMenuItem) for the row's ⋮ menu; null for none. */
  rowActions?: (row: T) => ReactNode;
  /** Names a row for the ⋮ button's screen-reader label. */
  rowLabel?: (row: T) => string;
  empty?: string;
  itemLabel?: string;
  toolbar?: ReactNode;
  rowClassName?: (row: T) => string | undefined;
  /** Saves an inline edit; resolve true when saved (the row closes), false to keep it open. */
  onEditRow?: (row: T) => void;
  onSaveRow?: (row: T, changes: RowChanges) => Promise<boolean>;
  /** Rows that may not be edited (a cancelled bill, a posted entry) return false. */
  canEditRow?: (row: T) => boolean;
}) {
  const navigate = useNavigate();
  // Seen across all branches, every row names its branch, and the list can be narrowed to one.
  const isAllBranches = false; const branches: string[] = []; // one mill, no branches
  const branchOf = isAllBranches ? list.branchOf : undefined;
  const columns: Column<T>[] = branchOf && !pageColumns.some((c) => c.key === "branch" || c.label === "Branch")
    ? [pageColumns[0], { key: "branch", label: "Branch", render: (r: T) => branchOf(r) || "—" }, ...pageColumns.slice(1)].filter(Boolean) as Column<T>[]
    : pageColumns;
  const branchFilter = branchOf && !list.ownBranchFilter && (list.branchOptions?.length ?? 0) > 1 ? (
    <FilterSelect icon={Building2} value={list.filters.branch ?? ""} onChange={(v) => list.setFilter("branch", v)} allLabel="All branches"
      options={(list.branchOptions ?? []).map((b) => ({ value: b, label: b }))} />
  ) : branchOf && !list.ownBranchFilter && list.initialLoading && branches.length > 1 ? (
    <FilterSelect icon={Building2} value="" onChange={() => {}} allLabel="All branches" options={[]} />
  ) : null;
  const [editing, setEditing] = useState<string | null>(null);
  const [draft, setDraft] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const p = list.pagination;
  const editable = !!onSaveRow && columns.some((c) => c.edit);
  const hasActions = !!rowActions || editable;
  const colCount = columns.length + (hasActions ? 1 : 0);

  // Every column sorts: by the page's own key, else by the value it shows.
  if (list.columnSorters) {
    const extra: Record<string, (row: T) => SortValue> = {};
    for (const c of columns) {
      if (c.sortKey || c.sortable === false) continue;
      extra[c.key] = c.sortValue ?? ((row: T) => sortableText(cellText(c.render(row))));
    }
    list.columnSorters.current = extra;
  }
  const sortKeyOf = (c: Column<T>) => c.sortKey ?? (list.columnSorters && c.sortable !== false ? c.key : undefined);

  const rowKey = (row: T, i: number) => String(row.id ?? i);

  const startEdit = (row: T, i: number) => {
    if (onEditRow) { onEditRow(row); return; }
    const d: Record<string, string> = {};
    for (const c of columns) for (const e of editsOf(c)) d[e.field] = str(e.value(row));
    setDraft(d);
    setEditing(rowKey(row, i));
  };
  const cancel = () => { setEditing(null); setDraft({}); };

  const save = async (row: T) => {
    if (!onSaveRow) return;
    const changes: RowChanges = {};
    for (const c of columns) {
      for (const e of editsOf(c)) {
        const now = (draft[e.field] ?? "").trim();
        if (now === str(e.value(row)).trim()) continue;
        if (e.required && !now) return void document.getElementById(`edit-${e.field}`)?.focus();
        changes[e.field] = e.type === "number" ? (now === "" ? null : Number(now)) : now === "" ? null : now;
      }
    }
    if (Object.keys(changes).length === 0) return cancel();
    setSaving(true);
    try {
      if (await onSaveRow(row, changes)) cancel();
    } finally {
      setSaving(false);
    }
  };

  const keys = (row: T) => (e: KeyboardEvent) => {
    e.stopPropagation();
    if (e.key === "Enter" && !(e.target instanceof HTMLTextAreaElement)) { e.preventDefault(); void save(row); }
    if (e.key === "Escape") { e.preventDefault(); cancel(); }
  };

  const editor = (row: T, e: CellEdit<T>, label: string) => {
    const value = draft[e.field] ?? "";
    const set = (v: string) => setDraft((d) => ({ ...d, [e.field]: v }));
    if (e.type === "select") {
      return <NativeSelect value={value} options={e.options ?? []} placeholder={e.placeholder ?? "Select"} onChange={set} className="h-8 min-w-[8rem]" />;
    }
    return (
      <Input
        id={`edit-${e.field}`}
        type={e.type === "number" ? "number" : e.type === "datetime-local" ? "datetime-local" : e.type === "date" ? "date" : "text"}
        value={value}
        onChange={(ev) => set(ev.target.value)}
        onKeyDown={keys(row)}
        placeholder={e.placeholder}
        aria-label={e.label ?? label}
        className="h-8 min-w-[7rem] text-sm"
      />
    );
  };

  return (
    <div data-list-card="" data-keyboard-list-state={JSON.stringify([list.search, list.filters, list.page, list.sort, list.dir])} className="bg-card rounded-xl border shadow-sm">
      {/* No strip at all for a register with nothing to filter (recent
          movements): an empty 4.6rem bar reads as a control that failed to load. */}
      {(filters || branchFilter || searchPlaceholder !== undefined || toolbar || list.isFiltered) && (
        <div data-list-filters="" className="p-4 border-b flex flex-wrap items-center gap-3">
          {branchFilter}
          {filters}
          {searchPlaceholder !== undefined && (
            <SearchInput
              placeholder={searchPlaceholder}
              value={list.search}
              onChange={(e) => list.setSearch(e.target.value)}
              containerClassName="w-full sm:w-auto sm:min-w-[15rem] sm:flex-1"
            />
          )}
          {list.isFiltered && (
            <Button variant="ghost" size="sm" onClick={list.clearFilters}>
              Clear
            </Button>
          )}
          {toolbar && <div className="ml-auto flex items-center gap-2">{toolbar}</div>}
        </div>
      )}
      {/* A refresh keeps the rows on screen; the loader sits in the table's corner meanwhile. */}
      <div className="relative">
      <RefreshLoader show={list.loading && !list.initialLoading} />
      <ScrollableX>
        <table className="w-full text-sm">
          <thead>
            <tr className="border-b bg-muted/50">
              {columns.map((c) => (
                <SortableHeader
                  key={c.key}
                  label={c.label}
                  sortKey={sortKeyOf(c)}
                  activeSort={list.sort}
                  dir={list.dir}
                  onSort={list.toggleSort}
                  align={c.align}
                  className="whitespace-nowrap"
                />
              ))}
              {hasActions && <th data-list-actions="" className="text-xs font-medium uppercase tracking-wider text-muted-foreground">Actions</th>}
            </tr>
          </thead>
          <tbody>
            {list.initialLoading ? (
              <TableSkeleton cols={colCount} />
            ) : list.rows.length === 0 ? (
              <EmptyTableRow colSpan={colCount} message={empty} filtered={list.isFiltered} onClearFilters={list.clearFilters} />
            ) : (
              list.rows.map((row, i) => {
                const k = rowKey(row, i);
                const isEditing = editing === k;
                const href = rowHref?.(row);
                const actions = rowActions?.(row);
                const open = isEditing ? null : href ? () => navigate(href) : onRowClick ? () => onRowClick(row) : null;
                const mayEdit = editable && (!canEditRow || canEditRow(row));
                return (
                  <tr
                    key={k}
                    className={cn("border-b hover:bg-muted/30 transition-colors animate-in fade-in-0 duration-300", open && ROW_OPEN_CLASS, isEditing && "bg-primary/5 hover:bg-primary/5", rowClassName?.(row), list.loading && "opacity-70")}
                    {...(open ? rowOpenProps(open) : {})}
                  >
                    {columns.map((c) => {
                      const edits = isEditing ? editsOf(c) : [];
                      return (
                        <td
                          key={c.key}
                          className={cn(
                            "py-3 px-4 text-card-foreground align-top",
                            c.align === "right" && "text-right tabular-nums",
                            c.align === "center" && "text-center",
                            c.className,
                            edits.length > 0 && "py-2",
                          )}
                        >
                          {edits.length > 0 ? (
                            <div className="flex flex-col gap-1.5" onClick={(e) => e.stopPropagation()} role="presentation">
                              {edits.map((e) => <div key={e.field}>{editor(row, e, c.label)}</div>)}
                            </div>
                          ) : (
                            c.render(row)
                          )}
                        </td>
                      );
                    })}
                    {hasActions && (
                      <td data-list-actions="">
                        <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} role="presentation">
                          {isEditing ? (
                            <>
                              <Button type="button" size="icon" className="h-8 w-8" disabled={saving} onClick={() => void save(row)} aria-label="Save changes" title="Save (Enter)">
                                {saving ? <Loader /> : <Check className="h-4 w-4" />}
                              </Button>
                              <Button type="button" size="icon" variant="ghost" className="h-8 w-8" disabled={saving} onClick={cancel} aria-label="Cancel editing" title="Cancel (Esc)">
                                <X className="h-4 w-4" />
                              </Button>
                            </>
                          ) : (
                            <>
                              {mayEdit && (
                                <Button type="button" size="icon" variant="ghost" className="h-8 w-8 text-muted-foreground hover:text-primary"
                                  disabled={editing !== null} onClick={() => startEdit(row, i)}
                                  aria-label={`Edit ${rowLabel?.(row) ?? "this row"}`} title={onEditRow ? "Edit record" : "Edit in the row"}>
                                  <Pencil className="h-4 w-4" />
                                </Button>
                              )}
                              {actions && <RowActionsMenu ariaLabel={`Actions for ${rowLabel?.(row) ?? "this row"}`}>{actions}</RowActionsMenu>}
                            </>
                          )}
                        </div>
                      </td>
                    )}
                  </tr>
                );
              })
            )}
          </tbody>
        </table>
      </ScrollableX>
      </div>
      {p && (
        <div className="p-4 border-t">
          <PaginationBar
            page={list.page}
            totalPages={p.total_pages}
            total={p.total}
            onPage={list.setPage}
            perPage={list.perPage}
            onPerPage={list.setPerPage}
            itemLabel={itemLabel}
            loading={list.loading}
          />
        </div>
      )}
    </div>
  );
}

export default ListShell;
