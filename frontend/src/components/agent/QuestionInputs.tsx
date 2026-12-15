import { useEffect, useMemo, useRef, useState } from 'react'
import {
  Building2,
  Calendar,
  ChevronDown,
  ChevronRight,
  FileSpreadsheet,
  List,
  Loader2,
  MapPin,
  Package,
  Plus,
  Search,
  Send,
  Truck,
  Users,
  X,
} from 'lucide-react'
import { api } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { cn } from '@/lib/utils'
import type { Card, CardActions } from './Cards'

export type PickerItem = { value: string; label: string; sub?: string }

function localIsoDate(offsetDays = 0): string {
  const d = new Date()
  d.setDate(d.getDate() + offsetDays)
  const y = d.getFullYear()
  const m = String(d.getMonth() + 1).padStart(2, '0')
  const day = String(d.getDate()).padStart(2, '0')
  return `${y}-${m}-${day}`
}

function shortDateLabel(offsetDays: number): string {
  const d = new Date()
  d.setDate(d.getDate() + offsetDays)
  return d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })
}

function pickerIcon(kind?: string) {
  switch (kind) {
    case 'suppliers': return Building2
    case 'brokers': return Users
    case 'commodities': return Package
    case 'open_pos': return FileSpreadsheet
    case 'states': return MapPin
    default: return List
  }
}

function pickerSearchPlaceholder(kind?: string): string {
  switch (kind) {
    case 'suppliers': return 'Search supplier or town…'
    case 'brokers': return 'Search broker or town…'
    case 'commodities': return 'Search item or grade…'
    case 'open_pos': return 'Search Ref, supplier or item…'
    case 'states': return 'Search state…'
    default: return 'Search…'
  }
}

function fallbackChoicesToItems(choices: unknown): PickerItem[] {
  if (!Array.isArray(choices)) return []
  return choices
    .filter((v): v is string => typeof v === 'string' && v.trim() !== '')
    .map((name) => {
      const idx = name.indexOf(' - ')
      if (idx > 0) {
        return { value: name, label: name.slice(idx + 3).trim() || name, sub: name.slice(0, idx).trim() }
      }
      return { value: name, label: name, sub: '' }
    })
}

type SubmitFn = (value: string, rawPrefix?: string) => void

