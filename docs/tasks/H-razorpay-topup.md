# Brief H: AI wallet top-up online with Razorpay (migration 019)

Today only Kynetropo (super_admin) can add money to the AI wallet by hand (`POST /wallet/topup`,
`Wallet::credit`). Table `wallet_topups` already has `method` ('manual','razorpay'), `status`
('pending','paid','failed'), `rzp_order_id`, `rzp_payment_id`.

## H1. Settings
- Settings → AI assistant → Wallet: a **Razorpay** card for super_admin only: Key ID, Key secret, Webhook secret,
  Test / Live mode, Save, Remove. Store secrets encrypted with `Fmt::encrypt` (see how `Mailer::cfg` stores and
  reads the SMTP password). Never return secrets to the browser: return only "saved" flags and the last 4 characters
  of the Key ID. Audit every change without the secret values.

## H2. Owner pays
- Owner sees **Add money** with amounts ₹500 / ₹1,000 / ₹2,000 / ₹5,000 or a custom amount (₹100 to ₹50,000).
- Use Razorpay **Payment Links** (no third-party script in our pages, so the site's Content-Security-Policy stays as
  it is): server creates the link (`POST https://api.razorpay.com/v1/payment_links`, basic auth key id + secret,
  amount in paise, `reference_id` = our `wallet_topups.id`, `callback_url` = `/wallet/return`,
  `callback_method` = get), saves a `pending` row with the link id, and returns the short URL. The screen opens it.
- `GET /api/wallet/return`: verify the `razorpay_signature` from the callback query (HMAC SHA256 of
  `payment_link_id|payment_link_reference_id|payment_link_status|razorpay_payment_id` with the key secret,
  constant-time compare), then fetch the link from Razorpay to confirm it is `paid` and the amount matches, then
  credit the wallet once. Redirect to the wallet screen with a result message.
- `POST /api/wallet/razorpay-webhook` (no login): verify `X-Razorpay-Signature` (HMAC SHA256 of the raw body with
  the webhook secret). Handle `payment_link.paid`: same idempotent credit. Unknown events: 200 and ignore.
- Crediting is idempotent: lock the `wallet_topups` row, credit only when it moves from `pending` to `paid`, store
  `rzp_payment_id` (unique). A second callback or webhook does nothing. Amount mismatch: mark `failed`, notify owner
  and Kynetropo, do not credit.
- Expired or cancelled links: mark `failed` when seen.
- Wallet screen lists top-ups with method, status and receipt.

## H3. Code
- HTTP to Razorpay through one small class (`backend/src/Ai/Razorpay.php` or `backend/src/Core/Razorpay.php`) using
  the cURL pattern in `backend/src/Ai/Providers/Http.php`, with a replaceable transport so tests can fake Razorpay.
- Migration 019: add `rzp_link_id text UNIQUE` (and anything else needed) to `wallet_topups`; settings table or rule
  rows for the encrypted keys.
- No real keys anywhere in the repo, seeds or tests. Tests use invented values.

## Tests: `backend/tests/H_scenarios.php`
1. Owner creates a ₹1,000 link (fake transport): pending row, link URL returned; non-owner refused.
2. Valid callback signature + fake "paid" fetch credits ₹1,000 once; repeating it and the webhook do not credit again.
3. Bad signature on callback and on webhook: refused, no credit.
4. Paid amount differs from the row: marked failed, no credit, owner notified.
5. Secrets are never in any API response.
