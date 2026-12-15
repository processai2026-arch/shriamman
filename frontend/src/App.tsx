import { lazy, Suspense, useEffect } from 'react'
import { BrowserRouter, Navigate, Route, Routes, useLocation } from 'react-router-dom'
import { AuthProvider, useAuth } from '@/contexts/Auth'
import { PageLoader } from '@/components/ui/loader'
import { Toaster } from '@/components/ui/sonner'
import { isNativeApp, setFullErpMode, wantsFullErp } from '@/lib/mobile'
import Login from '@/pages/Login'

const AppShell = lazy(() => import('@/components/layout/AppShell').then((m) => ({ default: m.AppShell })))
const MobileAgent = lazy(() => import('@/pages/MobileAgent'))
const Dashboard = lazy(() => import('@/pages/Dashboard'))
const NeedsYou = lazy(() => import('@/pages/NeedsYou'))
const Deals = lazy(() => import('@/pages/purchase/Deals'))
const PurchaseChecklist = lazy(() => import('@/pages/purchase/Checklist'))
const PurchaseRules = lazy(() => import('@/pages/settings/PurchaseRules'))
const DealForm = lazy(() => import('@/pages/purchase/DealForm'))
const DealCapture = lazy(() => import('@/pages/purchase/DealCapture'))
const DealDetail = lazy(() => import('@/pages/purchase/DealDetail'))
const Lorries = lazy(() => import('@/pages/purchase/Lorries'))
const LorryDetail = lazy(() => import('@/pages/purchase/LorryDetail'))
const QcQueue = lazy(() => import('@/pages/purchase/QcQueue'))
const LorryIncidents = lazy(() => import('@/pages/purchase/LorryIncidents'))
const Stock = lazy(() => import('@/pages/stock/Stock'))
const Milling = lazy(() => import('@/pages/stock/Milling'))
const DayBook = lazy(() => import('@/pages/accounts/DayBook'))
const Ledgers = lazy(() => import('@/pages/accounts/Ledgers'))
const BankPage = lazy(() => import('@/pages/accounts/Bank'))
const Reports = lazy(() => import('@/pages/reports/Reports'))
const StaffKpi = lazy(() => import('@/pages/reports/StaffKpi'))
const ReportView = lazy(() => import('@/pages/reports/ReportView'))
const VoucherList = lazy(() => import('@/pages/accounts/VoucherList'))
const Parties = lazy(() => import('@/pages/accounts/Parties'))
const Items = lazy(() => import('@/pages/stock/Items'))
const Godowns = lazy(() => import('@/pages/stock/Godowns'))
const StockCount = lazy(() => import('@/pages/stock/StockCount'))
const StockCountDetail = lazy(() => import('@/pages/stock/StockCount').then((m) => ({ default: m.StockCountDetail })))
const Movement = lazy(() => import('@/pages/stock/Movement'))
const Repack = lazy(() => import('@/pages/stock/Repack'))
const YieldStandards = lazy(() => import('@/pages/stock/YieldStandards'))
const VoucherDetail = lazy(() => import('@/pages/accounts/VoucherDetail'))
const ItemDetail = lazy(() => import('@/pages/stock/ItemDetail'))
const MillingDetail = lazy(() => import('@/pages/stock/MillingDetail'))
const VoucherEntry = lazy(() => import('@/pages/accounts/VoucherEntry'))
const EmailSettings = lazy(() => import('@/pages/settings/EmailSettings'))
const WhatsAppSettings = lazy(() => import('@/pages/settings/WhatsAppSettings'))
const Statement = lazy(() => import('@/pages/accounts/Statement'))
const AiSettings = lazy(() => import('@/pages/settings/AiSettings'))
const SettingsHome = lazy(() => import('@/pages/settings/SettingsHome'))
const Automations = lazy(() => import('@/pages/settings/Automations'))
const WalletPage = lazy(() => import('@/pages/settings/WalletPage'))
const Rules = lazy(() => import('@/pages/settings/Rules'))
const Audit = lazy(() => import('@/pages/settings/Audit'))
const ImportExport = lazy(() => import('@/pages/settings/ImportExport'))
const VoucherPrint = lazy(() => import('@/pages/accounts/VoucherPrint'))
const Sales = lazy(() => import('@/pages/sales/Sales'))
const InvoiceForm = lazy(() => import('@/pages/sales/InvoiceForm'))
const Orders = lazy(() => import('@/pages/sales/Orders'))
const OrderDetail = lazy(() => import('@/pages/sales/OrderDetail'))
const OrderForm = lazy(() => import('@/pages/sales/OrderForm'))
const Dispatch = lazy(() => import('@/pages/sales/Dispatch'))
const Visits = lazy(() => import('@/pages/sales/Visits'))

