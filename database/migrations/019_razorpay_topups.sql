-- Pending links keep the credentials they were created with through a settings change.
CREATE TABLE razorpay_settings (
  id                  bigserial PRIMARY KEY,
  active              boolean NOT NULL DEFAULT true,
  mode                text NOT NULL CHECK (mode IN ('test', 'live')),
  key_id_last4        text NOT NULL,
  key_id_enc          text NOT NULL,
  key_secret_enc      text NOT NULL,
  webhook_secret_enc  text NOT NULL
);
CREATE UNIQUE INDEX razorpay_one_active_setting ON razorpay_settings (active) WHERE active;
-- Payment credentials are private to the application, like the SMTP settings.

ALTER TABLE wallet_topups
  ADD COLUMN rzp_link_id text UNIQUE,
  ADD COLUMN rzp_settings_id bigint REFERENCES razorpay_settings(id) ON DELETE SET NULL,
  ADD COLUMN rzp_mode text CHECK (rzp_mode IN ('test', 'live'));
-- rzp_payment_id is already unique (004_ai_wallet.sql).
CREATE INDEX wallet_topups_pending_razorpay ON wallet_topups (rzp_settings_id)
  WHERE status = 'pending';
