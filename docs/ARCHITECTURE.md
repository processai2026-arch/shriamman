# Shri Amman Dhall Mill ERP + AI Secretary — Architecture, Tech Stack, Build Plan

Status: planning, agreed with the owner on 2026-12-06. Source material: BRD, transcript (5 audios),
quotation (₹65,000, 3 Dec 2026), service agreement (4 Dec 2026), videos s1/s2/s3 (frames in `_notes/frames`).

## 1. Decisions (owner-chosen)

| # | Topic | Decision |
|---|---|---|
| 1 | Backend | PHP 8.3, plain API (Diamond Fencing pattern), reuse Eco Sudar AI agent engine |
| 2 | Database | PostgreSQL 16 (constraints enforce stock ≥ 0, freight lock, exact money) |
| 3 | AI models | Fully pluggable: provider adapters + task→model routing table in DB, editable in admin |
| 4 | AI billing | Prepaid wallet (pay as you go) |
| 5 | Top-up | Manual by Kynetropo now + Razorpay in-app (same wallet ledger) |
| 6 | Mobile | Same React app as Android APK (Capacitor) — owner app with full AI, staff by role |
| 7 | Test server | Existing Kynetropo VPS, subdomain (e.g. amman.kynetropo.com); client's own server from month 4 |
| 8 | Tally | No live link. Tally terms everywhere; Tally XML + Excel import/export engine |
| 9 | CCTV | Not built. Inward/dispatch keep `bag_count_source` field as a hook for a later add-on |
| 10 | Messaging | In-app push + email first; WhatsApp later as the separately quoted add-on |
| 11 | Approval mode | Auto-post when every check passes; any mismatch, payment or deduction waits for owner. Switchable to Manual |
| 12 | Language | English screens with Tally terms; agent understands/replies Tamil, Tanglish, English (voice + text) |
| 13 | Test AI keys | Free keys only during build/test (Gemini free tier, Groq); paid models switched on at production via routing table |

## 2. System shape

```
┌──────────────────────── React 18 + Vite + TS + Tailwind + shadcn (Diamond Fencing UI kit) ────────────────────────┐
│  ERP workspace (left)                                    │  AI Secretary panel (right, dockable / full-screen)     │
│  sidebar · tabs · Tally F-keys · record pages · PDFs      │  chats list · files · jobs · approvals · quick chips    │
│                                                           │  result cards: checklist, cross-check, deduction chart │
└───────────────────────────────┬────────────────────────────┴───────────────────────────┬────────────────────────────┘
        Web (office PCs, tablet)│            Android APK via Capacitor (owner + staff)     │ SSE stream for agent replies
                                ▼                                                          ▼
┌──────────────────────────────────────── PHP 8.3 API (nginx + PHP-FPM) ──────────────────────────────────────────────┐
│ Router · Auth/JWT · Roles (RBAC) · Migrate · Codes · Patch · Audit log · Undo/Redo                                   │
│ Domain services (deterministic, no AI):                                                                              │
│   Purchase (PO, Ref ID, multi-lorry) · Inward docs · Rules & tolerances · Deduction gate · Debit/Credit notes        │
│   Inventory (raw/WIP/finished, godown, bag size) · Milling & 4-output yield · Repacking (Stock Journal)              │
│   Sales & GST invoice · Accounts (vouchers, ledgers, TDS 194Q) · Expenses · Bank statement match · Reports           │
│ AI layer (Eco Sudar engine, rewired):                                                                                │
│   Agent controller → function calling → propose → single-use confirm token → app API as the user → read-back → audit│
│   Masking gateway · Model router · Context manager (cache + compaction) · Wallet meter · Retriever (BM25, no vectors)│
└───────────────┬───────────────────────────────┬─────────────────────────────────┬─────────────────────────────────┘
                ▼                               ▼                                 ▼
   PostgreSQL 16 (app login +          Jobs worker (PHP CLI, systemd)      File store (docs/photos, private,
   read-only AI login, RLS)            OCR queue · 24 h PO watch ·          outside web root) + nightly backup
                                       07:00 digest · evening report ·      (pg_dump + files → separate server)
                                       automations · wallet alerts
```

