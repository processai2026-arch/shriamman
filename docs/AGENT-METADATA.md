# Kynetropo Agent: metadata, ERP state and how to change it

The agent has one brain, the model. It decides what the user means and which tool to call. The ERP checks every value,
keeps the truth about each draft and saves nothing until the user approves the card. Everything the model knows about
the ERP comes from three metadata files and a state block that is rebuilt on every turn.

## How a turn works

| Step | Chat | Live Talk |
|---|---|---|
| 1. The user's words | Typed message | Gemini Live transcript |
| 2. Answers to the card on screen | An approval word on the current card, the card's answer box or buttons ("Town: Madurai"), or skipping the optional question shown. The ERP applies these directly | The same, sent as `purchase_answer`. A yes or no to an approval card, or to a phone number waiting on its card, comes from the glossary |
| 3. Everything else | The model reads the message with the ERP state and calls tools, up to 6 steps per message (look up, read, then propose) | The model calls the same tools over the Live socket |
| 4. Tool call | The ERP validates against the metadata, checks values against what the user said, and returns a question or an approval card | The same, plus `erp_state` in every tool reply |
| 5. Save | Only after Yes on the card (or the approval phrase). The ERP records `last_saved` | The same; the result goes to the model as an `[ERP update]` with the state |

No code guesses intent from free text any more. Patterns live only in the built-in test model (`ScriptedProvider`),
which stands in for a real model when no AI key is connected.

## The files

`backend/src/Ai/Metadata/` (versioned with the code, deployed with it, checked by the tests):

