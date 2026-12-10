# Brief D: scanned bank statements, Tally openings and repeat exchange, owner's reports, handover

Migration number: **016**. Test script: `backend/tests/D_scenarios.php`.
Runs after briefs A, B, C are merged: `Bank::post` already takes `po_id` / `payment_kind` (brief B), exceptions have
`deferred`/`cleared` (A, B), stock moves carry `load_id` (C). Read the current code first.
Main files: `backend/src/Domain/Bank.php`, `TallyIO.php`, `backend/src/Jobs/Automations.php`, `backend/src/Ai/DataSets.php`,
`backend/src/routes.php` (bank, import/export, jobs routes), `frontend/src/pages/accounts/Bank.tsx`,
`pages/settings/ImportExport.tsx`, `pages/reports/*`, new `docs/HANDOVER.md`, `backend/scripts/restore.php` or
`deploy/restore.sh`.

## D1. Scanned bank statement to reconciliation (point 19)
The bank screen takes only XLSX, XLS and CSV.
- Upload a PDF or photo of a bank statement: store it as a document (`Documents::upload` with doc_type
  `bank_statement`), read it with the `ocr_document` route asking for rows (date, description, ref/cheque, debit,
  credit, balance) per page. Show an editable preview table (fix a row, delete a row) and a check that the running
  balance adds up (rows where it does not are highlighted). "Import these lines" sends the rows to the existing
  `Bank::import` path (same duplicate skip).
- Suggestions: for each debit line, suggest the supplier ledger and open deal (amount equal to a payment due,
  party name found in the description, RTGS/UTR ref) so posting is one click with `po_id`. Suggestions are only
  suggestions: the user confirms each.

## D2. Tally openings and repeat exchange (point 20)
- Opening bill-wise dues: import (Excel/CSV, same preview-then-apply style as ledgers) with columns party, bill no,
  bill date, due date, amount, Dr/Cr. Each line becomes an opening bill reference for that party (table for opening
  bills, or opening vouchers dated the day before the books start — choose one, explain it) so Outstandings and
  bill-wise payments see them; the sum per party must equal the ledger opening balance, else show the difference and
  refuse until fixed or confirmed by the owner.
- Opening stock: import item, godown, bags, kg, value (rate shown). Posts one "Opening Stock" Stock Journal dated the
  books' start date (once; a second import replaces it only if nothing moved since, else refuses).
- Voucher XML export for repeat runs: every exported voucher carries a stable `REMOTEID`/GUID
  (`amman-voucher-<id>`); keep an export log table (when, from–to, voucher ids, which action). Export mode
  "Changes since last export": new vouchers as `ACTION="Create"`, vouchers cancelled since their export as a
  cancellation entry for the same GUID/number/type. Document in the screen help exactly what Tally does with it and
  mark it "to be confirmed with the mill's Tally" (we cannot test Tally here). Also a reconciliation export: counts
  and totals per voucher type for the period, to compare with Tally's Day Book.

## D3. The owner's proactive reports (point 21)
Existing jobs: quiet deals, morning checklist, evening report. Add (each runs once per period, notifies the owner,
appears in Settings → automations list):
- Month-end ledger check (1st of month for the month before): ledgers on the wrong side — supplier (Sundry
  Creditors) with a debit balance, customer with a credit balance, loan/GST/Duties ledgers negative — listed with
  balance and link.
- Customer payment follow-ups (daily): customers with bills past their credit days (ledger `credit_days`, default
  rule 30), oldest first, with amount and days; one notification per customer per N days (rule
  `customer_followup_every_days`, default 3) and a ready-to-send reminder text (not sent automatically).
- Monthly buying and selling review (1st of month): purchases and sales by item and party vs the month before and the
  same month last year, average buying rate 30/60/90 days, best and worst margins, with plain-English notes on what
  changed. Also as a report in the catalog and a dataset the agent can read (`monthly_review`).

## D4. Handover (point 23, handover part)
- `docs/HANDOVER.md`: how a second developer gets the code, sets up a new Ubuntu server from scratch with
  `deploy/server-setup.sh`, moves the database and uploaded files from the old server (backup files, restore order),
  changes DNS, issues certificates and the renewal timer, rotates every secret, creates logins, and checks the site.
  Who owns what at hand-over (server root, domain, GitHub, AI keys, email account).
- A restore script (`deploy/restore.sh`) that restores a nightly backup (database dump + storage) into a fresh
  setup, with a dry-run mode. It must refuse to run against a database that already has vouchers unless `--force`.

## Scenarios your test script must cover
1. Bank rows from a (mocked) OCR result import like an Excel upload; a running-balance error is reported.
2. Suggestion picks the supplier and deal for a debit equal to that deal's balance.
3. Opening bills for a party that do not add up to its opening balance → refused with the difference.
4. Opening stock import posts one journal; a second import after a sale → refused.
5. Export, cancel one voucher, export changes → the cancelled voucher appears as a cancellation with the same GUID.
6. Month-end check lists a supplier with a debit balance; follow-ups list a customer past credit days once per period.