Rule from Eco Sudar kept as law: **the model never writes to the DB and never calls the API itself.** It proposes;
PHP validates, and the owner (or auto-mode, only when every check passes) confirms.

## 3. Tech stack

| Layer | Choice | Reused from |
|---|---|---|
| Front end | React 18, TypeScript, Vite, Tailwind 3, shadcn/Radix, react-hook-form + zod, sonner, cmdk, date-fns | Diamond Fencing `frontend/` |
| UI parts | RecordListPage / RecordDetailPage / RecordFormPage, NativeSelect, ComboboxWithAdd, chips, enterprise skin | Diamond Fencing |
| Loader | `components/ui/loader.tsx` (Diamond loader) for ERP; new **agent activity loaders** (see §6) | Diamond + new |
| Keyboard | KeyboardProvider, remapped to **Tally keys** (F9 Purchase, F8 Sales, F5 Payment, F6 Receipt, F7 Journal, F4 Contra, Alt+F5 Debit Note, Alt+F6 Credit Note, Alt+F7 Stock Journal) | Diamond, keys changed |
| PDF | jsPDF + autotable (invoice, debit note, settlement sheet, reports) | Diamond `lib/pdf` |
| Excel | SheetJS (xlsx) | Diamond |
| Mobile | Capacitor 6: camera, voice recorder, share-target (WhatsApp → app), push (FCM), biometric lock, geolocation, offline queue | new |
| API | PHP 8.3 plain (Router, controllers, helpers), Composer for: anthropic-ai/sdk (PHP), guzzle (Gemini/Groq REST), phpmailer, dompdf (server PDFs for email) | Diamond + Eco Sudar |
| DB | PostgreSQL 16, `NUMERIC(14,2)` money, `NUMERIC(14,3)` kg, CHECK + partial unique indexes, RLS, materialized views | new (helpers ported) |
| Jobs | PHP CLI worker under systemd + cron; queue table with `FOR UPDATE SKIP LOCKED` | new |
| Realtime | SSE for agent streaming + notification bell | new |
| Server | Ubuntu VPS, nginx, PHP-FPM, PostgreSQL, Let's Encrypt, ufw, fail2ban | Kynetropo VPS |

## 4. AI architecture

### 4.1 Pluggable model routing
- `ai_providers` — anthropic, gemini, groq, openai_compatible (Kimi or any later model). Keys stored encrypted, set in the app.
- `ai_models` — provider, model id, capabilities (vision, audio, tools, cache, max context), price per 1M input / output /
  cache-write / cache-read, status.
- `ai_routes` — task → primary model + fallback chain + max tokens + effort. Editable by super-admin, no code change.

| Task key | What | Starting model (production) | Test (free) |
|---|---|---|---|
| `ocr_document` | Proforma, tax invoice, weighbridge slips, LR, declaration, RC, GPS photo, bank PDF | Claude Haiku 5.5 (vision) | Gemini Flash free |
| `voice_transcribe` | Tamil/English voice notes, call recordings | Gemini (audio) | Gemini free |
| `extract_entities` | Voice/text → draft PO / SO / payment | routed (owner picks) | Gemini / Groq free |
| `agent_chat` | Questions, plans, actions | routed (owner picks) | Gemini / Groq free |
| `digest` | 07:00 checklist, evening report text | cheap model | Groq free |
| `bank_categorise` | Statement line → ledger | cheap model | Groq free |

Router behaviour (from Eco Sudar `AiModel`/`AiQuota`): per-model call counting, 429 cooldown, race-retry on another key
after 5 s, skip a failing model, fall to next in chain. Every call logged in `ai_model_calls`.