function ExpandablePickerInput({
  c,
  act,
  submit,
}: {
  c: Card
  act: CardActions
  submit: SubmitFn
}) {
  const primaryKind = String(c.picker || '')
  const secondaryKind = typeof c.secondary_picker === 'string' ? c.secondary_picker : ''
  const [openKind, setOpenKind] = useState<string | null>(null)
  const [itemsByKind, setItemsByKind] = useState<Record<string, PickerItem[]>>({})
  const [loadingKind, setLoadingKind] = useState<string | null>(null)
  const [errByKind, setErrByKind] = useState<Record<string, string>>({})
  const [query, setQuery] = useState('')
  const [manual, setManual] = useState('')
  const searchRef = useRef<HTMLInputElement>(null)

  const narrowChoices: string[] = c.narrow_choices && Array.isArray(c.choices)
    ? c.choices.filter((v: unknown): v is string => typeof v === 'string' && v.trim() !== '')
    : []

  const openPicker = async (kind: string) => {
    if (openKind === kind) {
      setOpenKind(null)
      setQuery('')
      return
    }
    setOpenKind(kind)
    setQuery('')
    if (itemsByKind[kind]) {
      setTimeout(() => searchRef.current?.focus(), 40)
      return
    }
    setLoadingKind(kind)
    setErrByKind((prev) => ({ ...prev, [kind]: '' }))
    try {
      const res = await api<{ kind: string; items: PickerItem[] }>(`/agent/picker/${encodeURIComponent(kind)}`)
      const list = Array.isArray(res?.items) ? res.items : []
      setItemsByKind((prev) => ({ ...prev, [kind]: list }))
    } catch (e: any) {
      const fallback = kind === primaryKind ? fallbackChoicesToItems(c.choices) : []
      if (fallback.length > 0) {
        setItemsByKind((prev) => ({ ...prev, [kind]: fallback }))
      } else {
        setErrByKind((prev) => ({ ...prev, [kind]: e?.message || 'Could not load list.' }))
      }
    } finally {
      setLoadingKind((cur) => (cur === kind ? null : cur))
      setTimeout(() => searchRef.current?.focus(), 40)
    }
  }

  const activeItems = useMemo(() => {
    if (!openKind) return []
    const all = itemsByKind[openKind] ?? []
    const q = query.trim().toLowerCase()
    if (!q) return all
    const tokens = q.split(/\s+/).filter(Boolean)
    return all.filter((it) => {
      const hay = `${it.label} ${it.sub ?? ''} ${it.value}`.toLowerCase()
      return tokens.every((t) => hay.includes(t))
    })
  }, [openKind, itemsByKind, query])

  const PrimaryIcon = pickerIcon(primaryKind)
  const SecondaryIcon = pickerIcon(secondaryKind)
  const knownCount = itemsByKind[primaryKind]?.length
    ?? (!c.narrow_choices && Array.isArray(c.choices) && c.choices.length > 0 ? c.choices.length : null)

  const handlePick = (item: PickerItem) => {
    if (openKind === secondaryKind && c.secondary_submit_prefix) {
      submit(item.value, String(c.secondary_submit_prefix))
    } else {
      submit(item.value)
    }
  }

  const triggerAddNew = (nameHint?: string) => {
    const clean = (nameHint ?? '').trim()
    const base = String(c.add_new_prompt || 'Add a new supplier')
    act.ask(clean ? `${base} named ${clean}` : base)
  }

  return (
    <div className="space-y-2.5">
      {narrowChoices.length > 0 && (
        <div className="space-y-1.5">
          <p className="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Closest matches</p>
          <div className="grid gap-1.5">
            {narrowChoices.map((choice) => (
              <button
                key={choice}
                type="button"
                disabled={act.busy}
                onClick={() => submit(choice)}
                className="flex min-h-[44px] w-full items-center justify-between gap-2 rounded-xl border border-primary/30 bg-primary/[0.05] px-3 py-2 text-left text-[13.5px] font-medium text-foreground transition-colors hover:border-primary/60 hover:bg-primary/[0.1] disabled:opacity-50"
              >
                <span className="min-w-0 flex-1 break-words">{choice}</span>
                <ChevronRight className="h-4 w-4 shrink-0 text-primary" />
              </button>
            ))}
          </div>
        </div>
      )}

      <div className="flex flex-wrap items-center gap-2">
        <button
          type="button"
          disabled={act.busy}
          aria-expanded={openKind === primaryKind}
          onClick={() => void openPicker(primaryKind)}
          className={cn(
            'inline-flex h-10 items-center gap-2 rounded-xl border px-3.5 text-[13px] font-medium transition-colors disabled:opacity-50',
            openKind === primaryKind
              ? 'border-primary bg-primary text-primary-foreground shadow-sm'
              : 'border-primary/35 bg-primary/[0.07] text-primary hover:bg-primary/[0.13]',
          )}
        >
          <PrimaryIcon className="h-4 w-4 shrink-0" />
          <span>{openKind === primaryKind ? 'Hide list' : (c.picker_label || 'List options')}</span>
          {knownCount !== null && openKind !== primaryKind && (
            <span className="rounded-full bg-primary/15 px-1.5 py-0.5 text-[11px] font-semibold tabular-nums leading-none">
              {knownCount}
            </span>
          )}
          <ChevronDown className={cn('h-3.5 w-3.5 shrink-0 transition-transform', openKind === primaryKind && 'rotate-180')} />
        </button>

        {secondaryKind && (
          <button
            type="button"
            disabled={act.busy}
            aria-expanded={openKind === secondaryKind}
            onClick={() => void openPicker(secondaryKind)}
            className={cn(
              'inline-flex h-10 items-center gap-2 rounded-xl border px-3.5 text-[13px] font-medium transition-colors disabled:opacity-50',
              openKind === secondaryKind
                ? 'border-primary bg-primary text-primary-foreground shadow-sm'
                : 'border-border bg-muted/50 text-foreground hover:border-primary/40 hover:bg-muted',
            )}
          >
            <SecondaryIcon className="h-4 w-4 shrink-0" />
            <span>{openKind === secondaryKind ? 'Hide POs' : (c.secondary_picker_label || 'List open POs')}</span>
            <ChevronDown className={cn('h-3.5 w-3.5 shrink-0 transition-transform', openKind === secondaryKind && 'rotate-180')} />
          </button>
        )}

        {c.allow_add_new && c.suggested_new && (
          <button
            type="button"
            disabled={act.busy}
            onClick={() => triggerAddNew(String(c.suggested_new))}
            className="inline-flex h-10 items-center gap-1.5 rounded-xl border border-dashed border-primary/40 bg-background px-3 text-[13px] font-medium text-primary hover:bg-primary/[0.06] disabled:opacity-50"
          >
            <Plus className="h-3.5 w-3.5 shrink-0" />
            <span>Add “{String(c.suggested_new)}”</span>
          </button>
        )}
      </div>

      {openKind && (
        <div className="overflow-hidden rounded-xl border border-border bg-background shadow-sm ai-fade-in">
          <div className="flex items-center gap-2 border-b bg-muted/35 px-3 py-2">
            <Search className="h-4 w-4 shrink-0 text-muted-foreground" />
            <input
              ref={searchRef}
              type="text"
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              placeholder={pickerSearchPlaceholder(openKind)}
              aria-label={pickerSearchPlaceholder(openKind)}
              className="min-w-0 flex-1 bg-transparent text-base outline-none placeholder:text-muted-foreground sm:text-sm"
            />
            {query && (
              <button
                type="button"
                aria-label="Clear search"
                onClick={() => setQuery('')}
                className="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
              >
                <X className="h-3.5 w-3.5" />
              </button>
            )}
          </div>

          {loadingKind === openKind ? (
            <div className="flex items-center justify-center gap-2 px-3 py-5 text-xs text-muted-foreground">
              <Loader2 className="h-4 w-4 animate-spin text-primary" />
              <span>Loading list…</span>
            </div>
          ) : errByKind[openKind] ? (
            <div className="px-3 py-3 text-xs text-destructive">{errByKind[openKind]}</div>
          ) : activeItems.length === 0 ? (
            <div className="space-y-2 px-3 py-4 text-center text-xs text-muted-foreground">
              <p>{query.trim() ? `No matches for “${query.trim()}”.` : 'No active records found.'}</p>
              {c.allow_add_new && openKind === primaryKind && (
                <Button
                  type="button"
                  size="sm"
                  variant="outline"
                  className="h-9 rounded-xl border-primary/40 text-primary"
                  disabled={act.busy}
                  onClick={() => triggerAddNew(query)}
                >
                  <Plus className="mr-1 h-3.5 w-3.5" />
                  {query.trim() ? `Add “${query.trim()}”` : (c.add_new_label || 'Add new')}
                </Button>
              )}
            </div>
          ) : (
            <div className="max-h-56 overflow-y-auto divide-y divide-border/60 ai-scroll" role="listbox" aria-label={c.picker_label || 'Options'}>
              {activeItems.map((item) => (
                <button
                  key={`${openKind}:${item.value}`}
                  type="button"
                  role="option"
                  aria-selected={false}
                  disabled={act.busy}
                  onClick={() => handlePick(item)}
                  className="flex min-h-[44px] w-full items-center justify-between gap-2.5 px-3 py-2 text-left transition-colors hover:bg-primary/[0.06] active:bg-primary/10 disabled:opacity-50"
                >
                  <span className="min-w-0 flex-1">
                    <span className="block truncate text-[13.5px] font-medium text-foreground">{item.label}</span>
                    {item.sub ? <span className="block truncate text-[11.5px] text-muted-foreground">{item.sub}</span> : null}
                  </span>
                  <ChevronRight className="h-4 w-4 shrink-0 text-muted-foreground/70" />
                </button>
              ))}
              {c.allow_add_new && openKind === primaryKind && (
                <button
                  type="button"
                  disabled={act.busy}
                  onClick={() => triggerAddNew(query)}
                  className="flex min-h-[44px] w-full items-center gap-2 bg-muted/25 px-3 py-2 text-left text-[13px] font-medium text-primary hover:bg-primary/[0.06] disabled:opacity-50"
                >
                  <Plus className="h-4 w-4 shrink-0" />
                  <span>{query.trim() ? `Add “${query.trim()}” as new` : (c.add_new_label || 'Add new')}</span>
                </button>
              )}
            </div>
          )}
        </div>
      )}

      <form
        className="flex items-center gap-1.5"
        onSubmit={(e) => {
          e.preventDefault()
          if (manual.trim()) submit(manual.trim())
        }}
      >
        <input
          className="h-10 min-w-0 flex-1 rounded-xl border bg-field px-3 text-base outline-none focus:border-primary/50 focus:ring-2 focus:ring-primary/15 sm:text-sm"
          value={manual}
          onChange={(e) => setManual(e.target.value)}
          placeholder={c.placeholder || `Type ${String(c.reply_label ?? c.field).toLowerCase()}…`}
          aria-label={c.reply_label ?? c.field}
          disabled={act.busy}
        />
        <Button size="sm" className="h-10 shrink-0 rounded-xl px-3.5" type="submit" disabled={!manual.trim() || act.busy}>
          <Send className="h-3.5 w-3.5 sm:mr-1.5" />
          <span className="hidden sm:inline">Send</span>
        </Button>
      </form>
    </div>
  )
}

