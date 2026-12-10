# Brief I: WhatsApp alerts (migration 020)

`App\Core\Notify::send` saves the bell alert and emails it to the recipients and alert kinds chosen on
Settings → Email (`Mailer::queue`, email outbox with retry, migration 010). Add WhatsApp as a second channel the
same way.

## I1. Settings → WhatsApp (owner)
- Provider: Meta WhatsApp Cloud API. Fields: Phone number ID, Business account ID, permanent access token
  (encrypted with `Fmt::encrypt` like the SMTP password; never returned to the browser), template name and language
  (default `en`), recipient numbers (E.164, Indian numbers accepted as 10 digits and turned into +91), alert kinds to
  send (same list as `Notify::KINDS`), on / off.
- **Send test message** button.
- Help text in plain English: the template must be created and approved in Meta WhatsApp Manager first, with two
  body variables: {{1}} the alert title, {{2}} the alert text. Messages to staff outside a 24-hour chat window can
  only be templates.

## I2. Sending
- `Notify::send` also queues one WhatsApp row per recipient when WhatsApp is on and the kind is ticked. Never block
  or break the alert; inside a transaction only queue.
- Table `whatsapp_outbox` (migration 020): recipient, kind, title, body, status (queued / sent / failed), attempts,
  last_error, provider message id, created_at, sent_at. Same retry rule as the email outbox (look at how the worker
  sends queued email and do the same: back off, give up after the same number of tries).
- Send: `POST https://graph.facebook.com/v21.0/{phone_number_id}/messages` with bearer token, type `template`,
  body parameters title and text (cut to 1,000 characters, no line breaks inside a parameter: replace them with
  " · "). One small class `backend/src/Core/WhatsApp.php` with a replaceable transport so tests can fake Meta.
- Webhook is not needed now.
- Settings screen shows the last 20 messages with status and error.

## Rules
- No real tokens or phone numbers in the repo, seeds or tests: invented ones only (+91 90000 00001 style).
- Mask numbers in lists except the last 4 digits for non-owner roles.
- English UI, no internal references.

## Tests: `backend/tests/I_scenarios.php`
1. WhatsApp on with kind `needs_you` ticked: `Notify::send('needs_you', ...)` queues one row per recipient; a kind not
   ticked queues none; WhatsApp off queues none.
2. Worker send with fake transport success: row sent, provider id saved.
3. Fake failure: retried, then failed after the limit with the error saved.
4. Token never appears in any API response; non-owner cannot read or change the settings.
5. 10-digit numbers become +91; invalid numbers are refused.
