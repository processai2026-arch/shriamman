-- 046 AI & purchase workflow reliability hardening:
--   H29: alias provenance + soft-delete tracking on ledger_aliases
--   M6:  explicit token cancellation timestamp on ai_confirm_tokens
--   M8:  atomic claim state ('sending'), delivery_key idempotency, and claim timestamp on email_outbox
--   M12: index live model spend including Thinker ask_erp calls linked to a live session
--   L2:  per-message source channel on ai_messages so switching a thread to voice never erases chat provenance

ALTER TABLE ledger_aliases
  ADD COLUMN IF NOT EXISTS source text NOT NULL DEFAULT 'did_you_mean',
  ADD COLUMN IF NOT EXISTS deleted_at timestamptz;

CREATE INDEX IF NOT EXISTS ledger_aliases_active_key
  ON ledger_aliases (alias_key) WHERE deleted_at IS NULL;

ALTER TABLE ai_confirm_tokens
  ADD COLUMN IF NOT EXISTS cancelled_at timestamptz;

ALTER TABLE email_outbox DROP CONSTRAINT IF EXISTS email_outbox_status_check;
ALTER TABLE email_outbox
  ADD CONSTRAINT email_outbox_status_check CHECK (status IN ('queued', 'sending', 'sent', 'failed')),
  ADD COLUMN IF NOT EXISTS delivery_key text,
  ADD COLUMN IF NOT EXISTS claimed_at timestamptz;

CREATE UNIQUE INDEX IF NOT EXISTS email_outbox_delivery_key
  ON email_outbox (delivery_key) WHERE delivery_key IS NOT NULL;

CREATE INDEX IF NOT EXISTS ai_model_calls_user_live_at
  ON ai_model_calls (user_id, at)
  WHERE live_session_id IS NOT NULL OR task = 'voice_live';

ALTER TABLE ai_messages
  ADD COLUMN IF NOT EXISTS source_channel text NOT NULL DEFAULT 'chat'
  CHECK (source_channel IN ('chat', 'voice')),
  ADD COLUMN IF NOT EXISTS ref_no integer;

UPDATE ai_messages m
   SET source_channel = c.channel
  FROM ai_conversations c
 WHERE c.id = m.conversation_id
   AND c.channel = 'voice';

CREATE INDEX IF NOT EXISTS ai_messages_conv_channel
  ON ai_messages (conversation_id, source_channel, id);

CREATE INDEX IF NOT EXISTS ai_messages_conv_ref
  ON ai_messages (conversation_id, ref_no) WHERE ref_no IS NOT NULL;

-- M13: Seed non-zero context-cache read pricing for paid Gemini models where left at 0.
UPDATE ai_models
   SET cache_read_usd = round(in_usd * 0.25, 4)
 WHERE cache_read_usd = 0 AND in_usd > 0 AND model_id LIKE 'gemini-%';
