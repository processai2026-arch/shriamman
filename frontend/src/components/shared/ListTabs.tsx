import type { ReactNode } from "react";
import { useRouteLoading } from "@/lib/routeLoading";

/**
 * The register's tab strip (`data-list-tabs` in record-list.css): it sits on
 * the top edge of the list card placed straight after it, and each tab
 * carries its count, since the count is what decides which tab to open.
 * Put the strip and the card in one wrapper so the page's spacing does not
 * push them apart.
 */
export function ListTabs({
  value,
  onValueChange,
  tabs,
  ariaLabel,
  action,
}: {
  value: string;
  onValueChange: (value: string) => void;
  tabs: { value: string; label: string; count?: number }[];
  ariaLabel: string;
  action?: ReactNode;
}) {
  const waiting = useRouteLoading();
  return (
    <div data-list-tabs="">
      <div role="tablist" aria-label={ariaLabel}>
        {tabs.map((t) => (
          <button key={t.value} type="button" role="tab" aria-selected={t.value === value} onClick={() => onValueChange(t.value)}>
            {t.label}
            {t.count !== undefined && <span data-list-tab-count="" className={waiting ? "text-transparent" : "animate-in fade-in-0 duration-300"}>{waiting ? "00" : t.count}</span>}
          </button>
        ))}
      </div>
      {action}
    </div>
  );
}

export default ListTabs;
