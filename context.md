# Shri Amman Dhall Mill ERP + Kynetropo Agent: complete context, A to Z

This is the full handover for anyone (person or AI) who continues this project. It covers everything from the
first planning message to the live deployment:
- the client and the contract;
- every request the owner made, in order;
- every decision the owner took;
- the architecture, database, API and screens;
- the AI design;
- how to run it locally and how it is deployed;
- the problems fixed;
- what is still pending.

Read it with `README.md` (short run and deploy steps) and `docs/ARCHITECTURE.md` (the original plan, the real
document set and the Tally findings).

| | |
|---|---|
| Last updated | 2026-12-12 |
| Live site | https://amman.kynetropo.com |
| Live version | `9ba9e08` on amman.kynetropo.com (production). Staging dallmill-test.kynetropo.com runs `develop-purchase-workflow` (`81c14a5`, the agent rebuild) |
| Git branch | `build/erp-v1` |
| GitHub | https://github.com/processai2026-arch/shriamman (**public**: checked 12 Dec 2026; only `build/erp-v1` is pushed) |
| Project folder on the build PC | `D:\startup\shri amman dall mill` |

---

## A. Client, contract and source material

- **Client:** Shri Amman Dhall Mill, Theni (Tamil Nadu). It buys urad (black gram) from suppliers and brokers,
  mostly delivered by lorry from Chennai and other places. It mills the urad into dal, split dal and by-products
  (husk, kurunai, dust), repacks them and sells to buyers. The mill has used Tally for many years.
- **Contract:**
  - Quotation of ₹65,000 dated 3 Dec 2026.
  - Service agreement dated 4 Dec 2026.
  - Build time 3 to 5 weeks, then a 3-month test on our server, then a move to the client's own server from month 4.
- **Source material in the project folder.** None of it is committed: PDFs, videos, `_notes/` and `client-docs/`
  are all git-ignored.
  - `Amman Dhall Mill - AI-Powered ERP Business Requirements Document (BRD).pdf`
  - `Amman Dhall Mill - Full Transcription (Audio 1 to 5).pdf`: the client meetings.
  - `Shri_Amman_Dhall_Mill_Quotation_65000 (1).pdf`, `Shri_Amman_Dhall_Mill_Service_Agreement.pdf`
  - `s1.mp4`, `s2.mp4`, `s3.mp4`: three concept videos made with Claude and sent to the client. Frames were
    extracted to `_notes/frames` and used to design the workflow and screens.
  - `client-docs/2026-12-06/`: real lorry bundles (bill 1416, bill 1441, mach.pdf and 19 phone photos).
    **They contain Aadhaar, PAN and bank account numbers of lorry owners. Never commit them, never put them in
    seeds or demo data, never use them unmasked.**
- **Reference projects reused:**
  - `D:\startup\diamond-fencing-new`: the UI kit and the look (main design source).
  - The Eco Sudar AI agent engine: its architecture (propose, then confirm, then the API acts as the user), router
    and retriever ideas.
  - Hostinger's AI agent panel: the layout of the chat panel. The owner shared screenshots.

## B. Timeline: every owner request and what was done

All times are IST, approximate.

### 6 Dec 2026: planning
1. **First request.** Study the transcript, BRD, quotation, agreement and the 3 videos (as frames). There is no Tally
   connection. Design the UI and workflow from the videos with the Diamond Fencing components as the main design,
   and look at the Eco Sudar agent architecture. Plan the architecture and tech stack first, asking the choices one
   by one. AI ideas from the owner:
   - Haiku for photos, Gemini for voice, "luna" for context;
   - model routing in production;
   - customers pay as they go, so an AI wallet;
   - KV caching, a context window with a compact option;
   - free AI keys only for testing;
   - small agent loader animations of different kinds, like Claude desktop;
   - the agent features and UI like Hostinger's.
2. **"Plan the agentic AI system architecture and tech stack first; can we reuse our old Diamond Fencing stack?"**
   → I asked the decisions one at a time (section C). The result is `docs/ARCHITECTURE.md`.
3. **"I am going out; before anything you need to download, ask me."** → I asked which installs were allowed. The owner
   approved all four: install Composer, enable PHP pgsql in php.ini, npm and Composer packages, Postgres for dev.
   In the end Postgres runs as a separate local PostgreSQL 17 cluster on port 5433 (`.dev/pgdata`), not Docker.
4. Usage limit hit, then reset: "continue from where you left off". The first version was built while the owner was out.

### 6 Dec 2026, evening: first version and first deploy
5. **"What is done, what is pending, what do you need?"** → A status report: everything built and tested locally,
   nothing deployed or committed. Pending list:
   1. deploy;
   2. Android APK;
   3. Razorpay top-up;
   4. WhatsApp;
   5. GST return helpers;
   6. testing with real mill data;
   7. security review and git commit;
   8. CCTV, left out.
6. **Owner's answers:**
   - Rename "Amman AI" to **"Kynetropo Agent"**.
   - The mill puts in Settings which email account sends all customer mail and which addresses receive alerts.
   - SSH access to the VPS is already on this PC.
   - "Can you convert it to Android SDK automatically?"
   - "5: build that" → GST return helpers (GSTR-1, GSTR-3B) were built.
   - "7: do it" → A security review was done and the first git commit made (`bf72785`).
7. **"Yes, deploy."** → The VPS was set up with `deploy/server-setup.sh` and the first deploy went live.
   Commits: `3d88acc`, `6816bc9`, `fcbba87`, `b04a5ee`, `6963b1f`.
8. **"Deployed to amman.kynetropo.com?"** → Confirmed live.
9. **"Change the UI to the Diamond Fencing look: components, dropdowns, detail pages, text size, screen size,
   colours, loader, boxes, spacing."** → `9eda09c`: the DF shell, kit and searchable dropdowns everywhere, and the
   split sign-in page.
10. **"Login id and password."** → The first logins were created with `scripts/create_user.php`. The passwords were
    written only to root-only files on the VPS (`/root/amman/<role>-login.txt`) and never printed in chat.
11. **"Don't build the SDK now; leave that, we do it later, but remember."** → The Android APK is **parked**.

### 7 Dec 2026: modules, record pages, dashboard, settings
12. **"Mock data for all places. A separate Reports module like Diamond Fencing. Module order: Purchase, Inventory,
    Production, Sales, Accounts, Reports, Settings. See the AI agent UI and workflows in Hostinger."** → `fc3ee89`.
13. **"Deploy + demo data."** → Deployed, and the demo data was loaded on live.
14. **"Every page that needs one gets a detail page with sub-tabs like Diamond Fencing. Sidebar collapse with
    mouse-hover flyout like DF. Kynetropo logo as the favicon. Header like DF with icons only, no big boxes. When a
    new update is deployed, show one button at the top. When I close the agent, an ask bar like Hostinger."**
    → `de09e90`.
15. **"Yes, deploy."** → Live.
16. **"Needs you shows only in Needs you, not on the dashboard; the dashboard like Diamond Fencing."** → `b7e43ad`.
17. **"Yes, deploy."** → Live.
18. **"Which AI keys do you need for testing? The best free API keys on the market for our product."** → Answer
    (no code change):
    - Google Gemini (AI Studio) as the main free key: vision, audio and a large context;
    - Groq as the free backup (fast, text only);
    - OpenRouter optional.
    Use free tiers only with demo data, because free plans may use what is sent to improve their models. The owner
    pastes the keys in the app; keys never go into chat or files.
19. **"Settings are very complex, and AI settings too; make them simpler with the needed features."** → `cb90b77`.
20. **"Yes, deploy."** → Live: `cb90b77`.

### 10 Dec 2026: GitHub and this file
21. **"git push, and add a file with the chat context in detail, named context.md."** → The first context.md was
    written (`f0c18de`). There was no remote yet.
22. **"Mention everything up to deployment, A to Z, leave nothing out"**, with the repo
    https://github.com/processai2026-arch/shriamman.git → This file was written, the full git history was scanned
    for secrets, the remote was added and `build/erp-v1` was pushed.
23. **"Check this review (23 points from another agent), false or mismatch, don't assume."** → All 23 points were
    checked against the code; all were true. This file's own claim that a lorry "posts by itself" in Auto mode was
    also wrong at the time (it was only marked accepted). Fixed below.
24. **"Fix this, use Codex account 2 (processai2026) to complete and fix all."** → Six briefs in `docs/tasks/`
    (A to F). Codex account 2 wrote each one in its own git worktree (no network, no secrets); Claude reviewed,
    ran each brief's test script on a copy of the database, fixed what was wrong and merged. See section T.

## C. Owner decisions (the owner is the only decision-maker)

| # | Topic | Decision (owner's words in brackets) |
|---|---|---|
| 1 | Backend | PHP 8.3, plain API, Diamond Fencing pattern ("based on the server, if PHP is really OK, go ahead") |
| 2 | Database | PostgreSQL, not MariaDB ("don't use MariaDB just because of reuse; if PostgreSQL is better, use it") |
| 3 | AI models | Fully flexible routing, a different model per task, changeable later without code ("in future we will change, so make a flexible architecture") |
| 4 | AI billing | Prepaid wallet, pay as you go |
| 5 | Top-up | Both: manual by Kynetropo and Razorpay in-app |
| 6 | Mobile | The same React app as an Android APK through Capacitor, as an **owner** app with full AI, not only a staff app |
| 7 | Test server | The existing Kynetropo VPS, subdomain amman.kynetropo.com (owner approved installing PostgreSQL 18 there) |
| 8 | Tally | No live link. Flexible import and export for our system and Tally, with Tally terms everywhere ("client used Tally for long years") |
| 9 | CCTV bag counting | Left out (it is in the BRD, not in the signed scope); a hook is kept (`bag_count_source`) |
| 10 | Messaging | In-app push and email first; WhatsApp later as a separately quoted add-on |
| 11 | Approval mode | Auto-post when every check passes; any mismatch, payment or deduction waits for the owner. Switchable to Manual |
| 12 | Language | English screens with Tally terms. The agent understands and replies in Tamil, Tanglish or English, in the user's own script |
| 13 | AI keys while testing | Free keys only (Gemini, Groq); paid models switched on at go-live |
| 14 | Agent name | "Kynetropo Agent" (renamed from "Amman AI") |
| 15 | Email | The mill sets the sending account and alert recipients in Settings → Email |
| 16 | UI | The Diamond Fencing look everywhere; agent panel like Hostinger |
| 17 | Android APK | Parked until the owner says so |
| 18 | Exception buttons | Yes = recover from the supplier (books a Debit Note once the lorry is posted); No = let it go; Alter = recover a different amount |

## D. Architecture and stack

| Layer | What |
|---|---|
| Web and owner app | React 18 + Vite + TypeScript + Tailwind with the Diamond Fencing kit (`frontend/src/components/shared`, `frontend/src/styles`). Installable PWA. Capacitor Android project in `frontend/android` (appId `com.kynetropo.amman`) |
| API | PHP 8.3 locally and PHP 8.5-FPM on the VPS, no framework. `backend/public/index.php` → `backend/src/routes.php` (all routes). Core helpers in `backend/src/Core` (DB, Auth/JWT, Router, Request, Response, V validation, Audit, Rules, Mailer, Notify, Fmt) |
| Domain logic | `backend/src/Domain`: Purchase, Loads (lorry cross-checks), Books (vouchers), Stock, Sales, Gst, Bank, Reports, TallyIO, VoucherMail. Deterministic: no AI in these |
| AI layer | `backend/src/Ai`: Agent (tools and loop), ModelRouter, Providers, Masker (PII masking), DataSets (read-only datasets), Documents (OCR and voice), Drafts, Wallet |
| Jobs | `backend/scripts/worker.php` every 5 minutes (cron) → `backend/src/Jobs/Automations.php` |
| Database | PostgreSQL: 17 locally (port 5433), 18 on the VPS. Money is `numeric`, stock can never go negative (CHECK), freight is locked once per lorry |

**Rule kept from Eco Sudar as law:**
- The model never writes to the database and never calls the API itself.
- It proposes; PHP validates; the owner confirms. Auto mode confirms only when every check passes.
- Writes go through a single-use confirm token, then the API acts as the user, then the result is read back and
  logged in the audit log.

## E. Repository layout

```
backend/
  public/index.php        entry point
  src/routes.php          every API route
  src/Core, Domain, Ai, Jobs
  scripts/                migrate.php, seed_dev.php, seed_demo.php, seed_demo_more.php, create_user.php, worker.php
  tests/
database/migrations/      001_core … 012_login_throttle (applied in name order)
frontend/
  src/App.tsx             routes
  src/components/layout   AppShell (sidebar, header), UpdateBar, AskBar, ChangePassword
  src/components/agent    AgentPanel (Kynetropo Agent)
  src/components/shared   Diamond Fencing kit (ListShell, RecordDetailPage, RecordProfileHeader, StatCard …)
  src/components/record.tsx  useTab, RecordTabs, ActivityTab
  src/pages/…             screens (section H)
  android/                Capacitor project (APK parked)
deploy/                   server-setup.sh (one time), deploy.sh (each release)
docs/                     ARCHITECTURE.md, samples/bank-statement-sample.csv
README.md, context.md
```

## F. Database (migrations)

| File | What it adds |
|---|---|
| 001_core.sql | Users, roles, audit log, rules, notifications, jobs, masters (ledgers, ledger groups, stock items, godowns, voucher types) |
| 002_purchase.sql | Purchase deals (Ref no, terms, 12-point checklist), loads / lorries, documents and document fields, cross-checks, exceptions |
| 003_accounts_stock.sql | Vouchers, entries (Dr/Cr), bill references, TDS, stock moves with the no-negative-stock check, milling batches and outputs, yield standards |
| 004_ai_wallet.sql | `ai_providers`, `ai_models`, `ai_routes`, `ai_model_calls`, conversations and messages, wallet, wallet ledger, top-ups (defaults: low alert ₹200, ₹88 per $, 20% margin) |
| 005_seed_base.sql | Base masters, voucher types in Tally names, rules with defaults, AI providers, models and routes |
| 006_ai_readonly.sql | Read-only database role for the AI's queries |
| 007_stock_move_fix.sql | Stock move correction |
| 008_recovery_debit_notes.sql | Recoveries from suppliers as Debit Notes |
| 009_sales.sql | Sales invoices and dues |
| 010_email_outbox.sql | Email outbox with retry |
| 011_email_settings.sql | Email settings (SMTP account encrypted, alert recipients and kinds) |
| 012_login_throttle.sql | Login lockout after repeated failures |
| 013_purchase_posting.sql | Deal progress counts posted lorries only (pending shown apart), owner approval and lorry-voucher links, document matching state, `cleared` exceptions, GPS distance and OCR confidence rules |
| 014_settlement_claims.sql | Settlement chart per deal (cash discount, shortage, quality lines), deal-linked payments with payment kind, deferred and reopened claims with history, supplier letters |
| 015_stock_production.sql | Stock moves carry the lorry (`load_id`), `raw_lots` view, milling by lot with the promised yield, batch expense allocation and cost, stock counts and the Physical Stock voucher |
| 016_bank_tally_reports.sql | Scanned bank statements, opening bills and opening stock from Tally, Tally export log with stable GUIDs, owner report automations |
| 017_capture_privacy.sql | Document AI privacy setting (Paid only / Any / Off), call-recording and register-photo capture |
| 018_sales_orders_dispatch.sql | Sales orders, dispatches with bag counts, customer visits, credit terms; invoices raised from a dispatch |
| 019_razorpay_topups.sql | Razorpay settings with encrypted credentials and wallet top-up links |

## G. API routes (all under `/api`)

| Area | Routes |
|---|---|
| Health and auth | `GET /health`, `POST /auth/login`, `POST /auth/refresh`, `POST /auth/password`, `GET /me` |
| Dashboard | `GET /dashboard?from&to`: money figures only for money roles |
| Masters | `GET/POST /masters/ledgers`, `GET /masters/ledger-groups`, `GET/POST /masters/items`, `GET /masters/items/{id}`, `GET /masters/godowns`, `GET /masters/voucher-types` |
| Purchase | `GET/POST /purchase/deals`, `GET/PUT /purchase/deals/{id}`, `GET /purchase/deals/{id}/clearance`, `POST /purchase/deals/{id}/loads`, `GET /purchase/lorries`, `GET/PUT /purchase/lorries/{id}`, `POST /purchase/lorries/{id}/check`, `POST /purchase/lorries/{id}/post` |
| Needs you | `GET /exceptions`, `POST /exceptions/{id}/decide` (yes / no / alter) |
| Documents | `POST/GET /documents`, `GET /documents/{id}`, `POST /documents/{id}/read` (OCR), `POST /documents/{id}/transcribe` (voice), `GET /documents/{id}/file` (document-only URL token) |
| Stock and milling | `GET /stock`, `GET/POST /stock/milling`, `GET /stock/milling/{id}`, `POST /stock/milling/{id}/finish`, `POST /stock/repack`, `GET /yield-standards` |
| Vouchers | `GET /vouchers`, `GET /vouchers/{id}`, `POST /vouchers`, `POST /vouchers/payment`, `POST /vouchers/receipt`, `POST /vouchers/{id}/cancel`, `POST /vouchers/{id}/email`, `GET /ledgers/{id}/statement` |
| Sales | `GET/POST /sales/invoices`, `GET /sales/dues` |
| Reports | `GET /reports/trial-balance`, `/reports/register/{kind}`, `/reports/tds-194q`, `/reports/outstandings/{kind}`, `/reports/gstr1`, `/reports/gstr3b`, `/reports/stock-movement` |
| Bank | `POST /bank/import`, `POST /bank/rematch`, `GET /bank/lines`, `POST /bank/lines/{id}/post`, `POST /bank/lines/{id}/ignore` |
| Tally and Excel | `GET /export/vouchers.xml`, `/export/vouchers.csv`, `/export/ledgers.xml`, `/export/ledgers.csv`, `/export/stock.csv`, `POST /import/ledgers`, `POST /import/items` |
| Agent | `POST /agent/message`, `POST /agent/execute` (confirm token), `GET /agent/conversations`, `GET/PUT /agent/conversations/{id}`, `POST /agent/conversations/{id}/compact`, `POST /agent/messages/{id}/feedback`, `GET /agent/privacy` (masking map) |
| AI setup (owner) | `GET /ai/models` (providers with key count and `server_key` flag; never the key itself), `PUT /ai/providers/{key}/keys` (`append: true` adds), `POST /ai/providers/{key}/test`, `PUT /ai/preset` (`free` or `quality`), `PUT /ai/routes/{task}`, `POST /ai/models` |
| Wallet | `GET /wallet`, `GET /wallet/usage?days=`, `POST /wallet/topup` (super admin), `GET/PUT/DELETE /wallet/razorpay-settings` (super admin), `POST /wallet/payment-link` (owner), `GET /wallet/return` and `POST /wallet/razorpay-webhook` (signed by Razorpay) |
| Settings and system | `GET /rules`, `PUT /rules/{key}` (owner), `GET/PUT /settings/email`, `GET /email/status`, `POST /email/test`, `POST /email/{id}/retry`, `GET /jobs`, `GET /notifications`, `POST /notifications/read`, `GET /audit`, `GET /audit/{entity}/{id}` |

## H. Screens (frontend routes) and sidebar

Sidebar modules in working order. Pages inside each module are also in working order.