| File | What it defines | Used by |
|---|---|---|
| `workflows.json` | Every agent tool: kind (conversation, action, utility, read), label, description for the model, the confirm action, its approval phrase, the roles that may confirm it, its purchase step. Every field: type, label, description, enum, format and pattern, optional or required, the condition it depends on (`when`), the question to ask, private or not, synonyms | Tool schemas (`Meta::tools`), question order and wording, value checks (`Meta::problem`), roles and phrases in `Agent`, the state block, draft lines and reply labels |
| `workflows.json` → `actions` | ERP actions outside purchase behind one tool, `draft_erp_action`: new customer, customer receipt, expense payment, sales order, sales order confirmation, customer visit, repack, milling output, claim follow-up, claim note, voucher email, and capability request (queues something the agent cannot do yet for the Codex worker; owner only). Each names its screen route, a JSON body template with `{field}` placeholders, the roles, approval phrase, and how each name resolves (ledger groups, item kinds, running batch, open claim, sales order by status, active voucher by number) | `RouteActions`: resolve names, ask for what is missing, mint the card; on approval call the route as the user through `Router::call` |
| `entities.json` | Every dataset `read_data` can read: computed summaries (including `briefing`, read when the user says hi) and catalogued screens (63 datasets across 20 tools). A screen entry names its API route, parameters and screen link | `read_data` (`EntityReader` calls the screen's route as the signed-in user, read-only) |
| `agent.json` | How the agent speaks: the reply languages offered in Settings (Tanglish by default, Tamil, English, same as the user) with the instruction each adds to the prompt; the 30 Gemini Live voices; the greeting rule (read the briefing, say unfinished work first, then ask what to do) | `Meta::languageInstruction`, `Meta::liveVoice`, `Meta::capabilities`, `AgentPreferences` (Settings → AI assistant → How the agent speaks), the system prompt and the Live session setup |
| `glossary.json` | Approval words, skip words, confirm answers, units, commodities and grades, Theni/spot and payment-term words, spoken digits, in English, Tamil and Tanglish | Approval and skip detection (server and browser), item matching, payment and delivery terms, spoken-number checks |

`Meta.php` loads them, generates tool schemas and checks a change. The system prompt also carries a capability list
generated from these files, so the agent offers only what a tool can do and names the screen for anything else. `AgentState.php` builds the state block.
`EntityReader.php` reads any catalogued screen. `AgentEval.php` scores the model on real sentences.

## The ERP state block

Sent as the "ERP state" in every chat turn and as `erp_state` in every Live tool reply and ERP update:

```json
{"workflow": {"tool": "draft_vendor", "name": "Supplier draft"},
 "captured": {"Supplier name": "Ganesh Traders", "Town": "Madurai", "Phone": "entered"},
 "skipped": ["PAN"],
 "question": {"field": "email", "label": "Email", "text": "What is the supplier’s email address?", "can_skip": true, "format": "Email address, …"},
 "follow_up": {"lorry_id": 41, "step": "planning", "question": "Will this material go into production or stay in inventory?"},
 "last_saved": {"action": "create_vendor", "saved": true, "text": "Supplier saved. Madurai - Ganesh Traders."},
 "rules": {"step": "order", "apply": [{"category": "question", "instruction": "Ask whether the broker confirmed the rate."}]}}
```

Private values (GSTIN, PAN, phone, email, address, state) appear only as `entered` in state, compacted chat history, and Live Talk transcripts. The model may claim a save only
when `last_saved` or an ERP update shows it. `last_saved` lapses 10 minutes after the confirmation
(`AgentState::SAVED_SECONDS`), and while another card is on screen it carries a note that it was saved before that
card, so it is never read as the open card being saved. The owner's rules for the current step travel in the state for every role.
Structured Ref linkage is recorded in `ai_messages.ref_no` (migration 046), and XML data-boundary tags are stripped from state, tool results, and Live Talk text inputs.

When the user closes the pinned step in chat (the × on "Current ERP step"), the draft is set aside. It is no longer the
`workflow`; the state carries `"set_aside": {"tool": "draft_vendor", "name": "Supplier draft", "how": "…"}` so the
model does not bring it up, and calling that tool again resumes it with what was entered. A closed lorry follow-up
leaves the chat; the purchase checklist keeps that reminder.

## Values the user said

A private value from the model must appear in what the user said in their last three messages. Spoken digits
("nine eight double four"), Tamil and Tanglish digit words and spelled codes ("a b c d e one two three four f") count.
When a value was not heard, the ERP does not drop it silently: the reply carries `not_heard` and a `say` line, and the
card shows "Not heard: PAN". A dictated phone number waits on the card until the user says or taps yes.

## Changing the metadata

1. Edit the JSON file. Keep labels in plain English and Tally terms. Put the format a person can follow in `format`
   whenever a field has a `pattern`.
2. Run `php backend/scripts/meta_check.php`. It needs no database and reports, for example, a duplicate approval phrase,
   a bad regular expression, a `when` on an unknown field, an unknown role, a route that does not exist, a claim type
   that no longer matches `Claims::QUALITY`, or a word that means both yes and no.
3. Run the database tests (`python3 scripts/db_scenarios.py .`). `Agent_scenarios.php` runs the same check, confirms
   every tool reaches its handler, every screen answers the agent without changing data, and the eval file still fits.
4. If the change is about understanding people, add a sentence to `backend/tests/eval/agent_utterances.json` and run
   `php backend/scripts/agent_eval.php --check` (no AI call) and, on staging, `php backend/scripts/agent_eval.php`.

The correction worker runs steps 2 and 3 compulsorily before any fix reaches staging, and its instructions tell Codex
to fix wording, formats and words here instead of adding patterns.

### Common edits

| To | Edit |
|---|---|
| Ask a question differently | `workflows.json` → the field's `ask` |
| Accept a new Tamil or Tanglish word | `glossary.json` (approval, skip, units, commodities, delivery, payment terms) or the field's `synonyms` |
| Make a field optional | `"optional": true` and an `ask` |
| Let another role confirm an action | the workflow's `roles` |
| Let the agent read another screen | add a dataset to `entities.json` with its GET `route`, `params` and `link` |
| Add an ERP action that a screen already does | an entry in `workflows.json` → `actions` with its POST route, body template, fields and roles; no code. The checker confirms the route exists and that the roles may use it |
| Change the default reply language or the voice list | `agent.json`; the owner's choice in Settings is kept in the rules `agent_reply_language` and `live_voice_name` |
| Change what the agent says when greeted | `agent.json` → `greeting`; the list itself is `Briefing.php` |
| Add a purchase workflow step | a workflow entry plus its handler (`PurchaseAssistant::propose/execute`) and a test |

## Arrival follow-ups

After a lorry arrival is saved, one follow-up runs in the conversation for Chat and Live Talk alike
(`PurchaseConversation::followUp`): the quality review for the owner, manager or accountant, then production or
storage, then its date. Mill and store staff go straight to the plan. Asking for a plan before the quality review
returns the quality question. The card keeps one step id until its answer arrives, so an answer to an older card is
refused.

## Approval words

A reply is Yes or No to the card on screen when it is made **only** of words from `glossary.json` → `approval`
(`yes` or `no` phrases, in any order and repeated, plus `filler` words such as "please"), at most six words, and is **not** an interrogative sentence (`?` or question words are checked before stripping punctuation in both `Meta::approval` and `Meta::isSkip`):
"seri", "ok seri", "yes correct please", "aama" are Yes; "thappu", "no no" are No; "aama illa", "yes?", "skip pannalama?", and "yes but change the
rate" are neither and go to the model. High-risk confirmations (posting a lorry, recording a payment, creating or confirming orders, raising or deciding claims) require the card's explicit confirmation phrase rather than bare "yes"/"ok". `Meta::approval` applies this in chat and in Live Talk.

**One durable decider for spoken answers.** In Live Talk every finished user turn goes to `POST /agent/live/turn` with a `turn_id`; the server transactionally claims `(session_id, turn_id)` in `ai_live_turn_decisions` (migration 044) so retries are idempotent and never double-confirm. The server alone decides, against the card it has on screen, whether the words answer it (Yes/No or the required phrase to an approval, Yes/No to a phone number on its card, skip or "don't know" to a question) and applies the answer. A Yes to a card no longer on screen is refused (and a `409` triggers an unconditional UI refresh). The browser matches no words itself; the model's tool calls for that turn wait for the decision, and a call on a turn the ERP handled gets `handled_by_erp`. Confirmation cards bind key totals/fingerprints (`bill_amount`, `origin_net_kg`, `exceptions_hash` on `post_lorry`) so drifting state refuses stale approval.

## Figures checked against the user's words

A spoken quantity, rate or arrival weight is never refused, but if the figure (as said, or in tons, quintals or lakh,
spoken digits included) is not in the user's own words, the confirm card highlights that line ("check this") and the
reply's `say` asks the model to read it back (`PurchaseConversation::CHECK_LINES`). An optional term dropped because
it was not heard is named on the card: "Not added because I did not hear it: broker."

## Live Talk sessions

Sessions start with context compression and session resumption. A call can run for up to 60 minutes; Google ends
uncompressed audio sessions at 15. When Google drops the connection, the browser reconnects with the latest
resumption handle (`POST /agent/live/session` with `resume_handle`), keeping the same session, draft and history: up
to three times in a row, and the count starts again after a minute connected. On Google's `goAway` the browser
reconnects at the next quiet moment, before Google closes the connection.

**Listening** (`agent.json` → `live_listening`, Settings → AI assistant → Live Talk listening): quiet office (default:
low sensitivity, 300 ms lead-in, 1 s of silence ends the turn), noisy mill (1.2 s), headset (high sensitivity, 0.7 s)
or hold to talk (Google's turn detection off; the browser sends `activityStart` and `activityEnd` while the Hold to
talk button or space bar is held). The profile is locked in the call's token as `realtimeInputConfig`, and every
tool is declared `BLOCKING`, so the model waits for the ERP's reply before it speaks about it. If Google refuses part
of the setup, the session drops one feature at a time (blocking tools, listening profile, resumption, voice) and logs
it, so Talk still starts.

- **In the browser** (`liveVoice.ts`):
  - While the agent's voice is playing (the playback worklet reports when it starts and stops, with a 3 ms fade-in/out on start and barge-in), the microphone (`autoGainControl: true`) is held
    back: silence is sent, so the agent never hears itself or the room as the user. Speaking over it for about 160 ms
    barges in: playback stops at once and the held-back audio is sent first.
  - The user's turn ends when Google says so: transcription finished, the model's turn complete, or the start of a new
    reply. A 3-second quiet fallback covers a session that never says so. There is no short timer, so a pause after
    "yes" does not confirm before the user finishes.
  - `[ERP update]` news waits until nobody is speaking and no tool is running, then goes as one merged `clientContent`
    turn. If the model refuses mid-call content (the connection closes as invalid), later news goes as plain text.
  - Tool calls run one at a time in Google's order while surfacing a `working` busy state in the panel. If the socket drops and reconnects while a tool call is in flight, its
    finished card still updates on screen and its outcome flushes as an `[ERP update]` on the resumed socket rather than
    sending an orphaned `toolResponse`. Releasing Hold-to-talk defers any pending `goAway` reconnect until after `endUserTurn()`/`decideTurn()` finish, and an HTTP `410` from `/turn`, `/tool`, or card answers stops the expired session cleanly.
  - Private-field answers capture the active field label before advancing cards so spoken phone/address/PAN/GSTIN/email values are always masked in captions, history and transcripts.
  - Starting Live Talk on an existing chat carries a compact masked summary of recent chat turns into the call.
  - After an arrival confirmation, documents uploaded earlier in the conversation come back as `attach_call`: a
    recorded call of its own, so a tap or a spoken yes confirms the attach, never the arrival again.

`npm run check:live` (in `frontend/`) drives the real session code against a fake Google socket, microphone and
speaker and checks all of the above (42 checks). `php backend/scripts/live_sim.php` runs a rolled-back multi-turn Live
Talk simulation end to end.

**Outcomes and claims.** Every Live tool reply carries `status` (`awaiting_confirmation`, `question`,
`draft_updated`, `read`); a failed call goes back to the model as `status: failed` with the words to say ("Nothing
was saved"); a confirmation result is `saved` or `declined`; a failed confirmation and a card from a call Google
cancelled are both reported as ERP updates. `glossary.json` → `claims` lists how the agent says work was done
("saved" phrases, "changed" phrases, and "not" words that make a sentence a question, future or denial;
`Meta::claims`, `claims()` in the browser, splitting unpunctuated Tamil/Tanglish post-negation clauses cleanly and ignoring read-only tool calls). When the agent says "saved" in a turn where nothing was saved, the
screen shows "Not saved yet" and the model is told to correct itself. After the call, the server checks the ordered
transcript against its own record of confirmations: each unbacked "saved" is recorded and marked in the saved chat
("[ERP: nothing was saved at this point.]") so later replies do not trust it.

**Event log & server-authored transcript.** `ai_live_events` records every call as it happens: the server writes tool calls (with status and any
unheard figure), confirmations and refusals (even when the call's transaction rolled back); the browser sends turns,
ERP updates, interruptions, barge-ins, reconnects, goAway, errors (with the close code) and claims to
`POST /agent/live/events` (with `client_now` for server clock alignment). Text is stored masked. When the call ends,
`LiveVoice::end()` builds the saved chat transcript directly from `ai_live_events` (and server confirmations) instead of
trusting client-posted lines, falling back only if no turn events were logged. `php backend/scripts/live_report.php [days|session]` lists each
call: counts, unbacked claims, refusals, errors, and confirmations whose figures were not heard.

**Google errors** are classified (`GeminiLive::classify`): refused key, model not offered, limit used up, setup
refused, or not answering; each has its own message, and only a refused setup is retried with a simpler one.

**Money guard.** `MoneyGuard::strip` runs on every agent tool result, card and confirmation receipt: for a role that
does not see money it removes rupee fields and card lines showing rupees.

**Spending caps & wallet accounting.** `live_daily_cap_inr` (Settings → Checks & limits, ₹500 by default, 0 = off) stops a user's Live
Talk for the day (including `ask_erp` calls) once the server has charged that much; a usage report larger than the call could use is refused.
`ModelRouter` reserves estimated spend up front (`Wallet::reserve`/`release`) and bills token usage on failed or retried provider calls, with non-zero cached-input pricing (`cache_read_usd`, migration 046).

**Talker and thinker (trial).** Settings → AI assistant → Live Talk design. Direct (default): the voice model calls
the ERP tools. Talker and thinker: the voice model has one tool, `ask_erp`, and a short instruction; `ask_erp` runs
`Agent::message` in read-and-propose mode (`live_propose`) only—it never executes confirmations inside `ask_erp`—and
returns what to say plus any proposed card recorded as a call, so every write still requires explicit voice or tap confirmation.

## Reading what is there instead of guessing

- **Words & dates:** `Meta::spoken` reads Tamil and Tanglish numbers (irupathu anju, rendu aayiram, onnara lakh, thonnooru
  point anju; `glossary.json` → spoken_tens, spoken_numbers); digits said one by one and written figures stay as they
  are. `Meta::spokenDate` reads Tamil, Tanglish and English dates (`innaiku`, `naalaiku`, `december padhinanju`,
  `பதினைந்து டிசம்பர்`; `glossary.json` → `spoken_dates`), including answering `Plan date` cards in Live Talk. Units come from `glossary.json` → units (mootai, kilo, டன்). Negation after the word (advance illa, spot vendam;
  `glossary.json` → negation) cancels that term only; case endings (thenila, credit-la, தேனியில்) are understood.
- **Names:** a supplier, broker or customer said differently gets up to three "did you mean" candidates
  (`NameMatch`: Tamil script in Latin letters, sounds written alike folded, every word must resemble one), never picked
  without asking; the name said is learned with provenance for the party picked (`ledger_aliases`, inspectable and removable via `GET/DELETE /masters/ledgers/aliases`).
- **Notes, settings, checklist, documents:** `read_data` notes (deal notes, change reasons, claim, plan, visit notes and
  the user's own masked past voice/chat transcripts; plan notes and own chats only for mill and store, with commercial terms stripped), business_rules, checklist_template and document (commercial documents blocked from non-money roles).
- **Charts & role-filtered reads:** `read_data` hides disallowed datasets and rupee chart measures from non-money roles.
  Twelve datasets support `show` {kind, measure, compare_with, top, highlight} or `view_id` (`entities.json` → `view`). The ERP reads
  with the user's role rules and computes every figure (marking partial coverage and separating visible-window vs full-period totals); the model gets facts to say, never rows. Rupee measures only
  for money roles; compare only in one unit. A figure in a chat reply that is not on the chart triggers a one-shot strict rewrite and is flagged if any ungrounded figure remains.
- **Tokens:** the chat instruction is byte-identical through the day and the turn's ERP context travels at the start
  of the latest user turn; each role is sent only its tools, actions and readable datasets; the route's effort is the thinking level;
  `ai_model_calls` records thinking tokens, tools sent and hop; `EntityReader::compact` marks truncated lists (`truncated: true`).

## Measuring the agent

`php backend/scripts/agent_eval.php` sends each sentence in `agent_utterances.json` with its ERP state to the
configured `agent_chat` route, exactly as chat sends it, and checks the first tool call. `--model=<id>` pins one model
(no fallback), `--repeat=N` runs each case N times and reports rates by language and unreliable cases.
`php backend/scripts/live_report.php 7 --cases` drafts cases from real Live calls to review. It reports a pass rate per case and language. It runs
inside a rolled-back transaction, so it leaves no logs or wallet charges. Use synthetic names only; run it on staging
with the free Gemini key, or with a paid key before go-live. The built-in test model scores about 20%; a real model
should score far higher, and any drop after a change is a regression.
