import { useState } from 'react'
import { Page, PageHeader, DateRange } from '@/components/page'
import { StockMovement } from '@/pages/reports/views'
import { fyStart, iso } from '@/pages/reports/views'

/** Opening, in, out and closing per item for the dates chosen (Tally's Stock Summary with movement). */
export default function Movement() {
  const [[from, to], setRange] = useState<[string, string]>([fyStart(), iso(new Date())])
  return (
    <Page>
      <PageHeader title="Stock movement" sub="Opening, inward, outward and closing for every item. Inward is lorries and milling output; outward is sales and milling issue."
        ask={`Explain stock movement from ${from} to ${to}. Anything unusual?`}
        actions={<DateRange from={from} to={to} onChange={(f, t) => setRange([f, t])} />} />
      <StockMovement from={from} to={to} />
    </Page>
  )
}
