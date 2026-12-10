# Brief A: lorry checks, matching, posting and purchase permissions

Migration number: **013**. Test script: `backend/tests/A_scenarios.php`.
Main files: `backend/src/Domain/Loads.php`, `Purchase.php`, `Books.php`, `backend/src/Ai/Documents.php` (only
`matchLoad` and what it needs), `backend/src/routes.php` (purchase, lorry, document, voucher-cancel routes),
`frontend/src/pages/purchase/LorryDetail.tsx`, `DealDetail.tsx`, `Lorries.tsx`.
Other workers are changing, in parallel: `Loads::decide` and the Needs you screen (brief B), Material Report fields in
`Documents.php` and stock code (brief C). Do not change those parts.

The owner's rule (decided 2026-12-06): **auto mode posts a lorry by itself only when every check passes; any
mismatch, missing proof, payment or deduction waits for the owner.** Today the code does not do this.

## A1. Deal progress counts only posted lorries (review point 4)
`po_progress` (migration 003) sums `origin_net_kg`, `theni_net_kg`, `bill_amount` of every load that is not rejected,
so lorries still in review inflate progress and the clearance sheet.
- Recreate the view: `billed_kg`, `received_kg`, `short_kg`, `billed_amount`, `loads` count only `status = 'posted'`.
  Add at the end: `pending_loads`, `pending_kg` (origin kg of loads not posted and not rejected), `pending_amount`.
- `Purchase::clearance` shows posted figures only and returns `pending_loads`, `pending_kg`, `pending_amount`
  separately ("Not yet in the books").
- Deal screens show pending lorries apart from posted ones (DealDetail loads tab, clearance tab, deal list progress).
- Anything that asks "is there quantity left on this deal" (matching, `maybeComplete`) must count posted + pending
  so a deal is not over-filled.

## A2. Proforma check compares weight, not only bags (point 5)
`crossCheck` check 4 compares bags only. A proforma has bags, a nominal quantity (often quintals), and sometimes a
handwritten actual kg (field `handwritten_kg`); the bill has bags and kg.
- Proforma kg = `handwritten_kg` if read, else `qty` converted from `qty_unit` (qtl ×100, mt ×1000, kg).
- Result `match` only if bags are equal **and** kg differ by no more than a new rule `proforma_kg_tolerance_kg`
  (default 0, add it to `rules` with a plain label, group "Lorry checks"). Otherwise `mismatch`, and the detail says
  which one differs ("600 bags both; bill 30,050 kg vs proforma 29,920 kg").
- Keep the Theni weight check as it is (it already gives the shortage).

## A3. Every proof must be present and sound before acceptance (point 6)
Today only a missing proforma check or Theni weight forces Needs you; a missing GPS photo, a lorry number seen on no
document, a missing or old 194C declaration and low-confidence readings still allow `accepted`.
- A lorry is `accepted` only if **every** check is `match`, except `theni_weight` = `warn` (shortage inside
  tolerance, which still creates its shortage exception). Any `missing`, `warn` (other than that) or `mismatch` →
  `needs_you`, and the notification lists each reason in plain words.
- GPS photo: `missing` if no photo; `mismatch` if the plate differs, the photo has no readable time, the time is
  before origin weighment, or the time is more than rule `gps_photo_max_minutes_after_theni` after the Theni
  weighment; place: add rules `mill_lat`, `mill_lng`, `gps_max_km_from_mill` (defaults: leave lat/lng empty = place
  not checked, 2 km) and when set, a photo with lat/lng farther than that is `mismatch`; with no lat/lng read and the
  rule set → `warn` ("place not readable").
- 194C declaration: must cover the lorry **for the financial year of the bill date** (`Books::fy`). An older year is
  `missing` ("declaration is for 2025-26, bill is 2026-27"). Only relevant when the load has freight; without freight
  the check is `match` with "no freight on this lorry".
