# Rules for every worker on the Shri Amman Dhall Mill ERP

You are fixing gaps found in a review of this ERP. Your brief is one file in `docs/tasks/`. Read `context.md` (whole
project) and `docs/ARCHITECTURE.md` first, then the code your brief names. Do exactly your brief; if something in it
is impossible or wrong, say so in your report instead of guessing.

## The system
- API: PHP 8.3, no framework. All routes in `backend/src/routes.php` (`$router->get/post/put(path, fn, ROLES)`).
  Role lists: `OWNER`, `MONEY` (manager, accountant), `PURCHASE_ROLES`; `Auth::is()` always lets owner and super_admin in.
  `Auth::seesMoney()` = owner, manager, accountant. Helpers: `DB::one/all/value/exec/insert/update/tx`, `V::` validation,
  `HttpError`, `Audit::log`, `Notify::send`, `Rules::num/get`. Domain logic in `backend/src/Domain`, AI in `backend/src/Ai`.
- Books: `Books::post(voucher, entries, moves)`; entries are `[ledger_id, +Dr/-Cr, bill_ref_kind?, bill_ref_no?]`.
  **A posted voucher is never edited**: it is cancelled (`Books::cancel`) and entered again. Stock can never go negative
  (database trigger). Money is `numeric`, never float columns.
- Database: PostgreSQL. **Add one new migration file only, with the number your brief gives**
  (`database/migrations/0NN_name.sql`). Never edit an existing migration. Views: `CREATE OR REPLACE VIEW` (new columns
  only at the end) or `DROP VIEW ... ; CREATE VIEW ...`. Grant SELECT on new tables to `amman_ai_ro` like 006 does,
  except tables holding bank numbers or personal IDs.
- Web: React + TypeScript + the Diamond Fencing kit (`frontend/src/components/shared`, `components/page.tsx`,
  `components/record.tsx`). Use the existing components (ListShell, RecordDetailPage, RecordTabs, Section, Stat,
  Choice, Dialog, Button, BusyLabel, toast). New record screens get sub-tabs and an Activity tab like
  `pages/accounts/VoucherDetail.tsx`. Routes in `frontend/src/App.tsx`, sidebar in `components/layout/AppShell.tsx`.
- Business standards: masters vs transactions; every money/stock change is a voucher; cancel with reversal, never edit;
  maker-checker where the brief asks for approval; every change audit-logged; money hidden from mill/store roles.

## Words on screen
English only, plain words, Tally terms (Ledger, Voucher, Debit Note, Bill-wise, Godown, Stock Journal). Never show `§`,
internal names (BRD, FR-x, brief numbers, ADR) or raw keys to users. Error messages say what to do next.

## What you may not do
- No git commands that change anything (no commit, add, checkout, stash). No network, no new packages.
- Never touch `client-docs/`, `.env` files, real customer data, keys or passwords. Test data must be invented.
- Do not rewrite code outside your brief except the minimum glue it needs; if you must, list it in the report.

## Checks you must run before reporting
1. `php -l` on every PHP file you changed or added.
2. `cd frontend && npx tsc --noEmit -p tsconfig.app.json` (must print nothing).
3. Write `backend/tests/<brief-number>_scenarios.php`: a CLI script that requires `../src/bootstrap.php`, does
   `App\Core\Auth::actAs('owner')` (logins available: owner, accountant, mill, kynetropo), opens a transaction with
   `App\Core\DB::pdo()->beginTransaction()`, builds its own invented test data, runs every scenario in your brief,
   prints `PASS`/`FAIL <reason>` per scenario, and **always rolls back** at the end. You cannot run it (the sandbox has
   no database); Claude runs it after your round, so make it correct and self-contained. It must also work after your
   migration is applied.

## Report (your final message)
- For each numbered item in the brief: what you changed (files, functions), or why not.
- New migration, routes and screens.
- Anything you were unsure of, and anything left undone.
