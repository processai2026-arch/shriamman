-- 010 email outbox: every email (Debit Notes to suppliers, invoices, owner briefs) is queued here first,
-- sent at once when SMTP is set, and retried by the worker. Nothing is lost when the mail server is down.
CREATE TABLE email_outbox (
  id           bigserial PRIMARY KEY,
  to_addr      text NOT NULL,
  subject      text NOT NULL,
  html         text NOT NULL,
  kind         text NOT NULL,                      -- debit_note, invoice, brief, test
  voucher_id   bigint REFERENCES vouchers(id),
  status       text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','sent','failed')),
  attempts     smallint NOT NULL DEFAULT 0,
  last_error   text,
  created_by   bigint REFERENCES users(id),
  created_at   timestamptz NOT NULL DEFAULT now(),
  sent_at      timestamptz
);
CREATE INDEX email_outbox_queued ON email_outbox (status, created_at) WHERE status = 'queued';