function QuantityInput({ c, act, submit }: { c: Card; act: CardActions; submit: SubmitFn }) {
  const units: string[] = Array.isArray(c.units) && c.units.length ? c.units : ['ton', 'qtl', 'kg', 'bag']
  const presets: string[] = Array.isArray(c.presets) ? c.presets : []
  const [val, setVal] = useState('')
  const [unit, setUnit] = useState<string>(String(c.default_unit || units[0] || 'ton'))

  const handleSend = () => {
    const clean = val.trim()
    if (!clean) return
    submit(`${clean} ${unit}`)
  }

  return (
    <div className="space-y-2.5">
      {presets.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {presets.map((p) => (
            <button
              key={p}
              type="button"
              disabled={act.busy}
              onClick={() => submit(p)}
              className="h-9 rounded-xl border border-border bg-muted/40 px-3 text-xs font-medium text-foreground transition-colors hover:border-primary/50 hover:bg-primary/[0.08] hover:text-primary disabled:opacity-50"
            >
              {p}
            </button>
          ))}
        </div>
      )}

      <div className="flex flex-wrap items-center gap-1.5">
        {units.map((u) => (
          <button
            key={u}
            type="button"
            disabled={act.busy}
            aria-pressed={unit === u}
            onClick={() => setUnit(u)}
            className={cn(
              'h-8 rounded-lg border px-2.5 text-xs font-semibold transition-colors',
              unit === u
                ? 'border-primary bg-primary text-primary-foreground shadow-sm'
                : 'border-border bg-background text-muted-foreground hover:bg-muted hover:text-foreground',
            )}
          >
            {u}
          </button>
        ))}
      </div>

      <form
        className="flex items-center gap-1.5"
        onSubmit={(e) => {
          e.preventDefault()
          handleSend()
        }}
      >
        <div className="relative flex min-w-0 flex-1 items-center">
          <input
            type="text"
            inputMode="decimal"
            className="h-10 w-full rounded-xl border bg-field pl-3 pr-14 text-base tabular-nums outline-none focus:border-primary/50 focus:ring-2 focus:ring-primary/15 sm:text-sm"
            value={val}
            onChange={(e) => setVal(e.target.value.replace(/[^\d.,]/g, ''))}
            placeholder={c.placeholder || 'Enter quantity'}
            aria-label={c.reply_label ?? c.field}
            disabled={act.busy}
          />
          <span className="pointer-events-none absolute right-3 text-xs font-medium text-muted-foreground">{unit}</span>
        </div>
        <Button size="sm" className="h-10 shrink-0 rounded-xl px-4" type="submit" disabled={!val.trim() || act.busy}>
          Send
        </Button>
      </form>

      {Array.isArray(c.choices) && c.choices.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {c.choices.map((choice: string) => (
            <Button key={choice} size="sm" variant="outline" className="h-9 rounded-xl text-xs" onClick={() => submit(choice)} disabled={act.busy}>
              {choice}
            </Button>
          ))}
        </div>
      )}
    </div>
  )
}