- Lorry number: `missing` (no document shows it) blocks acceptance.
- Low confidence: new rule `ocr_min_confidence` (default 0.7). Any document used by a check with confidence below
  it adds check `reading_confidence` = `warn` naming the documents ("Theni slip read with low confidence: please
  check the figures").
- Commodity `warn` and travel-time `warn` block acceptance.

## A4. Auto mode really posts (point 7)
When `crossCheck` ends with `accepted` and rule `auto_accept_when_all_match` is on, call `Loads::post($id, 'auto')`
in the same flow (post must succeed or the load goes to `needs_you` with the reason, e.g. "bill amount not read").
Notify the owner "Lorry X posted automatically" (info). When the rule is off the load stays `accepted` and waits.

## A5. Posting cannot skip the checks (point 8)
`Loads::post` today needs only four fields, ignores status and open exceptions, and marks an open GPS exception
"yes" by itself.
- Post is allowed only when the load is `accepted`, **or** the owner approves it: new endpoint
  `POST /purchase/lorries/{id}/approve` (OWNER only) with a required reason, which records the approval
  (columns on `loads`: `approved_by`, `approved_at`, `approval_note`; audit-logged) and then posts.
- Even with approval, posting is refused while the load has open exceptions (decide them first) or while the deal's
  checklist is not confirmed (A7).
- Remove the line that marks GPS exceptions "yes". GPS exceptions are decided by the owner like the others.
- `POST /purchase/lorries/{id}/post` keeps working for `accepted` loads (MONEY roles); for anything else it returns
  409 with what is missing. The screen shows "Post to books" only when allowed, "Approve and post" (owner, with a
  reason box) when checks failed but every exception is decided, and otherwise a plain list of what blocks it.

## A6. Posting is safe to repeat, and cancelling a lorry undoes all of it (point 9)
- In `post`, lock the load row (`SELECT ... FOR UPDATE`) inside the transaction and re-check the status there; the
  update to `posted` must be conditional. Add `loads.purchase_voucher_id` (unique) and set it.
- The TDS journal and freight journal must carry `load_id`; add `tds_entries.source_voucher_id` (the purchase voucher).
- New `Loads::cancelPosting(int $loadId, string $reason)` (OWNER, `POST /purchase/lorries/{id}/cancel-posting`):
  in one transaction cancel the purchase voucher, its TDS journal(s), freight journal(s) and freight booking, and
  every Debit Note booked for that load's exceptions (clear `exceptions.voucher_id`, keep the decision); set the load
  back to `needs_you`, clear `purchase_voucher_id`, re-run the checks, audit-log it.
- `POST /vouchers/{id}/cancel` on a voucher that belongs to a posted lorry (its purchase voucher, TDS or freight
  journal) must refuse with "This voucher belongs to lorry X: cancel the lorry posting instead" (link to the lorry).
- LorryDetail: "Cancel posting" button for the owner on posted lorries, with a reason, confirmation text listing what
  will be reversed.

## A7. Deal checklist controls posting (point 2, the checklist part)
`po_checklist.status` exists ('pending','ok','issue','na') but nothing uses it.
- DealDetail checklist tab: each line can be marked OK / Issue / Not needed (MONEY roles), with a "Confirm all terms"
  button; audit-logged.
- A lorry of a deal cannot be posted while any checklist line is `pending` or `issue`. The block message names them.
- Seed/demo data must still post: update `backend/scripts/seed_demo.php` and `seed_demo_more.php` minimally so their
  deals are confirmed before their lorries are posted.

## A8. Matching documents to the right lorry and deal (point 3)
`Documents::matchLoad` attaches by plate to the newest non-posted load of **any** deal (rejected ones included), or
creates a load on the supplier's oldest open deal without checking that the bill fits that deal.
- Plate match: only loads in `arriving`, `reading`, `needs_you`, `accepted`. If loads of more than one deal match,
  do not attach.
- New lorry from a bill or proforma: candidate deals = that supplier's open deals with quantity left (A1), whose item
  matches the bill item (commodity and grade, using the item's name/grade), whose rate equals the bill rate within
  `rate_tolerance_per_kg`, and whose broker matches when the bill names one. Pick the oldest candidate. If none fit,
  or the fit is ambiguous, do not create a load.
- A document that could not be matched gets `documents.match_status = 'unmatched'` (new column) and appears in a
  "Documents waiting for a lorry" list on the Lorries page with a deal picker; `POST /documents/{id}/assign` with
  `po_id` (and optional `load_id`) creates or attaches the load and runs the checks. Show the reason it was not matched.

## A9. Freight is booked once, whichever screen books it (point 10)
Only the lorry posting writes `freight_bookings`. A Payment or Journal entered on the voucher screen can book the same
lorry's freight again.
- Migration: `freight_bookings.po_id` may be NULL.
- `POST /vouchers`: if any line uses a freight ledger (`Lorry Freight Inward`, `Lorry Freight Payable`, or a ledger
  whose name contains "freight"), the body must carry `freight: {vehicle_no, lr_no}`; insert a `freight_bookings` row
  (`paid_by` = mill_cost, `po_id` from the lorry when one is found for that vehicle) in the same transaction, so the
  existing unique indexes refuse a duplicate with a clear message ("Freight for TN30BS3659 LR 2543 is already booked
  in Journal 57"). Cancelling that voucher cancels the booking (already handled by `Books::cancel`).
- `frontend/src/pages/accounts/VoucherEntry.tsx`: when a freight ledger is picked, show Lorry number and LR number
  fields (required).

## A10. Re-checking keeps decisions (point 13, the re-check part)
`crossCheck` deletes every open exception and creates new ones, losing their ids and anything attached.
- Upsert by `(load_id, kind)`: an open exception whose condition still holds is updated (amount, detail) in place; a
  new condition inserts one; an open exception whose condition is gone is closed (add status `cleared` to the CHECK,
  with `decided_at`, note "No longer applies after re-check"). Decided exceptions are never touched.
- Brief B adds statuses and follow-up dates to exceptions in its own migration; write your status change so both
  work (only add `cleared`).

## A11. Mill and store staff do not see or change prices (point 22, purchase part)
`GET /purchase/deals/{id}` and `GET /purchase/lorries/{id}` return rates and amounts to mill and store roles, and
`PUT /purchase/lorries/{id}` lets them change billed rate, amount and freight.
- For roles without `Auth::seesMoney()`: remove rate, amount, value and freight fields from deal, loads list, revisions,
  lorry, clearance-like data and document `fields` (`amount`, `rate`, `rate_per_kg`, `freight`, `advance`,
  `handwritten_amount`, any key containing "amount" or "rate").
- `PUT /purchase/lorries/{id}`: non-money roles may change only bags, origin/Theni kg, bill number, LR number; sending
  a money field returns 403 "Only the owner, manager or accountant can change amounts".
- Screens already hide money for these roles; make sure nothing breaks when the fields are absent.

## Scenarios your test script must cover
1. A lorry in review does not change the deal's billed kg / amount; posting it does; pending figures show apart.
2. Proforma 600 bags / 29,920 kg vs bill 600 bags / 30,050 kg → `bill_vs_proforma` mismatch; equal kg → match.
3. Missing GPS photo → needs_you; GPS without time → mismatch; declaration of last FY with freight → needs_you.
4. All checks pass with auto on → a GST PURCHASE voucher exists for the load and status is `posted`; auto off → `accepted`, no voucher.
5. `post` on a `needs_you` load → refused; owner approve with open exception → refused; after deciding → approve posts.
6. Posting twice → second refused, one purchase voucher; cancel-posting reverses purchase, TDS, freight, Debit Note,
   stock, and the load is `needs_you`; cancelling the purchase voucher directly is refused.
7. Checklist pending → post refused.
8. Two open deals of one supplier, different rates: a bill at the second deal's rate attaches to the second deal;
   a bill fitting neither → document `unmatched`, no load created.
9. A Journal booking freight for a lorry/LR already booked by posting → refused.
10. Re-check keeps the open exception id; a resolved condition becomes `cleared`; a decided one is unchanged.
11. As `mill`: deal and lorry responses carry no rate/amount fields; PUT with `bill_amount` → 403.
