export const orderStatus = {
  draft: 'Draft',
  confirmed: 'Confirmed',
  part_dispatched: 'Part dispatched',
  dispatched: 'Dispatched',
  cancelled: 'Cancelled',
}

export const dispatchStatus = { loaded: 'Loaded', invoiced: 'Invoiced', cancelled: 'Cancelled' }

export type Customer = {
  id: number
  name: string
  place: string | null
  over_credit_limit: boolean | null
  overdue: boolean
}

export type SaleStock = { id: number; name: string; pack_kg: string | null; bags: string; kg: string }

export type Order = {
  id: number
  financial_year: string
  order_no: number
  order_date: string
  customer_ledger_id: number
  customer: string
  delivery_date: string | null
  delivery_place: string | null
  taken_by: number
  taken_by_name: string
  note: string | null
  status: keyof typeof orderStatus
}

export type OrderLine = {
  id: number
  item_id: number
  item: string
  bags: string
  kg: string
  rate_per_kg?: string
  note: string | null
  loaded_bags: string
  loaded_kg: string
}

export type Dispatch = {
  id: number
  order_id: number
  order_no: number
  financial_year: string
  customer: string
  dispatch_date: string
  vehicle_no: string
  driver_phone?: string | null
  loaded_by: string
  bag_count_source: 'manual' | 'cctv'
  status: keyof typeof dispatchStatus
  bags: string
  kg: string
}

export type OrderDetail = Order & {
  lines: OrderLine[]
  dispatches: (Dispatch & { lines: { id: number; item: string; bags: string; kg: string }[] })[]
  invoices: { id?: number; voucher_no: string; voucher_date: string; dispatch_id: number; status: 'active' | 'cancelled' }[]
}

export const orderRef = (o: Pick<Order, 'financial_year' | 'order_no'>) => `${o.financial_year}/${o.order_no}`
export const awaitingLoad = (o: Order) => o.status === 'confirmed' || o.status === 'part_dispatched'
export const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date())

export function creditWarnings(customer: Customer) {
  return [customer.over_credit_limit && 'Over credit limit', customer.overdue && 'Payment overdue'].filter(Boolean).join(' · ')
}
