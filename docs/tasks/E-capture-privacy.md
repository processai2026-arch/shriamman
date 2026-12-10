# Brief E: full call recordings and register photos to draft deals, document privacy

Migration number: **017**. Test script: `backend/tests/E_scenarios.php`.
Runs after briefs A, B, C are merged (deal checklist confirmation and matching changed in A). Read the current code first.
Main files: `backend/src/Ai/Documents.php` (upload, transcribe, read), `backend/src/Ai/Providers/*` (Gemini),
`backend/src/Ai/Drafts.php`, `backend/src/Ai/ModelRouter.php`, `backend/src/routes.php` (documents, deals),
`frontend/src/components/agent/AgentPanel.tsx` (recorder), `frontend/src/pages/purchase/Deals.tsx`, `DealForm.tsx`,
`pages/settings/AiSettings.tsx` (privacy setting), `deploy/server-setup.sh` (PHP upload limits).

## E1. Full phone recordings become an editable deal (point 1)
The client's call recordings are 23–41 MB; uploads stop at 15 MB and the browser recorder stops at 5 minutes.
- Audio uploads up to 100 MB (images and PDFs stay at 15 MB). Make sure PHP accepts it: `upload_max_filesize` /
  `post_max_size` in the site's PHP-FPM pool (`deploy/server-setup.sh`, applied on re-run) and any Apache body limit;
  say in the report what must be re-run on the server.
- Audio over the provider's inline limit (Gemini about 20 MB of request) goes through the provider's file upload API
  (Gemini Files API: upload, wait until ACTIVE, reference by `file_uri`, delete after use). Implement it in the Gemini
  provider behind the `audio` capability; other providers keep inline. If the routed model cannot take long audio,
  say so plainly to the user.
- Browser recorder: allow up to 60 minutes, warn at 55.
- New flow "New deal from a call": Deals page button → upload or record → transcript shown → `Drafts::purchase` on
  the transcript → an **editable table** with supplier, broker, item/grade, quantity, unit, rate, rate unit, delivery
  (Theni/spot, place), delivery window, payment terms, cash discount, each with the words it came from; unknown
  values blank and highlighted → "Save as draft deal" (status `draft`) or "Save and open". Nothing is saved without
  the user pressing a button.

## E2. Purchase register photo to draft deals (point 2)
The handwritten daily purchase register is read only as "key figures".
- Reading `purchase_register` returns rows: date, delivery time, payment time, party, commodity/grade, rate + unit,
  qty + unit (tons, boxes, bags), broker, cancelled (struck-through) yes/no.
- Review screen (from the document or the Deals page): one editable row per entry, matched to ledgers/items with the
  same matching as `Drafts::purchase`, struck rows unticked by default, duplicates of existing deals flagged (same
  party, date, qty, rate) → "Create draft deals" for the ticked rows. Drafts still need checklist confirmation
  (brief A) before their lorries can post.

## E3. Document privacy (point 23, OCR part)
Bill photos go to the AI provider unmasked; masking happens after reading.
- Setting on the AI assistant page (owner): "Reading documents with AI": `Paid AI only` (default once a paid key
  exists: free-tier models are skipped for `ocr_document` and `voice_transcribe`), `Any connected AI` (testing),
  `Off` (no document leaves the server; staff type the figures). Enforce it in `ModelRouter` for those tasks.
- Before sending a bank page or RC photo, warn in the upload dialog that it contains personal details; bank pages are
  never sent when the setting is `Paid AI only` unless the owner ticks "send this one".
- Plain explanation on the page of what is sent, to whom, and what is stored (redacted fields), for the client to
  accept; record the owner's acceptance (who, when) in settings.

## Scenarios your test script must cover
1. A 40 MB audio file is accepted; a 40 MB image is refused.
2. A transcript with a deal sentence produces a draft with supplier, qty, rate, unit, delivery, payment terms;
   saving creates a `draft` deal and nothing else.
3. A register reading with 3 rows (one struck) proposes 2 drafts; a row equal to an existing deal is flagged.
4. Privacy `Off` → `ocr_document` refuses with a clear message; `Paid AI only` → free models are skipped.