function RateInput({ c, act, submit }: { c: Card; act: CardActions; submit: SubmitFn }) {
  const units: { value: string; label: string }[] = Array.isArray(c.units) && c.units.length
    ? c.units
    : [{ value: 'kg', label: '/ kg' }, { value: 'qtl', label: '/ qtl' }, { value: 'mt', label: '/ ton' }]
  const [val, setVal] = useState('')
  const [unit, setUnit] = useState<string>(String(c.default_unit || units[0]?.value || 'kg'))
  const currentLabel = units.find((u) => u.value === unit)?.label ?? `/ ${unit}`

  const handleSend = () => {
    const clean = val.trim()
    if (!clean) return
    submit(`${clean} per ${unit}`)
  }

  return (
    <div className="space-y-2.5">
      <div className="inline-flex rounded-xl border bg-muted/40 p-1">
        {units.map((u) => (
          <button
            key={u.value}
            type="button"
            disabled={act.busy}
            aria-pressed={unit === u.value}
            onClick={() => setUnit(u.value)}
            className={cn(
              'h-8 rounded-lg px-3 text-xs font-semibold transition-colors',
              unit === u.value
                ? 'bg-primary text-primary-foreground shadow-sm'
                : 'text-muted-foreground hover:text-foreground',
            )}
          >
            {u.label}
          </button>
        ))}
      </div>

      <form
        className="flex items-center gap-1.5"
        onSubmit={(e) => {
          e.preventDefault()
          handleSend()
        }}
      >
        <div className="relative flex min-w-0 flex-1 items-center">
          <span className="pointer-events-none absolute left-3 text-sm font-semibold text-muted-foreground">₹</span>
          <input
            type="text"
            inputMode="decimal"
            className="h-10 w-full rounded-xl border bg-field pl-7 pr-16 text-base tabular-nums outline-none focus:border-primary/50 focus:ring-2 focus:ring-primary/15 sm:text-sm"
            value={val}
            onChange={(e) => setVal(e.target.value.replace(/[^\d.,]/g, ''))}
            placeholder={c.placeholder || 'e.g. 90'}
            aria-label={c.reply_label ?? c.field}
            disabled={act.busy}
          />
          <span className="pointer-events-none absolute right-3 text-xs font-medium text-muted-foreground">{currentLabel}</span>
        </div>
        <Button size="sm" className="h-10 shrink-0 rounded-xl px-4" type="submit" disabled={!val.trim() || act.busy}>
          Send
        </Button>
      </form>
    </div>
  )
}

