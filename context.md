# Shri Amman Dhall Mill ERP: working context

This file is the handover for anyone (person or AI) who picks up this project. It records what was built, why,
how to run and deploy it, the owner's decisions and what is still pending. Read it together with `README.md`
(run and deploy steps) and `docs/ARCHITECTURE.md` (the original plan).

Last updated: 2026-12-10. Live version: `cb90b77` on branch `build/erp-v1`.

---

## 1. The project in one paragraph

An ERP for Shri Amman Dhall Mill (urad dal mill, Theni) with an AI assistant called **Kynetropo Agent**. It covers
purchase deals and lorries, inventory, milling (production), sales, accounts in Tally terms, GST and reports.
The agent reads bills, weighment slips and voice notes, checks each lorry against the deal and the rules, posts what
passes by itself and brings the rest to the owner ("Needs you"). Client contract: ₹65,000, agreement dated
4 Dec 2026. Live at **https://amman.kynetropo.com**.

## 2. Stack

| Part | Choice |
|---|---|
| API | Plain PHP 8.3 (`backend/src/routes.php` holds every route), Diamond Fencing pattern |
| Database | PostgreSQL (dev: Postgres 17 on port 5433, db `amman`; live: PostgreSQL 18 on the shared VPS) |
| Web app | React + Vite + TypeScript, with the Diamond Fencing (DF) UI kit copied into `frontend/src/components/shared` and `frontend/src/styles` |
| AI | Pluggable routing: tables `ai_providers`, `ai_models`, `ai_routes` (task → ordered list of models). The built-in `scripted-v1` model always answers last, so the app never goes silent |
| Android | Capacitor project in `frontend/android` (appId `com.kynetropo.amman`). **Parked** by the owner |

## 3. Running it locally

- Dev DB: `"/c/Program Files/PostgreSQL/17/bin/psql" -U postgres -p 5433 -d amman`
- Dev API: `127.0.0.1:8047` (preview config `amman-api` in `D:\startup\.claude\launch.json`)
- Web: Vite (preview config `amman-web`, usually port 5176)
- Type-check: `cd frontend && npx tsc --noEmit -p tsconfig.app.json`
- PHP lint: `php -l backend/src/routes.php`
- Demo data: `backend/scripts/seed_demo.php` and `seed_demo_more.php`
- Browser fetch from the app tab: header `Authorization: Bearer ${localStorage.amman_access}`

## 4. Deploying

- `bash deploy/deploy.sh` from the project root. It needs a clean git tree, builds the web app, uploads, releases
  and prints `live: <sha>`.
- VPS app folder: `/var/www/sites/amman.kynetropo.com/app`, files owned by `site_amman`.
  Run PHP scripts there as `sudo -u site_amman php ...` (running as www-data fails with "Could not open input file").
- First logins for each role are in root-only files on the VPS. Never print them into chat or commit them.
- **Deploy only when the owner says so.**

## 5. Roles

- `owner`: everything, including AI settings, email settings, audit log and rule changes.
- Money roles (`owner`, `manager`, `accountant`): see amounts, vouchers, ledgers, reports with money.
- `mill`, `store`: quantities only (dashboard shows four quantity cards).

## 6. What was built, in order

### fc3ee89: modules in business order, report centre, agent panel, demo data
- Sidebar modules in working order: Purchase, Inventory, Production, Sales, Accounts, Reports, Settings.
- New list pages: purchase bills, supplier payments, receipts, expenses (`pages/accounts/VoucherList.tsx`),
  suppliers and customers (`pages/accounts/Parties.tsx`), items, godowns, stock movement, repack, yield standards.
- Report centre in the DF style: 15 reports in 6 categories (purchase, inventory, production, sales, accounts, GST),
  favourites, search, period presets, print and Ask AI (`pages/reports/catalog.tsx`, `Reports.tsx`, `ReportView.tsx`).
- Kynetropo Agent panel in a Hostinger-like layout: chats, files, skills, jobs, approvals, voice input and read-aloud.
- Demo data loaded locally and on live: 5 deals, 8 lorries, 44 vouchers, 3 milling batches, 3 AI chats, 5 users.

### de09e90: record pages, header, sidebar, update button
- Detail pages with sub-tabs (DF style) for deals, lorries, vouchers, items, milling batches and party statements,
  each with an Activity tab from `/audit/{entity}/{id}`.
- Header uses icon buttons with tooltips and a breadcrumb instead of big boxes.
- Collapsed sidebar opens a flyout on mouse hover.
- "New version ready" button appears when a new build is deployed (`components/layout/UpdateBar.tsx`).
- Floating "Ask Kynetropo Agent" bar when the agent panel is closed (`components/layout/AskBar.tsx`).
- Kynetropo favicon.

### b7e43ad: dashboard
- Dashboard rebuilt the DF way: date presets, stat cards, top suppliers and buyers, who owes, expenses,
  stock by item, recent lorries and invoices.
- The "Needs you" decisions list lives only on the Needs you page; the dashboard just shows the count with a link.