### 4.2 Context, caching (KV cache) and compaction
- **Stable prefix first, cached:** tool declarations (sorted, deterministic) → system prompt (business rules, Tally terms,
  checklist rules) → mill master summary. No timestamps or per-request ids in the prefix. Anthropic: `cache_control`
  breakpoints; Gemini: context cache; others: provider-side automatic caching where offered.
- **Volatile last:** today's date, user role, current screen, the message.
- **Retrieval, not dumping:** BM25 over our own metadata (datasets, virtual tables, actions) picks only what this message
  needs (Eco Sudar `AiRetriever`).
- **Context window manager:** each conversation tracks tokens used vs the routed model's window. At ~70 % it
  **compacts**: older turns summarised into a pinned "conversation memory" block (open deal refs, decisions, pending
  approvals kept verbatim); tool results older than N turns cleared. Owner sees a "Compact" button and a usage ring
  in the chat header (like Claude desktop). Provider-native compaction is used when the routed model supports it.
- **Deal memory:** each Purchase Ref (e.g. REF 3777) keeps a structured memory row (terms, checklist, loads, open
  disputes) so the agent never needs the whole chat to remember a deal.

### 4.3 Data masking gateway
Before any text/image leaves the server: party names → `PARTY_07`, GSTIN → `GSTIN_07`, phone → `PHONE_03`,
bank a/c → `BANK_02`, PAN → `PAN_01`. Map kept per conversation in our DB; real names restored only in the reply shown
to the user. Documents for OCR: sent as images (needed to read them) to a business API that does not train on data —
stated in the agreement; the extracted fields are masked before any later reasoning call.

### 4.4 Agent tools (function calling)
`read_data` (fixed datasets) · `query_data` (one SELECT over virtual tables, read-only login, 5 s limit) · `find_actions` ·
`ask` · `offer_choices` · `propose_plan` · `draft_message` · one typed function per allowed action (create PO, attach
docs to load, accept/claim rate, apply deductions, post voucher, start milling, record yield, repack, invoice,
match bank line…). Writes → confirm card → token → API → read-back → audit. Numbers guard: every ₹ in a reply must
come from rows read.

### 4.5 Document pipeline (the video's core flow)
```
upload / share-to-app / email-in → doc row (status queued) → worker: classify type → OCR (ocr_document route)
→ fields + confidence → link to lorry (vehicle no.) and Purchase Ref → cross-check rules (PHP, not AI):
   vehicle no. on all docs · declaration covers lorry (TDS on freight) · commodity · bill vs proforma (bags, kg)
   · travel time · GPS photo plate/time/place · origin vs Theni weight → shortage ₹ · bill rate vs PO rate
→ all pass + auto-mode → post silently   |   any fail → card in agent panel: Deduct / Ignore / Ask staff / Claim
```

### 4.6 Wallet
- `wallet_accounts`, `wallet_ledger` (top-up, ai_charge, refund, adjustment; running balance; never edited, only
  appended), `ai_price_book` (our price per model = provider cost × margin), `wallet_topups` (manual: receipt no. +
  entered by; Razorpay: order id, payment id, webhook verified).
- Each AI call: estimate before → reserve → actual usage (input, output, cache read/write tokens) → charge → release.
- Low balance alert (push + email) at owner-set threshold; at zero, AI calls stop but ERP and approvals keep working.
- Owner screen: balance, usage by day / task / user / model, cache savings shown.

### 4.7 Automations and jobs (approval list, never auto-send money)
24 h inactive open PO · 07:00 morning checklist · evening daily report (push + email) · overdue customer dues ·
regular buyer not called (every N days) · low stock / negative-stock attempt · TDS 194Q threshold crossed (₹50 L per
PAN per FY) · unlinked bank entries · abnormal yield (outside 2–3 %) · price-buying advice (30/60/90-day average).

### 4.8 Real document set (client samples, 2026-12-06)

