import { useEffect, useState, useSyncExternalStore } from "react";
import { cn } from "@/lib/utils";
import { Loader } from "@/components/ui/loader";

/*
 * One loader per screen, not one per box: of the placeholders on screen, only the first one
 * (top of the page) carries the moving loader; the rest are calm, still boxes that keep the
 * space their content will take. A dashboard of eleven cards loading reads as one wait.
 */
let seq = 0;
let shown: number[] = [];
const subs = new Set<() => void>();
const emit = () => subs.forEach((f) => f());
const subscribe = (f: () => void) => { subs.add(f); return () => { subs.delete(f); }; };

function useFirstOnScreen(): boolean {
  const [id] = useState(() => ++seq);
  useEffect(() => {
    shown = [...shown, id];
    emit();
    return () => { shown = shown.filter((x) => x !== id); emit(); };
  }, [id]);
  return useSyncExternalStore(subscribe, () => shown[0] === id, () => false);
}

/** A loader only when the wait is long enough to notice — a quick answer shows no flash of it. */
function useAfter(ms: number): boolean {
  const [late, setLate] = useState(false);
  useEffect(() => { const t = window.setTimeout(() => setLate(true), ms); return () => window.clearTimeout(t); }, [ms]);
  return late;
}

/**
 * A panel that is still loading: keeps the space the content will take (set by `className`) as a
 * soft, still box. The first one on screen shows the shared loader in its middle once the wait
 * passes a moment.
 */
function Skeleton({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  const first = useFirstOnScreen();
  const late = useAfter(300);
  return (
    <div className={cn("flex items-center justify-center rounded-md bg-muted/40", className)} {...props}>
      {first && late && <Loader size="lg" />}
    </div>
  );
}

export { Skeleton };