| Module | Pages (route) |
|---|---|
| (top) | Dashboard `/`, Needs you `/needs-you` |
| Purchase | Deals `/purchase/deals` (+ `/:id` detail, new deal form), Lorries `/purchase/lorries` (+ `/:id`), Purchase bills `/purchase/bills`, Supplier payments `/purchase/payments`, Suppliers `/purchase/suppliers` (+ `/:id` statement) |
| Inventory | Stock `/stock`, Movement `/inventory/movement`, Items `/inventory/items` (+ `/:id`), Godowns `/inventory/godowns` |
| Production | Milling `/milling` (+ `/:id`), Repack `/production/repack`, Yield standards `/production/yield` |
| Sales | Invoices `/sales`, Dues `/sales/dues`, New invoice `/sales/new`, Receipts `/sales/receipts`, Customers `/sales/customers` (+ `/:id`) |
| Accounts | Day Book `/vouchers` (+ `/vouchers/:id`, `/vouchers/new`, print), Expenses `/accounts/expenses`, Ledgers `/ledgers` (+ `/:id` statement), Bank reconciliation `/bank` |
| Reports | All reports `/reports`, one report `/reports/:key`, shortcuts to GST returns, Trial balance, Outstandings |
| Settings | All settings `/settings`, AI assistant `/settings/ai`, Checks & limits `/settings/rules`, Email `/settings/email`, Import / Export `/settings/import-export`, Audit log `/settings/audit`; AI wallet `/settings/wallet` is opened from the AI page |

**Detail pages with sub-tabs.** The tab is kept in the address as `?tab=`.

| Page | Tabs |
|---|---|
| Deal | Loads, Clearance, Checklist, Documents, Activity |
| Lorry | Documents, Cross-checks, Decisions, Details, Activity |
| Supplier / customer / ledger | Statement, Outstanding bills, Deals or Invoices, Details, Activity |
| Voucher / invoice | Entries, Items, Stock moved, Activity (actions: Print, Email, Cancel) |
| Stock item | Stock by godown, Movements, Details, Activity |
| Milling batch | Outturn against standard, Lorries, Vouchers, Activity |

**Reports centre.**
- 15 reports in 6 categories (purchase, inventory, production, sales, accounts, GST), with favourites and search.
- Each report has period presets (range, as-on date, month, financial year), Print and Ask AI.
- The reports include:
  - Trial balance;
  - Outstandings: receivables and payables with ageing. A negative payable reads "Advances with suppliers";
  - Purchase and Sales registers;
  - TDS 194Q per PAN;
  - Stock movement;
  - GSTR-1 and GSTR-3B;
  - Deal balance;
  - Lorry shortage;
  - Milling yield;
  - Stock summary;
  - Sales by buyer;
  - Expenses.
- Excel export.

**Shell.**
- Diamond Fencing sidebar that collapses to an icon rail; resting the mouse on a module shows its pages beside it.
- Icon-only header with tooltips: search, notifications, full screen, agent, account. A module > page breadcrumb.
- "New version ready" button (`UpdateBar`): checks the built script name every 2 minutes, on window focus and on
  page change.
- Floating "Ask Kynetropo Agent" bar while the agent panel is closed (`AskBar`).
- Kynetropo favicon.
- Tally keys: F9 purchase deals, F8 sales invoice, F5 ledgers, F4 lorries, F10 Day Book, Alt+J Kynetropo Agent.

**Dashboard (DF style).**
- Date presets, remembered in the browser: today, week, month, last month, 30 days, FY, custom.
- 8 headline cards: purchases, sales, collected, expenses, to collect, to pay suppliers, stock value, received at
  Theni. Mill and store roles see 4 quantity-only cards.
- Charts and lists:
  - purchases and sales by day;
  - urad received;
  - milling yield;
  - top suppliers and buyers;
  - who owes the most;
  - expenses by head;
  - stock by item;
  - a "Needs attention" count list;
  - recent lorries and invoices.
- The Needs you decision list is **not** on the dashboard; only its count, which links to Needs you.

## I. Kynetropo Agent (AI)

**Panel (Hostinger style).**
- Menu: Search chats, New chat, Files, Skills, Jobs, Approvals, More, plus the chat list. In full screen it becomes
  a left column.
- Quick-action cards.
- Replies show their time, with copy, read aloud (ta-IN / en-IN) and thumbs up or down.
- Composer: + (attach), Manual / Auto shield, mic, send, and the note "AI can make mistakes. Double-check replies."
- Small activity loaders.
- A conversation that no longer exists is cleared from the browser.

**Tools the model can call** (`backend/src/Ai/Agent.php`):
- `read_data`, which has these datasets: needs_you, open_deals, deal, stock, party_balances, lorries_recent,
  unit_cost, buyer_dues, sales_recent, bank_open, books_summary;
- `find_lorry`;
- `decide_exception`;
- `draft_purchase_order`;
- `post_lorry`;
- `start_milling`;
- and more.

Every write is a proposal shown as a confirm card. It goes through the confirm token, then the API, then a
read-back, then the audit log.

**Privacy.**
- `Masker` swaps party names, GSTIN, phone, bank and PAN for placeholders (`PARTY_07`, …) before any text leaves the
  server. Real values are restored only in what the user sees.
- The map is per conversation (`GET /agent/privacy`).

**Context.**
- A stable cached prefix: tools, system rules, master summary.
- A compact button summarises old turns and keeps decisions and open deals verbatim.

**Model routing.**
- Each task tries its models in order. A rate-limited model rests and the next answers.
- `scripted-v1` (built-in test replies, no key) always answers last.
- Tasks: agent_chat, extract_entities, ocr_document, voice_transcribe, digest, bank_categorise, compact.
- Models in the table: Gemini 3.5 Flash-Lite, Gemini 3.5 Flash, GPT-OSS 120B on Groq, Claude Sonnet 5.5,
  Claude Haiku 5.5, Built-in.

| Task | Free preset (route mode `test`) | Best-quality preset (mode `production`) |
|---|---|---|
| agent_chat | Gemini Flash-Lite → Gemini Flash → GPT-OSS 120B | Claude Sonnet → Claude Haiku → Gemini Flash |
| extract_entities | Gemini Flash-Lite → Gemini Flash → GPT-OSS 120B | Claude Haiku → Gemini Flash |
| ocr_document | Gemini Flash → Flash-Lite | Gemini Flash → Claude Sonnet |
| voice_transcribe | Gemini Flash → Flash-Lite | Gemini Flash |
| digest, bank_categorise, compact | Flash-Lite → GPT-OSS 120B | Claude Haiku → Flash-Lite |

Every chain ends with `scripted-v1`.

**Keys.**
- Pasted on Settings → AI assistant and stored encrypted in the database. Never shown again, never in files or chat.
- A server can also have `GEMINI_API_KEY` / `GROQ_API_KEY` / `ANTHROPIC_API_KEY` in its `.env`. The AI page shows
  that as "Connected (server key)" without sending the key to the browser.
- Free keys to test with: Gemini at https://aistudio.google.com/apikey (main), Groq at https://console.groq.com/keys
  (backup), OpenRouter optional.
- Claude key: https://console.anthropic.com/settings/keys (paid, for go-live).

**Wallet.**
- Prepaid. Each AI call costs the model's price × ₹ per $ (default 88) + margin (default 20%).
- Free-tier models cost nothing. Cached context is billed at the cache rate.
- Low-balance alert at ₹200 by default. At zero, AI stops but the ERP keeps working.
- Kynetropo (super admin) can add money manually and configure Razorpay in the AI wallet. The owner can pay through a hosted Razorpay link. Verified payments credit the wallet once, and the top-up history shows the payment reference.

## J. Business rules and flows

- **Purchase deal:** Ref no, supplier or broker, rate (₹/kg, ₹/Qtl or ₹/MT, all stored as ₹/kg with the original
  unit kept), quantity, delivery (Theni or spot Chennai), payment terms, CD %, and the 12-point checklist.
  A deal can have many lorries.
- **Lorry cross-checks** (PHP, not AI):
  - vehicle number matches on every document;
  - the transporter's 194C declaration covers this lorry (then no TDS on freight);
  - commodity;
  - bill against proforma (bags, kg);
  - travel time;
  - GPS photo plate, time and place;
  - origin weight against Theni weight, giving the shortage in kg and ₹;
  - bill rate against the deal rate.

  Every check must pass (GPS plate, time and distance from the mill, the 194C declaration for the bill's year, OCR
  confidence, proforma bags and kg). If they all pass and Auto is on, the lorry posts by itself: purchase voucher,
  stock in with its lorry lot, TDS and freight (once per lorry, from any screen). If posting fails, the reason goes
  to **Needs you**. Otherwise the owner approves with a reason. Posting also needs every deal checklist line OK or
  Not needed. A posted lorry is cancelled as a whole (purchase, TDS, freight, stock, Debit Notes), never one voucher
  at a time. Mill and store staff never see or change rates or amounts.
- **Needs you:** Yes = recover from the supplier (a Debit Note once the lorry is posted), No = let it go,
  Alter = recover a different amount.
- **Accounts in Tally terms:**
  - voucher types: Purchase, Sales, Payment, Receipt, Contra, Journal, Debit Note, Credit Note, Stock Journal and
    the mill's own names;
  - ledger names "Place - Party";
  - bill-wise references.

  A posted voucher is never edited: it is cancelled (entries and stock reversed) and entered again.
- **TDS 194Q:** starts after ₹50 lakh of purchases per supplier PAN per financial year, at 0.1%.
- **Stock:** raw, in-milling (WIP) and finished, by godown. Stock can never go negative.
- **Milling:** batch from raw stock, then outputs (dal, split, husk, kurunai, dust, loss) against the yield standards.
- **Repack:** Stock Journal.
- **Sales invoice:** CGST + SGST, or IGST from the buyer's state. Printed tax invoice; email to the buyer.
- **Bank reconciliation:** upload the bank's Excel or CSV; lines auto-match or are posted or ignored.
  Sample: `docs/samples/bank-statement-sample.csv`.

**Checks & limits** (Settings, owner edits; every change is logged):

| Key | Default | Shown as |
|---|---|---|
| weight_shortage_tolerance_kg | 50 | Weight shortage allowed, kg |
| weight_shortage_tolerance_pct | 0.5 | Or, as a share of the load, % |
| rate_tolerance_per_kg | 0 | Bill rate difference allowed, ₹/kg |
| gps_photo_max_minutes_after_theni | 720 | Unloading photo within 12 hours (stored in minutes) |
| auto_accept_when_all_match | true | Accept a lorry by itself when every check passes |
| default_cd_percent | 3 | Cash discount on a new deal, % |
| tds_194q_threshold | 5000000 | TDS 194Q starts after, ₹ |
| tds_194q_rate | 0.1 | TDS 194Q rate, % |
| po_inactivity_hours | 24 | Alert when a deal is quiet for, hours |
| morning_checklist_time | 07:30 | Morning checklist at |
| evening_report_time | 20:00 | Evening report at |

## K. Automations (worker every 5 minutes)

`backend/src/Jobs/Automations.php`:
- quiet-deal watch (`po_inactivity_hours`);
- morning checklist;
- evening report.

Each runs once per period. Alerts go to the notification bell and to email (the kinds picked in Settings → Email).
Nothing ever sends money by itself.

## L. Security (from the review before the first commit)

- JWT with refresh.
- Role checks on every route and on every agent action.
- Money hidden from the mill and store roles.
- Login lockout after repeated failures (migration 012).
- Document files are served only with document-only URL tokens.
- CORS allow-list. CSV exports are formula-safe.
- Keys and the SMTP password are encrypted at rest.
- PII masking before AI. Audit log of every change. The AI has a read-only database role.
- Secrets only in the server's `app/.env`, generated by `server-setup.sh`.
- This repo has no pre-commit hook: scan for secrets by hand before every push (as done on 10 Dec 2026).

## M. Running it on the build PC

- **Database:** a separate PostgreSQL 17 cluster at `.dev/pgdata`, port 5433, database `amman`.
  - Command line: `"/c/Program Files/PostgreSQL/17/bin/psql" -U postgres -p 5433 -d amman`.
- **Backend:**
  - Create `backend/.env` from `.env.example` with `JWT_SECRET` and `APP_ENC_KEY` (32 random bytes, base64). Never
    commit it.
  - Then run `php scripts/migrate.php`, `php scripts/seed_dev.php`, `php scripts/seed_demo.php` and
    `php scripts/seed_demo_more.php`.
- **API:** from `backend/`, run `php -S 127.0.0.1:8047 -t public public/index.php`. Preview config `amman-api` in
  `D:\startup\.claude\launch.json`. Ports 8000 and 8010 are taken by other projects.
- **Web:** `npm install`, then `npm run dev` in `frontend/`. Preview config `amman-web`, usually port 5176.
  Vite proxies `/api` to the API.
- **Checks:**
  - type-check: `cd frontend && npx tsc --noEmit -p tsconfig.app.json`;
  - PHP lint: `php -l backend/src/routes.php`.
- **Browser API calls from the app tab:** header `Authorization: Bearer ${localStorage.amman_access}`.
- **Demo logins:** local test values listed at the top of `scripts/seed_dev.php`.

## N. Deployment, A to Z

**Server:**
- The shared Kynetropo VPS (Ubuntu, Apache, PHP 8.5-FPM, PostgreSQL 18), `root@[server address, kept outside the repository]`.
- SSH key `~/.ssh/kyk_tailor_deploy`, with the host key pinned in
  `D:\startup\kynetropo-portfolio\deploy\vps\known_hosts`.

**One-time setup: `deploy/server-setup.sh`, run as root on the server (done 6–7 Dec 2026).** It can be re-run
safely: each step checks first. It:
1. installs the missing packages (PostgreSQL 18, PHP extensions) and stops if PostgreSQL is not listening on
   localhost only;
2. creates the database `amman`, role `amman` and read-only role `amman_ai_ro` with generated passwords, and
   `pg_trgm`;
3. creates Linux user `site_amman` with its own PHP-FPM pool (`/run/php/php8.5-fpm-site_amman.sock`);
4. lays out `/var/www/sites/amman.kynetropo.com/`: `app/` (code, outside the web root), `public_html/` (web app and
   `api/index.php`), `database/`, `storage/` (uploads), `backups/`;
5. writes `app/.env` with the database passwords, JWT secret and encryption key. They exist only there;
6. sets up the Apache vhost (HTTP and SSL) and the Let's Encrypt certificate through the shared webroot;
7. installs the worker cron `/etc/cron.d/amman-worker` (every 5 minutes);
8. installs the nightly backup `/usr/local/sbin/amman-backup` at 21:20: database dump and uploads, newest 14 kept;
9. serves app icons from `/app-icons`, because Apache's global `/icons` alias hid them.

**Certificate renewal:**
- `certbot.timer` is off on this VPS; each site has its own timer.
- On 10 Dec 2026 `cert-renew@amman.kynetropo.com.timer` was enabled from a shared template; its dry run passed.

**Logins:**
- Created with `sudo -u site_amman php app/scripts/create_user.php <login> "<name>" <role> <file>`.
- The generated password goes to a root-only file (`/root/amman/<role>-login.txt`) for owner, manager, accountant,
  mill and store. Nothing is printed.
- Users change their password from the key icon next to Sign out; other sessions are then signed out.

**Each release: `bash deploy/deploy.sh` from the project root in Git Bash.**
1. Refuses to run if the git tree has uncommitted changes (it ships committed code only).
2. Builds the web app (`npm --prefix frontend run build`).
3. Packs the committed `backend` and `database` (git archive) plus `backend/vendor`, without `storage` or `.env`,
   with the built web app in `public_html/` and `RELEASE` = the short commit id.
4. Uploads it with scp to `/root/amman-rel-<sha>.tgz`.
5. On the server:
   1. backs up the live `app`, `public_html` and `database` to `backups/pre-deploy-<time>.tgz` (newest 5 kept);
   2. copies the live `.env` into the new release;
   3. sets ownership `root:site_amman` and tight permissions;
   4. swaps the folders;
   5. runs `migrate.php` as `site_amman`;
   6. reloads php8.5-fpm;
   7. checks `https://amman.kynetropo.com/api/health` for `"db":true`.
   If the migration or the health check fails, it **rolls back** to the backup.
6. Prints `live: <sha>`.

**Releases so far:**

| Version | What went live |
|---|---|
| First deploy | `bf72785` … `6963b1f`, 6–7 Dec 2026 |
| `9eda09c` | Diamond Fencing UI |
| `fc3ee89` | Modules, report centre, agent, demo data. Demo data also loaded on live: 5 deals, 8 lorries, 44 vouchers, 3 milling batches, 3 AI chats, 5 users |
| `de09e90` | Record pages, header, flyout, update button, ask bar |
| `b7e43ad` | Dashboard |
| `cb90b77` | Simpler settings (current) |

**Demo data on live:**
- Loaded with `sudo -u site_amman php app/scripts/seed_demo.php --demo`, then `seed_demo_more.php`. Production needs
  `--demo`.
- Running it as www-data fails with "Could not open input file".

**Rules for deploying:**
- Deploy only when the owner says so.
- After a deploy, check the site and that the new API routes answer 401 without a login.

## O. What each release changed (commit by commit)

| Commit | Date | Summary |
|---|---|---|
| `bf72785` | 7 Dec 00:42 | First version: purchase deals with the checklist, lorries with cross-checks, Needs you with automatic Debit Notes, stock and milling, GST sales, receipts and dues, Day Book, vouchers, ledgers, bank reconciliation, reports incl. GSTR-1 / GSTR-3B and TDS 194Q, Tally XML and Excel import and export, Kynetropo Agent (chat, files, jobs, approvals, voice, Tamil and English, routing, wallet, compaction), email settings, security hardening |
| `d213b57` | 7 Dec | Removed a stray empty PHP file |
| `3d88acc` | 7 Dec | Change password; create_user.php; server-setup.sh and deploy.sh |
| `6816bc9` | 7 Dec | Shell scripts kept with LF line endings |
| `fcbba87` | 7 Dec | Backup dump verified as root |
| `b04a5ee` | 7 Dec | App icons served from /app-icons |
| `6963b1f` | 7 Dec | README: live setup and deploy |
| `9eda09c` | 7 Dec 01:13 | Diamond Fencing look: collapsible sidebar, tinted top bar, DF kit (PageHeader, Panel, StatCard, StatusBadge, ListShell with tabs, search, filters, sorting and pages), record pages and forms, searchable dropdowns, split sign-in page |
| `fc3ee89` | 7 Dec 11:46 | Modules in business order; new list pages (bills, supplier payments, receipts, expenses, suppliers, customers, items, godowns, movement, repack, yield); report centre with 15 reports; Hostinger-style agent; demo data scripts; unique stock row keys |
| `de09e90` | 7 Dec 12:12 | Detail pages with sub-tabs; `/audit/{entity}/{id}`, `/masters/items/{id}`, `/stock/milling/{id}`; icon header with breadcrumb; hover flyout; update button; ask bar; favicon |
| `b7e43ad` | 7 Dec 12:22 | DF dashboard; Needs you list only on Needs you; `/dashboard` with from/to |
| `cb90b77` | 7 Dec 15:22 | Settings home; 3-step AI page (connect a key with Save, Test and Remove; Free or Best quality; wallet; Advanced); `POST /ai/providers/{key}/test`, `PUT /ai/preset`, `append` keys, `server_key`; Checks & limits grouped with units and one Save bar; simpler Email page; shorter Settings menu |
| `f0c18de` and later | 10 Dec | context.md |
| `8b40879` to `01b0ff8` | 10 Dec | The 23 review fixes, briefs A to F (section T) |

## P. Problems met and how they were fixed

- **Deploys need the owner's explicit OK.** The tool refused deploys that weren't explicitly asked for. Always ask
  before deploying.
- **Live seed failed as www-data** ("Could not open input file"). Run scripts as `site_amman`.
- **Apache's global `/icons` alias hid the app icons.** Moved to `/app-icons`.
- **Backup verification failed** because the backup folder is root-only. The dump is now verified as root.
- **Duplicate React keys on the Stock list.** Row ids are now `${id}-${state}-${godown}`.
- **The payables report showed a negative "net to pay".** It now reads "Advances with suppliers".
- **Duplicate icon import in LorryDetail** broke the build. Fixed.
- **Browser check scripts timed out or were cut by hot reload.** Run them in shorter batches and store the result in
  `window.__out`.