function Gate() {
  const { me, ready, seesMoney, isOwner, isQc } = useAuth()
  const location = useLocation()
  const erpParam = new URLSearchParams(location.search).get('erp')
  useEffect(() => {
    if (erpParam === '1') setFullErpMode(true)
    else if (erpParam === '0') setFullErpMode(false)
  }, [erpParam])
  if (!ready) return <PageLoader fullScreen />
  if (!me) return <Routes><Route path="*" element={<Login />} /></Routes>
  const fieldSales = me.role === 'sales'
  const salesOffice = fieldSales || seesMoney
  const dispatch = me.role === 'store' || seesMoney
  const qcAccess = isOwner || ['qc', 'mill', 'manager'].includes(me.role)
  const incidentAccess = isOwner || ['qc', 'mill', 'store', 'manager'].includes(me.role)
  const staffKpiAccess = isOwner || me.role === 'manager'
  const fullErp = erpParam === '1' || (erpParam !== '0' && wantsFullErp())
  const mobileHome = !fieldSales && isNativeApp() && !fullErp
  const home = fieldSales ? '/sales/orders' : mobileHome ? '/agent' : isQc ? '/purchase/qc' : '/'
  return (
    <Routes>
        {seesMoney && <Route path="vouchers/:id/print" element={<Suspense fallback={<PageLoader fullScreen />}><VoucherPrint /></Suspense>} />}
        {!fieldSales && <Route path="agent" element={<Suspense fallback={<PageLoader fullScreen />}><MobileAgent /></Suspense>} />}
        <Route element={<Suspense fallback={<PageLoader fullScreen />}><AppShell /></Suspense>}>
          {(fieldSales || isQc || mobileHome) && <Route index element={<Navigate to={home} replace />} />}
          {!fieldSales && <>
            <Route path="purchase/lorries" element={<Lorries />} />
            <Route path="purchase/lorries/:id" element={<LorryDetail />} />
          </>}
          {qcAccess && <Route path="purchase/qc" element={<QcQueue />} />}
          {incidentAccess && <Route path="purchase/incidents" element={<LorryIncidents />} />}
          {staffKpiAccess && <Route path="reports/staff-kpi" element={<StaffKpi />} />}
          {(salesOffice || dispatch) && <>
            <Route path="sales/orders" element={<Orders />} />
            <Route path="sales/orders/:id" element={<OrderDetail />} />
          </>}
          {salesOffice && <>
            <Route path="sales/orders/new" element={<OrderForm />} />
            <Route path="sales/orders/:id/edit" element={<OrderForm />} />
            <Route path="sales/customers" element={<Parties key="cus" kind="customers" />} />
            <Route path="sales/visits" element={<Visits />} />
          </>}
          {dispatch && <Route path="sales/dispatch" element={<Dispatch />} />}
          {seesMoney && <>
            <Route path="sales" element={<Sales />} />
            <Route path="sales/dues" element={<Sales />} />
            <Route path="sales/new" element={<InvoiceForm />} />
            <Route path="sales/receipts" element={<VoucherList key="rc" kind="receipts" />} />
            <Route path="sales/customers/:id" element={<Statement />} />
          </>}
          {!fieldSales && !isQc && <>
          {!mobileHome && <Route index element={<Dashboard />} />}
          <Route path="needs-you" element={<NeedsYou />} />
          <Route path="purchase/deals" element={<Deals />} />
          <Route path="purchase/checklist" element={<PurchaseChecklist />} />
          <Route path="purchase/deals/new" element={<DealForm />} />
          <Route path="purchase/deals/capture/:kind" element={<DealCapture />} />
          <Route path="purchase/deals/:id/edit" element={<DealForm />} />
          <Route path="purchase/deals/:id" element={<DealDetail />} />
          <Route path="purchase/bills" element={<VoucherList key="pb" kind="purchase-bills" />} />
          <Route path="purchase/payments" element={<VoucherList key="sp" kind="supplier-payments" />} />
          <Route path="purchase/suppliers" element={<Parties key="sup" kind="suppliers" />} />
          <Route path="purchase/suppliers/:id" element={<Statement />} />
          <Route path="stock" element={<Stock />} />
          <Route path="inventory/movement" element={<Movement />} />
          <Route path="inventory/items" element={<Items />} />
          <Route path="inventory/items/:id" element={<ItemDetail />} />
          <Route path="inventory/godowns" element={<Godowns />} />
          <Route path="inventory/stock-count" element={<StockCount />} />
          <Route path="inventory/stock-count/:id" element={<StockCountDetail />} />
          <Route path="milling" element={<Milling />} />
          <Route path="milling/:id" element={<MillingDetail />} />
          <Route path="production/repack" element={<Repack />} />
          <Route path="production/yield" element={<YieldStandards />} />
          <Route path="accounts/expenses" element={<VoucherList key="ex" kind="expenses" />} />
          <Route path="vouchers" element={<DayBook />} />
          <Route path="vouchers/new" element={<VoucherEntry />} />
          <Route path="vouchers/:id" element={<VoucherDetail />} />
          <Route path="ledgers" element={<Ledgers />} />
          <Route path="bank" element={<BankPage />} />
          <Route path="reports" element={<Reports />} />
          <Route path="reports/:key" element={<ReportView />} />
          <Route path="ledgers/:id" element={<Statement />} />
          <Route path="settings" element={<SettingsHome />} />
          <Route path="settings/ai" element={<AiSettings />} />
          <Route path="settings/wallet" element={<WalletPage />} />
          <Route path="settings/rules" element={<Rules />} />
          <Route path="settings/purchase-rules" element={<PurchaseRules />} />
          <Route path="settings/automations" element={<Automations />} />
          <Route path="settings/email" element={<EmailSettings />} />
          {isOwner && <Route path="settings/whatsapp" element={<WhatsAppSettings />} />}
          <Route path="settings/audit" element={<Audit />} />
          <Route path="settings/import-export" element={<ImportExport />} />
          </>}
          <Route path="*" element={<Navigate to={home} replace />} />
        </Route>
    </Routes>
  )
}

export default function App() {
  return (
    <AuthProvider>
      <BrowserRouter>
        <Gate />
        <Toaster position="bottom-center" />
      </BrowserRouter>
    </AuthProvider>
  )
}