Source: `client-docs/2026-12-06/` (bill no1416.pdf 12 pages, bill no1441.pdf 14 pages, mach.pdf) + 19 phone photos.
**These contain Aadhaar, PAN and bank account numbers of lorry owners — never commit, never use as seed data
unmasked; `client-docs/` is git-ignored.**

One lorry bundle, in the order the office files it:

| # | Document | Example | Fields we read | Notes |
|---|---|---|---|---|
| 1 | Bill of Supply (final bill) | Mach Impex MI/1416/2026-27, MI/1441, MI/1502 | bill no, date, lorry no, HSN 07133110, bags, kg, rate ₹/kg, amount, seller GSTIN/PAN, bank | Nil GST (Bill of Supply). Billed on **origin net kg** |
| 2 | Proforma invoice | 1522, 1452, 1632, 1633 | proforma no, date, lorry in "Marks" column, bags, **quintals**, rate **₹/Qtl**, amount | Staff write actual kg + recomputed ₹ by hand on it (e.g. 250 Qtl → 24,970 kg) |
| 3 | Origin weighbridge | Perfect Balaji (Chennai, rotated slips, load + empty), Hari & Co weighment slip | serial, vehicle, date/time, gross, tare, net, bags | Two slips per lorry (load, empty) on some bridges |
| 4 | Lorry receipt / consignment note | Victory Transport G.C. 2543/2600, Sakthi Transport LR 425 | LR no, date, lorry, from/to, consignor, weight, freight ₹ (44,500 / 57,000), advance | Mostly handwritten |
| 5 | Theni weighbridge | Fores Bridges (green slip; sometimes a photo of 3 copies) | date/time, vehicle, gross, tare, net | Destination weight for shortage |
| 6 | 194C(6) declaration | stamp paper, notarised, FY 2026-27 | transporter name, PAN, FY, **list of vehicles** | One per transporter per year, covers several lorries → no TDS on freight if lorry is listed |
| 7 | RC book | TN60AA1650, TN30BS3659 | regn no, owner name | Owner must match the declarant |
| 8 | GPS photos | GPS Map Camera stamp | plate, place, lat/long, date/time | Plate/time/place checked against the load |
| 9 | Mill vouchers | Shri Amman Dhall Mill VOUCHER | payee, lorry, purpose (unloading labour e.g. 25×30 bags ₹750, driver ₹1,750), amount | Expense tied to the lorry |
| 10 | Lorry owner bank page | passbook/CIF page | holder, a/c no, IFSC | Used to pay freight. **Contains Aadhaar — redact on upload** |
| 11 | Material Report (quality) | mill's own form | date, bill no & date, party, from, lorry, origin wt, Theni wt, excess/shortage, 1 kg sample 6-mesh g, 4/5-mesh g, moisture %, quality notes (Tamil), black gram flour, **approx outturn %** | New screen: Quality check. Outturn sets the expected yield for that lot |
| 12 | Purchase Report register | handwritten daily book | date, delivery time, payment time, party, commodity, rate, qty (tons/boxes/bags), broker; struck rows = cancelled | Becomes the Purchase Orders list; importable from photos |
| 13 | Settlement sheet (letter pad) | Ref T311 Mach Impex, Sidesh/Devraj Dulraj | rate × kg, TDS, RTGS payments, load table, LF, balance; CD 3 %, quality claim | Agent rebuilds it automatically (video) |
| 14 | Our Tally purchase voucher | Invoice 472, supplier inv 1449, 499 bags 24,950 kg @ 91.35, round-off | | Shows how they book: item "50kgs Faq Orid", Bag + kg alt unit |