- **A page stuck on the loader after its file was rewritten** while the dev server was open. A full reload fixes it;
  it is not a code bug.
- **The AI card said "Not set up"** while a server-environment Gemini key worked. `/ai/models` now reports
  `server_key`.

## Q. Pending work and open items

1. **Android APK: parked by the owner.** When asked: download the Android SDK to D: (about 1–2 GB; ask first), then
   build `frontend/android` with `VITE_API_URL=https://amman.kynetropo.com/api`. Remind the owner it is pending when
   Amman work resumes.
2. **Clear the demo data before go-live**, when the owner asks.
3. **AI key on live:** check Settings → AI assistant. If nothing is connected, the owner pastes a free Gemini key
   (demo data only) and later a Claude key for go-live.
4. **Razorpay** online top-up is implemented in brief H. Database scenarios and a Razorpay Test mode checkout still need to be run before rollout.
5. **WhatsApp** alerts: a later, separately quoted add-on.
6. **CCTV bag counting:** left out; the hook is in place.
7. **Testing with the mill's real data.**
8. **Web bundle size:** the build warns that a chunk is over 500 kB; split it if load time matters.
9. **Move to the client's own server** from month 4; hand over the production root credentials then.
10. **Needed from the mill:**
    - the final purchase checklist and tolerances;
    - the item, grade, brand and bag-size list;
    - godowns and standard yields;
    - the invoice format with HSN;
    - a Tally export of masters and opening balances;
    - the user list with roles;
    - the email account for sending Debit Notes, and who gets alerts;
    - 2–3 suppliers' sample document sets for OCR testing.

## R. Standing rules for whoever continues

- The owner is the only decision-maker. Ask all open questions in one batch, not one by one.
- English UI only. Never show § signs or internal document names (blueprint, P0, ADR) in the app.
- The agent replies in the user's own language and script.
- `client-docs/` (Aadhaar, PAN, bank numbers): never commit it, never use it in seeds, never show it unmasked.
- Secrets never go into repo files or chat. Never type passwords or API keys into live forms on the owner's behalf;
  the owner pastes them.
- Free AI tiers only with demo data.
- Commit and push only when asked. Deploy only on the owner's explicit OK.
- Run the secret scan before every push.
- Keep the Diamond Fencing look for every new screen, and the Hostinger-style agent panel.
- Every new page that shows one record gets a DF detail page with sub-tabs and an Activity tab.
- Update this file when something important changes.

## S. Git and GitHub

- Local branch `build/erp-v1`, pushed to `origin` = https://github.com/processai2026-arch/shriamman.git (public, checked 12 Dec 2026) on
  10 Dec 2026, after a secret scan of the full history.
- `.gitignore` excludes:
  - `client-docs/`, `_notes/`, `.dev/`;
  - `*.pdf`, `*.mp4`;
  - `node_modules/`, `vendor/`, `frontend/dist/`;
  - `.env` and `.env.*` (except `.env.example`);
  - `backend/storage/`, `*.tsbuildinfo`.
- `deploy.sh` copies `backend/vendor` from the build PC, so run `composer install` in `backend/` after a fresh clone.

## T. Review fixes, 10 Dec 2026 (briefs A to F)

An outside 23-point review was checked line by line against the code: every point was true. The fixes were split
into six briefs in `docs/tasks/` (worker rules in `docs/tasks/README.md`). Codex CLI account 2 (processai2026,
model gpt-6.2-sol, high reasoning) wrote each brief in its own worktree `D:\startup\amman-w<X>` on branch
`fix/<x>`, sandboxed with no network and no secrets (`D:\codex\run-amman-worker.ps1`). Claude reviewed each change,
ran its scenario script on a throwaway copy of the database, fixed problems, and merged into `build/erp-v1`.

| Brief | Review points | What changed | Tests |
|---|---|---|---|
| A purchase posting | 2–10, 13, 22 | Strict checks, real auto-post, owner approval, whole-lorry cancel, posted-only deal progress, document matching queue, freight once per lorry from any screen, checklist gating, money hidden from mill and store | 11 |
| B settlement and claims | 11–14 | Settlement chart approved by the owner before the final payment (cash discount Journal, Debit Notes), payments linked to a deal or On account, defer / reopen claims with history, quality dispute letters | 8 |
| C stock and production | 15–18 | Milling by lorry lot with lot cost and Material Report yield, repack keeps loose remainder, item stock ledger, stock count with owner approval, batch costing, Daily profit and Unit cost by batch reports | 6 |
| D bank, Tally, reports, handover | 19–21, 23 | Scanned bank statements with suggestions, Tally opening bills and stock, re-export with cancellations, month-end and customer follow-ups, monthly review, `docs/HANDOVER.md`, `deploy/restore.sh` (dry run, `--force`) | 6 |
| E capture and privacy | 1, 2, 23 | Recordings up to 100 MB / 60 min to an editable draft deal, purchase register photos to draft deals, document AI privacy setting enforced in ModelRouter | 4 |
| F sales | 22 | Sales orders, store dispatch with bag checks, customer visits, invoice from a dispatch | 3 |

Run the tests on a copy, never on live: `DB_NAME=<copy> php backend/scripts/migrate.php`, then
`DB_NAME=<copy> php backend/tests/<X>_scenarios.php` (each rolls back). All 38 pass on a database built from
scratch with `seed_dev.php`.

Fixed by Claude during review: stock-count approval allowed the owner's own count with a required note; the demo
seeds mill by lorry lot; freight guard on deal-linked payments; lorry-then-exception lock order; duplicate column in
016; broken lines in `restore.sh`; bank statements follow the privacy setting.

**Deployed 10 Dec 2026 21:15 IST as `de80486`.** Before it: a database dump
`backups/pre-review-fixes-db-20261210-154532.dump` on the server; PHP-FPM pool raised to 100 MB uploads and the
SSL vhost given `LimitRequestBody 115343360` and `ProxyTimeout 300` (old files kept as
`/root/site_amman.conf.bak-20261210-154532` and `/root/amman-ssl.conf.bak-20261210-154532`). Migrations 013–018
applied; health check passed.

**Still open after this deploy:**
1. Owner decision: the document privacy setting defaults to *Any connected AI* while no paid key is connected.
   Real bills, bank and RC pages should use *Paid AI only* (needs a paid key) or *Off*.
2. (Done) upload limits and migrations 013–018.
3. Existing live lorries keep their status; deal progress now counts posted lorries only.
4. Tally re-export of cancellations and live OCR of scanned statements are still to be confirmed with Tally and a
   real statement. `restore.sh` still needs a rehearsal on Ubuntu.

## U. Briefs G, H, I (10 Dec 2026, deployed as `44504a8` at about 21:40 IST)

| Brief | What | Tests |
|---|---|---|
| G web bundle | Vendor chunks; Excel and screen-only libraries load on demand. Main bundle 530 kB to 97 kB | build |
| H Razorpay top-up (migration 019) | Owner adds money to the AI wallet with Razorpay Payment Links; signed callback and webhook (`/api/wallet/return`, `/api/wallet/razorpay-webhook`); credit once; keys set by Kynetropo (super_admin) in Settings, encrypted | 6 |
| I WhatsApp alerts (migration 020) | Meta WhatsApp Cloud API template messages from `Notify::send`, outbox with 5 tries, Settings → WhatsApp with test message | 5 |

Pre-deploy database dump: `backups/pre-ghi-db-20261210-160821.dump` on the server. All 49 scenarios pass on a
fresh database. To use them: Kynetropo enters the Razorpay keys and sets the webhook URL
`https://amman.kynetropo.com/api/wallet/razorpay-webhook` in the Razorpay dashboard (event `payment_link.paid`); the
owner creates and gets approved a WhatsApp template with two body variables (title, text) and enters the Meta
phone number ID and token.

## V. Live voice agent (brief J, deployed as `e207f65` at about 22:31 IST, 10 Dec 2026)

- **Talk** in the Agent panel opens a Gemini Live session over one streaming WebSocket (native audio both ways,
  captions, tool calls). Model is chosen in Settings → AI assistant → Live voice from the models the Gemini key
  lists (`bidiGenerateContent`); `gemini-4-live` is suggested by default (owner's choice).
- The server mints a one-use ephemeral token locked to the model, audio, transcription, instruction and tools; the
  API key never reaches the browser. Tools run through `Agent::runTool` with the user's role; anything that changes
  the books is a card confirmed on screen.
- Live voice is Off by default; 15-minute sessions; usage debited from the AI wallet; transcript saved in chat history.
- Migration 021. Server: amman SSL vhost CSP now allows `connect-src wss://generativelanguage.googleapis.com`
  (backup `/root/amman-ssl.conf.bak-*`); pre-deploy DB dump `backups/pre-voice-db-*.dump`.
- All 54 scenarios pass (A–F, H, I, J). Not yet tried with a real Gemini key and a real voice session.

## W. Agent correction flow

The developer staging branch is `develop`. Production releases use `build/erp-v1`.

- Owners can type `/correction-flow` in chat or say “correction flow” in Talk, then review and save a report.
- Migration 022 stores the correction queue, statuses, and follow-up questions and answers. A question appears
  in the app even when the Agent panel is closed. The worker gets a redacted report and UI counts.
- `amman-corrections <cx-account>` continues one project conversation across CX accounts in a local terminal.
  While the terminal is open, `scripts/correction_worker.py` uses the conversation's saved context in an isolated
  checkout, verifies the candidate, and publishes only to a separately configured staging site. See
  `docs/CORRECTION-FLOW.md` for configuration and the staging adapter contract.
- A completed Talk tool card stays visible even if Gemini interrupts the turn after the ERP returned the card.
- The report recorder uses the configured Gemini Live model in a separate session without ERP tools (migration 023).
- Database tests are compulsory for every correction (11 Dec 2026). The worker runs all `backend/tests/*_scenarios.php`
  on a fresh throwaway PostgreSQL cluster (`scripts/db_scenarios.py`): first on the untouched staging release as a
  baseline, then on Codex's fix. Nothing reaches staging unless every scenario passes and no scenario is removed.
  A failing fix gets one repair round, then the correction is marked failed and not deployed. Corrections 1 to 5
  went to staging without database tests because the Codex sandbox cannot reach a database.

## X. Purchase workflow walkthrough

- The candidate starts at staging correction release `47ff31f` in the `develop-purchase-workflow` worktree.
  [Purchase workflow acceptance guide](docs/PURCHASE-WORKFLOW.md) records the walkthrough.
- Typed chat and Live Talk share purchase questions and approval state. An arrival can match a single vendor
  by raw item and remaining weight, select its oldest eligible order, and wait for the lorry details.
- Migration 024 adds the per-lorry evidence checklist and quality review. Migration 025 adds material plans,
  stage-specific Agent rules and a link from each uploaded supplier payment voucher to the posted voucher.
- The purchase checklist uses booked values and open tasks. Rules use the owner's stage-specific instructions.
  Supplier reports can be downloaded and enter the mail outbox after approval.
- Migration 026 tracks individual expected lorries and links the selected plan to its actual arrival. Migration 027
  requires operator review before a bank statement creates or matches a voucher.
- Migration 028 applies cash cutting to an explicitly confirmed immediate payment and posts TDS at eligible
  delivery bill posting, using the requested 0.1% rate and ₹50 lakh supplier threshold. The owner can enter
  outside-ERP opening figures. Migration 029 adds a negative-stock movement trail and approved resolution voucher.
- Local verification passed all 98 backend scenarios on a disposable PostgreSQL database, the frontend production build
  and browser checks. Phone microphone, provider OCR on customer evidence and delivery through the staging SMTP
  account are acceptance checks.
- The verified purchase candidate is packaged from `develop-purchase-workflow` for `dallmill-test.kynetropo.com`.
  The correction worker’s staging history follows the verified deployed commit.

## Y. Purchase walkthrough follow-up

- Migration 030 stores confirmed Theni or spot terms on the physical lorry. Freight validation compares the
  voucher’s reported weight against the named measurement. Supplier address and state are optional fields.
- Migration 031 binds evidence files uploaded during Live Talk to the conversation. Documents require link
  approval before they can contribute to a lorry’s evidence checklist. Posting uses its own approval. Tamil
  and Tanglish confirmation words use the same latest-card check as English.
- The follow-up questions cover arrival quality and the material plan and date. Enabled purchase instructions
  are scoped to the current step. The order verification tab combines evidence, claims and clearance.
- Migration 032 links verified bank payments to booked freight or TDS liabilities. Purchase petty expenses
  appear separately from the supplier payable. Month-end review lists purchase overpayments by Ref.
- Supplier email queues with the recipient on the owner’s quality approval card. The staging sender and
  inbox test are configured separately. See [Purchase workflow acceptance guide](docs/PURCHASE-WORKFLOW.md).

## Z. Visible ERP steps in Chat and Talk

- The Agent keeps the current purchase question or approval above the composer. Draft details show captured
  values and skipped fields. It restores the current question when the owner reopens the conversation.
- The ERP handles “skip the PAN” directly from typed chat or a Live Talk transcript. It advances to the next
  question, rejects answers from superseded questions, and keeps the supplier in draft until approval.
- The Agent opens the actual record after the ERP confirms a save. The ERP status stays visible beside Live
  captions throughout the purchase workflow.

## AA. Find new suppliers and ERP records

- An explicit new purchase order in Chat or Talk starts with the active supplier master. Lookup uses the
  full ledger name or party name even when the supplier has no orders, vouchers or balance.
- Duplicate supplier names trigger a choice. A missing supplier gets a master lookup message before
  any further purchase terms are collected. The order stays in draft until approval.
- The Agent can search named ERP records and open their pages, including parties, stock, godowns, purchase
  and sales orders, lorries, vouchers, milling batches and linked purchase evidence. The lookup respects
  the signed-in role and uses sales order visibility rules.

## AB. Supplier phone confirmation in Live Talk

- A dictated phone number waits on the supplier card for review. A Yes or **Use this number** confirms the
  field and advances to the next question. A No returns to the phone question. Creating the supplier keeps its
  own approval. Dictated digits are masked in model history, including spelled-out digits.
- Since AC, the model sends the dictated number with `draft_vendor` (checked against the user's words) and the
  browser applies the user's yes or no to that card from the glossary. The `purchase_phone` pattern route is gone.


## AC. Agent foundation: metadata, truthful ERP state and full-system reads (11 Dec 2026)

Built after an audit of the agent and Live Talk. Root causes found: three places decided what the user meant
(browser patterns, PHP patterns and the model) and raced; the model never saw the true ERP state, so it said "done"
when nothing changed; spoken values were dropped silently when the transcript did not match letter for letter;
there was no metadata layer, only hand-written tool schemas over 1,200 lines of workflow code; Live Talk had no
resumption or compression; tests ran against scripted replies only. See `docs/AGENT-METADATA.md`.

- **Metadata** in `backend/src/Ai/Metadata/`: `workflows.json` (18 tools: fields, formats, questions, roles,
  approval phrases, steps), `entities.json` (58 readable datasets: 14 summaries and 44 screens) and `glossary.json`
  (English, Tamil and Tanglish words). `Meta.php` generates tool schemas, questions, value checks, roles and
  phrases from them. `php backend/scripts/meta_check.php` checks an edit; `Agent_scenarios.php` runs it with the
  database tests, so the correction worker's compulsory gate checks metadata too.
- **One brain.** Free-text intent patterns were removed from `Agent::message`, `PurchaseConversation::input`,
  `LiveVoice::tool` (`purchase_skip`, `purchase_intent`, `purchase_phone` and the read-to-order override) and the
  browser. The code still applies, without the model, only answers to what the screen shows: approval words on the
  current card, the card's answer box and buttons, and skipping the optional question on screen. The built-in test
  model learned the common commands so tests and keyless chat behave like a real model.
- **Truthful state** (`AgentState`): the open draft, captured and skipped fields, the question with its format, the
  approval with its confirm phrase, the arrival follow-up, `last_saved` and the owner's rules for the step. It goes
  into every chat turn and every Live tool reply and ERP update; private values show only as `entered`. Chat history
  keeps what each card asked or approved instead of "[showed card]". ERP news reaches Gemini as `[ERP update] …`;
  the browser never answers a tool call with a placeholder.
- **Heard values**: a private value must appear in the user's last three messages; spoken digits, Tamil and
  Tanglish digit words and spelled codes count. A value not heard comes back as `not_heard` with a line to say,
  and the card shows "Not heard: …". Codes are normalised (`33 abcde 1234 f1z5` → `33ABCDE1234F1Z5`), and a wrong
  format explains itself.
- **Full-system reads**: `read_data` reaches every catalogued screen (purchase, lorries, claims, stock, milling,
  sales, vouchers, bank, ledgers, reports, GST, TDS) through the screen's own API route as the signed-in user
  (`Router::call`, `Response::capture`, `Request::with`), read-only or rolled back, so the screen's role and money
  rules apply. Results are compacted to fit a model turn.
- **Rules** apply as context for every role, not only the owner, and no longer change how answers are parsed or
  make Live take a detour.
- **Multi-step chat**: up to 6 tool steps per message. Migration 033 puts Gemini Flash before Flash-Lite for agent
  chat when the free preset is untouched; the preset button does the same.
- **Live Talk**: sessions start with context compression and session resumption (up to 60 minutes); a dropped
  connection resumes up to three times with Google's handle; a model that refuses the durable setup falls back to a
  plain 15-minute session. Approval words come from the glossary in the session reply.
- **Eval**: `backend/tests/eval/agent_utterances.json` holds 33 real sentences (English, Tamil, Tanglish) with the
  expected first tool call; `php backend/scripts/agent_eval.php` scores the configured model (rolled back).
- **ERP actions beyond purchase** through one tool, `draft_erp_action` (`RouteActions`, `workflows.json` →
  `actions`): new customer, customer receipt, expense payment, sales order, repack, milling output and claim
  follow-up. Names are
  matched word by word to ledgers, items, running batches or open claims; anything missing is asked for; the card
  saves through the screen's own POST route as the user, so the screen's roles and checks apply. A refused action
  keeps its card for a retry. 19 tools in all.
- **One arrival follow-up** for Chat and Live Talk (`PurchaseConversation::followUp`), kept in the conversation:
  quality review (money roles), then production or storage and its date. Live Talk's own copy
  (`ai_live_sessions.arrival_follow_up`, now unused) and its separate wording and rules were removed.
- **Correction worker**: Codex runs corrections at reasoning effort `xhigh` (was `none`), with 40 minutes per draft
  and the lease renewed after the draft.
- Codex's `35c648b` (dictated phone confirmation) was merged and rebuilt on this design.
- Tests: 130 database scenarios (11 in `Agent_scenarios.php`, Live resumption and fallback in J), browser checks
  for chat, Live skips, Tamil approval, resumption and the phone review against the real ERP. Not yet verified: a
  real Gemini Live call and the eval against a real model on staging.

### Deployed to staging (12 Dec 2026, about 00:00 IST)

- `81c14a5` on dallmill-test.kynetropo.com through `~/.local/share/shriamman-staging/deploy-staging.sh` (database
  dump before migration 033, health check passed). The correction worker's staging history was advanced to `81c14a5`.
- `php scripts/agent_eval.php` on staging with the free Gemini key passed 32 of 32 sentences (Gemini 3.5 Flash, then
  Flash-Lite once the free tier rate-limited Flash). Production is unchanged on `9ba9e08`.
- The repository is public. Infrastructure details in this file (server address, paths) are readable by anyone.
- After a live multi-turn check on staging: replies follow the language of the latest message, the step list names
  the ERP action, and `create_customer` lets the agent add a customer it could not find (Town - Name, Sundry Debtors,
  duplicate names refused).

## AD. Reply language, Live voice, greeting brief and honest capabilities (12 Dec 2026)

The owner asked for more agent settings, a greeting that lists pending work, no promises of features the ERP lacks,
and the purchase walkthrough checked against the system again.
- **Settings → AI assistant → How the agent speaks.** Reply language: Tanglish (default), Tamil, English, or same as the
  user. Live Talk voice: Google's default or one of the 30 Gemini voices (searchable list with each voice's style).
  Owner only, audited (`set_agent_preferences`), kept in the rules `agent_reply_language` and `live_voice_name`
  (migration 034). The Rules page and `PUT /rules/{key}` no longer touch these keys. The language instruction goes into
  Chat and Live Talk prompts. The voice is locked into the Live token (`generationConfig.speechConfig`). If Google
  refuses a setup, Talk retries without resumption, then in the default voice.
- **Greeting brief.** "hi", "vanakkam", "good morning" or "what is pending" makes the agent read `briefing`
  (`Briefing.php`). The list shows, in order:
  - unfinished work in this chat (draft and its next question, or a lorry follow-up);
  - drafts left in the user's other chats (last 7 days);
  - purchase tasks due today;
  - decisions waiting;
  - counts of the rest (upcoming tasks, unverified orders, sales orders to confirm or dispatch by role).

  The agent then asks which one to do now, or whether the user wants something else. The built-in fallback does the
  same without an AI key.
- **Honest capabilities.** The prompt lists, from the metadata, every action the agent can prepare and every screen it
  can read, and says what it cannot do (cancel or edit saved vouchers, settings, users, GST filing, bank transfers,
  deletion). It names the screen instead.
- **New agent actions** (metadata only): confirm a draft sales order (manager), record a customer visit, add a note to
  a supplier claim, email a voucher.
- **Purchase walkthrough gaps closed:**
  - "Inferior quality" claim type;
  - charts on the Purchase checklist (pending work by type, balance to pay by Ref, suggested raw purchase before the
    season);
  - charts on the order's Verification tab (weights by slip and document; deductions and recoveries, with the amount
    still open to adjust);
  - Needs-you quality claims now name the Ref, supplier and lorry;
  - the agent suggests the final payment and deduction from the order's verification figures, without proposing a
    payment until the owner decides.

  All other walkthrough points were already covered (`docs/PURCHASE-WORKFLOW.md`).
