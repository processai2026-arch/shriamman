# Brief J: Kynetropo Agent by live voice (migration 021)

Today voice is record, transcribe, then type-style chat. The owner wants to talk to the agent live and have it do
the work: ask for data, open a lorry, draft a deal, prepare a decision, all by voice, with spoken replies.

Use the **Gemini Live API** (WebSocket `BidiGenerateContent`, native audio in and out, function calling).

## J1. Model: never hard-coded
- Do not hard-code a model name. Add a task `voice_live` to the existing model routing (`ai_routes` / `ModelRouter`,
  same as `ocr_document` etc.). Settings → AI assistant lists, for the connected Gemini key, the models whose
  `supportedGenerationMethods` contain `bidiGenerateContent` (from `GET https://generativelanguage.googleapis.com/v1beta/models`),
  and the owner picks one. Store the choice like other routes. No choice saved = voice button explains what to set.

## J2. Session start (server)
- `POST /api/agent/live/session` (logged-in users allowed to use the agent; same role rules as chat):
  - refuse when the wallet is empty, when the owner turned Live voice off, or when no Gemini key / live model is set;
  - create or reuse an agent conversation (`ai_conversations`) and mark it `channel = 'voice'`;
  - mint a Gemini **ephemeral token** (`POST https://generativelanguage.googleapis.com/v1alpha/auth_tokens`, API key
    in the `x-goog-api-key` header, never sent to the browser) with `uses: 1`, `newSessionExpireTime` 1 minute,
    `expireTime` 15 minutes, and `liveConnectConstraints` locking: the chosen model, response modality AUDIO,
    input and output audio transcription on, the system instruction (the agent's existing instruction plus a short
    voice section: speak briefly, reply in the user's language and script: Tamil, English or Tanglish; numbers
    clearly; never read codes aloud; say that changes appear as a card to confirm), and the function declarations
    built from `Agent::tools()` (convert our JSON schema to Gemini `functionDeclarations`).
  - return `{token, model, conversation_id, ws_url}` only. Audit the session start.
- Put the Gemini HTTP calls in one class with a replaceable transport so tests can fake Google.

## J3. Browser (Agent panel)
- A **Talk** button in the Agent panel (next to the existing mic). Opens a live session:
  - WebSocket to `wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1alpha.GenerativeService.BidiGenerateContentConstrained?access_token=<token>`;
  - microphone through an AudioWorklet (module file served from our own origin, no CDN), 16 kHz 16-bit PCM mono
    chunks as `realtimeInput.audio`; play the 24 kHz PCM replies with an AudioWorklet queue; stop playback at once
    when the server says `interrupted`;
  - live captions from the input and output transcriptions; big Stop button; mic level; timer; auto-stop at 15 min
    or when the tab is hidden for more than 2 minutes.
- **Tool calls:** when the server sends `toolCall`, the browser posts each call to
  `POST /api/agent/live/tool {conversation_id, id, name, args}`; the server runs it through the same path as chat
  (`Agent::runTool` with the user's role and the conversation's approval mode; actions only mint a confirmation card
  exactly like chat) and returns `{result, card}`. The browser sends `toolResponse` back to Gemini and shows any card
  in the panel. **Nothing that changes the books is done by voice alone**: the user taps Confirm on the card, as in
  chat (the card's existing rules, roles and expiry stay).
- Privacy of tool results: keep the existing Masker for GSTIN, phone, bank and identity numbers. Party and broker
  names may be given to the voice model in clear (it must say them aloud); state this in the Live voice setting text.
- When the session ends, the browser posts the full transcript (both sides, with tool calls) to
  `POST /api/agent/live/end`, which saves it as messages in the conversation so it shows in chat history.

## J4. Cost and limits
- `POST /api/agent/live/usage` with the `usageMetadata` the server sends (token counts by modality); debit the AI
  wallet with the model's prices the same way `ModelRouter` debits other calls (add audio token prices for the
  model in `ai_models` if missing; owner can edit them in Advanced). Refuse a new session below the low-balance mark.
- Owner setting **Live voice: On / Off** (default Off) on Settings → AI assistant, with a short note that live voice
  sends the conversation audio to Google.

## J5. Security headers
- The site's Content-Security-Policy `connect-src 'self'` blocks the WebSocket. Update `deploy/server-setup.sh` so the
  amman SSL vhost CSP has `connect-src 'self' wss://generativelanguage.googleapis.com` (only that host added). Do the
  edit idempotently like the existing LimitRequestBody step. Claude applies it on the server.
- Permissions-Policy already allows the microphone for self.

## Tests: `backend/tests/J_scenarios.php` (fake Google transport)
1. Session start with Live voice off, empty wallet, or no model: refused with a clear message.
2. Session start mints a token with the locked model, AUDIO modality, transcription on, system instruction and every
   `Agent::tools()` declaration; the API key never appears in the response.
3. `/agent/live/tool` with `find_lorry` returns data; with `draft_purchase_order` returns a confirmation card and
   writes nothing to the books; a role that cannot use a tool is refused.
4. `/agent/live/end` saves the transcript into the conversation; `/agent/live/usage` debits the wallet once per report id.
5. Models list keeps only models with `bidiGenerateContent`.
