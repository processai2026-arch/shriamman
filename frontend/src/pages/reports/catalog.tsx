import type { ReactNode } from 'react'
import {
  BookOpenCheck, Boxes, ClipboardList, Factory, FileText, HandCoins, Landmark, Percent, ReceiptIndianRupee, Scale, ShoppingCart,
  Truck, Users, Wallet, ArrowLeftRight, BarChart3, type LucideIcon,
} from 'lucide-react'
import { GstReturns, Outstandings, Register, StockMovement, Tds, TrialBalance } from './views'
import { DailyProfit, DealBalance, ExpenseSummary, LorryShortage, MillingYield, MonthlyReview, SalesByParty, StockSummaryReport, UnitCostByBatch } from './more'

/*
 * Every report in the report centre, grouped the way the sidebar is: Purchase → Inventory → Production →
 * Sales → Accounts → GST & tax. Each says what it covers, what period it runs over, and how to draw it.
 */

/** range = from–to dates, asof = one date, month = a GST month, fy = a financial year, none = as of now. */
export type Period = 'range' | 'asof' | 'month' | 'fy' | 'none'
export interface PeriodValue { from: string; to: string; month: string; fy: string }

export interface ReportDef {
  key: string
  title: string
  description: string
  category: string
  icon: LucideIcon
  period: Period
  /** Shows money: only owner, manager and accountant see it. */
  money?: boolean
  render: (p: PeriodValue) => ReactNode
}

export const CATEGORIES: { key: string; title: string; icon: LucideIcon }[] = [
  { key: 'purchase', title: 'Purchase', icon: ShoppingCart },
  { key: 'inventory', title: 'Inventory', icon: Boxes },
  { key: 'production', title: 'Production', icon: Factory },
  { key: 'sales', title: 'Sales', icon: ReceiptIndianRupee },
  { key: 'accounts', title: 'Accounts', icon: Landmark },
  { key: 'gst', title: 'GST & tax', icon: Percent },
]

export const REPORTS: ReportDef[] = [
  // Purchase
  { key: 'purchase-register', title: 'Purchase register', description: 'Every purchase bill with taxable value, GST, TDS and total', category: 'purchase', icon: ClipboardList, period: 'range', money: true,
    render: (p) => <Register kind="purchase" from={p.from} to={p.to} /> },
  { key: 'deal-balance', title: 'Deal balance', description: 'Ordered, received and still to come on every deal', category: 'purchase', icon: ShoppingCart, period: 'none',
    render: () => <DealBalance /> },
  { key: 'lorry-shortage', title: 'Lorry shortage', description: 'Origin weight against Theni weighbridge, lorry by lorry', category: 'purchase', icon: Truck, period: 'none',
    render: () => <LorryShortage /> },
  { key: 'payables', title: 'Supplier outstanding', description: 'What the mill owes each supplier, with age of the bill', category: 'purchase', icon: Wallet, period: 'none', money: true,
    render: () => <Outstandings kind="payables" /> },
  // Inventory
  { key: 'stock-summary', title: 'Stock summary', description: 'Bags and kg on hand by item, stage and godown, with value', category: 'inventory', icon: Boxes, period: 'none',
    render: () => <StockSummaryReport /> },
  { key: 'stock-movement', title: 'Stock movement', description: 'Opening, in, out and closing for every item over the dates', category: 'inventory', icon: ArrowLeftRight, period: 'range', money: true,
    render: (p) => <StockMovement from={p.from} to={p.to} /> },
  // Production
  { key: 'milling-yield', title: 'Milling yield', description: 'Dal, split, husk and loss per batch against the standard', category: 'production', icon: Factory, period: 'none',
    render: () => <MillingYield /> },
  { key: 'unit-cost-by-batch', title: 'Unit cost by batch', description: 'Raw lot costs, production expenses and dal yield for each finished batch', category: 'production', icon: Factory, period: 'range', money: true,
    render: (p) => <UnitCostByBatch from={p.from} to={p.to} /> },
  // Sales
  { key: 'sales-register', title: 'Sales register', description: 'Every sales invoice with taxable value, GST and total', category: 'sales', icon: FileText, period: 'range', money: true,
    render: (p) => <Register kind="sales" from={p.from} to={p.to} /> },
  { key: 'sales-by-buyer', title: 'Sales by buyer', description: 'Quantity and value sold to each buyer, with share', category: 'sales', icon: Users, period: 'range', money: true,
    render: (p) => <SalesByParty from={p.from} to={p.to} /> },
  { key: 'receivables', title: 'Buyer outstanding', description: 'What each buyer owes, with age of the invoice', category: 'sales', icon: HandCoins, period: 'none', money: true,
    render: () => <Outstandings kind="receivables" /> },
  // Accounts
  { key: 'trial-balance', title: 'Trial balance', description: 'Every ledger balance, debit and credit, as on a date', category: 'accounts', icon: Scale, period: 'asof', money: true,
    render: (p) => <TrialBalance to={p.to} /> },
  { key: 'expenses', title: 'Expenses', description: 'Electricity, labour, diesel and other running costs paid', category: 'accounts', icon: BookOpenCheck, period: 'range', money: true,
    render: (p) => <ExpenseSummary from={p.from} to={p.to} /> },
  { key: 'daily-profit', title: 'Daily profit', description: 'Taxable sales, cost of goods sold, gross margin and net profit by day', category: 'accounts', icon: ReceiptIndianRupee, period: 'range', money: true,
    render: (p) => <DailyProfit from={p.from} to={p.to} /> },
  { key: 'monthly-review', title: 'Monthly buying and selling review', description: 'Purchases and sales by item and party, buying rates and gross margins', category: 'accounts', icon: BarChart3, period: 'month', money: true,
    render: (p) => <MonthlyReview month={p.month} /> },
  // GST & tax
  { key: 'gstr1', title: 'GSTR-1', description: 'Outward supplies for the month: B2B, B2C and HSN summary', category: 'gst', icon: Percent, period: 'month', money: true,
    render: (p) => <GstReturns month={p.month} part="gstr1" /> },
  { key: 'gstr3b', title: 'GSTR-3B', description: 'Tax payable and input credit for the month', category: 'gst', icon: Percent, period: 'month', money: true,
    render: (p) => <GstReturns month={p.month} part="gstr3b" /> },
  { key: 'tds-194q', title: 'TDS on purchase (194Q)', description: 'TDS deducted from suppliers past ₹50 lakh in the year', category: 'gst', icon: Landmark, period: 'fy', money: true,
    render: (p) => <Tds fy={p.fy} /> },
]

export const reportByKey = (key: string) => REPORTS.find((r) => r.key === key)
export const categoryOf = (key: string) => CATEGORIES.find((c) => c.key === key)
