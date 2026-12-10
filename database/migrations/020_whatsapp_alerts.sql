CREATE TABLE whatsapp_settings (
  id                  smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),
  enabled             boolean NOT NULL DEFAULT false,
  phone_number_id     text,
  business_account_id text,
  access_token_enc    text,
  template_name       text,
  template_language   text NOT NULL DEFAULT 'en',
  alert_recipients    text[] NOT NULL DEFAULT '{}',
  alert_kinds         text[] NOT NULL DEFAULT '{}',
  updated_by          bigint REFERENCES users(id),
  updated_at          timestamptz NOT NULL DEFAULT now()
);
INSERT INTO whatsapp_settings (id) VALUES (1);

CREATE TABLE whatsapp_outbox (
  id                  bigserial PRIMARY KEY,
  recipient           text NOT NULL,
  kind                text NOT NULL,
  title               text NOT NULL,
  body                text NOT NULL,
  status              text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'sent', 'failed')),
  attempts            smallint NOT NULL DEFAULT 0,
  last_error          text,
  provider_message_id text,
  created_at          timestamptz NOT NULL DEFAULT now(),
  next_attempt_at     timestamptz NOT NULL DEFAULT now(),
  sent_at             timestamptz
);
CREATE INDEX whatsapp_outbox_due ON whatsapp_outbox (next_attempt_at, id) WHERE status = 'queued';

-- Keep credentials, staff numbers, message contents and provider errors out of the AI login.
DO $$ BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'amman_ai_ro') THEN
    EXECUTE 'GRANT SELECT (id, kind, status, attempts, created_at, sent_at) ON whatsapp_outbox TO amman_ai_ro';
  END IF;
END $$;
