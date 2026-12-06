import * as React from "react";

import { cn } from "@/lib/utils";

const Input = React.forwardRef<HTMLInputElement, React.ComponentProps<"input">>(
  ({ className, type, onClick, value, onChange, onBlur, ...props }, ref) => {
    const isDateLike = type === "date" || type === "month";

    /**
     * Number fields: what the user typed, kept while it means the same number as `value`.
     *
     * Most forms keep a number in state and write `Number(e.target.value)` back, so clearing a
     * field gave 0 straight back (backspace did nothing) and typing after it gave "010". Showing
     * the typed text while it still equals the value lets the field be empty, and leading zeros
     * are dropped as they are typed. Leaving the field shows the value again.
     */
    const [draft, setDraft] = React.useState<string | null>(null);
    const isNumber = type === "number" && value !== undefined;
    const shown = isNumber && draft !== null && Number(draft || 0) === Number(value || 0) ? draft : value;
    const change = (e: React.ChangeEvent<HTMLInputElement>) => {
      if (isNumber) {
        const typed = e.target.value.replace(/^(-?)0+(?=\d)/, "$1");
        if (typed !== e.target.value) e.target.value = typed;
        setDraft(typed);
      }
      onChange?.(e);
    };
    const blur = (e: React.FocusEvent<HTMLInputElement>) => {
      if (isNumber) setDraft(null);
      onBlur?.(e);
    };

    /**
     * Open the calendar from anywhere in the field, not just the small button.
     *
     * The button is a ~16px target at one end of a field the user has already
     * aimed at and hit. Clicking the text put the caret in a date segment and
     * did nothing visible, so the calendar looked broken unless you found the
     * icon — and on a Month field the segment you land on is not even the one
     * most people want to change.
     *
     * `showPicker` throws rather than returning false when it will not run: no
     * user gesture, an unsupported type, or a picker already opening because
     * the click landed on the button itself. All of those are fine to ignore —
     * the browser's own behaviour is the fallback in every one of them.
     */
    const openPicker = (event: React.MouseEvent<HTMLInputElement>) => {
      onClick?.(event);
      if (!isDateLike || event.defaultPrevented) return;
      const el = event.currentTarget;
      if (el.disabled || el.readOnly) return;
      try {
        el.showPicker();
      } catch {
        /* Not available here; the field still types and the button still works. */
      }
    };

    return (
      <input
        type={type}
        className={cn(
          "flex h-10 w-full rounded-md border border-input bg-field px-3 py-2 text-base ring-offset-background file:border-0 file:bg-transparent file:text-sm file:font-medium file:text-foreground placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 md:text-sm",
          // Date and month fields, whose calendar button Chrome renders itself.
          //
          // Chrome lays the button out as the last flex item of the field's own
          // shadow DOM, so its position depends on how wide the DATE TEXT is.
          // That coupling is the whole bug: on a narrow field — a Month picker,
          // or a w-40 date range — "September, 2026" will not shrink, so the
          // button gets pushed past the padding and the rounded border cuts it
          // in half, or clips it away entirely.
          //
          // Taking it out of flow breaks the coupling for good: pinned to the
          // right edge, it lands in the same place at every width, and pr-10
          // keeps the text from ever running underneath it.
          (type === "date" || type === "month") &&
            // The whole field opens the picker, so the whole field says so.
            "relative cursor-pointer pr-10 " +
            "[&::-webkit-calendar-picker-indicator]:absolute " +
            "[&::-webkit-calendar-picker-indicator]:right-3 " +
            "[&::-webkit-calendar-picker-indicator]:top-1/2 " +
            "[&::-webkit-calendar-picker-indicator]:-translate-y-1/2 " +
            "[&::-webkit-calendar-picker-indicator]:m-0 " +
            "[&::-webkit-calendar-picker-indicator]:cursor-pointer",
          className,
        )}
        ref={ref}
        onClick={openPicker}
        value={shown}
        onChange={onChange ? change : undefined}
        onBlur={blur}
        {...props}
      />
    );
  },
);
Input.displayName = "Input";

export { Input };
