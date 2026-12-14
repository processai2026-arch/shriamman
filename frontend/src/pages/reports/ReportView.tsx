import { useEffect, useState } from 'react'
import { Navigate, useParams, useSearchParams } from 'react-router-dom'
import { Printer } from 'lucide-react'
import { Page, PageHeader, DateRange, Choice } from '@/components/page'
import { Button } from '@/components/ui/button'
import { SegmentedTabs } from '@/components/shared/SegmentedTabs'
import { useAuth } from '@/contexts/Auth'
import { TdsOpening } from './TdsOpening'
import { date } from '@/lib/format'
import { categoryOf, reportByKey, type PeriodValue } from './catalog'
import { fyOf, fyStart, iso, monthKey } from './views'

type Preset = 'month' | 'last_month' | 'last_30' | 'quarter' | 'fy' | 'custom'
const PRESETS: { value: Preset; label: string }[] = [
  { value: 'month', label: 'This month' }, { value: 'last_month', label: 'Last month' }, { value: 'last_30', label: 'Last 30 days' },
  { value: 'quarter', label: 'This quarter' }, { value: 'fy', label: 'This FY' }, { value: 'custom', label: 'Custom' },
]
function presetDates(p: Preset): [string, string] {
  const now = new Date(), y = now.getFullYear(), m = now.getMonth()
  if (p === 'last_month') return [iso(new Date(y, m - 1, 1)), iso(new Date(y, m, 0))]
  if (p === 'last_30') return [iso(new Date(y, m, now.getDate() - 29)), iso(now)]
  if (p === 'quarter') { const q = Math.floor(((m + 9) % 12) / 3); const startMonth = (q * 3 + 3) % 12; const sy = startMonth > m ? y - 1 : y; return [iso(new Date(sy, startMonth, 1)), iso(now)] }
  if (p === 'fy') return [fyStart(), iso(now)]
  return [iso(new Date(y, m, 1)), iso(now)]
}
/** The last twelve GST months and the last four financial years, newest first. */
const MONTHS = Array.from({ length: 12 }, (_, i) => { const d = new Date(); d.setDate(1); d.setMonth(d.getMonth() - i); return { value: monthKey(d), label: d.toLocaleDateString('en-IN', { month: 'long', year: 'numeric' }) } })
const FYS = Array.from({ length: 4 }, (_, i) => { const y = Number(fyOf().slice(0, 4)) - i; const v = `${y}-${String((y + 1) % 100).padStart(2, '0')}`; return { value: v, label: `FY ${v}` } })

/** One report on its own page: back, title, period controls, Print and Ask AI, then the report. */
export default function ReportView() {
  const key = useParams().key ?? ''
  const [params, setParams] = useSearchParams()
  const review = key === 'monthly-review'
  const def = reportByKey(key)
  const { seesMoney, isOwner } = useAuth()
  const [reportRevision, setReportRevision] = useState(0)
  // A link from the agent or another screen can open the report on a period: ?from=&to=, ?to= (as on), ?month=, ?fy=.
  const day = (v: string | null) => (v && /^\d{4}-\d{2}-\d{2}$/.test(v) ? v : null)
  const linkedFrom = day(params.get('from'))
  const linkedTo = day(params.get('to'))
  const linkedMonth = /^\d{4}-\d{2}$/.test(params.get('month') ?? '') ? params.get('month')! : linkedFrom?.slice(0, 7) ?? null
  const linkedFy = /^\d{4}-\d{2}$/.test(params.get('fy') ?? '') ? params.get('fy')! : null
  const [preset, setPreset] = useState<Preset>(linkedFrom && linkedTo ? 'custom' : 'fy')
  const [[from, to], setRange] = useState<[string, string]>(linkedFrom && linkedTo ? [linkedFrom, linkedTo] : presetDates('fy'))
  const [asOn, setAsOn] = useState(linkedTo ?? iso(new Date()))
  const [month, setMonth] = useState(linkedMonth ?? monthKey())
  const [fy, setFy] = useState(linkedFy ?? fyOf())
  useEffect(() => {
    if (linkedFrom && linkedTo) {
      setPreset('custom')
      setRange([linkedFrom, linkedTo])
      setAsOn(linkedTo)
      setMonth(linkedFrom.slice(0, 7))
    } else if (linkedFrom) {
      const today = iso(new Date())
      setPreset('custom')
      setRange([linkedFrom, today])
      setAsOn(today)
      setMonth(linkedFrom.slice(0, 7))
    } else if (linkedTo) {
      setPreset('fy')
      setRange([presetDates('fy')[0], linkedTo])
      setAsOn(linkedTo)
    } else {
      setPreset('fy')
      setRange(presetDates('fy'))
      setAsOn(iso(new Date()))
    }
    setMonth(linkedMonth ?? monthKey())
    setFy(linkedFy ?? fyOf())
  }, [key, linkedFrom, linkedTo, linkedMonth, linkedFy, params])
  if (!def || (def.money && !seesMoney)) return <Navigate to="/reports" replace />

  const selectedMonth = review ? (params.get('month') || MONTHS[1].value) : month
  const monthOptions = review ? MONTHS.slice(1) : MONTHS
  const p: PeriodValue = { from, to: def.period === 'asof' ? asOn : to, month: selectedMonth, fy }
  const label = def.period === 'range' ? `${date(from)} to ${date(to)}` : def.period === 'asof' ? `As on ${date(asOn)}`
    : def.period === 'month' ? MONTHS.find((m) => m.value === selectedMonth)?.label ?? selectedMonth : def.period === 'fy' ? `FY ${fy}` : `As of ${date(iso(new Date()))}`
  const box = 'h-10 rounded-lg border border-input bg-card px-3 text-sm'

  return (
    <Page>
      <PageHeader back="/reports" title={def.title} sub={`${categoryOf(def.category)?.title} · ${label}`}
        ask={`Explain the ${def.title} report for ${label} and point out anything I should act on`}
        actions={<Button variant="outline" onClick={() => window.print()}><Printer className="h-4 w-4" />Print</Button>} />
      {def.period !== 'none' && (
        <div className="flex flex-wrap items-center gap-3 rounded-xl border bg-card p-3 shadow-sm print:hidden">
          {def.period === 'range' && <>
            <SegmentedTabs tabs={PRESETS} value={preset} onChange={(v) => { setPreset(v); if (v !== 'custom') setRange(presetDates(v)) }} />
            <DateRange from={from} to={to} onChange={(f, t) => { setPreset('custom'); setRange([f, t]) }} />
          </>}
          {def.period === 'asof' && <label className="flex items-center gap-2 text-sm text-muted-foreground">As on<input type="date" aria-label="As on date" className={box} value={asOn} onChange={(e) => setAsOn(e.target.value)} /></label>}
          {def.period === 'month' && <div className="w-56"><Choice ariaLabel="Report month" value={selectedMonth}
            onChange={(value) => review ? setParams({ month: value }) : setMonth(value)} options={monthOptions} /></div>}
          {def.period === 'fy' && <div className="w-44"><Choice ariaLabel="Financial year" value={fy} onChange={setFy} options={FYS} /></div>}
        </div>
      )}
      <div key={reportRevision}>{def.render(p)}</div>
      {key === 'tds-194q' && isOwner && <TdsOpening key={fy} fy={fy} onSave={() => setReportRevision((value) => value + 1)} />}
    </Page>
  )
}