function SegmentedInput({ c, act, submit }: { c: Card; act: CardActions; submit: SubmitFn }) {
  const choices: string[] = Array.isArray(c.choices) ? c.choices : []
  const meta: Record<string, { label?: string; hint?: string }> = c.option_meta ?? {}

  return (
    <div className={cn('grid gap-2', choices.length === 3 ? 'grid-cols-3' : 'grid-cols-2')}>
      {choices.map((choice) => {
        const info = meta[choice] ?? {}
        return (
          <button
            key={choice}
            type="button"
            disabled={act.busy}
            onClick={() => submit(choice)}
            className="flex min-h-[52px] flex-col items-start justify-center rounded-xl border border-border bg-background px-3 py-2 text-left transition-all hover:border-primary/55 hover:bg-primary/[0.06] active:scale-[0.99] disabled:opacity-50"
          >
            <span className="text-[13.5px] font-semibold leading-snug text-foreground">{info.label || choice}</span>
            {info.hint && <span className="mt-0.5 text-[11px] leading-tight text-muted-foreground">{info.hint}</span>}
          </button>
        )
      })}
    </div>
  )
}

function EtaInput({ c, act, submit }: { c: Card; act: CardActions; submit: SubmitFn }) {
  const [fromDate, setFromDate] = useState('')
  const [toDate, setToDate] = useState('')
  const [showRange, setShowRange] = useState(false)
  const serverChoices: string[] = Array.isArray(c.choices) ? c.choices : ['unknown', 'multiple lorries']

  const quickDates = [
    { label: 'Today', sub: shortDateLabel(0), value: localIsoDate(0) },
    { label: 'Tomorrow', sub: shortDateLabel(1), value: localIsoDate(1) },
    { label: 'In 3 days', sub: shortDateLabel(3), value: localIsoDate(3) },
    { label: 'In 7 days', sub: shortDateLabel(7), value: localIsoDate(7) },
  ]

  const applyDate = () => {
    if (!fromDate) return
    submit(showRange && toDate && toDate >= fromDate ? `${fromDate} to ${toDate}` : fromDate)
  }

  return (
    <div className="space-y-2.5">
      <div className="grid grid-cols-2 gap-1.5 sm:grid-cols-4">
        {quickDates.map((d) => (
          <button
            key={d.label}
            type="button"
            disabled={act.busy}
            onClick={() => submit(d.value)}
            className="flex min-h-[46px] flex-col items-start justify-center rounded-xl border border-border bg-background px-2.5 py-1.5 text-left transition-colors hover:border-primary/50 hover:bg-primary/[0.06] disabled:opacity-50"
          >
            <span className="text-xs font-semibold text-foreground">{d.label}</span>
            <span className="text-[11px] text-muted-foreground">{d.sub}</span>
          </button>
        ))}
      </div>

      <div className="rounded-xl border border-border/80 bg-muted/30 p-2.5 space-y-2">
        <div className="flex items-center justify-between gap-2">
          <span className="inline-flex items-center gap-1.5 text-xs font-medium text-muted-foreground">
            <Calendar className="h-3.5 w-3.5 text-primary" />
            Pick exact date{showRange ? ' window' : ''}
          </span>
          <button
            type="button"
            onClick={() => { setShowRange((v) => !v); setToDate('') }}
            className="text-[11px] font-medium text-primary hover:underline"
          >
            {showRange ? 'Single date' : '+ Date range'}
          </button>
        </div>
        <div className="flex flex-wrap items-center gap-1.5">
          <input
            type="date"
            value={fromDate}
            onChange={(e) => setFromDate(e.target.value)}
            aria-label="Expected arrival date"
            disabled={act.busy}
            className="h-10 min-w-0 flex-1 rounded-xl border bg-background px-2.5 text-base sm:text-sm"
          />
          {showRange && (
            <input
              type="date"
              value={toDate}
              min={fromDate || undefined}
              onChange={(e) => setToDate(e.target.value)}
              aria-label="Expected arrival end date"
              disabled={act.busy}
              className="h-10 min-w-0 flex-1 rounded-xl border bg-background px-2.5 text-base sm:text-sm"
            />
          )}
          <Button size="sm" className="h-10 shrink-0 rounded-xl px-3.5" disabled={!fromDate || act.busy} onClick={applyDate}>
            Set ETA
          </Button>
        </div>
      </div>

      {serverChoices.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {serverChoices.map((choice) => (
            <Button key={choice} size="sm" variant="outline" className="h-9 rounded-xl text-xs capitalize" onClick={() => submit(choice)} disabled={act.busy}>
              {choice}
            </Button>
          ))}
        </div>
      )}
    </div>
  )
}