Design consequences:
- **Rate units:** ₹/kg, ₹/Qtl, ₹/MT all stored as ₹/kg (NUMERIC) with the original unit kept; bills compare after conversion.
- **Bill basis:** purchase bill value = origin net kg × rate; shortage = origin net − Theni net (valued at bill rate).
- **Items carry bags and kg** (Tally alternate unit): "50kgs Faq Orid" = Bag with kg conversion.
- **Transporters master** with yearly 194C declarations (PAN, FY, vehicle list, file) and bank details (masked).
- **Material Report** per lorry → `quality_checks`; its outturn % is the lot's expected yield; quality notes feed disputes.
- **Image handling:** auto-rotate, multi-slip split (one photo of 3 weighbridge copies), a page classifier for PDF bundles
  (12–14 pages, one doc type per page), Tamil handwriting allowed in notes fields.
- **OCR eval set:** bundles 1416, 1441, 1502/1633 become the first test cases (expected values typed once, masked copies).

### 4.9 What their Tally shows (meeting screenshots, 30 Nov 2026)

- **Voucher types in use** (keep these names): CASH RECEIPT, CASH SALES, Contra, Credit Note, CREDIT SALES, CST
  PURCHASES, Debit Note, EXPORT SALES, GST PURCHASE, GST SALES, IMPORT PURCHASES, Journal, LOCAL PURCHASES,
  Memorandum, OTHER STATE PURCHASE - EXEMPTED, Payment, Purchase, PURCHASE EXPENSES, Receipt, Reversing Journal,
  SALE PATTIAL, Sales. Inventory: DC, Physical Stock, **Processing (Alt+F7)**, Receipt Note, Rejections In/Out,
  Stock Journal. → voucher types are data (a table with base type + shortcut), not a fixed list.
- **Ledger names are "Place - Party"** ("BIJAINAGAR - DEVRAJ DULRAJ", "Chennai - Mach Impex", "THENI - ICICI Loan A/c").
  Import keeps the full name and also splits place and party.
- **Bill-wise payments:** Payment 3620, Theni ICICI → Devraj Dulraj ₹1,52,500 "Agst Ref 1160". Bill references are a
  first-class table.
- **Stock items carry the bag size in the name** ("30kgs Orid Dhall (Split)", "50kgs Orid Dust", "50Kgs Orid (Rain
  Damaged)"), unit Bag with kg as alternate unit; also loose items (Orid, Orid Dhall, Orid Dhall Split). Our model:
  item = commodity + grade + pack size; Tally name kept for import/export.
- **Problems we fix:** negative stock (30kgs Orid Dhall Split −4 bags, 20kgs Dhaniya −₹39,902); a long Negative Ledger
  list (party balances on the wrong side, loan and GST ledgers); by-products valued at almost nothing (Orid Dhall
  Split ₹2.37/bag); 70+ stock items, most empty, in one flat list. The ERP blocks negatives at the database,
  values by-products from the milling cost, and shows only items with movement by default.

## 5. Data model outline (PostgreSQL)

Masters (Tally terms): `ledgers` (group: Sundry Creditors/Debtors, Bank, Cash, Expenses, Duties & Taxes…; GSTIN, PAN,
state, credit days, brokers flagged), `stock_groups`, `stock_items` (commodity, grade, brand, bag size, HSN, GST %),
`godowns`, `units`, `vehicles`.
Purchase: `purchase_orders` (Ref ID, terms: delivery place Theni / Spot-Chennai, payment, CD %, broker, window; all
editable until locked), `po_revisions`, `po_checklists` (12 points), `loads` (lorry, Ref, origin/Theni weights),
`documents` + `document_fields`, `cross_checks`, `exceptions` (Yes / No / Alter + reason).
Accounts: `vouchers` (type: Purchase, Sales, Payment, Receipt, Journal, Contra, Debit Note, Credit Note, Stock Journal)
+ `voucher_lines` (ledger, Dr/Cr, bill-wise ref), `bill_refs`, `tds_entries`, `deduction_charts`, `ledger_reopenings`.
Freight lock: `UNIQUE (vehicle_no, purchase_ref_id) WHERE status <> 'cancelled'` on freight vouchers.
Stock: `stock_ledger` (item, godown, state raw/WIP/finished, qty, bags) with balance table `CHECK (qty >= 0)`.
Milling: `milling_batches` (input, start, expected 48–72 h), `milling_outputs` (dal, split, husk/pattai, kurunai, dust,
loss), `yield_standards` (owner-editable), `repack_journals`.
Sales: `sales_orders`, `sales_invoices`, `dispatches` (`bag_count_source`: manual | cctv), `customer_visits` (GPS).
Bank: `bank_statements`, `bank_lines`, `bank_matches`.
System: `users`, `roles`, `audit_log`, `undo_stack`, `rules` (tolerances), `notifications`, `jobs`, AI tables (§4).

