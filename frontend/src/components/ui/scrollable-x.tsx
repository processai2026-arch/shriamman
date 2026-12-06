import { useRef, useEffect, useState, useCallback } from "react";
import { createPortal } from "react-dom";
import { ChevronLeft, ChevronRight } from "lucide-react";
import { cn } from "@/lib/utils";

interface ScrollableXProps {
  children: React.ReactNode;
  className?: string;
}

/**
 * Wraps any horizontally-scrollable container and renders a floating mirror
 * scrollbar via a portal, fixed at the bottom of the viewport. The bar is
 * only shown when the element is actually wider than its container and is
 * currently visible on screen.
 */
export function ScrollableX({ children, className }: ScrollableXProps) {
  const contentRef = useRef<HTMLDivElement>(null);
  const mirrorRef  = useRef<HTMLDivElement>(null);

  const [bar, setBar] = useState<{
    visible: boolean;
    left: number;
    width: number;
    scrollWidth: number;
    /** More to see on that side (the edge hints show it). */
    more: { left: boolean; right: boolean };
  }>({ visible: false, left: 0, width: 0, scrollWidth: 0, more: { left: false, right: false } });

  const refresh = useCallback(() => {
    const el = contentRef.current;
    if (!el) return;
    const rect = el.getBoundingClientRect();
    const vh   = window.innerHeight;
    const hasH = el.scrollWidth > el.clientWidth + 2;
    /*
     * Hidden while a modal is open.
     *
     * This bar is portaled to <body> at z-index 9999, well above the dialog
     * overlay's z-50, so it went on floating across the bottom of the screen in
     * front of the dimmed backdrop — a live control for a table the dialog was
     * covering. Worse, it is the one thing on screen that still looked
     * interactive while everything behind it was inert.
     *
     * Radix stamps `data-scroll-locked` on <body> for exactly the duration of a
     * modal, which is a more honest signal than counting open dialogs: it is
     * set by the same scroll-lock that makes the page behind unusable.
     */
    const modalOpen = document.body.hasAttribute("data-scroll-locked");
    setBar({
      visible:     hasH && !modalOpen && rect.top < vh - 10 && rect.bottom > 10,
      left:        rect.left,
      width:       rect.width,
      scrollWidth: el.scrollWidth,
      more:        { left: hasH && el.scrollLeft > 2, right: hasH && el.scrollLeft + el.clientWidth < el.scrollWidth - 2 },
    });
  }, []);

  /*
   * Each side follows the other only when they actually differ. A flag set around the
   * assignment never worked: the echoing scroll event arrives after the flag is cleared,
   * and with display scaling (125% on most laptops) scrollLeft is fractional and rounds
   * differently on each element, so the two kept writing each other back — the table
   * stuck and jittered under the wheel or the bar.
   */
  const onContentScroll = useCallback(() => {
    const m = mirrorRef.current, c = contentRef.current;
    if (m && c && Math.abs(m.scrollLeft - c.scrollLeft) > 1) m.scrollLeft = c.scrollLeft;
    refresh();
  }, [refresh]);

  const onMirrorScroll = useCallback(() => {
    const m = mirrorRef.current, c = contentRef.current;
    if (m && c && Math.abs(m.scrollLeft - c.scrollLeft) > 1) c.scrollLeft = m.scrollLeft;
  }, []);

  useEffect(() => {
    const el   = contentRef.current;
    const main = document.querySelector("main");
    if (!el) return;

    el.addEventListener("scroll", onContentScroll, { passive: true });
    main?.addEventListener("scroll", refresh, { passive: true });
    window.addEventListener("resize", refresh);

    const ro = new ResizeObserver(refresh);
    ro.observe(el);

    // Nothing scrolls or resizes when a dialog opens, so without watching the
    // attribute itself the bar would keep whatever visibility it had at the
    // moment the modal appeared.
    const bodyObserver = new MutationObserver(refresh);
    bodyObserver.observe(document.body, { attributes: true, attributeFilter: ["data-scroll-locked"] });

    refresh();

    return () => {
      el.removeEventListener("scroll", onContentScroll);
      main?.removeEventListener("scroll", refresh);
      window.removeEventListener("resize", refresh);
      ro.disconnect();
      bodyObserver.disconnect();
    };
  }, [onContentScroll, refresh]);

  return (
    <>
      {/* eco-noscrollbar: the floating mirror below is the horizontal control.
          Leaving the native bar on as well put two near-identical scrollbars
          for the same axis one above the other. */}
      <div className="relative">
        <div ref={contentRef} className={cn("overflow-x-auto eco-noscrollbar", className)}>
          {children}
        </div>
        {/* Edge hints: a fade and an arrow on each side that has more columns, so a cut-off table reads as one that scrolls. */}
        {(["left", "right"] as const).map(side => bar.more[side] && (
          <div key={side} aria-hidden className={cn("pointer-events-none absolute inset-y-0 w-10 from-card to-transparent", side === "left" ? "left-0 bg-gradient-to-r" : "right-0 bg-gradient-to-l")}>
            <button type="button" tabIndex={-1}
              onClick={() => contentRef.current?.scrollBy({ left: (side === "left" ? -1 : 1) * Math.max(160, (contentRef.current?.clientWidth ?? 0) * 0.6), behavior: "smooth" })}
              className={cn("pointer-events-auto absolute top-2 grid h-7 w-7 place-items-center rounded-full border bg-card text-muted-foreground shadow-sm hover:text-foreground", side === "left" ? "left-1" : "right-1")}>
              {side === "left" ? <ChevronLeft className="h-4 w-4" /> : <ChevronRight className="h-4 w-4" />}
            </button>
          </div>
        ))}
      </div>

      {bar.visible && createPortal(
        <div
          /* Tokens, not literals: a hardcoded white rail was invisible against
             the dark theme's background, and the bar it framed disappeared with
             it. Only geometry stays inline, since it is measured at runtime. */
          className="rounded-lg border border-border bg-card/95 shadow-sm backdrop-blur-sm"
          style={{
            position: "fixed",
            bottom:   6,
            left:     bar.left,
            width:    bar.width,
            height:   16,
            zIndex:   9999,
            padding:  "2px 0",
          }}
        >
          <div
            ref={mirrorRef}
            onScroll={onMirrorScroll}
            className="eco-float-scroll"
            style={{
              overflowX:      "auto",
              overflowY:      "hidden",
              height:         "100%",
              borderRadius:   8,
              scrollbarWidth: "thin",
            } as React.CSSProperties}
          >
            <div style={{ width: bar.scrollWidth, height: 1 }} />
          </div>
        </div>,
        document.body,
      )}
    </>
  );
}
