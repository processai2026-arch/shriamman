# Shri Amman Dhall Mill ERP + Kynetropo Agent

Purchase deals, lorries and documents, stock and milling, sales, accounts, bank reconciliation and reports for
Shri Amman Dhall Mill (Theni), with an AI personal secretary that reads documents, answers in Tamil or English and
prepares entries for approval. Tally terms throughout; Tally XML and Excel move data both ways.

Design and decisions: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Stack

| Part | What |
|---|---|
| API | PHP 8.3, plain (no framework), PDO pgsql. `backend/` |
| Database | PostgreSQL 17. Migrations in `database/migrations/`, applied in name order |
| Web / owner app | React 18 + Vite + TypeScript + Tailwind (Diamond Fencing UI). Installable PWA. `frontend/` |
| AI | Pluggable model router (Gemini, OpenAI-compatible such as Groq / OpenRouter, scripted fallback). Keys are stored encrypted from the AI models screen |
| Jobs | `backend/scripts/worker.php` every 5 minutes (cron or Task Scheduler) |

## Run on a development machine

1. PostgreSQL 17 with a database `amman` owned by user `amman`, plus `CREATE EXTENSION pg_trgm`.
   A read-only role for the AI (`DB_AI_RO_USER`) is created by migration 006.
2. `backend/.env` from `backend/.env.example`. Generate `JWT_SECRET` and `APP_ENC_KEY` (32 random bytes, base64).
   Never commit `.env`.
3. Database and demo data:
   ```
   cd backend
   php scripts/migrate.php
   php scripts/seed_dev.php
   ```
   The seed refuses to run when `APP_ENV=production`. The demo logins are listed at the top of `scripts/seed_dev.php`
   (local test values only; change them before any real use).
4. API: `php -S 127.0.0.1:8047 -t public public/index.php` from `backend/`.
5. Web: `npm install` then `npm run dev` from `frontend/`. Vite proxies `/api` to the API
   (set `AMMAN_API` to point elsewhere).
6. AI for testing: put a free Gemini key in the environment as `GEMINI_API_KEY`, or add Groq / other free keys on
   **Settings → AI models & routing**. Without a key the scripted fallback still answers simple questions.

To reset the demo: drop and re-create the database, then run steps 3 again.

## Deploy (Kynetropo VPS)

1. `npm run build` in `frontend/` and serve `frontend/dist` as static files; send `/api/*` to PHP-FPM with
   `backend/public/index.php` as the front controller. Unknown paths fall back to `index.html` (client routes).
2. HTTPS is required for the installable app (service worker) and the microphone (voice notes).
3. `APP_ENV=production`, its own database user and password, `STORAGE_DIR` outside the web root, `CORS_ORIGIN` set to
   the site address.
4. Cron: `*/5 * * * * php /path/backend/scripts/worker.php` (PO watch, morning and evening briefs).
5. Email: set the `SMTP_*` values in `.env` (see `backend/.env.example`) and the company email in the database.
   Until then, emails are only queued; the worker sends them once SMTP is set.
6. Back up the database nightly (`pg_dump -Fc`) and the storage folder (uploaded bills, photos, voice notes).

## What is in the app

| Area | Screens |
|---|---|
| Owner | Dashboard, Needs you (exceptions with Yes / No / Alter), Kynetropo Agent panel (chat, files, jobs, approvals) |
| Purchase | Deals with the 12-point checklist, lorries with document cross-check (bill, weighbridge, LR, GPS photo, 194C), Debit Notes for recoveries |
| Sales | GST invoices (CGST + SGST or IGST from the buyer's state), receipts, bill-wise dues |
| Accounts | Day Book, voucher entry (Payment, Receipt, Contra, Journal), ledgers and statements, bank reconciliation (upload the bank's Excel or CSV), email vouchers to parties |
| Reports | Trial Balance, Outstandings (receivables and payables with ageing), Purchase and Sales Registers, TDS 194Q per PAN, stock movement; each exports to Excel |
| Stock | Stock summary by godown, milling batches with yield check |
| Settings | AI models and routing, AI wallet, rules and tolerances, Tally / Excel import and export, audit log |

A sample bank statement for trying the upload is in `docs/samples/bank-statement-sample.csv`.

Tally keys work as in Tally: F9 purchase deals, F8 sales invoice, F5 ledgers, F4 lorries, F10 Day Book, Alt+J Kynetropo Agent.

## Still needed from the mill

Final purchase checklist and tolerances, the item / grade / brand / bag-size list, godowns, standard yields,
invoice format with HSN, a Tally export of masters and opening balances, the user list with roles, the email account
for sending Debit Notes, and two or three suppliers' sample document sets for reading tests.
