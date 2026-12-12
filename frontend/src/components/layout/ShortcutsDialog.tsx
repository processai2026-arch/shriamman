import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog'

const ROWS: { keys: string; what: string; money?: boolean; agent?: boolean }[] = [
  { keys: 'Ctrl K', what: 'Search a lorry, Ref no, party, voucher or page' },
  { keys: 'Alt V', what: 'Talk to Kynetropo Agent (Live voice), with or without the agent panel open', agent: true },
  { keys: 'Alt J', what: 'Open or close Kynetropo Agent', agent: true },
  { keys: 'F9', what: 'Purchase deals' },
  { keys: 'F4', what: 'Lorries & documents' },
  { keys: 'F8', what: 'New sales invoice', money: true },
  { keys: 'F5', what: 'Ledgers', money: true },
  { keys: 'F10', what: 'Day Book', money: true },
  { keys: 'F1', what: 'This list' },
]

/** F1: the keyboard shortcuts, Tally style. */
export function ShortcutsDialog({ open, onOpenChange, seesMoney, agent }: { open: boolean; onOpenChange: (o: boolean) => void; seesMoney: boolean; agent: boolean }) {
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-md">
        <DialogHeader><DialogTitle>Keyboard shortcuts</DialogTitle></DialogHeader>
        <ul className="divide-y text-sm">
          {ROWS.filter((r) => (!r.money || seesMoney) && (!r.agent || agent)).map((r) => (
            <li key={r.keys} className="flex items-center justify-between gap-4 py-2">
              <span className="text-muted-foreground">{r.what}</span>
              <kbd className="shrink-0 rounded border bg-muted px-2 py-0.5 text-xs font-semibold">{r.keys}</kbd>
            </li>
          ))}
        </ul>
      </DialogContent>
    </Dialog>
  )
}
