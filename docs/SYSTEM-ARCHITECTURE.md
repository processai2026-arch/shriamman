# Shri Amman Dhall Mill ERP + Kynetropo Agent: system architecture (as built, 10 Dec 2026)

This is the system as it runs today at https://amman.kynetropo.com (release `9ba9e08`). The original plan is in
`docs/ARCHITECTURE.md`; the full history, decisions and every step are in `context.md` at the project root.

## 1. Big picture

```mermaid
flowchart LR
  subgraph Users["People at the mill"]
    O[Owner] ; A[Accountant] ; M[Mill / Store] ; S[Sales]
  end
  subgraph Browser["Web app (React + Vite + Diamond UI)"]
    UI[Screens: Purchase, Inventory, Production, Sales, Accounts, Reports, Settings]
    AG[Kynetropo Agent panel: chat, files, voice notes, Talk = live voice]
  end
  subgraph VPS["Kynetropo VPS (Ubuntu, Apache, PHP 8.5-FPM, PostgreSQL 18)"]
    API[PHP API /api/* - backend/src/routes.php]
    DOM[Domain: Books, Loads, Purchase, Settlement, Claims, Stock, StockCounts, Sales, SalesOrders, Bank, Gst, TallyIO, Reports]
    AI[AI: Agent, ModelRouter, Documents OCR, Drafts, Masker, DocumentPrivacy, LiveVoice, Wallet]
    JOB[worker.php every 5 min: Automations, email + WhatsApp outbox]
    DB[(PostgreSQL 'amman': 21 migrations)]
    ST[(storage/: uploaded documents, audio)]
  end
  subgraph Outside["Outside services"]
    GEM[Google Gemini: chat, OCR, transcription]
    LIVE[Gemini Live WebSocket: gemini-4-live]
    GRQ[Groq / Anthropic / OpenAI-compatible: optional]
    RZP[Razorpay payment links]
    WA[Meta WhatsApp Cloud API]
    SMTP[Mill email account]
  end
  Users --> Browser
  UI --> API
  AG --> API
  AG <-- "audio + tool calls (ephemeral token)" --> LIVE
  API --> DOM --> DB
  API --> AI --> DB
  AI --> GEM & GRQ
  DOM --> ST
  JOB --> DB
  JOB --> SMTP & WA
  API <--> RZP
```

## 2. Stack

| Layer | What |
|---|---|
| Web | React 19 + Vite + TypeScript, Diamond Fencing UI kit (`frontend/src/components/shared`), lazy-loaded screens, vendor chunks (first load about 97 kB) |
| API | Plain PHP 8.x router (`backend/src/routes.php`, 176 routes), JWT access + refresh, role lists `OWNER`, `MONEY`, `PURCHASE_ROLES`, `SALES_ROLES`, `ORDER_ROLES`, `DISPATCH_ROLES`, `ACCOUNT_ROLES` |
| Data | PostgreSQL, migrations `database/migrations/001`–`021` run by `backend/scripts/migrate.php` |
| Jobs | `backend/scripts/worker.php` from cron every 5 minutes: automations, email outbox, WhatsApp outbox |
| Hosting | One site on the shared Kynetropo VPS: own Linux user `site_amman`, own PHP-FPM pool, code outside the web root |

## 3. Roles

| Role | Sees and does |
|---|---|
| owner | Everything; approves lorries, settlements, stock counts, claims; AI settings, wallet, privacy |
| manager | Purchase, stock, milling, sales order confirm, money |
| accountant | Vouchers, bank, GST, TDS, settlements (prepare), payments, invoices |
| mill / store | Lorries and documents, milling, stock, dispatch; **never sees rates or amounts** |
| sales | Sales orders, customers (credit flags only), visits |
| super_admin | Kynetropo support: manual wallet top-up, Razorpay keys |

## 4. Business flow (purchase to payment)

```mermaid
flowchart TD
  D[Deal / purchase order: Ref no, qty, rate, terms, 12-point checklist] --> L[Lorry arrives: bill, weighbridge slips, LR, RC, 194C, GPS photo]
  L --> OCR[AI reads documents, matches lorry to deal by plate, supplier, item, rate, available kg]
  OCR --> CK[8 cross-checks: proforma bags and kg, Theni weight, GPS plate time distance, bill rate, 194C, OCR confidence]
  CK -->|all match + Auto mode + checklist confirmed| P[Post: Purchase voucher, stock in by lorry lot, TDS 194Q, freight once]
  CK -->|any mismatch| NY[Needs you: Yes recover, No let go, Alter amount, Defer to a date]
  NY --> AP[Owner approves with a reason] --> P
  NY -->|Yes / Alter on a posted lorry| DN[Debit Note]
  P --> ST[Settlement chart per deal: cash discount, shortage, quality; owner approves]
  ST --> PAY[Final payment linked to the deal; bank line matched]
  P --> MILL[Milling by lorry lots: lot cost, Material Report yield] --> OUT[Dal, split, dust, kurunai, husk; batch cost]
  OUT --> SO[Sales order] --> DSP[Store dispatch, bags checked] --> INV[GST invoice from dispatch] --> REC[Receipts, dues, follow-ups]
```

A posted lorry is cancelled only as a whole (purchase, TDS, freight, stock, Debit Notes together).

## 5. Accounts (Tally terms)