function DateInput({ c, act, submit }: { c: Card; act: CardActions; submit: SubmitFn }) {
  const [pickedDate, setPickedDate] = useState('')
  const choices: string[] = Array.isArray(c.choices) ? c.choices : []

  return (
    <div className="space-y-2.5">
      {choices.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {choices.map((choice) => (
            <Button key={choice} size="sm" variant="outline" className="h-9 rounded-xl text-xs" onClick={() => submit(choice)} disabled={act.busy}>
              {choice}
            </Button>
          ))}
        </div>
      )}
      <div className="flex items-center gap-1.5">
        <input
          type="date"
          value={pickedDate}
          onChange={(e) => setPickedDate(e.target.value)}
          aria-label={c.reply_label ?? c.field}
          disabled={act.busy}
          className="h-10 min-w-0 flex-1 rounded-xl border bg-field px-3 text-base sm:text-sm"
        />
        <Button size="sm" className="h-10 shrink-0 rounded-xl px-3.5" disabled={!pickedDate || act.busy} onClick={() => submit(pickedDate)}>
          Set date
        </Button>
      </div>
    </div>
  )
}

function NumberPresetsInput({ c, act, submit }: { c: Card; act: CardActions; submit: SubmitFn }) {
  const presets: string[] = Array.isArray(c.presets) ? c.presets : []
  const suffix = String(c.unit_suffix || '')
  const [val, setVal] = useState('')

  const handleSend = () => {
    const clean = val.trim()
    if (!clean) return
    submit(suffix === '%' ? `${clean}%` : suffix ? `${clean} ${suffix}` : clean)
  }

  return (
    <div className="space-y-2.5">
      {presets.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {presets.map((p) => (
            <button
              key={p}
              type="button"
              disabled={act.busy}
              onClick={() => submit(p)}
              className="h-9 rounded-xl border border-border bg-muted/40 px-3 text-xs font-medium text-foreground transition-colors hover:border-primary/50 hover:bg-primary/[0.08] hover:text-primary disabled:opacity-50"
            >
              {p}
            </button>
          ))}
        </div>
      )}
      <form
        className="flex items-center gap-1.5"
        onSubmit={(e) => {
          e.preventDefault()
          handleSend()
        }}
      >
        <div className="relative flex min-w-0 flex-1 items-center">
          <input
            type="text"
            inputMode="decimal"
            className="h-10 w-full rounded-xl border bg-field pl-3 pr-14 text-base tabular-nums outline-none focus:border-primary/50 focus:ring-2 focus:ring-primary/15 sm:text-sm"
            value={val}
            onChange={(e) => setVal(e.target.value.replace(/[^\d.,]/g, ''))}
            placeholder={c.placeholder || 'Enter value'}
            aria-label={c.reply_label ?? c.field}
            disabled={act.busy}
          />
          {suffix && <span className="pointer-events-none absolute right-3 text-xs font-medium text-muted-foreground">{suffix}</span>}
        </div>
        <Button size="sm" className="h-10 shrink-0 rounded-xl px-4" type="submit" disabled={!val.trim() || act.busy}>
          Send
        </Button>
      </form>
    </div>
  )
}

