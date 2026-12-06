import { TableLoaderRow } from '@/components/ui/loader';

interface TableSkeletonProps {
  /** Kept for older callers; the table shows one loader row whatever the count. */
  rows?: number;
  cols: number;
  colWidths?: string[];
}

/** A table body still loading: one row across every column with the shared loader in the middle. */
export function TableSkeleton({ cols }: TableSkeletonProps) {
  return <TableLoaderRow colSpan={cols} className="py-12" />;
}

export default TableSkeleton;
