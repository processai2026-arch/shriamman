-- 011 email settings, kept in the app (Settings → Email): the account customer mail is sent from,
-- and who receives which alerts. The SMTP password is stored encrypted with the app key, never in plain text.
CREATE TABLE email_settings (
  id             smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),
  smtp_host      text,
  smtp_port      integer NOT NULL DEFAULT 587 CHECK (smtp_port BETWEEN 1 AND 65535),
  smtp_secure    text NOT NULL DEFAULT 'tls' CHECK (smtp_secure IN ('ssl','tls','none')),
  smtp_user      text,
  smtp_pass_enc  text,
  from_addr      text,
  from_name      text NOT NULL DEFAULT 'Shri Amman Dhall Mill',
  reply_to       text,
  alert_emails   text[] NOT NULL DEFAULT '{}',
  alert_kinds    text[] NOT NULL DEFAULT '{morning_checklist,evening_report,po_watch,needs_you,wallet_low}',
  updated_by     bigint REFERENCES users(id),
  updated_at     timestamptz NOT NULL DEFAULT now()
);
INSERT INTO email_settings (id) VALUES (1);