function OpeningBalanceInput({ c, act, submit }: { c: Card; act: CardActions; submit: SubmitFn }) {
  const [val, setVal] = useState('')
  const [side, setSide] = useState<'cr' | 'dr'>('cr')

  const handleSend = () => {
    const clean = val.trim()
    if (!clean) return
    submit(Number(clean.replace(/,/g, '')) === 0 ? '0' : `${clean} ${side}`)
  }

  return (
    <div className="space-y-2.5">
      <div className="flex flex-wrap items-center gap-1.5">
        <button
          type="button"
          disabled={act.busy}
          onClick={() => submit('0')}
          className="h-8 rounded-lg border border-border bg-muted/40 px-2.5 text-xs font-medium hover:border-primary/50 hover:text-primary disabled:opacity-50"
        >
          ₹0 (Nil)
        </button>
        <div className="inline-flex rounded-lg border bg-muted/40 p-0.5">
          {([['cr', 'Cr · Payable'], ['dr', 'Dr · Receivable']] as const).map(([k, lbl]) => (
            <button
              key={k}
              type="button"
              disabled={act.busy}
              aria-pressed={side === k}
              onClick={() => setSide(k)}
              className={cn(
                'h-7 rounded-md px-2.5 text-xs font-semibold transition-colors',
                side === k ? 'bg-primary text-primary-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
              )}
            >
              {lbl}
            </button>
          ))}
        </div>
      </div>

      <form
        className="flex items-center gap-1.5"
        onSubmit={(e) => {
          e.preventDefault()
          handleSend()
        }}
      >
        <div className="relative flex min-w-0 flex-1 items-center">
          <span className="pointer-events-none absolute left-3 text-sm font-semibold text-muted-foreground">₹</span>
          <input
            type="text"
            inputMode="decimal"
            className="h-10 w-full rounded-xl border bg-field pl-7 pr-12 text-base tabular-nums outline-none focus:border-primary/50 focus:ring-2 focus:ring-primary/15 sm:text-sm"
            value={val}
            onChange={(e) => setVal(e.target.value.replace(/[^\d.,]/g, ''))}
            placeholder={c.placeholder || 'e.g. 50000'}
            aria-label={c.reply_label ?? c.field}
            disabled={act.busy}
          />
          <span className="pointer-events-none absolute right-3 text-xs font-semibold uppercase text-muted-foreground">{side}</span>
        </div>
        <Button size="sm" className="h-10 shrink-0 rounded-xl px-4" type="submit" disabled={!val.trim() || act.busy}>
          Send
        </Button>
      </form>
    </div>
  )
}

function TextPresetsInput({ c, act, submit }: { c: Card; act: CardActions; submit: SubmitFn }) {
  const presets: string[] = Array.isArray(c.presets) ? c.presets : []
  const [val, setVal] = useState('')

  return (
    <div className="space-y-2.5">
      {presets.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {presets.map((p) => (
            <button
              key={p}
              type="button"
              disabled={act.busy}
              onClick={() => submit(p)}
              className="h-9 rounded-xl border border-border bg-muted/40 px-3 text-xs font-medium text-foreground transition-colors hover:border-primary/50 hover:bg-primary/[0.08] hover:text-primary disabled:opacity-50"
            >
              {p}
            </button>
          ))}
        </div>
      )}
      <form
        className="flex items-center gap-1.5"
        onSubmit={(e) => {
          e.preventDefault()
          if (val.trim()) submit(val.trim())
        }}
      >
        <input
          type="text"
          className="h-10 min-w-0 flex-1 rounded-xl border bg-field px-3 text-base outline-none focus:border-primary/50 focus:ring-2 focus:ring-primary/15 sm:text-sm"
          value={val}
          onChange={(e) => setVal(e.target.value)}
          placeholder={c.placeholder || `Enter ${String(c.reply_label ?? c.field).toLowerCase()}…`}
          aria-label={c.reply_label ?? c.field}
          disabled={act.busy}
        />
        <Button size="sm" className="h-10 shrink-0 rounded-xl px-4" type="submit" disabled={!val.trim() || act.busy}>
          Send
        </Button>
      </form>
    </div>
  )
}

