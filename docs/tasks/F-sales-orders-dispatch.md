# Brief F: sales role, sales orders and dispatch

Migration number: **018**. Test script: `backend/tests/F_scenarios.php`.
Runs after briefs A, B, C are merged. Read the current code first.
Main files: `backend/src/Domain/Sales.php`, new `backend/src/Domain/SalesOrders.php`, `backend/src/routes.php`
(sales routes), `frontend/src/pages/sales/*`, `components/layout/AppShell.tsx` (Sales menu), `App.tsx`.

The `sales` role exists (users CHECK) but no screen or route lets it work. In the meetings the mill described a field
salesperson taking orders from buyers, the store loading bags, and accounts raising the invoice.

## F1. Sales orders (point 22, sales part)
- Tables `sales_orders` (no per FY, date, customer ledger, delivery date, place, status draft|confirmed|part_dispatched|
  dispatched|cancelled, taken_by, note) and `sales_order_lines` (item, bags, kg, rate, note).
- Role `sales`: create and edit own draft orders, see customers (name, place, phone, GSTIN, credit days, and whether
  they are over their credit limit or overdue — not ledger amounts unless the role sees money), see stock available
  per item (bags), record a customer visit (date, customer, note, next visit, GPS from the phone when given; table
  `customer_visits`). Cannot see purchase rates, ledgers or other money screens.
- Manager/owner confirm an order. Confirmed orders show in a list for the store.

## F2. Dispatch
- Table `dispatches` (order, date, vehicle, driver phone, bags loaded per line, `bag_count_source` manual|cctv,
  status loaded|invoiced|cancelled, loaded_by). Store role records what was loaded (cannot exceed stock; part
  dispatch allowed).
- Accounts raise the GST invoice from a dispatch: `Sales::create` prefilled from the dispatch lines and order rates;
  the invoice links back (`sales_invoices`/voucher gets `dispatch_id`), dispatch → invoiced, order status updates.
- Screens: Sales → Orders (list, detail with tabs Lines, Dispatches, Invoices, Activity), Dispatch (store), Visits.
  Sidebar shows each role only what it can use.

## Scenarios your test script must cover
1. As `sales`: create an order; cannot read `/vouchers` or purchase deals (403); customer list has no ledger amounts.
2. Confirm as owner; dispatch part as store; invoice from dispatch → voucher linked, order part_dispatched.
3. Dispatch more than stock → refused.
