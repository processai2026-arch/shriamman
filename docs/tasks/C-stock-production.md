# Brief C: milling by lot, repacking, stock count and drill-down, unit cost and daily profit

Migration number: **015**. Test script: `backend/tests/C_scenarios.php`.
Main files: `backend/src/Domain/Stock.php`, `backend/src/Domain/Reports.php`, `backend/src/Ai/DataSets.php`
(`unitCost`), `backend/src/Ai/Documents.php` (only the Material Report part of the prompt and `saveQuality`),
`backend/src/routes.php` (stock, milling, repack, report routes), `frontend/src/pages/stock/*`,
`frontend/src/pages/reports/catalog.tsx` / `more.tsx`.
Briefs A and B change purchase posting, exceptions and payments in parallel; do not touch those. Brief A will add
`loads.purchase_voucher_id`; do not rely on it.

## C1. Milling uses the lots actually milled (point 15)
Today `startMilling` takes an item and kg, costs it at the average raw rate and expects the global 76 % dal yield,
even when the lorry's Material Report promised 70–72 %. The extractor also drops the "mesh 4 changed to 5" note
(column `quality_checks.mesh_size_alt` exists but is never filled).
- Lot tracking: migration adds `stock_moves.load_id` (nullable). Purchase posting already passes the voucher's
  `load_id`: make `Books::post` copy the voucher's `load_id` onto raw `stock_moves` when a move has none (small,
  safe change in `Books::post`). View `raw_lots`: per load, raw kg in, kg issued to milling, kg left, cost per kg
  (purchase value / kg in), party, vehicle, bill, Material Report outturn min/max.
- `POST /stock/milling` accepts `lots: [{load_id, kg}]` (and still accepts the old item + kg for stock that has no
  lot: opening stock). Issue moves carry the `load_id`; value = each lot's own cost; cannot take more than a lot has.
- Expected dal % = weighted average over the lots of the Material Report mid-point ((min+max)/2), else the
  standard. Store the basis on the batch (`expected_basis` text, e.g. "Material Report 70–72 % (TN30BS3659)").
- Milling screen: pick lots from a list (vehicle, party, date, kg left, outturn promised, cost/kg), kg per lot.
- Material Report reading: prompt asks for `mesh_size_alt` (the mesh actually used when the printed size is struck
  out or changed, e.g. 5) and keeps `mesh4_g` / `mesh6_g`; `saveQuality` stores it, and links `party_ledger_id`
  from the load's deal when known. MillingDetail shows the lots with their promised outturn vs the batch result.

## C2. Repacking keeps loose stock separate (point 16)
`repack` puts the whole kg (packed + loose) onto the packed item: 50 kg into one 30 kg bag shows 1 bag holding 50 kg.
- Packed item gets `toBags × pack_kg`; the remainder goes to a loose item of the same commodity and kind: use the
  existing stock item with no bag size whose name matches, else create one named "Loose <source item name without
  the bag-size prefix>" (kind same as source, no `pack_kg`, same HSN/GST). Value split by kg at the source rate.
- The voucher narration and the screen state both lines. Scenario: 1 × 50 kg → 1 × 30 kg + 20 kg loose.

## C3. Stock drill-down and physical count (point 17)
- Item stock ledger: `GET /stock/items/{id}/ledger?godown_id=&from=&to=` returns every move in date order with
  running bags and kg per godown and the voucher (type, number, party, link). ItemDetail "Movements" tab shows the
  running balance and highlights any day it would have gone below zero in imported history (opening + moves).
- Physical stock count: tables `stock_counts` (id, count_date, godown_id, status draft|approved|cancelled,
  counted_by, approved_by, note) and `stock_count_lines` (count_id, item_id, counted_bags, counted_kg, book_bags,
  book_kg, diff_bags, diff_kg, note). Screen "Stock count" under Inventory: pick godown → list of items there with
  book figures (by item = brand + bag size) → enter counted bags (kg = bags × pack, editable for loose) → save draft
  → owner approves → a "Physical Stock" voucher (Tally type; add it to `voucher_types` if missing) posts the
  differences as stock moves at the current average rate, plus a Journal for the value difference to a
  `Stock Shortage / Excess` ledger (Indirect Expenses). Approval is OWNER only, with the variance shown first.

## C4. Unit cost and daily profit (point 18)
`unitCost()` takes the last batch, adds that day's direct expenses and charges everything to dal.
- Batch costing: when a batch is finished, production expenses (ledgers in group Direct Expenses, excluding purchase
  freight booked against lorries) dated within the batch's start–end are shared among the batches running in that
  period by input kg, added to the batch's WIP value, and so carried into the outputs (still shared by weight among
  saleable outputs, as today). Store `expense_value` and `cost_per_kg_dal` on the batch. A finished batch is not
  recosted later; expenses after it fall to the next batch.
- Cost of goods sold: make sure a sales invoice's stock-out moves carry value at the item's average cost at that time
  (check `Sales::create`; fix only if it does not).
- New report "Daily profit" in the report catalog (category accounts): per day — sales (taxable), cost of goods sold
  (value of stock-out moves on sales vouchers), gross margin, indirect expenses, net; plus a "Unit cost by batch"
  report (batch, lots, raw cost, expenses, dal kg, cost/kg dal, yield vs expected). `unitCost()` in DataSets uses the
  batch figures.

## Scenarios your test script must cover
1. Post two lots with different rates and Material Reports (70–72 %, 75–77 %); mill 1,000 kg from each → batch value
   = each lot's own rate × kg; expected % = 73.5 weighted; taking more than a lot has → refused.
2. Material Report fields with `mesh_size_alt = 5` are stored.
3. Repack 1 × 50 kg → 1 × 30 kg bag (30 kg) + loose item 20 kg; values add up to the source value.
4. Stock ledger shows a running balance that ends at the current balance.
5. Count with a 2-bag shortage → approve → Physical Stock voucher, balance now equals the count; non-owner approve → 403.
6. Batch with expenses in its period → outputs carry raw + expenses; daily profit for a day with one invoice shows
   sales, COGS and margin that agree with the vouchers.