- Vouchers: Purchase, Sales, Payment, Receipt, Contra, Journal, Debit Note, Credit Note, Stock Journal, Processing,
  Physical Stock, Delivery Note. `Books::post` writes entries (Dr/Cr with bill references) and stock moves in one
  transaction; stock can never go negative (trigger), raw lots can never be over-issued.
- GST (GSTR-1, GSTR-3B), TDS 194Q and 194C, bill-wise dues.
- Tally exchange: XML export with stable GUIDs (`amman-voucher-<id>`), changes since last export including
  cancellations, Excel import of masters, opening bills and opening stock.

## 6. Kynetropo Agent (AI)

| Part | How it works |
|---|---|
| Model routing | `ai_routes` maps each task (`agent_chat`, `ocr_document`, `voice_transcribe`, `extract_entities`, `bank_categorise`, `compact`, `digest`, `voice_live`) to an ordered list of models. `ModelRouter` tries them in order, retries Google once on 500–504, rests a model after 429 or timeouts, and falls back to built-in test replies; when a real model was tried and failed, the built-in model says so on every reply and only reads (it never starts a draft). No model names are hard-coded. Free mode uses the free Gemini key; Best quality runs every task on Gemini 3.8 Flash with the paid Google key (`gemini_paid`), Claude next when connected. Live Talk keeps its own route (Gemini 4 Live on the free key). A Google Cloud key ("AQ.") is sent to Vertex AI, an AI Studio key to the Gemini API. |
| Providers | Gemini (free and paid), Groq, Anthropic, OpenAI-compatible, scripted. Keys encrypted, set in Settings → AI assistant. |
| Tools and metadata | Generated from `backend/src/Ai/Metadata/*.json` (`docs/AGENT-METADATA.md`): 18 tools with typed, described fields; `read_data` reads every catalogued screen through its own route as the user; one word list for English, Tamil and Tanglish. Every change is a confirmation card (`ai_confirm_tokens`); nothing is saved without a tap or the spoken approval. |
| ERP state | `AgentState`: the open draft, question, approval, follow-up, last saved record (lapses after 10 minutes, marked as earlier work while another card is open) and step rules, sent with every chat turn and Live tool reply. The model may only claim what it shows. |
| Privacy | `Masker` swaps GSTIN, phone, bank and ID numbers for codes before the AI sees them. `DocumentPrivacy`: Paid AI only / Any connected AI / Off for reading documents; bank pages need the owner's approval in paid mode. |
| Documents | Upload, share, camera, email: photos and PDFs up to 15 MB, audio up to 100 MB. OCR splits PDFs into pages, classifies each, extracts fields; calls and register photos become draft deals. |
| Live voice | Talk button: server mints a one-use Gemini ephemeral token locked to the model (`gemini-4-live` suggested), audio, transcription, instruction, tools (declared blocking), the owner's listening profile (`realtimeInputConfig`: quiet office, noisy mill, headset or hold to talk), context compression and session resumption; browser streams PCM over one WebSocket, holds the mic back while the agent's voice plays (speaking over it barges in), ends the user's turn on Google's signal and sends it to the server's turn decider (the one place a spoken answer to a card is decided), queues ERP news until a pause and sends it as conversation content; tool calls go back to our API one at a time. Every event is logged in `ai_live_events`; a "saved" said without a save is flagged on screen and in the saved chat. A trial setting runs Live as talker and thinker (`ask_erp` to the chat agent). Off by default; calls up to 60 minutes, resumed after a dropped connection or Google's goAway. Details in AGENT-METADATA.md. |
| Wallet | Prepaid in rupees; every paid call is charged; low alert at ₹200; top-up manual (Kynetropo) or Razorpay payment link (signed callback and webhook, credited once). |
| Languages | Replies in the user's language and script: Tamil, English, Tanglish. |

## 7. Automations (worker, every 5 minutes)

Deal watch (quiet deals), morning checklist, evening report, claim follow-ups, month-end wrong-side ledgers,
customer follow-ups, monthly buying and selling review, wallet low. Alerts go to the bell, email (Settings → Email)
and WhatsApp (Settings → WhatsApp) for the kinds ticked there.

## 8. Security

- JWT with refresh, login lockout after failures, passwords hashed, roles checked on every route.
- Secrets only in the server's `app/.env` and encrypted settings rows; never in git.
- Apache: HSTS, CSP (`connect-src 'self' wss://generativelanguage.googleapis.com`), no directory listing, uploads
  outside the web root, 110 MB request limit.
- Audit log for every change; read-only database role for AI queries.
- `client-docs/` (real Aadhaar, PAN, bank numbers) is never committed or used in seeds.

## 9. Deploy and backup

- `bash deploy/deploy.sh` from the project root: builds, packs committed code, uploads, backs up the live copy,
  swaps, runs migrations, health check, rolls back on failure.
- Nightly database and storage backup at 21:20 (14 kept); manual dumps before risky deploys in `backups/`.
- `deploy/restore.sh` with `--dry-run` and `--force`; handover steps in `docs/HANDOVER.md`.

## 10. Where to look

| Need | File |
|---|---|
| Everything that happened, decisions, pending work | `context.md` |
| This architecture | `docs/SYSTEM-ARCHITECTURE.md` |
| Original plan and client requirements | `docs/ARCHITECTURE.md`, `_notes/*.txt` (local only) |
| Fix briefs A–J and worker rules | `docs/tasks/` |
| Handover and restore | `docs/HANDOVER.md`, `deploy/restore.sh` |
| Tests (run on a database copy) | `backend/tests/<X>_scenarios.php` |
