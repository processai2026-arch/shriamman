import { useCallback, useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";

/**
 * A vertical scrollbar for a dialog, rendered at the right edge of the WINDOW.
 *
 * ## Why a mirror rather than the panel's own bar
 *
 * A modal cannot hand its overflow to the page scrollbar; it is its own box. Left
 * alone, a tall dialog grows a second vertical bar floating in the middle of the
 * screen, a few hundred pixels left of the one the user has been using all day.
 * So the panel scrolls, hides its own bar, and this mirrors it out to the same
 * place every other vertical scrollbar lives.
 *
 * ## Why not put the bar on the overlay
 *
 * Radix wraps dialog content in `react-remove-scroll` with `shards: [content]`,
 * which makes the content element the ONLY thing allowed to scroll while a modal
 * is open. A bar rendered on the overlay would be a control that visibly does
 * nothing when you turn the wheel over it, which is worse than a bar in the
 * wrong place.
 *
 * ## Why a real overflow container
 *
 * The mirror is a genuine scroll container with a tall spacer inside, not a div
 * with drag maths behind it. That way the thumb is the platform's own: it drags,
 * it responds to a click in the track, it page-scrolls on the trackpad, and it
 * matches the user's scrollbar settings. Reimplementing those behaviours is
 * where hand-rolled scrollbars always fall short.
 */
export function FloatingScrollbarY({
  targetRef,
}: {
  targetRef: React.RefObject<HTMLElement>;
}) {
  const mirrorRef = useRef<HTMLDivElement>(null);
  /** Stops the two-way sync feeding itself back and fighting the drag. */
  const syncing = useRef(false);

  const [bar, setBar] = useState({
    visible: false,
    top: 0,
    height: 0,
    maxScroll: 0,
  });

  const refresh = useCallback(() => {
    const el = targetRef.current;
    if (!el) return;
    const rect = el.getBoundingClientRect();
    const maxScroll = el.scrollHeight - el.clientHeight;
    setBar({
      // +2 rather than >: a sub-pixel rounding difference is not overflow, and
      // a bar that appears for one stray pixel reads as a glitch.
      visible: maxScroll > 2,
      top: rect.top,
      // offsetHeight, not rect.height. Radix opens the panel with a
      // `zoom-in-95` animation, so a rect measured mid-animation reports 95% of
      // the real height - and because a transform does not change the border
      // box, ResizeObserver never fires to correct it. The bar would stay
      // sized to a panel 5% smaller than the one it scrolls, for as long as the
      // dialog was open. offsetHeight is layout, so the transform cannot skew it.
      height: el.offsetHeight,
      maxScroll,
    });
  }, [targetRef]);

  const onContentScroll = useCallback(() => {
    if (syncing.current || !mirrorRef.current || !targetRef.current) return;
    syncing.current = true;
    mirrorRef.current.scrollTop = targetRef.current.scrollTop;
    syncing.current = false;
  }, [targetRef]);

  const onMirrorScroll = useCallback(() => {
    if (syncing.current || !mirrorRef.current || !targetRef.current) return;
    syncing.current = true;
    targetRef.current.scrollTop = mirrorRef.current.scrollTop;
    syncing.current = false;
  }, [targetRef]);

  useEffect(() => {
    const el = targetRef.current;
    if (!el) return;

    el.addEventListener("scroll", onContentScroll, { passive: true });
    window.addEventListener("resize", refresh);
    // The open animation ends with no resize and no scroll, so nothing else
    // here would re-measure once the panel reaches its true size and position.
    el.addEventListener("animationend", refresh);
    el.addEventListener("transitionend", refresh);

    // The dialog's content can grow after mount — a section expanding, an async
    // list arriving — and the bar has to appear when it does.
    const ro = new ResizeObserver(refresh);
    ro.observe(el);
    for (const child of Array.from(el.children)) ro.observe(child);

    refresh();

    return () => {
      el.removeEventListener("scroll", onContentScroll);
      window.removeEventListener("resize", refresh);
      el.removeEventListener("animationend", refresh);
      el.removeEventListener("transitionend", refresh);
      ro.disconnect();
    };
  }, [targetRef, onContentScroll, refresh]);

  if (!bar.visible) return null;

  return createPortal(
    <div
      style={{
        position: "fixed",
        top: bar.top,
        right: 4,
        height: bar.height,
        width: 12,
        // Above the dialog (z-50) so the bar is not painted over by the panel
        // it belongs to.
        zIndex: 60,
        // Radix sets `pointer-events: none` on <body> for the life of a modal,
        // so that only the dialog stays interactive. This bar is portaled to
        // <body>, so it inherits that and becomes a scrollbar you can see but
        // cannot drag - the wheel still works, the thumb does not. Opting back
        // in restores the drag, the click-in-track jump, and the thumb hover.
        pointerEvents: "auto",
      }}
    >
      <div
        ref={mirrorRef}
        onScroll={onMirrorScroll}
        className="eco-float-scroll"
        style={{
          overflowY: "auto",
          overflowX: "hidden",
          height: "100%",
          scrollbarWidth: "thin",
        }}
      >
        {/*
          Sized so the mirror's travel equals the panel's exactly:
          (height + maxScroll) - height === maxScroll. Copying the panel's raw
          scrollHeight instead would give the two containers different ranges
          whenever their heights differ by even a border, and the thumb would
          run out before the content did - or, worse, keep moving after it stopped.
        */}
        <div style={{ height: bar.height + bar.maxScroll, width: 1 }} />
      </div>
    </div>,
    document.body,
  );
}

export default FloatingScrollbarY;
