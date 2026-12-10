# Brief B: settlement chart before payment, payments linked to deals, deferring claims, quality disputes

Migration number: **014**. Test script: `backend/tests/B_scenarios.php`.
Main files: new `backend/src/Domain/Settlement.php` and `backend/src/Domain/Claims.php`; `Purchase.php` (`clearance`
only), `Loads.php` (`decide` and `bookRecovery` only), `Bank.php` (`post` only), `backend/src/Jobs/Automations.php`
(one new job), `backend/src/routes.php` (voucher, payment, exception, bank-post, new settlement and claim routes),
`frontend/src/pages/NeedsYou.tsx`, `pages/purchase/DealDetail.tsx` (clearance/settlement tab only),
`pages/purchase/LorryDetail.tsx` (claim button only), `pages/accounts/VoucherEntry.tsx`, `pages/accounts/Bank.tsx`.
Brief A is changing, in parallel: `crossCheck`, `post`, `po_progress` (it will count only posted lorries and add
`pending_*` columns), freight lines on the voucher screen. Keep your edits away from those parts.

The client's example (Ref 3777): Tally showed ₹4,22,500 payable, the owner's own sheet ₹3,22,870. The ₹99,630
difference was ₹92,250 cash discount (3 %) plus ₹7,380 shortage. The owner wants to see each deduction line, approve
or waive it, and only then release the final payment.

## B1. Settlement chart before the final payment (point 11)
Tables `deduction_charts` and `deduction_lines` (migration 002) exist but nothing uses them. The deal's `cd_percent`
is stored but never deducted anywhere.
- `Settlement::build(int $poId)`: creates or refreshes the deal's **draft** chart from the books:
  posted bill value; cash discount = `cd_percent` × posted bill value (basis shown, e.g. "3 % of ₹30,75,000");
  shortage and rate-difference recoveries (decided yes/alter, booked or not); quality claims (B4); freight to recover
  (`freight_bookings.paid_by = 'mill_for_supplier'`); TDS deducted; advances and payments already made.
  Each line keeps `source_ref` (exception id, voucher id).
- Owner screen (DealDetail, tab "Settlement"): every line with amount, basis, and per line **Apply** / **Waive**
  (waive needs a note) and an editable amount (owner only, audit-logged with before/after). Totals: bill value −
  applied deductions − TDS − paid = **balance to pay**.
- `POST /purchase/deals/{id}/settlement/approve` (OWNER): approves the chart; books what is not yet in the books in
  one transaction: cash discount as a Journal Dr supplier / Cr `Cash Discount Received` (group Indirect Incomes),
  quality and other applied deductions not yet booked as Debit Notes (reuse `Loads::bookRecovery` where an
  exception exists). Stores voucher ids on the chart lines. An approved chart is locked; a new draft can be built
  after cancelling the approval (owner, reason; reverses what approval booked).
- Clearance (`Purchase::clearance`) shows the cash discount line (booked, or "not yet approved") so it matches the
  owner's sheet.