## 6. UI plan

- **Main design = Diamond Fencing enterprise skin** and components; screen layouts follow the videos: ERP left,
  "Kynetropo Agent · Personal Secretary" right with "Online" and "Approval on/Manual" chips.
- **Agent panel like Hostinger's:** collapsible chat list (search, New chat, Files, Jobs, Approvals), expand to
  full-screen, quick-action chips under each reply ("Lorry arrived", "Open deals", "Pay a vendor"), "Pick several"
  multi-chip, "Worked through N steps" collapsible step log, mic + attach + send, thumbs up/down, copy, read aloud.
- **Agent loaders (small animations, by activity, like Claude desktop):** thinking (orbiting dots), reading documents
  (page-flip / scan line over a doc icon), checking (tick sweep), calculating (counting digits), listening/transcribing
  (voice wave), writing (typing caret), waiting for approval (soft pulse ring). One loader on screen at a time; ERP
  pages keep the Diamond loader.
- Context ring + "Compact" button and wallet balance chip in the agent header.
- ERP sidebar: Dashboard · Purchase (Orders, Lorries & documents, Rate checks, Deductions) · Accounts (Vouchers,
  Payments, Ledger clearance, Bank, TDS) · Stock & milling (Stock, Processing, Yield, Repacking) · Sales (Orders,
  Invoices, Customers, Follow-ups) · Reports (Daily P&L, Unit cost, Prices, Exceptions) · Settings (Users & devices,
  Security, Roles, AI privacy, AI models & routing, Wallet, Import/Export).

## 7. Security

TLS, HSTS + CSP; JWT with short expiry + refresh; RBAC per route and per AI tool; PostgreSQL RLS for the AI read-only
login; audit log of every change (who, what, before/after); undo/redo on approvals; daily encrypted backup to a
separate server; secrets in server env/app settings, never in git; PII masking before AI; production root credentials
handed to the owner at go-live (agreement + BRD).

## 8. Build plan (3–5 weeks, then 3-month test)

| Week | Deliver |
|---|---|
| 0 (now) | Repo scaffold from Diamond Fencing (strip modules), PostgreSQL schema v1, port helpers, VPS subdomain, CI build |
| 1 | Masters + Tally import (Excel/XML) · Purchase Orders with Ref ID · voice → draft PO · 12-point checklist · agent panel shell + loaders |
| 2 | Documents upload / share-to-app · OCR worker · cross-checks · shortage & rate check cards · deduction chart · debit note PDF + email · freight lock · TDS 194Q |
| 3 | Payments/Receipts/Journal/Contra · ledger clearance · bank statement match · inventory (raw/WIP/finished, godowns) · negative-stock block |
| 4 | Milling + 4-output yield · repacking (Stock Journal) · sales order + GST invoice · dues & follow-ups · expenses → unit cost |
| 5 | Reports (10) + Excel/PDF/Tally XML export · morning checklist / evening report · wallet + top-ups · model routing admin · APK build · hardening |
| Test (3 months) | Real data on test server, fixes, training; month 4 move to client's own server |

## 9. Open inputs needed from the client
Purchase checklist (final 10–12 points), tolerance values, item / grade / brand / bag-size list, godowns, standard
yields, invoice format + GSTIN + HSN, Tally export of masters and opening balances, user list + roles, email for
sending debit notes, 2–3 suppliers' sample document sets for OCR testing.