function VehicleInput({ c, act, submit }: { c: Card; act: CardActions; submit: SubmitFn }) {
  const [val, setVal] = useState('')
  return (
    <form
      className="flex items-center gap-1.5"
      onSubmit={(e) => {
        e.preventDefault()
        if (val.trim()) submit(val.trim().toUpperCase())
      }}
    >
      <div className="relative flex min-w-0 flex-1 items-center">
        <Truck className="pointer-events-none absolute left-3 h-4 w-4 text-muted-foreground" />
        <input
          type="text"
          autoCapitalize="characters"
          className="h-10 w-full rounded-xl border bg-field pl-9 pr-3 font-mono text-base uppercase tracking-wider outline-none focus:border-primary/50 focus:ring-2 focus:ring-primary/15 sm:text-sm"
          value={val}
          onChange={(e) => setVal(e.target.value.toUpperCase())}
          placeholder={c.placeholder || 'TN 30 BS 3659'}
          aria-label={c.reply_label ?? c.field}
          disabled={act.busy}
        />
      </div>
      <Button size="sm" className="h-10 shrink-0 rounded-xl px-4" type="submit" disabled={!val.trim() || act.busy}>
        Send
      </Button>
    </form>
  )
}

function DefaultQuestionInput({ c, act, submit }: { c: Card; act: CardActions; submit: SubmitFn }) {
  const [val, setVal] = useState('')
  const choices: string[] = Array.isArray(c.choices) ? c.choices : []
  const isCode = c.field === 'gstin' || c.field === 'pan'

  useEffect(() => { setVal('') }, [c.step_id, c.field, c.text])

  return (
    <div className="space-y-2.5">
      {choices.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {choices.map((choice) => (
            <Button
              key={choice}
              size="sm"
              variant="outline"
              className="h-9 rounded-xl border-border/90 px-3 text-[13px] font-medium hover:border-primary/50 hover:bg-primary/[0.06] hover:text-primary"
              onClick={() => submit(choice)}
              disabled={act.busy}
            >
              {choice}
            </Button>
          ))}
        </div>
      )}
      {c.field && c.field !== 'evidence' && (
        <form
          className="flex items-center gap-1.5"
          onSubmit={(e) => {
            e.preventDefault()
            if (val.trim()) submit(isCode ? val.trim().toUpperCase() : val.trim())
          }}
        >
          <input
            className={cn(
              'h-10 min-w-0 flex-1 rounded-xl border bg-field px-3 text-base outline-none focus:border-primary/50 focus:ring-2 focus:ring-primary/15 sm:text-sm',
              isCode && 'font-mono uppercase tracking-wide',
            )}
            value={val}
            onChange={(e) => setVal(isCode ? e.target.value.toUpperCase() : e.target.value)}
            placeholder={c.placeholder || (c.phone_review ? 'Enter corrected phone…' : `Type ${String(c.reply_label ?? c.field).toLowerCase()}…`)}
            aria-label={c.phone_review ? 'Corrected phone number' : c.reply_label ?? c.field}
            inputMode={c.field === 'phone' ? 'tel' : undefined}
            autoCapitalize={isCode ? 'characters' : undefined}
            disabled={act.busy}
          />
          <Button size="sm" className="h-10 shrink-0 rounded-xl px-4" type="submit" disabled={!val.trim() || act.busy}>
            Send
          </Button>
        </form>
      )}
    </div>
  )
}

export function QuestionInputVariety({ c, act, submit }: { c: Card; act: CardActions; submit: SubmitFn }) {
  const kind = String(c.input_kind || '')
  if (kind === 'picker' && c.picker) return <ExpandablePickerInput c={c} act={act} submit={submit} />
  if (kind === 'quantity') return <QuantityInput c={c} act={act} submit={submit} />
  if (kind === 'rate') return <RateInput c={c} act={act} submit={submit} />
  if (kind === 'segmented' && Array.isArray(c.choices) && c.choices.length > 0) return <SegmentedInput c={c} act={act} submit={submit} />
  if (kind === 'eta') return <EtaInput c={c} act={act} submit={submit} />
  if (kind === 'date') return <DateInput c={c} act={act} submit={submit} />
  if (kind === 'number_presets') return <NumberPresetsInput c={c} act={act} submit={submit} />
  if (kind === 'opening_balance') return <OpeningBalanceInput c={c} act={act} submit={submit} />
  if (kind === 'text_presets') return <TextPresetsInput c={c} act={act} submit={submit} />
  if (kind === 'vehicle') return <VehicleInput c={c} act={act} submit={submit} />
  return <DefaultQuestionInput c={c} act={act} submit={submit} />
}