- **Checks:**
  - 134 database scenarios pass (new: preferences, briefing, sales-order confirmation, Live voice in the token);
  - metadata check OK (19 tools, 59 datasets);
  - 39 eval sentences, including hi, vanakkam, Tamil good morning, two cannot-do requests and "how much should I pay";
  - TypeScript and the Vite build are clean;
  - browser check on a throwaway stack: settings save, checklist and verification charts, and hi giving the brief.

### Deployed to staging (12 Dec 2026)

- `ba4fa8a` on dallmill-test.kynetropo.com: database dump before migration 034, migration applied, health check
  passed. The correction worker's staging history was advanced to `ba4fa8a`. Production is unchanged on `9ba9e08`.
- `php scripts/agent_eval.php` on staging with the free Gemini key: 39 of 39 sentences pass on Gemini 3.5 Flash-Lite.
  17 passed in the full run. The other 22 hit the free tier's per-minute limit and were re-run one by one, 12 s apart.
- A rolled-back live chat on staging: "hi" got a Tanglish summary (other-chat drafts, today's due tasks by Ref,
  decisions waiting, unverified count) ending "Idhula edhu ippo seiyanum, illaina vera edhavathu venuma?". "Can you
  cancel voucher 245?" got a plain no and the Vouchers screen.

## AE. Paid Google key: Gemini 3.8 Flash for every task, Live Talk on the free key (12 Dec 2026)

The owner gave a paid Google key and asked for Gemini 3.8 Flash for all work, with Live Talk staying on Gemini 4 Live
with the earlier free key.
- The key is a Google Cloud (Vertex AI) key: Google blocks it on the Gemini API and accepts it on Vertex AI.
  `GeminiProvider` now sends "AQ." keys to Vertex AI (`aiplatform.googleapis.com/v1/publishers/google`). AI Studio keys
  still go to the Gemini API. Vertex AI has no file upload for API keys, so on that key a recording over 14 MB moves
  to the next model in the chain. Live Talk never uses a Vertex key.
- Migration 035 adds Gemini 3.8 Flash to the paid Google connection (`gemini_paid`) at Google's list price, $0.75 input
  and $3.75 output per 1M tokens until 31 Dec 2026. Google lists $1.50 and $7.50 from 1 Jan 2027: update the price in
  Settings → AI assistant → Advanced then.
- Best quality now runs every task on Gemini 3.8 Flash with the paid key, then Claude if connected, then free Gemini,
  then the built-in replies. Free mode never uses the paid key. Neither mode touches the Live Talk route.
- Settings → AI assistant → Connect an AI has a "Google Gemini (paid)" card, so the owner can paste or replace the
  paid key. Keys stay encrypted in the database and never go in files.

### Deployed to staging and opened to everyone (12 Dec 2026)

- `2bf30f2` on dallmill-test.kynetropo.com: database dump before migration 035, migration applied, health check passed.
  The correction worker's staging history was advanced to `2bf30f2`.
- The paid Google key was saved through the Settings route (encrypted, audited; never in a file) and staging switched
  to Best quality. The connection test answered on Gemini 3.8 Flash. Routes: every task starts on
  `gemini_paid:gemini-3.8-flash`; `voice_live` stays `gemini:gemini-4-live` on the free key, and a rolled-back Talk
  start minted a durable session on it. The 39 eval sentences on Gemini 3.8 Flash: 38 pass.
  `repack-tamil` first looked up the stock items (`find_records`) instead of drafting the repack. The run took 679 s,
  about 17 s per sentence, slower than Flash-Lite. Gemini 3.8 Flash thinks before answering, and the app sets no
  thinking level yet.
- The staging site had an Apache IP allowlist (11 Dec), which refused the owner's new IP with 403. At the owner's
  request it is now open to everyone (`Require all granted`). Dotfiles and .sql/.log/.sh/.conf files stay denied, and
  `X-Robots-Tag: noindex, nofollow` keeps it out of search results. Backup of the old config:
  `/root/amman-stage-deploy/dallmill-test-ssl.conf.bak-20261212T064850`. Before opening, none of the staging logins
  accepted the default passwords from `scripts/seed_dev.php`, which is in the public repository. The owner password
  that appeared in a Codex chat should be changed now that the login page is public.
- Production is unchanged on `9ba9e08`.

## AF. Staging deploy from the build PC (12 Dec 2026)

- Work continues on `develop-purchase-workflow`. Every change goes to staging (dallmill-test.kynetropo.com) first.
  Production (amman.kynetropo.com, `deploy/deploy.sh`) gets a release only when the owner says so.
- The local staging script was on another PC, so it was recreated on this build PC at
  `~/.local/share/shriamman-staging/deploy-staging.sh`. It is kept outside the repo, as `docs/CORRECTION-FLOW.md`
  requires.
- What the script does:
  - refuses a dirty tree or any branch other than `develop-purchase-workflow`;
  - fetches origin and refuses if `origin/develop-purchase-workflow` has commits this checkout lacks, or if the release
    staging runs is not in this checkout's history;
  - builds the web app;
  - packs `app/`, `database/` and `public_html/` (no vendor, no dotfiles; `app/RELEASE` holds the full SHA);
  - uploads to `/root/amman-stage-deploy/incoming/<sha>.tar.gz`;
  - runs the server's `/root/amman-stage-deploy/install-release.sh`.
- What the server's install script does:
  - dumps the `amman_test` database;
  - copies vendor from production, but only if `composer.lock` matches;
  - runs the migrations;
  - swaps the `current` link;
  - checks `/api/health` for the SHA and rolls the link back if the check fails.
- `--pack-only` builds and packs without uploading. Its bundle for `2bf30f2` matched the one already on the
  server (315 entries).
- Staging has been open to everyone since 12 Dec 2026 (see the section above). Before each staging deploy, fetch and merge
  the latest pushes on `develop-purchase-workflow`: another PC also works on this branch and deploys to staging.

## AG. Live Talk orb, talk from anywhere, screen moves and the Diamond Fencing header (12 Dec 2026)

The owner asked for a 3D circle for Live Talk with the old content moved out of the way and the live text clearly below
it; for talking without opening the agent, with the AI moving between screens and doing the work; for the screen to move
left when the agent opens; and for the Diamond Fencing header.
- **Orb** (`frontend/src/components/agent/VoiceOrb.tsx`, styles in `agent.css`): a lit 3D sphere made of CSS layers.
  It swells teal with the user's voice and ripples violet with the agent's voice. `liveVoice.ts` now reports
  `speaking`, the loudness of the agent's audio. Its states are Connecting, Listening, Speaking and Saving.
- **Talk in the panel:**
  - the chat folds into an "Earlier chat (n)" button;
  - the orb, status and timer sit on top;
  - large captions (You / Kynetropo Agent) sit below, then any cards;
  - the composer becomes a bar with Attach evidence, Report a problem and a round Stop.
- **Talk from anywhere:**
  - the header orb, the orb in the floating ask bar and **Alt V** start Live voice without opening the panel;
  - closing the panel no longer ends a talk: it carries on in a dock at the bottom (orb, latest words, the card waiting
    for a decision, attach, open the agent, Stop);
  - when a talk fails while the panel is closed, a message pops up saying why.
- **Screen moves:**
  - new agent tool `open_screen` (`backend/src/Ai/Screens.php`, 20 tools now): it opens a screen by name, or a record
    link from find_records / read_data, with the same role rules as the sidebar;
  - it works in Chat and in Live Talk, and the browser moves there;
  - a full-screen agent steps back to the side panel so the page shows on the left;
  - on a phone, a talking agent steps down to the dock;
  - the built-in test replies understand "open <screen>".
- **Header like Diamond Fencing:**
  - a centre search box: Ctrl K, records through the new `GET /api/search` (RecordFinder for every kind the role may
    see), every page under "Go to", and "Ask Kynetropo Agent";
  - Talk orb, agent, bell, **F1 Shortcuts** (dialog), Settings, Install app (when the browser offers it), fullscreen,
    Report a problem (owner) and account;
  - the open-page **tab strip** below: pin with a right-click, Clear all, up to 6 unpinned tabs;
  - the menu list moved to `components/layout/nav.ts`, shared by the sidebar, search, tabs and shortcuts.
- **Checks:**
  - 135 database scenarios pass on a fresh database. Agent test 13 fails only when this PC's `.env` Gemini key answers
    instead of the built-in replies; with the keys blanked, all 15 agent tests pass;
  - `open_screen`: role refusals (mill cannot open the checklist or the Day Book), outside links refused, search by Ref
    and by lorry;
  - TypeScript, the Vite build and the metadata check are clean;
  - browser checks: header, Ctrl K search, tabs, panel stage, dock, desktop layout, and "purchase checklist screen open
    pannu" in chat opening the screen.
- **Not yet tried:** a real Live voice call with the orb reacting to real audio, and a phone.
- **Build PC:** `scripts/db_scenarios.py` is Linux-only (Unix sockets). On Windows, run the scenarios against a
  throwaway database on the local 5433 cluster with `DB_NAME=<copy>`.

### Deployed to staging (12 Dec 2026, 12:54 IST)

- `15a0472` went to dallmill-test.kynetropo.com from the build PC with `deploy-staging.sh`, after a fetch showed no newer
  pushes. The server dumped `amman_test` first. There were no new migrations, and the health check passed with the full
  SHA.
- From outside, `GET /api/search` answers 401 without a login, and the new header bundle is served. Production is
  unchanged.

## AH. The screen follows the agent's work (12 Dec 2026)

The owner asked that, while talking in the agent or from the page, the screen moves to whatever work the agent is
doing.
- Each tool reply in Chat and in Live Talk now carries `screen`, worked out by `Screens::follow`, in this order:
  - the record the work landed on (a lorry card, a deal card, a single find_records match);
  - else the card's or result's link;
  - else the dataset's `link` in `entities.json` (the built-in summaries now have one);
  - else the tool's `screen` in `workflows.json`. Every workflow and action has one, and `{load_id}`-style values are
    filled from the tool's values, or fall back to the list screen.
- The sidebar's role rules apply: a role is never sent to a screen it cannot open. The greeting brief and a step's
  rules do not move the screen. The metadata check rejects a `screen` or dataset `link` that is not an ERP screen.
- The browser follows during Live Talk (panel or dock) and in typed chat. It does not follow in three cases:
  - **Follow** is switched off (the chip beside Manual/Auto and in the Talk bar, kept per browser);
  - the user is on a `new` or `capture` form, so typing in progress is never lost;
  - the user is already on that screen or on a record inside it.

  An explicit "open X" (open_screen) and a saved record always move the screen.
- Examples: "Ref 3760 status enna?" opens deal Ref 3760; needs-you questions open Needs you; checking or posting a
  lorry opens that lorry; drafting a purchase opens Deals; an expense payment opens Expenses.
- **Checks:**
  - new Agent scenario 16 (open_screen refusals, follow targets by role, template fallback);
  - 136 scenarios pass on a fresh database, with this PC's AI keys blanked;
  - metadata check OK;
  - in the browser, the chat question about Ref 3760 moved the page to the deal while the agent answered.

### Deployed to staging (12 Dec 2026, 13:07 IST)

- `c1b4a8c` went to dallmill-test.kynetropo.com after a fetch showed no newer pushes. The server dumped `amman_test`
  first. There were no new migrations, and the health check passed with the full SHA. Production is unchanged.

## AI. Capability requests: the agent notes what it cannot do and Codex builds it (12 Dec 2026)

The owner asked that, when the agent cannot do something (creating stock and others), it note the request with the flow
the owner describes and queue it in the database. Codex sessions on any of the four accounts then work through the
queue.
- One queue for corrections and capabilities. Migration 036 adds `kind` (`fix` or `capability`) and `title` to
  `agent_corrections`. A capability keeps what the owner wants in `observed` and the flow in `expected`.
  `POST /agent/corrections` accepts `kind` and `title`, and makes the request id when the agent sends none.
- New metadata action `request_capability`, owner only, behind a card with the phrase "confirm request". The prompt's
  capability rule now says: say plainly the agent cannot do it yet, name or open the screen, then offer the owner a
  capability request and ask how it should work. Staff are told the owner can request it.
- Corrections (the wrench button) shows these as **Agent capability** items, with the title and "How it should work".
- `scripts/correction_worker.py` (also on `develop`, which the launcher runs) gives Codex a capability prompt. It
  adds a metadata route action when a screen's route exists, otherwise the smallest route; every write stays behind
  the card; it adds a scenario and the eval sentence. Commits are titled "Add Agent capability N: …". The compulsory
  database tests, the path limits and the staging deploy are unchanged.
- `amman-corrections <account>` (personal, poiuhjkl0197@gmail.com, client1, client2) is the queue terminal. It resumes
  the full-context conversation and runs one item at a time. Switch accounts when one hits its usage limit.
  `docs/CORRECTION-FLOW.md` covers asking for a capability, the terminal, and how staged commits get to GitHub.
- Checks: 137 database scenarios pass (new: capability request queued with its flow, staff refused, the worker
  receives kind and title without the conversation). 40 eval sentences, including "note it down … create stock items".
  An offline worker check confirmed the capability prompt and commit title, with fixes unchanged.

### Deployed to staging (12 Dec 2026)

- `04a0804` on dallmill-test.kynetropo.com: database dump before migration 036, migration applied, health check passed.
  The correction worker's staging history was advanced to `04a0804`.
- On staging, the eval sentence "note it down … create stock items" gave Gemini 3.8 Flash's `request_capability` card
  with the title, the request and the flow. A rolled-back request was queued as an Agent capability with its flow and
  the "Noted for the developers" reply, and nothing was left in the queue.
- To work the queue, open `amman-corrections <account>` in a terminal on this computer.

## AJ. Close the pinned step in chat (12 Dec 2026)

The owner asked to be able to close a card that stays in the chat after they move on.
- The pinned "Current ERP step" above the message box has a close button (×). It calls
  `POST /agent/conversations/{id}/set-aside` (own chats only). `PurchaseConversation::setAside` keeps an open draft's
  values but makes it no longer current. Asking to continue resumes it, because the tool reuses the saved fields. A
  `draft_erp_action` card is dropped, and a lorry follow-up leaves the chat; the purchase checklist keeps reminding
  about it. The response returns any next pinned card.
- The ERP state carries `set_aside` with "do not bring it up; resume only if asked". The "hi" briefing lists it as
  "set aside, ask to continue it", including drafts set aside in other chats.
