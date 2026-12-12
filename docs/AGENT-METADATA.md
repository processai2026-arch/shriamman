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
| `entities.json` | Every dataset `read_data` can read: 15 computed summaries (including `briefing`, read when the user says hi) and 44 screens. A screen entry names its API route, parameters and screen link | `read_data` (`EntityReader` calls the screen's route as the signed-in user, read-only) |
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

Private values (GSTIN, PAN, phone, email, address, state) appear only as `entered`. The model may claim a save only
when `last_saved` or an ERP update shows it. The owner's rules for the current step travel in the state for every role.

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

## Live Talk sessions

Sessions start with context compression and session resumption. A call can run for up to 60 minutes; Google ends
uncompressed audio sessions at 15. When Google drops the connection, the browser reconnects up to three times with
the latest resumption handle (`POST /agent/live/session` with `resume_handle`), keeping the same session, draft and
history. If Google refuses the durable setup for a model, the session starts as a plain 15-minute session.

## Measuring the agent

`php backend/scripts/agent_eval.php` sends each sentence in `agent_utterances.json` with its ERP state to the
configured `agent_chat` route and checks the first tool call. It reports a pass rate per case and language. It runs
inside a rolled-back transaction, so it leaves no logs or wallet charges. Use synthetic names only; run it on staging
with the free Gemini key, or with a paid key before go-live. The built-in test model scores about 20%; a real model
should score far higher, and any drop after a change is a regression.