### cb90b77: simpler settings (current live version)
The owner said settings, and AI settings especially, were too complex. Changes:
- **Settings home** (`/settings`, `pages/settings/SettingsHome.tsx`): one card per area with a Ready / Not set up badge.
- **AI assistant** (`/settings/ai`, `pages/settings/AiSettings.tsx`) in three steps:
  1. Connect an AI: cards for Google Gemini (recommended, free), Groq (free backup) and Claude (paid, for go-live).
     Paste a key and Save: it is added (not replaced) and tested straight away. Test and Remove buttons.
     A key set in the server's environment shows as "Connected (server key)"; the key itself is never sent to the browser.
  2. Choose how it answers: one switch, "Free (testing)" or "Best quality (paid)".
  3. AI wallet summary with a link to full usage (`/settings/wallet`).
  The old per-task routing and model price tables are folded under "Advanced" (`AiAdvanced` in `AiModels.tsx`).
- **Checks & limits** (`/settings/rules`): rules grouped into Lorry checks, Purchase and TDS, Alerts and daily reports,
  each with its unit. The GPS photo window is shown in hours (stored in minutes). One Save bar with Undo.
- **Email** (`/settings/email`): pick the provider first, then only address and password; server, port, security,
  sender name and reply-to are under Advanced.
- New API routes (owner only): `POST /ai/providers/{key}/test` (sends "Say OK", costs nothing, never touches the
  wallet), `PUT /ai/preset` with `{preset: "free" | "quality"}`, `PUT /ai/providers/{key}/keys` accepts
  `append: true`, and `/ai/models` now returns `server_key` per provider.

## 7. AI routing reference

| Task | Free preset | Best-quality preset |
|---|---|---|
| agent_chat | Gemini Flash-Lite → Gemini Flash → GPT-OSS 120B (Groq) | Claude Sonnet → Claude Haiku → Gemini Flash |
| extract_entities | as agent_chat | Claude Haiku → Gemini Flash |
| ocr_document | Gemini Flash → Flash-Lite | Gemini Flash → Claude Sonnet |
| voice_transcribe | Gemini Flash → Flash-Lite | Gemini Flash |
| digest, bank_categorise, compact | Flash-Lite → GPT-OSS 120B | Claude Haiku → Flash-Lite |

Every chain ends with the built-in `scripted-v1`. Free preset sets the route mode to `test`, quality sets `production`.

Free keys for testing (the owner enters them; never paste keys into chat or files):
- Google Gemini: https://aistudio.google.com/apikey (primary)
- Groq: https://console.groq.com/keys (backup)
- OpenRouter: optional
Free plans may use what is sent to improve their models, so use them with demo data only.

## 8. Rules (defaults)

| Key | Default | Meaning |
|---|---|---|
| weight_shortage_tolerance_kg | 50 | Shortage per lorry accepted without asking (kg) |
| weight_shortage_tolerance_pct | 0.5 | Same, as % of the load |
| rate_tolerance_per_kg | 0 | Bill rate difference accepted (₹/kg) |
| gps_photo_max_minutes_after_theni | 720 | Unloading photo window after the Theni weighment (shown as 12 hours) |
| auto_accept_when_all_match | true | Post a lorry by itself when every check passes |
| default_cd_percent | 3 | Cash discount on a new deal |
| tds_194q_threshold | 5000000 | TDS 194Q starts after this purchase value per PAN per year (₹) |
| tds_194q_rate | 0.1 | TDS 194Q rate % |
| po_inactivity_hours | 24 | Alert when an open deal is quiet this long |
| morning_checklist_time | 07:30 | Morning checklist |
| evening_report_time | 20:00 | Evening report |

## 9. Owner decisions and standing rules

- The owner is the only decision-maker. Ask all open questions in one batch.
- App and UI in English only. Never show § signs or internal document references in the UI.
- The agent replies in the user's own language and script (Tamil, English or Tanglish).
- Exception buttons: Yes = recover from supplier (Debit Note once the lorry is posted), No = let it go,
  Alter = recover a different amount.
- No live Tally link: Tally names, groups and voucher types everywhere, with Tally XML / Excel import and export.
- Push notifications and email first; WhatsApp later. CCTV left out (hook only).
- `client-docs/` holds real Aadhaar, PAN and bank numbers: never commit it, never use it in seeds or demo data.
- Secrets never go into repo files. Never type passwords or API keys into live forms on the owner's behalf.
- Commit or push only when asked; deploy only on the owner's explicit OK.

## 10. Pending

- **Android APK: parked** ("don't build SDK now, we do later, but remember"). When asked: download the Android SDK
  to D: (about 1-2 GB, ask first), then build `frontend/android` with `VITE_API_URL=https://amman.kynetropo.com/api`.
- **Clear demo data before go-live**, when the owner asks.
- **Live AI key**: check Settings → AI assistant on live; if no AI is connected, the owner pastes a free Gemini key.
- Email sending account and alert recipients are set by the mill in Settings → Email.
- Razorpay top-up for the AI wallet (manual top-up only today).
- Web bundle has a chunk over 500 kB (build warning); split it if load time becomes a problem.

## 11. Fixes worth remembering

- Live seed scripts must run as `site_amman`, not www-data.
- Stock list rows need unique ids (`${id}-${state}-${godown}`) or React warns about duplicate keys.
- A negative supplier outstanding is shown as "Advances with suppliers", not a negative amount to pay.
- After rewriting a page while the dev server is open, Vite hot reload can leave it on the loader; a full reload fixes it.