- The "saved … Open record" note above the message box can be closed too. Live Talk keeps its own pinned card.
- Checks: 138 database scenarios pass (new: close, state and briefing, close twice, resume with values, lorry follow-up,
  another user's chat refused). TypeScript is clean. A browser check on a throwaway stack: supplier draft pinned, ×
  closes it with the toast, and "hi" lists it as set aside.

### Deployed to staging (12 Dec 2026)

- `a2b16b2` on dallmill-test.kynetropo.com: database dump taken (no migrations), health check passed. The correction
  worker's staging history was advanced to `a2b16b2`.
- A rolled-back check on staging: a supplier draft was closed ("Supplier draft", no pinned card, state `set_aside`),
  then resumed with its name kept. Signed out, the route answers 401.

## AK. Queue terminal: no silent exit (12 Dec 2026)

- The owner's `amman-corrections personal` returned to the prompt with no message, and `client11`/`client12` are not
  account names. In a captured terminal, Codex opened on its start-up "update available" question (0.177.1 → 0.177.3).
  Picking "Update now" there closes Codex, which ends the queue terminal, and the full-screen view clears, so the
  command looks as if it did nothing.
- `run_terminal` now passes `-c check_for_update_on_startup=false` to `codex resume`. It prints "Opening Codex …"
  before the session, "Codex closed (exit code N). Stopping the queue worker…" when the session ends, and "Queue
  worker stopped" afterwards. The `develop` copy, which the launcher runs, and this branch's copy match.
- Checked: a stand-in Codex that closes at once gave all three messages. The real launcher opened Codex straight to its
  ready screen (no update question) and stayed open for the whole 25 s capture.

## AL. Popups: a request finished, and a new version is ready (12 Dec 2026)

The owner got no notice on the site when Codex staged "Create stock items" (item 7, release `798b4a9`).
- The owner's Corrections check, every 8 s, now calls `announce()`, which reports every step. "Codex is working on …"
  when the worker claims an item. "… is ready on staging" when Codex changed it, the tests passed and it deployed.
  "… was not deployed" with the reason when Codex could not do it or the tests failed. Each popup carries an Open
  button for Corrections. What was seen is kept per user in this browser, so an item that finished while the owner was
  away is announced once, and a browser's first visit only remembers the current state. Questions from Codex still use
  the existing answer dialog.
- `useNewVersionNotice` (in the app shell, for everyone) reads the release from `/api/health` about once a minute and
  when the tab comes back into view. When it changes, it shows "A new version of the ERP is ready" with Reload.
  Backend-only changes, such as a new metadata action, work without a reload.
- Checked in a browser on a throwaway stack: the started, ready and not-deployed (with reason) popups all appeared,
  Open showed Corrections, a reload did not repeat them, and a release change showed the Reload popup. No page errors.

## AM. Everything deployed together; the Codex worker keeps the branch and staging in step (12 Dec 2026)

The owner asked to deploy everything, and for Codex to deploy everything after its tests.
- Codex's item 7 (`798b4a9`, create stock items) was merged into `develop-purchase-workflow` as `b8abee6`, together
  with the popups. Checks on the merge: 139 database scenarios, 42 eval cases, metadata, TypeScript and the build.
- Worker (`develop` copy, which the launcher runs, and this branch's copy):
  - `sync_base` moves the staging history to the app branch before a job when the branch already contains it, so the
    candidate and its deploy include all committed work. When the two have diverged, it says so and changes nothing.
  - `sync_branch` fast-forwards `~/vscode/shriamman-purchase-workflow` to the staged commit when that folder is on the
    branch and clean, and appends the result to the summary ("Added to develop-purchase-workflow; push it to GitHub when
    ready", or why it was not added).
  - The launcher passes `--app-branch develop-purchase-workflow --app-worktree ~/vscode/shriamman-purchase-workflow`.
- An offline test on throwaway repositories covered: branch ahead (base moves), staging ahead (stays), a clean
  fast-forward, a dirty folder (left alone), diverged (nothing forced) and another branch (left alone).
- A queue terminal that is already open runs the old worker until it is closed and opened again.

### Deployed to staging (12 Dec 2026)

- `f7375dc` on dallmill-test.kynetropo.com: database dump taken (no migrations), health check passed. It holds Codex's
  stock-item capability, the popups and the worker sync. The correction worker's staging history was advanced to
  `f7375dc`.
- A rolled-back check on staging after the merge: the create-stock-item card showed every value, the approved item
  was saved (30 kg bag, HSN 0713, 5% GST) and opened its page, and nothing was left behind.
- To pick up the worker sync, close the queue terminal and open `amman-corrections <account>` again.

## AN. Ask about the payment once every document is verified (12 Dec 2026)

The owner asked that, after all lorry documents qualify, the agent ask whether to record the payment.
- Complete evidence posts the lorry automatically (`Loads::crossCheck`). After the agent attaches documents, waives
  one, reviews quality or posts the lorry and the lorry ends up posted, the arrival follow-up gets a Payment step. It
  asks "All documents for lorry … are verified and the purchase is booked. Shall I record the payment to … for Ref …
  now? Balance to pay: ₹…", with Record payment or Later. The wording is in `agent.json` → `payment_follow_up`, checked
  by the metadata check.
- Record payment opens `draft_purchase_payment` with the supplier and Ref, and the chat says what else is needed (amount,
  account, date). Later answers with a note that the balance stays on the purchase checklist. Either answer is
  remembered per lorry in the chat (`payments_offered`), so the question is asked once. It is asked only to roles that
  see money, and only while there is a balance to pay.
- A direct (tapped) answer whose draft still lacks values now replies with what is needed instead of nothing.
- The lorry screen: when the open lorry turns posted (Post button or the last document upload), a popup offers "Record
  payment", which hands it to the agent.
- Checks: 140 database scenarios pass (new: question after auto-post, Later closes it for good, Record payment asks for
  the payment details for that Ref). TypeScript is clean.

### Deployed to staging, and a test scenario for the owner (12 Dec 2026)

- `04a5485` on dallmill-test.kynetropo.com (payment question): database dump taken, no migrations, health check
  passed. The correction worker's staging history was advanced to `04a5485`.
- The owner asked to delete all purchase orders on staging. That cannot be done on its own: the purchased urad was
  milled (3 batches) and sold (7 invoices), and stock may never go below zero (`stock_never_negative`). Removing the
  purchase bills would take raw stock to -10,010 kg in a godown. The cleanup ran in one transaction and rolled back
  both times. The owner chose to keep the old data. Backup taken first:
  `backups/pre-delete-purchase-orders-20261212T111323.dump`. Delivery plans also have a no-delete guard.
- Test scenario: Ref 3786, created through the agent (chat "Test PO for Mach Impex lorry TN30BS3659", real
  Gemini 3.8 Flash). Terms: Chennai - Mach Impex, 50kgs Faq Orid, 30,000 kg at ₹90.50/kg, spot at Chennai (mill pays
  freight), advance, no cash cutting, deal date 25 Nov 2026, ETA 28-30 Nov. A rolled-back arrival ("receiving 30 tons
  of FAQ urad from Mach Impex, lorry TN30BS3659") mapped straight to Ref 3786.
- The owner's photos (a WhatsApp zip and a photo in Downloads) were sorted into
  `~/Downloads/Amman test upload - Mach Impex TN30BS3659/` on the owner's computer: 9 required documents numbered in
  upload order, plus a note of what the checks should find:
  - Chennai 30,050 kg against Theni 29,955 kg (95 kg short);
  - the GPS photo shows plate TN 33 BP 9930;
  - the GPS time is before the Theni weighing;
  - the bill is at ₹90.60 against the agreed ₹90.50;
  - freight ₹57,000.

  The transporter's bank page (Aadhaar and account number) and a duplicate were left out. Nothing from these documents
  is in the repository.

## AO. Clean sweep on staging, and the balance breakdown at payment (12 Dec 2026)

- At the owner's word ("delete all records in purchase module, let's start clean sweep") the staging transactions were
  cleared, after a fresh dump (`backups/pre-clean-sweep-20261212T113416.dump`). Removed:
  - all 52 vouchers, with their entries, stock movements and sales lines;
  - 3 milling batches, 12 purchase orders and 9 lorries, with their checks and evidence;
  - 19 claims, TDS entries, freight bookings and delivery plans;
  - the bank statement, 12 documents and 31 notifications;
  - the transporter registry (Sakthi Transport, its 194C declaration and 8 vehicles), so uploads are checked fresh.

  Kept: ledgers, items, users, settings, AI keys, the wallet and chats. Vouchers were deleted newest first, because
  undoing history in reverse never takes stock below zero (`stock_never_negative` refused the other orders). The
  delivery-plan guard trigger was switched off inside the transaction only.
- Test order recreated through the agent: Ref 3787 (the Ref counter continues), with the same Mach Impex terms as 3786.
- Payment: `Settlement::breakdown()` lists bills booked less TDS, freight recovered, claim Debit Notes, cash cutting and
  payments, the balance to pay, and what is not settled yet (freight to recover, open claims, expected cash cutting).
  It is shown in the payment question after the documents, in the reply that asks for the payment details, in the
  `missing` result the model reads, and on the payment card. TDS is booked when the bill posts; freight follows the
  order's delivery terms; claims are recovered by Debit Notes; cash cutting is asked on an immediate payment. None of
  them is entered by hand at payment.
- 140 database scenarios pass (the payment scenario now also checks the breakdown).

## AP. Real supplier papers: what the first end-to-end run on Ref 3787 found and fixed (12 Dec 2026)

The owner's 9 photos were run through the whole flow on staging inside a transaction that was rolled back: arrival,
quality, plan, three upload batches with real AI reading (Gemini 3.8 Flash, paid key), waivers, claims, posting.
- Worked: arrival straight to Ref 3787 (proforma 1633, spot confirmed). Quality and material plan saved. The proforma
  rate ₹90.60 against ₹90.50 was flagged at once. The origin weighbridge (30,050 kg), lorry receipt and RC verified.
  The 95 kg shortage became a claim of ₹8,597.50. GPS waiver and both claim decisions worked.
- Blocked, now fixed:
  1. Mach Impex's final bill is a Bill of Supply (nil-GST urad; see `docs/ARCHITECTURE.md` table). The evidence
     checklist only took doc type `tax_invoice`, so the bill was ignored. An original Bill of Supply now fills the
     final invoice slot. Copies still fail.
  2. The freight voucher became required once the LR showed mill-paid freight on a spot lorry, and could not be waived.
     The owner may now waive it with a reason (`canWaive` and the re-evaluation in `evaluate` agree). Freight is still
     booked from the mill's freight payment in Voucher Entry.
  3. The reader turned 28-Nov-26 into 2024 and the bill number into 2024-25. Each read now tells the model today's date
     and to copy numbers and dates exactly. The date is in the message, so the cached prompt stays the same.
  4. The 194C declaration lists the transporter's lorries, so it never matched a single lorry number. It now attaches
     to the one lorry in its list that is being checked.
- Not a bug, a test instruction: saying "30 tons" recorded 30,000 kg, so the Theni slip (29,955 kg) needed a manual
  correction. Say the actual Theni weight at arrival. The Theni slip's "DHALL" and the handwritten bag count need a
  person's review on the lorry page. A GPS photo of another lorry (TN 33 BP 9930) is rightly not attached
  automatically.
- 141 database scenarios pass (new: real supplier papers end to end).
- Second and third runs (after `364eee5` on staging):
  - The second run lost its AI calls after the first photo. It was most likely Google's per-minute limit on the new Cloud
    project after back-to-back runs; the key tested fine afterwards. The third run paced the photos 4 s apart.
  - Third run: the Bill of Supply was read right (MI/1502/2026-27, 2026-11-28) and the declaration attached itself. The
    freight voucher and GPS waivers and both claims worked. The GPS photo sheet could not be read at all (waived).
- Then fixed (`LoadEvidence`, `RouteActions`, metadata):
  - Verify on the final invoice refused a Bill of Supply (`canReviewDocument` compared doc types). It now accepts it,
    so the owner can confirm an unmarked printed bill is the original.
  - Party names compare without word order (RC "A MANIKANDAN" = declaration "MANIKANDAN.A").
  - Posting also needs the order's deal terms confirmed (`po_checklist`: delivery place, cash discount, shortage,
    quality, advance, freight, TDS, rate, broker, documents). New metadata action `confirm_deal_terms` (Ref lookup
    resolver `purchase_order`) calls `POST /purchase/deals/{id}/checklist/confirm` after the card.
  - Still flagged but not blocking: the declaration's transporter against the LR's Sakthi Transport (a commission
    agent), and the Theni slip's "DHALL".
- 141 database scenarios pass (the real-papers scenario now covers Verify on an unmarked Bill of Supply, reversed
  names and confirming terms through the agent).

## AQ. Nebula orb and rainbow talk box (12 Dec 2026)

The owner picked from a design page of 6 orbs and 4 edge lights (local only, `_notes/orb-designs.html`): orb 2
**Nebula** and talk box A **Rainbow light**.
- `VoiceOrb` is now the Nebula orb everywhere: the header Talk button, the Ask bar, the floating talk box and the
  agent panel (normal and full screen).
  - It is a dark glass ball with cyan, pink and violet light swimming inside, a glossy top and a turning colour halo.
  - It swells and glows with the user's voice and the agent's voice. The light swims faster while the agent talks.
  - Colours dim while connecting or saving. Large orbs also cast a soft floor shadow.
- New `VoiceRim`: purple, blue, pink and orange light runs round the edge (a CSS `@property` angle on a conic
  gradient). It glows brighter with the voice. It wraps the floating talk box and the captions box in the panel.
- Frontend only. tsc and the build are clean, and it was checked in the browser.
- Not deployed: the owner said merge and push only.

## AR. Live Talk: spoken skip, "don't know" and claims the ERP did not make (12 Dec 2026)

The owner's Live Talk order (chat 63) stalled. Spoken "skip" did nothing, and the agent said it was confirming with the
ERP and then waited. Root causes from that session's log:
1. The ERP refused correct answers. The agent sent `eta: "unknown"` for "I don't have" and "athu exact-a theriyala",
   and `cd_percent: 0` for "No cash cutting percent". `spokenPurchaseTerms` accepted "unknown" only for a fixed English
   pattern plus one Tamil word, and 0 only when "0 %" or "0 percent" was said. Both answers came back as "I did not
   catch ...".
2. The model then narrated success with no tool result: "unknown nu select panren" and "Ungal confirmation update
   aagiruthu, konjam irunga". No confirm card existed; the draft was still at the ETA question.
3. Spoken skip depends on the model calling the tool with that field. Tapped skips ("Advance terms: skip") always
   worked.

Fixes:
- `glossary.json` gets `unknown` and `none` (English, Tamil, Tanglish: theriyala, therila, தெரியல, kedayathu, இல்லை …),
  checked by the metadata check. `Meta::says()` matches whole phrases. "unknown" and a 0% cash cutting are now taken
  when said in the user's own words; "next week Monday" or "three percent" still are not.
- Live Talk (`spokenAnswer.ts`, `liveVoice.ts`): a whole reply that is a skip word on a skippable question card, or a
  "don't know" phrase on a card offering unknown or undecided, is sent like tapping the card (`answerQuestion`, as for
  approval words and the phone yes/no). The model then hears an [ERP update]. Longer sentences, required questions
  and approval cards still go to the model. The session carries `skip_words` and `unknown_words` from the glossary.
- The Live [ERP update] rule now says that only a tool call changes the draft. The model must never say it selected,
  skipped or confirmed anything, or that it is confirming with or waiting for the ERP, unless a tool reply or update
  shows it. A confirmation exists only with `erp_state.approval`.
- Checks: 142 database scenarios pass (new: spoken unknown and none accepted, a real date and a stated rate not
  mistaken, the stricter Live rule, the session word lists). A direct test of `spokenCardAnswer` with the glossary
  passed 11 of 11.
- Fourth real-papers run (Ref 3787): the final bill was read and filled (MI/1502/2026-27, ₹27,22,530), waivers and
  `confirm all deal terms` worked, and posting waited only on one open "other" exception to decide in Needs you.
  The test order Ref 3787 and the two test chats were then deleted at the owner's word.

## AS. Shining Ask bar, agent badge and the Three grains logo (12 Dec 2026)

- **Ask bar:** the floating "Ask Kynetropo Agent…" box now has a soft rainbow light running round it all the time
  (`VoiceRim` with `vo-rim-soft`: slower and dimmer than the talk box).
- **Agent badge:** new `AgentMark` replaces the plain blue star in the Ask bar, the agent panel's title bar and the
  agent menu. It is a glossy dark badge with Nebula colours turning behind a glowing white star, and a sheen sweeps
  across it every few seconds. The top bar's agent button and the "Ask AI" page buttons keep the plain star.
- **Sidebar:** the "Theni · FY 2026-27" line is gone; only the mill's name shows.
- **Logo:** the owner picked logo 3, **Three grains**, from 8 options (local page `_notes/logo-options.html`). It shows
  three split pulses (two gold, one green) in a blue-framed white square.
  - New `MillLogo` (inline SVG) replaces the "SA" square in the sidebar, on the login card and in the login
    showcase.
  - The browser tab icon stays Kynetropo.
- Frontend only. tsc and the build are clean. The sidebar logo, Ask bar light and badge were checked in the browser.
- Not deployed: the owner said merge and push only.

## AT. Orb shine, header orb follows the voice, F1 as an icon (12 Dec 2026)

- **Cross-check:** voice levels reached the orbs in the panel and the floating talk box, but the header's Talk orb got
  none, so it could not glow with speech. Now the panel shares the levels (`setLiveLevels` in `VoiceOrb.tsx`). The
  header orb reads them each frame (`follow`, on while a talk runs) and switches to the speaking look by itself.
  Checked in the browser: with the agent talking, the header orb's `--voice` reached 0.9 and it took the speaking class;
  then it faded back.
- **Shine:**
  - Every orb has a light that glints across it every few seconds. While the agent talks it sweeps fast.
  - The outer glow and the brightness rise with your voice and rise much more with the agent's voice ("super shine").
  - Connecting and saving still dim the colours.
- **Top bar:** the "F1 Shortcuts" text is now a keyboard icon. Its tooltip says "Keyboard shortcuts (F1)", and F1 still
  opens the list.
- Frontend only. tsc and the build are clean.

## AU. Name the documents still outstanding, and keep reminding (12 Dec 2026)

The owner asked that the arrival check every document against the others, carry on with the next steps, and remind
about any document not uploaded or not verified. Cross-checking already runs after every upload (lorry number,
weights, rate, GPS, declaration, RC; mismatches become claims). The arrival steps already continue (quality, plan,
posting, payment). The reminder only said "N documents to resolve".
- `LoadEvidence::pending()` and `pendingText()` name what is outstanding: not uploaded, uploaded but to verify, and
  mismatches to decide. Optional, waived and verified documents are left out.
- The checklist task now says, for example, "TN30BS3659 — not uploaded: Theni weighbridge, Original final tax
  invoice; to verify: GPS unloading photo; mismatch to decide: Proforma." The same line reaches the "hi" briefing and
  the morning alert.
- When the arrival steps move on (quality, plan, attach, waive, post) and the lorry still has documents outstanding, the
  agent adds `agent.json` → `documents_pending`: "Still needed for lorry …: …. I will remind you on the purchase
  checklist and in the morning alert until they are uploaded and verified." The result also carries
  `documents_pending`.
- 143 database scenarios pass (new: pending documents named in the reminder and when moving on).

## AV. Documents uploaded before the arrival, and quality disputes later (13 Dec 2026)

- Problem seen on staging (Live session "Live voice", Ref 3788, lorry TN30BS3659): 8 photos were uploaded in Live
  Talk before the arrival was saved. All were read, but nothing attached them when the lorry was created. The agent
  then said "not uploaded", and later attached only 6 of the 8.
- After an arrival is saved (chat or Live Talk), the agent offers one attach card for every document read in this
  conversation that is still waiting: exactly the documents the attach card accepts (`PurchaseAssistant::attachable`:
  read, not on a lorry, unmatched, a lorry evidence type; a multi-page PDF's pages, not its "other" root). Preparing
  that card can never undo the arrival. In Live Talk the card comes back as `attach_call`, a recorded call of its own
  (see AW). While documents still wait, the arrival steps say "N uploaded documents are waiting to be attached".
- Quality disputes later: `draft_arrival_quality` says it can be used after arrival or posting; the arrival question
  adds "If you find one later, tell me then and I will raise it."
- First committed as untested work in progress (`1f55d40`); the owner's research review (13 Dec) found two bugs in it,
  both fixed in AW: an arrival rolled back when a multi-page PDF or an "other" page was waiting, and in Live Talk the
  attach card replayed the arrival.

## AW. Fixes from the owner's Live Talk research review (13 Dec 2026)

The owner's deep research report on the Live Talk agent (127 claims checked by two verifiers) was checked again
against the code. The 12 findings confirmed there, plus one the report missed (the Live confirm dropped the attach
suggestion), were fixed. The report's other recommendations are listed at the end. Not deployed to production.
- **Attach card (AV):** waiting documents are only those the card accepts, and a failure to prepare it is caught, so
  an arrival is never rolled back. Live Talk returns the attach card as its own call (`attach_call`) instead of under
  the arrival's call id, holds the follow-up question until it is answered, and a retried arrival confirmation returns
  its saved result instead of "Review the latest draft".
- **Stock money leak:** the stock totals carried the rupee value to mill and store users through the agent
  (`read_data` stock) and the dashboard. `Stock::visible()` now strips value, rate per kg and average rate for roles
  that do not see money, on the stock screen, the dashboard and the agent. Production has the same leak; it is fixed
  there with the next production release.
- **Approval words:** a reply made only of approval words is Yes or No ("seri", "ok seri", "yes correct please",
  "thappu"); mixed replies still go to the model. Same rule on server and browser. A Live confirmation carries the
  card's token and is refused for any other card.
- **last_saved** lapses after 10 minutes and is marked as earlier work while another card is open.
- **Turn-taking:** the owner chooses Live Talk listening in Settings → AI assistant: quiet office (default), noisy
  mill, headset, or hold to talk (button or space bar). It is locked into the call's token with the tools declared
  blocking; if Google refuses, the session falls back one feature at a time and logs it.
- **Browser:** the mic is held back while the agent's voice plays (speaking over it barges in and stops playback at
  once); the user's turn ends on Google's signal, not a 1.6-second timer; ERP news waits for a pause and goes as one
  `clientContent` turn (plain text if the model refuses it); tool calls run one at a time; the reconnect budget
  resets after a minute connected; `goAway` reconnects at a quiet moment; speaking state follows the playback.
- **Assuming:** a spoken quantity, rate or weight not in the user's words is highlighted on the card ("check this")
  and read back; an optional term dropped for not being heard is named on the confirm card.
- **Built-in model:** when a real model was tried and failed, the built-in model says so and only reads; it no longer
  starts a purchase draft from a pattern match.
- **Repository exposure:** `seed_dev.php` no longer holds passwords (random per login, printed once, or
  `SEED_PASSWORD`). `deploy/deploy.sh` reads the server login from `VPS_HOST` or a `host` file beside the
  known_hosts file, outside the repository: **the build PC must create that file before its next production
  deploy.** The old values remain in git history while the repository is public. A read-only check on staging found
  no login using a published seed password.
- **Tests:** 8 new database scenarios (151 in all) and `npm run check:live`, 21 browser checks of the Live session
  against a fake Google socket. The two old tests that asserted the previous behaviour (field mask; "yes please" and
  "sari" refused) were updated.
- **Not done here (owner decisions or larger work):** Live Talk still uses the free AI Studio key (owner's choice;
  the owner's rule says free tiers only with demo data); making the repository private and scrubbing history;
  the talker/thinker redesign, charts (`show_view`), the Live event log and false-claim detector, Tamil number words,
  fuzzy supplier names and token savings from the report.

## AX. Research review, stage 1 finished: claims, event log, outcomes, errors, money guard (13 Dec 2026)

Continues AW (the owner asked to go on with the rest of the report). Report items 5, 10, 11, 12 and the general part
of 2:
- **Outcomes back to the model (5):** every Live tool reply has a `status` word; failures go back as `status: failed`
  with "Nothing was saved"; confirmation results say saved or declined; failed confirmations and cards from cancelled
  calls are reported as ERP updates.
- **Claim guard (10):** `glossary.json` claims lists; a "saved" in a turn with nothing saved shows "Not saved yet" and
  makes the agent correct itself. "Ungal confirmation update aagiduchu" (the staging false claim) is caught.
- **Event log (11):** migration 038 `ai_live_events`, `POST /agent/live/events`, server-side tool, confirm and refusal
  events; end-of-call check of claims against the server's record of confirmations, recorded as `claim_unbacked` and
  marked in the saved chat; `backend/scripts/live_report.php` for counts, claims, refusals, errors and the
  heard-versus-recorded measure (confirmations whose figures were not in the user's words).
- **Errors (12):** Google failures classified (key refused, model not offered, limit used up, setup refused, not
  answering) with their own messages; only a refused setup falls back to a simpler one; socket close codes logged.
- **Money guard (2):** `MoneyGuard::strip` on every agent tool result, card and receipt for mill and store.
- Tests: 2 more database scenarios (153 pass) and 5 more browser checks (`npm run check:live`, 26 pass).

## AY. Research review, stages 2 and 3 (13 Dec 2026)

Continues AX, on the owner's "go ahead and fix in the core". Report items 13 to 24, and the code side of 3 and 4.
- **Numbers and words (14):** a real Tamil/Tanglish number reader, glossary units, negation after the word, case
  endings, "camp" as spot.
- **Short Live prompt (15):** `Agent::LIVE`, 3.8k characters against 8.6k, the claim rule stated once; one
  reply-language rule; the chat card line follows the reply language.
- **Did-you-mean names (18):** `NameMatch`, `Ledgers::candidates`, `ledger_aliases` (migration 039).
- **Screens and dock (16):** reports link to their own page and period; the Live dock shows the latest result; table
  cards put the telling columns first.
- **Tokens (19):** stable cached instruction, turn context last, role-filtered tools, thinking level per task
  (migration 040), finish-reason retry, token measures, history summarised before it leaves the window, Live context
  compression at 25k keeping 12k (accepted by Google's gemini-4-live).
- **Charts (17):** `read_data` with show, `Views`, `ai_views` (migration 041), `ViewCard` (checked in light and dark),
  numbers check.
- **Notes and settings (23):** notes search, business_rules, checklist_template, document datasets.
- **Deploy (24):** `deploy.sh` checks the branch and that it is pushed, and dumps the database before migrations.
  Staging stays open without a login (owner's choice, 12 Dec).
- **One decider (20):** `POST /agent/live/turn`; the browser's word matching (`spokenAnswer.ts`) is gone.
- **Talker and thinker (21):** a trial setting (migration 042), direct stays the default.
- **Evals (22):** pinned model, repeats and rates, chat's own request, 19 of 54 cases Tanglish, cases drafted from
  real calls.
- **Spending (3, code side):** daily Live cap per user (migration 043) and refused oversized usage reports.
- **Repository (4, code side):** demo seed identities replaced with synthetic ones (company address, FSSAI, GSTINs,
  PAN, phones, GPS location).
- **Also:** document text fenced as data against prompt injection; the owner's step rules capped at 15 per turn.
- **Tests:** 163 database scenarios; 27 browser checks (`npm run check:live`).
- **Still the owner's:** Live Talk on a paid key; changing passwords, making the repository private and cleaning its
  history (the old values are still in git history); real Tamil and Tanglish audio clips for an audio test; a
  second model family for an LLM judge.
- **Not done (larger, or needs a live trial):** replaying in-flight tool replies after a reconnect; the server writing
  the transcript from the event log instead of the browser's; a simulated-user harness.

## AZ. Research review, remaining code items closed (13 Dec 2026)

Continues AY on the owner's instruction to finish the remaining code gaps and deploy to staging:
- **Role-filtered `read_data` & 12 chart views:** `Meta::readTool()` and `Views::help()` now filter datasets and rupee
  measures by the signed-in role (cutting ~40% of `read_data` schema for mill and store roles while keeping the cached
  prefix byte-stable per role). Added `view` definitions for `purchase_orders`, `claims`, `purchase_checklist` and
  `stock_movement` (12 chartable datasets total). `EntityReader::compact()` explicitly flags `truncated: true` +
  `shown_rows`, and `AgentState::describeCards()` preserves compact row digests and chart facts in history.
- **Server-authored Live transcript & chat continuity:** `LiveVoice::instruction()` carries a compact masked summary of
  recent chat turns when starting or resuming Live Talk on an existing conversation. `LiveVoice::events()` aligns
  browser timestamps with `client_now` to handle device clock skew, and `LiveVoice::end()` authors the saved
  `ai_messages` transcript directly from `ai_live_events` (merged with server `tool_call` and `confirm` events) instead
  of trusting client-posted transcripts. `DataSets::notes()` also searches the user's own masked past voice/chat
  conversations (`Voice call note` / `Chat note`).
- **Reconnect tool-reply recovery & audio polish:** `liveVoice.ts` tracks WebSocket generation; any tool call whose
  HTTP response returns after a socket drop/reconnect still renders its card and delivers its outcome as a queued
  `[ERP update]` on the resumed connection (never as an orphaned `toolResponse`). Microphone capture explicitly sets
  `autoGainControl: true`, and `live-voice-audio.js` adds a 3 ms fade-in/out on start and barge-in.
- **Tamil/Tanglish spoken dates:** `glossary.json` → `spoken_dates` and `Meta::spokenDate()` parse relative days
  (`innaiku`, `naalaiku`, `nethu`, `naalaaniku`, Tamil equivalents) and spoken month+day dates (`december padhinanju`,
  `பதினைந்து டிசம்பர்`), wired into `PurchaseConversation` and `LiveVoice::turn` for `Plan date` answers.
- **Multi-turn Live simulation & worker gates:** added `backend/scripts/live_sim.php` (rolled-back multi-turn Live Talk
  simulator), 4 new database scenarios (167 pass), and 4 new browser checks (`npm run check:live`, 31 pass).
  `scripts/correction_worker.py` (synced to `develop`) now runs secret-scanning, `tsc`, and `npm run check:live`
  before build and database tests, and supports `--no-deploy` for review-only runs.
- **Still the owner's:** Live Talk on a paid key; password rotation, making GitHub private and cleaning git history;
  real Tamil/Tanglish voice clips & Claude judge; production deploy (only on explicit owner OK); Android APK (parked).

## BA. Full Astra security, accounting & Live Talk audit resolved (14 Dec 2026)

A comprehensive read-only reliability, security, accounting and Live Talk audit identified 64 findings (`C1–C8`, `H1–H34`,
`M1–M16`, `L1–L6`) plus deployment staging hardening (`deploy/deploy.sh`). All 64 findings and `deploy/deploy.sh` were
implemented across two coordinated waves, independently verified against the code by three read-only verifiers, and every
remaining gap was closed with regression coverage before commit. Production (`amman.kynetropo.com` @ `9ba9e08`) is
untouched; nothing has been pushed or deployed yet pending owner OK.

- **Voice & Live Talk reliability (`C1–C3`, `H1–H7`, `M3`, `H27`, `M12`):**
  - **Durable turn arbitration (migration 044, `ai_live_turn_decisions`):** `POST /agent/live/turn` claims each
    `(session_id, turn_id)` transactionally so duplicate retries cannot double-confirm, and a browser reconnect/resume
    never abandons in-flight tool calls or forgets the pending card (`working` busy state surfaced in `liveVoice.ts` &
    `AgentPanel.tsx`, unconditional 409 refresh, `holdEnd` defers reconnect until after `endUserTurn`/`decideTurn`, HTTP
    `410` stops expired sessions cleanly).
  - **Approval & skip safety:** `Meta::approval()` and `Meta::isSkip()` reject interrogative sentences (`?` and question
    words checked before punctuation stripping) and high-risk actions require their explicit confirmation phrase rather
    than bare "yes"/"ok".
  - **Safe Talker/Thinker (`ask_erp`):** runs in `live_propose` read-and-propose mode only—never confirms or executes
    writes inside `ask_erp`, enforces `overDailyCap()`, and hands back cards for explicit user confirmation.
  - **Claim guard & private redaction:** clause-level Tamil/Tanglish/English post-negation splitting in `Meta::claims()`
    and `liveVoice.ts` (ignoring read-only tools); private field labels (`phone`, `gstin`, `pan`, `email`, `address`,
    `state`) are captured before advancing cards and masked in `LiveVoice`, `PurchaseConversation`, `AgentState`, and
    history compaction (`M4`).
- **Core ERP accounting, stock & purchase integrity (`C4–C8`, `H10–H12`, `H14–H25`, `H31`, `M8–M11`, `L4`, `L6`):**
  - **Migrations 045 (`045_erp_integrity.sql`):** partial unique index on active superseded-aware child document items,
    atomic lorry/bill locking, `purchase_tds_adjustments` resolution columns (`adjustment_voucher_id`, `resolved_by`,
    `resolved_at`, `resolution_note`, nullable `cancelled_source_voucher_id`), and voucher/claim concurrency guards.
  - **Double-entry, payment & TDS integrity:** atomic deal/lorry locks prevent concurrent overpayment, duplicate lorry
    posting or race-induced negative stock; completed deals reject `payment_kind='advance'` bypassing open dispute
    holdbacks and invalidate stale `approval_basis` without `'disputes'`; `PurchaseTax::reconcileFy()` shares threshold
    catch-up across opening balances and cancellations with `GET/POST /purchase/tds/adjustments`; cancelled vouchers no
    longer block `Bank::review()['can_post']` and unwind clears stale review links; `via='agent'` propagates cleanly
    through `PurchasePayment → Settlement → Books::postManual → Books::post` and audit logs.
  - **Milling, sales & stock integrity:** milling partial-output variance override persists `loss_reason` &
    `loss_approved_by` with an audit trail and owner UI control (`Milling.tsx`); `SalesOrders` rejects `rate_per_kg = 0`
    and `Sales` rejects sub-paisa `taxable <= 0`; `Stock::repack()` rejects graded-vs-ungraded mixing;
    `StockCounts::allocateRawLots()` caps unassigned bag deductions; `Stock::allocateExpenses()` excludes `'Lorry Freight
    Inward'`; P&L/margins (`more.tsx`) render `direct_freight`, `cash_discount_income`, `claim_recoveries`,
    `operating_margin` and `scope_note`.
  - **Documents, evidence & role boundaries:** `COMMERCIAL_TYPES` (including `mill_voucher`) blocked from non-money roles
    in `Documents::read()` and `RecordFinder::documents()`, `withoutMoney()` strips `seller_gstin` and `round_off`, and
    `PurchaseChecklist::plan()` filters commercial notes; manual-mode chat uploads pass `conversation_id`/`manual_mode`
    and persist `require_manual_post`; `Documents::saveRead()` supersedes existing children before writing new versions
    and re-checks all previously linked loads; `Claims::reopen()` and `raiseQuality()` call `Purchase::recomputeStatus()`.
  - **Outbox & PDF hardening:** `DB::tx()` flushes deferred mail post-commit and discards on rollback (`Mailer::flushDeferred`
    is safe inside nested transactions); `RouteActions::email_voucher` locks `vouchers` without `LEFT JOIN ... FOR UPDATE`
    (fixing a Postgres `0A000` error) and shows the resolved party email on the card; `Claims::queueLetter` and
    `VoucherMail::send` carry deterministic `delivery_key`s; `chromiumPdf()` enforces a 15 s timeout and `findUnicodeFont()`
    verifies both Latin and Tamil cmaps; claim letters expose `supplier_email` into `ClaimActions.tsx` & `LorryDetail.tsx`.
- **AI reliability, evals, wallet & UI polish (`H8`, `H9`, `H13`, `H26`, `H28–H30`, `M1–M7`, `M12–M16`, `L1–L3`, `L5`):**
  - **Migration 046 (`046_ai_reliability.sql`):** structured `ai_messages.ref_no` column + index (L2) and non-zero
    `cache_read_usd` backfill on paid Gemini models (M13).
  - **Workflow & grounding hardening:** deterministic `step_id` on read-only `followUp()` + locked `paymentStart()` (M1);
    paused payment falls through to `'planning'` without repeating `'payment'` (M2); unanchored spoken dates, decimal &
    cross-turn negation fixes, last `rate_unit` preservation (H8); PO/vehicle-scoped `proformaGrounded()` (H9); `LIMIT 50`
    + deduped unidentifiable document offers (H13); `post_lorry` confirmation binds `bill_amount`, `origin_net_kg`, and
    `exceptions_hash` and detects `null → non-null` claim drift (H28); alias provenance + `GET/DELETE /masters/ledgers/aliases`
    (H29); `purchase_checklist` `total_rows`/`partial_coverage` and visible-vs-full totals in `Views::facts()` (H30);
    stock lot vs opening-stock prompt (M5); `payment_kind` OCR disagreement & `ocr_override_reason` (M7); `Wallet::reserve()`
    / `release()` in `ModelRouter` and billing of failed/retried token usage (M12/M13); re-checking `$questionStep` under
    lock (M14); XML data-tag sanitization on state, tool results and `realtimeInput.text` (M15); `live_report.php` seq
    ordering & strict `AgentEval::validate()` (M16); `ReportView` period param reset on mode switch (L3); chart number
    verification with unit-typed currency checks and 1-shot strict rewrite (L5).
- **Correction worker & deploy hardening (`H32–H34`, `deploy/deploy.sh`):**
  - `scripts/correction_worker.py` & `scripts/db_scenarios.py` (synced to `develop` worktree): isolated candidate refs
    so failed runs never pollute `corrections-staging`, continuous lease heartbeat with 30 s retry & TTL deadline + `409`
    conflict preservation and subprocess `stop_event` polling, immutable baseline test enforcement, isolated Node `HOME` /
    stripped `CODEX_HOME`, and a `SENSITIVE_PATHS` review gate (`--allow-sensitive`).
  - `deploy/deploy.sh`: stages inside `$D/.staging-XXXX` (`root:site_amman` `0750`) so `sudo -u site_amman php migrate.php`
    can read it, fails loudly on `composer install` errors, and requires `$D/app/RELEASE` when `EXPECTED_PRIOR` is set.
- **Verification:**
  - `python3 -B scripts/db_scenarios.py .`: **226 of 226** database scenarios pass (`0` files failed), including 59 new
    audit scenarios across `Audit_voice_scenarios.php` (8), `Audit_domain_scenarios.php` (19), `Audit_ops_w2_scenarios.php`
    (6), and `Audit_ai_w2_scenarios.php` (26).
  - `cd frontend && npx tsc --noEmit -p tsconfig.app.json && npm run check:live && npm run build`: **42 of 42** Live Talk
    browser checks pass; TypeScript and Vite build clean.
  - `python3 -B scripts/test_correction_worker.py`: **10 of 10** Python unit tests pass (verified on both
    `develop-purchase-workflow` and `develop`).
  - `meta_check.php` OK (20 tools, 63 datasets); `agent_eval.php --check` OK (54 cases); `bash -n deploy/deploy.sh` OK;
    secret scan clean.
- **Not yet deployed:** awaiting explicit owner OK before pushing `develop-purchase-workflow` / `develop` or deploying to
  staging (`dallmill-test.kynetropo.com`). Production (`amman.kynetropo.com` @ `9ba9e08`) is untouched; Android APK remains
  parked.

## BB. Client meeting workflow, milling yield box & mill-floor controls (14 Dec 2026)

Cross-verified all 15 operational requirements from the owner's meeting transcripts (Audio 1 + Audio 2) against `b907199`
(1 already clean — WhatsApp dispatch scraping intentionally skipped; 9 partial; 5 missing) and built all 14 remaining
requirements across three parallel tracks (`cx poiuhjkl0197@gmail.com` on `gpt-6.3-astra xhigh`, `agy2`, and `agy3` on
`gemini-4-hydrogen-xhigh`), merged cleanly into `develop-purchase-workflow`:

- **Track A — Commercial adjustments, daily bank allocation, supplier position & 24h disputes (migration `047_client_finance_adjustments.sql`):**
  - **Occasional resale / cross-bill profit adjustments (`PurchaseAdjustments.php`, `po_rate_adjustments`):** owner/manager
    can log an approved resale profit or rate credit (e.g., 30 MT resold at ₹93 vs ₹90 PO → ₹90,000 benefit → next 30 MT
    bill at ₹87/kg) via Deal Detail or agent action `record_purchase_adjustment`; `LoadEvidence`, `Loads`, and
    `Documents::matchLoad()` recognize the authorized credit rate without raising a nagging `rate_difference` dispute,
    consume credit on posting (supporting split tranches), and restore credit if a posting is cancelled.
  - **Daily bank statement supplier identification & voice/chat PO tranche allocation (`Bank.php`, `BankPurchaseReview.php`,
    `PurchaseBankPosting.php`, `Bank.tsx`, `BankLineReview.tsx`):** unmatched supplier debits attach open PO candidates
    even without `Ref #` in narration, emit one proactive owner notification (`bank_allocation_needed`), surface in
    `Briefing` & `NeedsYou`, accept optional `tranche_kg` and `allocation_note` via UI or `allocate_bank_payment`,
    reconcile exact unique posted transfers automatically, and emit `bank_supplier_tallied` when a PO or supplier clears
    to ₹0.
  - **Combined supplier position & 24h recurring receivable disputes (`SupplierDisputes.php`, `Settlement::supplierPosition()`,
    `supplier_disputes`, `NeedsYou.tsx`):** `GET /purchase/suppliers/{id}/position` and upgraded `party_balances` report
    paid vs invoiced vs ledger balance combined with agreed pending disputes (e.g. ₹20k Dr + ₹25k dispute = ₹45k
    receivable); owner can record/settle disputes (`record_supplier_dispute`, `settle_supplier_dispute`), reversing a
    linked Receipt reopens the instalment, and `Automations::supplierReceivableFollowUps()` alerts the owner every 24
    hours until settled.
- **Track B — Concise lorry approval, silent PO balance, processing wait-timer, 48h milling timer & Yield Breakdown Box (migration `048_milling_schedule_yield_box.sql`):**
  - **Concise PO-progress approval (`Agent.php`, `PurchaseAssistant.php`, `Cards.tsx`):** `post_lorry` confirm cards and
    `LorryCard` summarize ordered kg, this lorry's verified kg, and remaining kg cleanly.
  - **Silent remaining PO tracking (`PurchaseChecklist.php`, `Automations.php`, `Rules.tsx`):** configurable rule
    `po_silent_remaining_tracking = true` keeps remaining PO kg tracked silently in `po_progress` / `deal` / `open_deals`
    without nagging daily on partially received POs unless a delivery schedule milestone is overdue.
  - **Post-arrival processing wait-timer (`PurchasePlanning.php`, `PurchaseConversation.php`, `LiveVoice.php`, `liveVoice.ts`,
    `MaterialPlan.tsx`):** supports `Process immediately` (auto-chaining `start_milling` confirm card via `next_call`),
    `Wait 1 day`, `Wait 2 days`, custom wait days, and `POST /purchase/lorries/{id}/plan/snooze`;
    `Automations::millingScheduleDueWatch()` alerts the owner when exact wait days elapse.
  - **48-hour milling timer & interactive Yield Breakdown Box (`Stock.php`, `YieldBreakdownEditor.tsx`, `Cards.tsx`,
    `Milling.tsx`, `MillingDetail.tsx`):** default milling timer switched from 60h to configurable `milling_alert_hours = 48`;
    `Automations::millingReadyWatch()` alerts after 48h (with `POST /stock/milling/{id}/snooze` for delays);
    `GET /stock/milling/{id}/yield-proposal` and `MillingYieldBoxCard` / `YieldBreakdownEditor` pre-fill standard `%` and
    `kg` for Uruttu (whole urad), Paththai (split), Kurunai (broken), Dust, Husk, and Loss with bidirectional inline
    editing and two-step stock update confirmation.
- **Track C — Zero-price Quality Controller role, Problem Creating Box + Watchlist, Ultra Scanner, ±50 kg Gross/Tare cross-check, 4 GPS slots & Staff KPI / ₹200 Batta (migration `049_lorry_controls_qc_kpi.sql`):**
  - **Quality Controller (`qc`) role (`QualityControl.php`, `Auth.tsx`, `QcQueue.tsx`, `LorryQcPanel.tsx`):** added `'qc'`
    role with strict zero-price/commercial isolation across API, Agent (`MoneyGuard`), `Documents`, and UI; lorry arrivals
    alert `qc`, structured QC reports compute claimable excess shortage above 50 kg permissible (`150 − 50 = 100 kg`) plus
    defects (`small_grain`, `mud`, `dust`, `damaged_bags`, `foreign_matter`, `moisture_pct`), and immediately alert the
    owner on issues.
  - **Problem Creating Box & Watchlist (`LorryControls.php`, `LorryIncidents.tsx`):** operators log lorry/driver incidents
    (torn tarpaulin, rain-wet, damaged bags, late arrival, drunk driver, theft suspicion); owner chooses `Ignore` or
    `Watchlist`, triggering high-priority arrival alerts and red yard banners whenever a watchlisted lorry returns.
  - **Lorry Ultra Scanner, ±50 kg Gross/Tare cross-check & 4 GPS photos/video (`LorryControls.php`, `LoadEvidence.php`,
    `Documents.php`, `LorryYardControlsPanel.tsx`):** operator sign-off for Lorry Ultra Scanner (`ok` / `issue` / owner
    `waived`); Origin vs Theni Gross and Tare weight extraction and ±50 kg comparison requiring mandatory loading-operator
    explanation when exceeded; 4 GPS slots (`gps_arrival_tarpaulin`, `gps_unloading` with legacy `gps_photo` alias,
    `gps_empty_lorry`, `gps_clean_area` accepting `video/mp4`, `video/webm`, `video/quicktime` up to 25 MB).
  - **Staff KPI ranking & ₹200 batta recommendations (`StaffKpi.php`, `Automations::operatorComplianceWatch()`, `StaffKpi.tsx`):**
    6-point per-lorry compliance scoring tracking 1st vs 2nd/3rd+ lorry-of-day performance, persistent operator reminders,
    owner-reviewed ₹200 batta deduction recommendations (`approved` / `waived`), and ranked Staff KPI leaderboard
    (`GET /reports/staff-kpi`, owner/manager only).
- **Greeting & interactive pending list (`Briefing.php`, `agent.json`, `Agent.php`, `ScriptedProvider.php`, `Cards.tsx`, `AgentPanel.tsx`):**
  - Deduplicated Problem Box / Staff Batta entries and capped stale other-chat drafts in `Briefing::read()`, added
    concise `top_items` (top 4) and actionable per-item `prompt` + `other_task_prompt` on the briefing card, and tightened
    Chat/Live greeting prompts to keep replies to 2–3 crisp sentences ending with *"which pending item to do now, or any
    other task?"* before proceeding directly with the user's choice.
  - Added interactive `BriefingCard` in `Cards.tsx` with numbered rows, per-item **Start** buttons, and an **Another
    task** button (working in both Chat and Live Talk), and ensured the Live Dock surfaces a fresh briefing card ahead of
    paused drafts.
- **Live Talk broker loop, transcript race & optional-tail fast-forward (`PurchaseConversation.php`, `LiveVoice.php`, `glossary.json`, `liveVoice.ts`, `Cards.tsx`):**
  - Unresolved broker names are cleared from `draft['fields']['broker']` (never falsely shown in `erp_state.captured`),
    returning active broker choices or an explicit `"could not find … say skip"` message instead of looping silently.
  - Included live in-flight `state.user` transcription + last 5 user turns in `liveVoice.ts` `recentWords()`, preserved
    already-captured fields in `spokenPurchaseTerms`, and surfaced an explicit `say` message whenever a skip is refused.
  - Added optional-tail fast-forward (`isFinishOptional` + `Skip rest & review` button + expanded Tamil/Tanglish `skip`,
    `unknown`, and `draft create aagiduchu` claim phrases in `glossary.json`) so saying `"Skip panniru"`,
    `"இல்ல, வேற எதுவும் இல்ல"`, or `"Sari okay, create pannu"` advances cleanly straight to the confirmation card.
- **272k context cap & Agent capability requests `#9` / `#8` (migration `050_context_cap_272k.sql`, `Agent.php`, `Purchase.php`, `PurchaseConversation.php`, `routes.php`, `workflows.json`, `AgentPanel.tsx`):**
  - Capped `ai_models.context_tokens` at **272,000** (`Agent::MAX_CONTEXT_TOKENS = 272000`, keeping KV/prefix caching active).
  - **Capability `#9` (`Create Broker`):** fixed active-broker lookup (`is_broker = true`) in `PurchaseConversation.php` and
    added `create_broker` under `draft_erp_action` (Sundry Creditors with `is_broker = true`, duplicate-name refusal,
    `"confirm broker"` approval card).
  - **Capability `#8` (`Delete drafts and records`, accounting-safe):** added owner-only `Purchase::cancelDraft()`
    (`POST /purchase/deals/{id}/cancel-draft`) and `cancel_draft_purchase_order` / `cancel_draft_sales_order` actions,
    strictly refusing any PO with lorries, vouchers, bank reviews, adjustments, disputes or claims (never hard-deleting
    posted books).
- **Auto-extract lorry/proforma/weight from uploaded documents & Conv 75 claim guard (`PurchaseConversation.php`, `LiveVoice.php`, `liveVoice.ts`, `Agent.php`, `workflows.json`, `glossary.json`):**
  - During `draft_lorry_arrival`, the ERP now automatically extracts unambiguous `vehicle_no`, `proforma_no`, `theni_net_kg`
    (from `theni_weighbridge` / `material_report` only), and open `ref_no` / `vendor` directly from read, unattached lorry
    documents uploaded in the conversation — respecting prior-arrival cutoffs, scope conflict filtering, and explicit user
    overrides (never guessing across ambiguous multi-lorry uploads).
  - Mid-draft uploads in both Chat (`PurchaseConversation::attachmentInput()`) and Live Talk
    (`LiveVoice::registerEvidence()` → `refresh_arrival_draft` → `liveVoice.ts` `refreshArrivalDraft()`) immediately advance
    the open arrival card without exposing raw OCR text to the voice provider; confirmation cards clearly list what was
    read from uploaded documents for owner verification.
  - Updated Chat/Live prompts and `workflows.json` to invite document uploads instead of forcing voice dictation of lorry/proforma
    numbers, and expanded `glossary.json` `claims` (`பதிவு செய்துவிட்டேன்`, `record pannen`, `request panniten`,
    `anuppiten`, `kandippa panniten`) plus explicit `draft_erp_action request_capability` guidance in `Agent::LIVE`.
- **Free-tier Gemini key routing fix & staging paid-key removal (`GeminiProvider.php`, `LiveVoice.php`, `routes.php`):**
  - Fixed `GeminiProvider::url()` / `chat()` / `generate()` and `LiveVoice::models()` so free-tier Google AI Studio keys on
    provider `gemini` (including newer `AQ.`-prefixed AI Studio keys) always route to `generativelanguage.googleapis.com`
    instead of Vertex AI (`aiplatform.googleapis.com`), avoiding HTTP 403 errors while preserving Vertex AI routing for paid
    Google Cloud keys.
  - Updated the `free` preset in `routes.php` to put fast `gemini-3.5-flash-lite` ahead of `gemini-3.5-flash`, and switched
    all staging (`dallmill-test.kynetropo.com`) routes to free-tier Gemini only while clearing and deactivating `gemini_paid`.
- **Real-human Gemini 4 Live E2E test findings & fixes (`LorryControls.php`, `RouteActions.php`, `PurchaseConversation.php`, `glossary.json`, `workflows.json`, `Agent.php`):**
  - Ran 7 real end-to-end Live Talk sessions against Google `gemini-4-live` on staging (modeling past Convs `68`/`74`/`75`
    and Client Audio 1 & 2) and fixed 6 live issues surfaced:
    1. Fixed PHP warning in `LorryControls::reportIncident()` when logging an incident by `vehicle_no` without `load_id`.
    2. `RouteActions` `purchase_order: "payable"` resolver now accepts a PO database `id` fallback when no `ref_no` matches
       (fixing `allocate_bank_payment` when the model passes `po_id` from `find_records`).
    3. `PurchaseConversation::spokenPurchaseTerms()` auto-captures unambiguous spoken `payment_terms` / `delivery_place` even
       when the model omits them (and strips bare `"advance"` from `advance_terms`).
    4. Added Conv 75/68 spoken confirmations (`Yes, confirm panren`, `கன்பார்ம் இட்`, `confirm pannu`) to `glossary.json`
       `approval.yes` and `register aayiduchu` / `பதிவு ஆயிடுச்சு` to `claims.saved`.
    5. Clarified `record_supplier_dispute` in `workflows.json` (supplier/PO level, no lorry arrival required) and told
       `Agent::LIVE` never to read the literal `[ERP update]` prefix aloud.
- **Hydrogen XHigh (`agy2` + `agy3`) second-pass Live Voice & reliability hardening (`QualityControl.php`, `PurchaseConversation.php`, `DataSets.php`, `GeminiProvider.php`, `ModelRouter.php`, `RouteActions.php`, `Agent.php`, `workflows.json`, `entities.json`, `glossary.json`, `run.mjs`):**
  - **Track 1 (`agy2`, `d9bb8c5`):** exposed structured `shortage_kg`, `mesh6_g`, `mesh4_g`, `severity`, and `suggested_deduction_per_kg`
    in `submit_qc_report` (preserving strict zero-price isolation for `qc` role); stripped bare redundant `"advance"` from
    `advance_terms` prior to `not_heard` comparison; added error/failure negators to `glossary.json` `claims.not` (stopping
    false positives on `"Adhu error aagiduchu."`); added `party_ledger_id`/`supplier_id`/`ledger_id`/`po_id` filter aliases in
    `DataSets::read()`; added Tamil/Tanglish `"இல்ல, கம்ப்ளீட் பண்ணிக்கோ"` completion & single-choice `"ஆமாம்"` fuzzy party
    confirmation in `PurchaseConversation`.
  - **Track 2 (`agy3`, `fe4c3f2`):** added 35s interactive `CHAT_TIMEOUT` and automatic Vertex `403` → AI Studio fallback in
    `GeminiProvider` plus full-error timeout/cooldown failover in `ModelRouter`; added `staff_kpi` chart view (`bar`/`compare`/`kpis`/`table`)
    in `entities.json`; added synonym/grade/lorry-first `RouteActions::prepareMilling()` with clear missing-field prompts;
    added Live Voice browser tests for mid-draft document refresh & updated claim guards (`44 / 44`).
- **Live Talk startup latency & strict Ready gate (`liveVoice.ts`, `AgentPanel.tsx`, `VoiceOrb.tsx`, `AppShell.tsx`, `LiveVoice.php`, `Agent.php`, `agent.json`, `routes.php`):**
  - **Parallel startup:** `VoiceSession::start()` now runs `POST /agent/live/session`, `audioWorklet.addModule()`, and
    `getUserMedia()` concurrently, opening the Gemini Live WebSocket the instant `/agent/live/session` returns so Google's
    `setupComplete` overlaps microphone/worklet initialization.
  - **Strict Ready gate ("only available when ready to respond"):** `maybeGoLive()` holds `phase = 'connecting'` until BOTH
    `audioReady` AND `setupDone` are true, blocking mic audio, hiding the call clock / interactive cards / `"Speak now"` text,
    showing `"Getting ready…"` / `"Preparing Kynetropo Agent…"` in the header orb, dock, and panel, and only flipping to
    `"Ready · Listening…"` (with a soft 90 ms ready chime on initial connect) once the agent can immediately hear and reply.
  - **Zero-round-trip call-start briefing & responsive office VAD:** `LiveVoice::start()` pre-loads `Briefing::read($cid)`
    (~87 ms), injects a compact masked `<call_start_briefing>` block into the Live setup instruction (so `"Hi"` / `"Vanakkam"`
    answers directly without an extra `read_data(briefing)` round-trip), and returns `briefing_card` (displayed only once
    `phase === 'live'`, unless a workflow card is open). Tuned `live_listening.office` in `agent.json` to
    `START_SENSITIVITY_HIGH`, `prefix_ms: 200`, `silence_ms: 750` (keeping `END_SENSITIVITY_LOW` for Tamil pauses).
  - **Faster free-tier chat:** `PUT /ai/preset` sets `agent_chat.effort = 'low'` for the `free` preset (and `'medium'` for
    `quality`) to cut hidden thinking-token latency on `Gemini 3.5 Flash-Lite`.
- **Mobile-first AI Agent UI (`/agent`) & Android Staging Web APK (`MobileAgent.tsx`, `mobile.ts`, `AgentPanel.tsx`, `App.tsx`, `Login.tsx`, `AppShell.tsx`, `index.css`, `manifest.webmanifest`, `AndroidManifest.xml`, `MainActivity.java`, `build.gradle`, `capacitor.config.ts`, `scripts/build-staging-apk.sh`):**
  - **Track 1 (`agy2`, `480d52a` + mobile polish):** built a dedicated, full-viewport (`100dvh`), voice-first `/agent` screen
    tailored for phone and APK testing — vertically centered **Tap to talk** `VoiceOrb` only (quick actions removed), clean
    header without **Full ERP** buttons (plus Back button for Files/Approvals/Skills/Jobs tabs, direct **Report** problem
    button in place of the wrench icon with mobile-friendly scrollable dialog + `Past reports` link, and compact header orb when
    returning to Live Talk from an active text chat), uncrowded bottom composer without redundant **Talk** button (`Attach doc`,
    `Take photo`, `Manual/Auto`, `Voice Note Mic`, `Send`), safe-area insets (`env(safe-area-inset-top/bottom)`), `16px` mobile
    inputs, calm Live Talk bottom bar with bottom-left **Attach doc** & 1-tap **Take photo** (`capture="environment"`), neutral
    non-red **End** button, and hidden below-orb initial pending-tasks table while running (AI still answers `"Hi"` verbally in
    ~0.6 s), plus upgraded incremental camera/doc picker in `DocumentUploadDialog.tsx`, mobile drawer with **Sign out** (for easy
    owner/QC/mill role switching), auto-routing `/` → `/agent` inside the native APK, and updated PWA shortcuts (`/agent` and
    `/agent?talk=1`).
  - **Track 2 (`agy3`, `39208b7` + Android status-bar/insets fix):** hardened `frontend/android` for Live Talk + Camera + GPS photos (`ACCESS_FINE_LOCATION`,
    `ACCESS_COARSE_LOCATION`, `usesCleartextTraffic="false"`, non-required hardware features, `FLAG_KEEP_SCREEN_ON`,
    `setMediaPlaybackRequiresUserGesture(false)`, `setGeolocationEnabled(true)`, `OnBackPressedCallback`, Capacitor 9
    `plugins.SystemBars` (`style: 'LIGHT'`, `hidden: false`, `insetsHandling: 'native'`) + `AppCompatDelegate.MODE_NIGHT_NO`
    + `SystemBarStyle.light` + `onResume` light-bar guard + `Theme.AppCompat.Light.NoActionBar` so Android top status bar icons
    stay crisp even when the phone is in Dark Mode), added optional
    Gradle staging flavor properties (`-PappIdSuffix=.staging -PappLabel="Amman Agent Test"` / `CAP_APP_ENV=staging` →
    `com.kynetropo.amman.staging` in **Live Web APK** mode with `server.url = https://dallmill-test.kynetropo.com/agent` so
    both frontend UI and backend staging deploys auto-update inside the app without reinstalling), and added
    `scripts/build-staging-apk.sh` (which builds the staging Live Web APK and restores clean default `frontend/dist` on exit).
  - **Adaptive ambient-noise gate (`liveVoice.ts`, `Agent.php`):** added a 160 ms pre-roll / 320 ms hangover adaptive noise gate
    in `VoiceSession::microphone()` (plus `AudioContext.resume()` after `getUserMedia` and in `maybeGoLive()`), sending clean
    zero-byte `SILENCE` during steady phone/AGC ambient hum so Google's VAD triggers in **~1.0 s** after speech ends instead of
    stalling **6–15 s** on room noise, and strengthened `<call_start_briefing>` guidance so Gemini never runs a redundant
    `read_data(briefing)` call on opening greetings.
  - **Interactive agent cards & field-specific input varieties (`PurchaseConversation.php`, `routes.php`, `workflows.json`, `Agent.php`, `QuestionInputs.tsx`, `Cards.tsx`):**
    added role-safe, zero-PII, zero-money `GET /agent/picker/{kind}` (`suppliers`, `brokers`, `commodities`, `open_pos`, `states`)
    and `PurchaseConversation::uiHints()` so every workflow question card renders a tailored interactive control — expandable
    searchable picker buttons (`List suppliers`, `List items`, `List brokers`, `List open POs`, `List states`, plus
    `+ Add new supplier` / `+ Add new broker` and secondary `List open POs` on empty lorry arrivals), quantity presets + unit pills,
    rate `₹` + `/ kg` `/ qtl` `/ ton`, 2-column segmented option cards with hints (`delivery_place`, `payment_terms`, `gst_status`,
    `opening_side`, `rate_unit`), ETA quick dates + calendar date/window picker, `Plan date` calendar picker, number presets
    (`credit_days`, `cd_percent`), `opening_balance` `₹` + `Cr`/`Dr`, `advance_terms` presets, and uppercase `vehicle_no` input —
    plus updated draft tool prompts so saying *"Create a purchase order"* (even without a supplier) immediately launches the
    interactive supplier picker card, and polished `WorkflowCard` (live draft summary pills, elevated header), `ConfirmCard`, and
    `BriefingCard` for mobile and desktop.
  - **In-agent AI Assistant Settings (`AgentSettingsTab.tsx` via `agy2`, `AgentPanel.tsx` via `agy3`):**
    added a top-level owner-only **AI settings** view directly inside Kynetropo Agent's drawer (`AgentNav`, with `←` Back to chat
    in both mobile `/agent` and desktop panel, and removed Full ERP `/settings/ai` & `/settings/wallet` escape links in standalone
    mobile mode) mirroring web ERP `/settings/ai`: **Noise area & listening mode** (`Quiet office`, `Noisy mill`, `Headset`,
    `Hold to talk`), searchable **Live Talk voice** picker (Google default + all 30 Gemini voices with style badges), **Reply
    language** (`Tanglish`, `Tamil`, `English`, `Same as the user`), **Live Talk design**, **Live voice** on/off + Gemini Live
    model picker, **Answer mode** (`Free` vs `Best quality`), **Reading documents with AI** (document privacy), and collapsible
    **AI keys & wallet** management (with inline 2-step key removal).
  - **Production Dual-Model Talker + Thinker (`GeminiLive.php`, `LiveVoice.php`, `Agent.php`, `GeminiProvider.php`, `agent.json`, `glossary.json`, `liveVoice.ts`, `VoiceOrb.tsx`, `agent.css`, `AgentPanel.tsx`):**
    graduated Option 3 (`live_design = 'talker'`) from trial to production architecture (and tuned from live staging call telemetry):
    - **Strict turn-locked `BLOCKING` sync (zero late fillers or overlapping audio):** keeps `ask_erp` strictly `'BLOCKING'`
      (preventing overlapping `ask_erp` turns and chopped speech) while `Agent::TALKER` explicitly forbids spoken filler
      phrases (`"Oru nimisham, paakkuren"`, `"One second, checking"`) and relies on the live **`Thinking · Checking ERP…`**
      orb & pill while `ask_erp` runs; `GeminiLive::setup()` and `liveVoice.ts` retain full `NON_BLOCKING` + `WHEN_IDLE` /
      `SILENT` capability for future models.
    - **Strict Reply-language translation & fast Flash-Lite Thinker:** `Agent::TALKER` and `LiveVoice::askErp()` (`reply_language`
      in every response) ensure English ERP workflow questions (`workflows.json`) are always spoken naturally in the configured
      Reply language (`tanglish`/`tamil`/`english`); `GeminiProvider` uses `thinkingLevel: 'minimal'` for low-effort voice
      Thinker calls on `flash-lite` to avoid ~5–7 s of hidden thinking tokens; added phonetic urad variants (`oraid`, `urid`,
      `urud`, `ulundhu`, `ulunthu`) to `glossary.json`.
    - **Multi-turn Live-call Thinker memory, grounding & voice output:** `LiveVoice::liveSessionMemory()` builds a masked,
      sanitized `<live_call_context>` from completed `ask_erp` calls + deduplicated `ai_live_events` without premature
      `ai_messages` writes; `Agent::thinkerMessage()` injects `[Voice Thinker output rule]` (1–3 crisp spoken sentences, no
      markdown), grounds `check_values` against both `user_words` and `args.request`, propagates `screen` / `open_screen` /
      `check_values`, and adds the `<call_start_briefing>` greeting fast-path to `Agent::TALKER`.
    - **Live Talk Thinking UI & speakerphone barge-in recovery:** added `'thinking'` mood (`Thinking · Checking ERP…`) on
      `VoiceOrb` + animated nebula pulse and `Talker + Thinker` status badge in `AgentPanel`, Talker-aware `resume_purchase`
      follow-up (`ask_erp`), raised speakerphone barge-in threshold (`0.05` min RMS / `4×` floor) to ignore residual Android
      speaker echo, added 700 ms auto-recovery when a local barge-in receives no Google `interrupted` / `inputTranscription`
      (preventing silent muted replies), and cleared `bargedIn` on `toolCall` / `toolResponse` / `turnComplete`.
    - **Deterministic localized spoken workflow questions & strict Thinker reply language (`agent.json`, `Meta.php`, `LiveVoice.php`, `Agent.php`, `liveVoice.ts`):**
      fixed Talker reading raw English workflow prompts verbatim after `ask_erp` by adding `spoken_questions` (Tanglish, Tamil, English) in `agent.json` and `Meta::spokenQuestion()` / `Meta::resolveVoiceLanguage()` (which also resolves `auto` from Tamil script or Tanglish speech). On-screen cards remain strictly English per the English UI rule, while `LiveVoice::askErp()`, `LiveVoice::tool()` (including screen card taps via `purchase_answer`), and `LiveVoice::confirmCall()` (`follow_up.say`) send native Tanglish/Tamil speech in `say`, `question`, and `erp_state.question.text`; `[Voice Thinker output rule]` now includes the concrete `STRICT Reply language` instruction for `read_data` / analytical Thinker answers too.
    - **Smart Voice Model Router (`live_design = 'hybrid'`, migration `051_voice_thinker_route.sql`, `Agent.php`, `LiveVoice.php`, `ModelRouter.php`, `GeminiProvider.php`, `PurchaseConversation.php`, `routes.php`, `AgentPanel.tsx`, `AgentSettingsTab.tsx`, `AiModels.tsx`):**
      eliminated 7–24 s Thinker latency on simple voice operations by adding **Smart router (fast + thinker)** (`hybrid` design) where Live Voice calls the 11 deterministic everyday tools (`draft_purchase_order`, `draft_vendor`, `draft_lorry_arrival`, `draft_purchase_revision`, `draft_arrival_quality`, `draft_purchase_plan`, `draft_attach_lorry_documents`, `find_lorry`, `find_records`, `open_screen`, `read_data`) directly in ~20 ms PHP and escalates ONLY complex reasoning, comparisons/math, and advanced ERP actions (`draft_erp_action`, `draft_purchase_payment`, `start_milling`, claims/rules) to `ask_erp` via a dedicated **`voice_thinker`** `ModelRouter` task (`max_tokens: 1024`, `effort: low`, 20 s timeout, configurable per preset and in AI Settings). Also added zero-LLM `PurchaseConversation::voiceFastStart()` for bare PO/vendor/arrival/revision starts, single-candidate fuzzy confirmation (`"Aama, avar thaan."`) in `LiveVoice::cardAnswer()`, and STT-tolerant commodity disambiguation (`"FAQ Normal-la read"` / `"50 kg FAQ Normal rate"` vs `"50kgs Faq Orid"` + spoken choices).
    - **Live Voice UX & Ergonomics Upgrade (`agy2` + `agy3`, `agent.json`, `Agent.php`, `LiveVoice.php`, `PurchaseConversation.php`, `AgentPanel.tsx`, `Cards.tsx`, `liveVoice.ts`, `agent.css`):**
      - **Crisp 1-sentence greeting & token savings:** greeting on `"Hi"` / `"Vanakkam"` asks in 1 crisp sentence whether to view pending tasks or start another task without dumping pending items aloud; `<call_start_briefing>` shrunk to `total_pending` count only and `recentHistory` capped to 4 turns / 600 chars.
      - **Removed live running transcript box & added Flight-Deck Live Stage:** removed the scrolling `Live captions` box below the orb; after the first turn or task starts (`liveEngaged`), the VoiceOrb docks into a sleek compact 44 px top bar and the main stage below displays the active `WorkflowCard`, `ConfirmCard`, or result card (with a Quick Intent Strip right after greeting when no card is open).
      - **Live Required/Optional Workflow Stepper & Elevated Cards:** `PurchaseConversation::prepare()` now sends `workflow_steps` (with `done` / `current` / `pending` / `skipped` + redacted private values) and `remaining_optional_count` on every `purchase_question` card; `WorkflowCard` displays a live `done / total required` progress bar, required & optional checklists, multi-input voice tip, and `Skip 2` / `Skip rest & review` buttons; `ConfirmCard` and output cards upgraded with crisp icon headers, gradient status strip, and aligned metric rows.
      - **Multi-input & cascading multi-step skip:** reinforced multi-field voice extraction and preservation across disambiguation turns; added `PurchaseConversation::skipCount()` and `remainingOptionalFields()` supporting repeated skip words (`skip skip`, `next next next`, `vendam vendam`) and counted phrases (`skip 2 steps`, `rendu step skip pannu`, `ரெண்டு ஸ்கிப்`) across `LiveVoice::turn()`, `purchase_answer` taps, and tool calls without ever skipping required fields.
    - **Action-First Live Voice & Double-Speak / STT Grounding Fix (`claude` Opus `xhigh` + `agy2` + `agy3`, `Agent.php`, `Meta.php`, `workflows.json`, `glossary.json`, `LiveVoice.php`, `PurchaseConversation.php`, `liveVoice.ts`):**
      fixed four real-call bugs from staging Chats `123` and `124`:
      - **Zero capability lectures / narration / long list readouts:** added strict action-first rules across `LIVE`, `HYBRID_ROUTING`, `TALKER`, and `SYSTEM`, stripped document-extraction prose from `draft_lorry_arrival` tool metadata and `LIVE`, and marked `Meta::capabilities()` internal-only so reports like `"30 tons of FAQ order vandhirukku"` call `draft_lorry_arrival` immediately instead of reciting ERP capabilities or reading 14 suppliers aloud.
      - **Localized `not_heard` / auto-skip & STT grounding:** localized `not_heard` and auto-skip refusal speech in `LiveVoice::tool()` and `LiveVoice::askErp()` (eliminating English `"I did not catch..."` leaks in Tanglish/Tamil), added phonetic Theni/urad aliases (`thenni`, `theeni`, `theny`, `tenni`, `uradh`, `urath`, `oridh`, `orath`), allowed Tamil/Tanglish filler words (`வந்து`/`vandhu`) in `statedArrivalDelivery()` (`"delivery வந்து Thenni."`), rejected ungrounded hallucinated grades (like `grade: "Nadu"` on `"FAQ normal oriented."`), preserved narrowed commodities across turns, and added `"order"` to item disambiguation stop words so `"FAQ order"` matches open FAQ POs cleanly.
      - **Eliminated blocking `handled_by_erp` English filler & double-speak:** in blocking Live Voice modes, `liveVoice.ts` now returns the real localized `say`/`text`/`erp_state` payload directly inside the `handled_by_erp` `toolResponse` and cancels that turn's duplicate queued `[ERP update]` (while preserving `non_blocking` `SILENT` flow, secondary `attach_call`/`next_call` updates, and in-flight `confirmation_in_progress`).
    - **Live Voice PO confirmation scroll-lock fix & Continue Live Talk resume controls (`AgentPanel.tsx`, `Cards.tsx`, `agent.css`):**
      - **Purchase order confirmation scroll-lock fix (`0aa7d91`):** stopped Live Voice auto-scroll from re-running on every audio `level` / `seconds` tick by keying scroll effects on card IDs / workflow keys (`prevLiveScrollRef`), and improved `.ai-scroll` touch scrolling (`-webkit-overflow-scrolling: touch`, `overscroll-behavior-y: contain`, `touch-action: pan-y`) and `dvh` sizing (`max-h-[56dvh]`).
      - **Continue Live Talk resume controls:** preserves `cid` eagerly in `done(id)` alongside `openConv(id)`, replaces the unlabelled header orb on standalone mobile (`/agent`) with a labelled **`Live`** pill button, adds a thumb-friendly **`Continue Live Talk`** button above the mobile composer (keeping the bottom icon row clean and leaving fresh empty chats untouched), and dynamically switches the desktop composer button to **`Continue Live`** when a session exists so Live Talk resumes the exact same conversation (`session.start(cid, approval)`).
    - **Tanglish/Tamil/English skip-all-optional & payment-plus-skip-all grounding (`PurchaseConversation.php`, `Audit_voice_scenarios.php`):**
      - Added `PurchaseConversation::hasExplicitSkipAll()` (called first by `isFinishOptional()` and `explicitSkips()`) to recognize English (`skip all`, `skip rest`, `other all fields skip`, `all other fields skip`), Tanglish (`Illa, mattha ella fields-um skip pannru.`, `Mattha ellam skip pannu`, `Mattha edhume theriyadhu`), and Tamil (`மத்த எல்லா பீல்டும் ஸ்கிப் பண்ணு`) skip-all phrases while strictly rejecting questions, negations (`don't skip`, `skip pannadha`, `ஸ்கிப் பண்ணாத`), and single-field/counted skips.
      - Updated `PurchaseConversation::explicitSkips()` / `prepare()` (`$hasProvided`) so explicit skip-all phrases jump straight to the confirmation card from optional questions OR alongside answered required fields (preserving any already-filled optional fields), and updated `PurchaseConversation::statedPayment()` to discard trailing skip/optional/unknown clauses (`"Credit. Other optional advance, cash cutting, mattha edhume theriyadhu."` -> `'credit'`) while keeping genuinely ambiguous `"Credit or advance"` unpicked.
    - **Unified System-Wide PO Resolver, Full PO Term Revisions & Conv 128/129 Reliability Guards (`claude` Opus 5.5 `xhigh`, `PurchaseOrderResolver.php`, `PurchaseConversation.php`, `PurchaseAssistant.php`, `PurchasePayment.php`, `Purchase.php`, `RouteActions.php`, `RecordFinder.php`, `DataSets.php`, `LiveVoice.php`, `Agent.php`, `Meta.php`, `NameMatch.php`, `workflows.json`, `agent.json`, `entities.json`, `liveVoice.ts`):**
      - **Single shared `PurchaseOrderResolver` + conversation-wide active PO memory:** unified PO lookup across `draft_purchase_revision`, `draft_lorry_arrival`, `draft_purchase_payment`, `RouteActions` (`draft_erp_action`), and `RecordFinder` (`find_records(kind=purchase_orders)`) supporting exact/fuzzy supplier names (`"Mac Impact"`, `"Mark Impex"`, `"Max Impex"` via `NameMatch` + `Ledgers::candidates`), commodity/grade (`"FAQ urad"`, `"FAQ order"`), combined queries (`"Mach Impex FAQ"`), and Ref numbers — listing clickable PO choices when multiple match, asking *"Use this purchase order…?"* confirmation on a single vendor/commodity match (`select_revision_order` / `select_arrival_order`), and remembering the created/selected PO across subsequent actions in the same conversation (overridable by naming another PO).
      - **Full PO term editing in `draft_purchase_revision`:** exposed all `Purchase::update()` terms (`payment_terms`, `credit_days`, `advance_terms`, `cd_percent`, `delivery_place`, `spot_location`, `eta`/`delivery_from`/`delivery_to`, `broker`, `note`, plus `qty`/`rate`) with clean cross-term transitions (e.g. `Credit → Advance` clears `credit_days`), negative/invalid value guards (preventing `-1` from poisoning drafts), and localized Tanglish/Tamil revision questions so the agent never falsely claims the ERP cannot revise PO terms or triggers premature `request_capability`.
      - **`DataSets` Ref-to-ID resolution & `LiveVoice::askErp()` anti-hallucination guard:** all PO datasets now resolve `ref_no` as well as internal DB `id` (eliminating false `"Deal not found"` on Ref `3796`); `LiveVoice::askErp()` deterministically overrides hallucinated *"approve/confirm on screen"* or *"changed/saved"* speech whenever no `confirm` card was actually created; `liveVoice.ts` distinguishes `order_selected` from `record_saved` so selecting a PO smoothly advances to the follow-up change confirmation card.
- **Verification:**
  - `python3 -B scripts/db_scenarios.py .`: **275 / 275** database scenarios passed (`0` files failed).
  - `cd frontend && npx tsc --noEmit -p tsconfig.app.json && npm run check:live && npm run build`: **60 / 60** Live Talk
    browser checks passed; TypeScript and Vite production build clean.
  - `meta_check.php` OK (20 tools, 71 readable datasets); `agent_eval.php --check` OK (58 cases); secret scan clean; staging
    Android APK (`builds/amman-agent-staging.apk`, gitignored) built and verified.
- **Deployed to staging (`dallmill-test.kynetropo.com`, 16 Dec 2026):** `da354c5` (migrations `044–049`), `c7ef8e9`
  (greeting/pending list), `43d7b11` (broker loop/skip reliability), `e4be337` (272k cap + `#9`/`#8`, migration `050`),
  `8f9607b` (arrival-document auto-extraction + claim guard), `e6a551c` (free-tier Gemini routing), `016b6ac` (first Live
  Voice E2E hardening), `d057b3b` (`agy2`/`agy3` Hydrogen XHigh hardening), `5f907b9` (startup latency & Ready gate),
  Mobile AI Agent UI + Staging Android APK release (`480d52a` + `39208b7`, `v1.0.2`), adaptive Live Talk noise gate (`3a79604`),
  interactive agent cards & input varieties (`40efc4a`), in-agent AI Assistant Settings (`4cb13ae`), full-duplex
  Dual-Model Talker + Thinker + Smart Router (`441c9bb`, `e8f8d8c`), Flight-Deck Live Stage (`84cf7ad`), Action-First
  Voice Grounding (`4062995`), PO Confirmation Scroll & Continue Live Talk (`35a998b`), Tanglish/Tamil Skip-All (`76365a1`),
  and Unified PO Resolver + Full PO Term Revisions (`4b9f9bd`). Production (`amman.kynetropo.com` @ `9ba9e08`) is untouched;
  production Android APK remains parked.

## BC. Replaying the owner's real calls (16 Dec 2026)

Conversations 127 to 129 were fixed in `4b9f9bd` with scripted tests only. Replaying the owner's own sentences against
the deployed code with the real model (rolled back) found what the scripts had missed:
- **"Approve" was not an approval word**, though the agent tells the user to say it. Added with its Tanglish and Tamil
  forms (`glossary.json` approval).
- **Naming a term without its value looped** on "What would you like to change?". `PurchaseConversation::changeTerm`
  reads the one term the latest line names and ignores the ones ruled out ("quantity illa, payment terms mattum",
  "same price"; word lists in `glossary.json` deal_terms). The revision then asks for that term, showing its present
  value and the other choices, and remembers it while the order is being picked. The change question offers the terms
  as buttons.
- **The reason was a dead end.** It is optional now: suggested answers, skip, and Yes or Approve opens the review. A
  reason nobody gave is stored as null and shown as "Not given".
- **No model for these turns.** The Live turn decider answers a revision's questions itself when the words are only
  that answer (`answersRevision`); chat does the same.
- **False claims in chat.** `Agent::correctedClaim` replaces a "saved" or "updated" said while the card it needs is
  still open, in chat and for the Thinker, as Live Talk already did for questions.
- **Busy models.** After one model fails, the next gets 15 seconds, not 35 (`ModelRouter::FALLBACK_TIMEOUT`).
- **The voice waits for the ERP (`liveVoice.ts` replyGate).** In call 127 "Confirm" saved the order within a second, but
  the voice model first announced "Confirmation result (pending)" and corrected itself 8 seconds later. With a card
  open, the model's own reply to a turn is now held until the turn decider answers (at most 1.5 s): dropped when the ERP
  handled the turn, so only the real result is spoken, and spoken as usual when it did not. 65 browser checks.
- **A second free model that answers (migration 052).** On the free key Gemini 3.5 Flash refused or timed out on every
  probe (and both real fallbacks of 15 Dec cost 35 s and failed), so one busy moment of 3.5 Flash-Lite became "The AI
  models are busy". Gemini 3.1 Flash-Lite is on the same key with its own quota: 25 of the 27 eval sentences it answered
  were right, about 1.5 s each. It now sits right after 3.5 Flash-Lite in every free chain and in the Free preset. No
  paid key. Gemini 2.5 is 404 on this key; 3.6 and 3.8 Flash time out.
- **Measuring inside one transaction:** `now()` stands still there, so a 60 s model rest never ends and later calls look
  "busy". Rolled-back replays must clear `ai_cooldowns` themselves.

