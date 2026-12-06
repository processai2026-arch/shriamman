import { useRouteLoading } from '@/lib/routeLoading';
import { TableLoaderRow } from '@/components/ui/loader';
import { EmptyRow } from '@/components/ui/empty-state';

interface EmptyTableRowProps {
  colSpan: number;
  message?: string;
  /** A search or filter is on: say nothing matched and offer to clear it. */
  filtered?: boolean;
  onClearFilters?: () => void;
}

/**
 * A list with no rows: the empty-state picture and message. With nothing recorded yet it offers
 * the page's own create button; when a search or filter left nothing, "Clear filters".
 */
export function EmptyTableRow({ colSpan, message = 'No records found', filtered = false, onClearFilters }: EmptyTableRowProps) {
  const waiting = useRouteLoading();
  if (waiting) {
    return <TableLoaderRow colSpan={colSpan} className="py-12" />;
  }
  return filtered
    ? <EmptyRow colSpan={colSpan} kind="no-match" title="No records match" hint="Try another search, or clear the filters." onClear={onClearFilters} />
    : <EmptyRow colSpan={colSpan} title={message} />;
}

export default EmptyTableRow;