## B2. Payments reach the right deal (point 12)
`POST /vouchers` has no deal link at all, `POST /vouchers/payment` leaves `po_id` optional, `Bank::post` has none; the
clearance sheet counts only payments with `po_id`, so money can sit in the ledger while the deal still shows it due.
- `POST /vouchers` (Payment, Receipt) and `POST /vouchers/payment` accept `po_id` and `payment_kind`
  (`advance` | `final` | `on_account`). When the party is a supplier with open or complete-but-unsettled deals and
  type is Payment, one of `po_id` or `payment_kind = on_account` is required ("Pick the deal this payment is for, or
  mark it On account").
- A `final` payment needs an approved settlement chart (B1) for that deal and may not exceed its balance to pay
  (owner may override with a reason, audit-logged). `advance` needs no chart.
- `Bank::post` and `POST /bank/lines/{id}/post` accept the same `po_id` / `payment_kind`; the bank screen offers the
  supplier's open deals when a supplier ledger is picked.
- New endpoint `GET /purchase/deals/open-for/{ledger_id}` (MONEY) for the pickers: ref, date, item, qty, balance.
- VoucherEntry and Bank screens: deal picker + kind, shown when a supplier ledger is on the voucher.
- Data fix in the migration is not needed; existing payments without `po_id` keep showing as on account.

## B3. A claim can wait for the supplier and be reopened (point 13)
Exceptions accept only one decision, then are locked; there is no follow-up date.
- Migration: exceptions status adds `deferred` (keep the existing ones; brief A adds `cleared` in its own
  migration, so write your CHECK change by dropping and re-adding the constraint with **all** of:
  open, yes, no, alter, deferred, cleared). Columns: `follow_up_on date`, `follow_up_note text`, `reopened_count int`.
  Table `exception_events` (id, exception_id, at, by_user, action, note, before jsonb, after jsonb): every decide,
  defer, reopen, note, letter, reply is a row.
- `POST /exceptions/{id}/defer` (OWNER, MONEY): date + note → `deferred`; it stays in Needs you under "Waiting for
  supplier" with the date.
- `POST /exceptions/{id}/reopen` (OWNER): a decided or deferred exception goes back to `open` with a reason. If its
  Debit Note was booked, the reopen cancels that Debit Note in the same transaction (confirmation text says so).
- `Loads::decide` accepts `deferred` exceptions too (a deferred claim can then be decided).
- Automations: daily job "follow-ups due": for each exception with `follow_up_on <= today` and status `deferred`,
  notify the owner once per day ("Follow up with Mach Impex on the shortage claim for TN30BS3659"), link to it.
- NeedsYou screen: Defer (date picker + note), Reopen, and the event history under each item.

## B4. Quality claim and dispute letter (point 14)
`bookRecovery` supports kind `quality` but nothing creates such a claim; there is no dispute history or approve-then-
send step.
- `POST /purchase/lorries/{id}/quality-claim` (MONEY): reason (pick from: moisture, mesh / size, damaged or rain-hit,
  foreign matter, outturn below promise, other) + note + claim basis (kg × rate, or a ₹ amount) → exception kind
  `quality`, status open, with an event row. LorryDetail: "Raise quality claim" button and dialog; the Material Report
  figures of that lorry (table `quality_checks`) are shown in the dialog when present.
- `Claims::draftLetter(int $exceptionId)`: a plain-English letter to the supplier (date, ref, lorry, bill, the issue,
  the figures, the amount claimed, request to confirm) built from a template — no AI call needed. Stored on an event
  (`action = 'letter_drafted'`). Owner can edit the text.
- `POST /exceptions/{id}/letter/send` (OWNER): sends the approved text to the supplier's email with `Mailer` /
  the email outbox used by `VoucherMail` (attach the Debit Note PDF link if booked); event `letter_sent`. If the
  supplier has no email, say so and keep the letter for printing.
- `POST /exceptions/{id}/note` to record the supplier's reply (event `supplier_reply`).
- NeedsYou and LorryDetail show the claim with its history: raised → letter drafted → sent → reply → decided → Debit
  Note.

## Scenarios your test script must cover
1. Deal with posted bills ₹30,75,000 and CD 3 % → chart has a ₹92,250 cash discount line; a decided shortage of
   ₹7,380 appears; balance to pay = bill − 92,250 − 7,380 − TDS − paid.
2. Waive the CD line → balance rises by 92,250; approve → Journal for CD only if applied; chart locked.
3. Final payment without an approved chart → refused; above the balance → refused; owner override with reason → posted.
4. Payment to a supplier with open deals and neither `po_id` nor on_account → refused; with `po_id` → clearance counts it.
5. Bank line posted with `po_id` → clearance counts it.
6. Defer an exception with a date → status deferred; follow-up job notifies when due; decide it later works.
7. Reopen a decided exception whose Debit Note was booked → Debit Note cancelled, status open, event rows exist.
8. Quality claim → exception kind quality; letter drafted contains the lorry and amount; send without supplier email
   → clear message; decide yes on a posted lorry → Debit Note booked.
