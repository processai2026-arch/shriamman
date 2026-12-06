import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { cn } from '@/lib/utils';
import { useLayoutEffect, useRef, useState, type ComponentType, type ReactNode } from 'react';

export interface TabItem {
  value: string;
  label: string;
  icon?: ComponentType<{ className?: string }>;
}

interface UnderlineTabsProps {
  value: string;
  onValueChange: (value: string) => void;
  tabs: TabItem[];
  children?: ReactNode;
}

export function UnderlineTabs({ value, onValueChange, tabs, children }: UnderlineTabsProps) {
  // One underline that slides to the chosen tab, rather than one per tab that blinks on and off.
  const listRef = useRef<HTMLDivElement>(null);
  const [bar, setBar] = useState<{ left: number; width: number } | null>(null);
  const labels = tabs.map((t) => t.label).join('|');
  useLayoutEffect(() => {
    const measure = () => {
      const el = listRef.current?.querySelector<HTMLElement>('[data-state="active"]');
      setBar(el ? { left: el.offsetLeft, width: el.offsetWidth } : null);
    };
    measure();
    const ro = typeof ResizeObserver !== 'undefined' && listRef.current ? new ResizeObserver(measure) : null;
    if (ro && listRef.current) ro.observe(listRef.current);
    return () => ro?.disconnect();
  }, [value, labels]);
  return (
    <Tabs value={value} onValueChange={onValueChange}>
      <TabsList ref={listRef} className="relative w-full justify-start border-b rounded-none bg-transparent p-0 h-auto mb-0">
        {tabs.map((t) => (
          <TabsTrigger
            key={t.value}
            value={t.value}
            className={cn(
              "rounded-none border-b-2 border-transparent data-[state=active]:bg-transparent data-[state=active]:shadow-none px-5 py-3 text-sm font-medium transition-colors duration-200",
              !bar && "data-[state=active]:border-primary",
            )}
          >
            {t.icon && <t.icon className="mr-2 h-4 w-4" />}
            {t.label}
          </TabsTrigger>
        ))}
        {bar && (
          <span aria-hidden className="pointer-events-none absolute bottom-[-1px] h-0.5 bg-primary transition-[left,width] duration-300 ease-out"
            style={{ left: bar.left, width: bar.width }} />
        )}
      </TabsList>
      {children}
    </Tabs>
  );
}

export default UnderlineTabs;
