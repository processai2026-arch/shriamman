-- 004 AI: providers, models, task routes, conversations, calls, masking, confirm tokens, deal memory; wallet

CREATE TABLE ai_providers (
  id          serial PRIMARY KEY,
  key         text NOT NULL UNIQUE,     -- anthropic, gemini, groq, openai_compat, scripted
  label       text NOT NULL,
  kind        text NOT NULL CHECK (kind IN ('anthropic','gemini','openai_compat','scripted')),
  base_url    text,
  api_keys_enc bytea,                   -- encrypted JSON array of keys (several keys = race / rotate)
  is_active   boolean NOT NULL DEFAULT true
);

CREATE TABLE ai_models (
  id            serial PRIMARY KEY,
  provider_id   integer NOT NULL REFERENCES ai_providers(id),
  model_id      text NOT NULL,          -- claude-haiku-5-5, gemini-3.5-flash, ...
  label         text NOT NULL,
  vision        boolean NOT NULL DEFAULT false,
  audio         boolean NOT NULL DEFAULT false,
  tools         boolean NOT NULL DEFAULT true,
  cache         boolean NOT NULL DEFAULT false,
  context_tokens integer NOT NULL DEFAULT 128000,
  -- provider cost in USD per 1M tokens
  in_usd        numeric(10,4) NOT NULL DEFAULT 0,
  out_usd       numeric(10,4) NOT NULL DEFAULT 0,
  cache_write_usd numeric(10,4) NOT NULL DEFAULT 0,
  cache_read_usd  numeric(10,4) NOT NULL DEFAULT 0,
  is_free_tier  boolean NOT NULL DEFAULT false,
  is_active     boolean NOT NULL DEFAULT true,
  UNIQUE (provider_id, model_id)
);

-- task -> primary model + fallbacks; editable on the AI models & routing screen
CREATE TABLE ai_routes (
  task          text PRIMARY KEY CHECK (task IN ('agent_chat','extract_entities','ocr_document','voice_transcribe','digest','bank_categorise','compact')),
  label         text NOT NULL,
  model_ids     integer[] NOT NULL,     -- first = primary, rest = fallback chain
  max_tokens    integer NOT NULL DEFAULT 4096,
  effort        text CHECK (effort IN ('low','medium','high')),
  mode          text NOT NULL DEFAULT 'test' CHECK (mode IN ('test','production')),
  updated_at    timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE ai_conversations (
  id            bigserial PRIMARY KEY,
  user_id       bigint NOT NULL REFERENCES users(id),
  title         text,
  pinned_memory text,                   -- compacted summary of older turns
  tokens_in_context integer NOT NULL DEFAULT 0,
  compacted_upto bigint,                -- last ai_messages.id folded into pinned_memory
  approval_mode text NOT NULL DEFAULT 'auto' CHECK (approval_mode IN ('auto','manual')),
  archived      boolean NOT NULL DEFAULT false,
  created_at    timestamptz NOT NULL DEFAULT now(),
  updated_at    timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ai_conversations_user ON ai_conversations (user_id, updated_at DESC);

CREATE TABLE ai_messages (
  id              bigserial PRIMARY KEY,
  conversation_id bigint NOT NULL REFERENCES ai_conversations(id) ON DELETE CASCADE,
  role            text NOT NULL CHECK (role IN ('user','assistant','tool','system')),
  content         text,                 -- shown text (real names restored)
  masked_content  text,                 -- what the model saw
  cards           jsonb,                -- result cards: checklist, cross_check, deduction_chart, confirm, choices ...
  steps           jsonb,                -- "Worked through N steps"
  attachments     bigint[] NOT NULL DEFAULT '{}',
  feedback        smallint CHECK (feedback IN (-1, 1)),
  created_at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ai_messages_conv ON ai_messages (conversation_id, id);

CREATE TABLE ai_model_calls (
  id              bigserial PRIMARY KEY,
  task            text NOT NULL,
  model_id        integer REFERENCES ai_models(id),
  conversation_id bigint REFERENCES ai_conversations(id),
  user_id         bigint REFERENCES users(id),
  input_tokens    integer NOT NULL DEFAULT 0,
  output_tokens   integer NOT NULL DEFAULT 0,
  cache_read_tokens  integer NOT NULL DEFAULT 0,
  cache_write_tokens integer NOT NULL DEFAULT 0,
  audio_seconds   numeric(8,2),
  cost_usd        numeric(12,6) NOT NULL DEFAULT 0,
  charge_inr      numeric(12,4) NOT NULL DEFAULT 0,
  ms              integer,
  ok              boolean NOT NULL,
  error           text,
  at              timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ai_model_calls_at ON ai_model_calls (at DESC);
CREATE INDEX ai_model_calls_model ON ai_model_calls (model_id, at DESC);

CREATE TABLE ai_cooldowns (
  model_id      integer PRIMARY KEY REFERENCES ai_models(id),
  until_at      timestamptz NOT NULL,
  reason        text
);

-- PARTY_07 <-> "Chennai - Mach Impex"; per conversation, never leaves the server
CREATE TABLE ai_mask_map (
  conversation_id bigint NOT NULL REFERENCES ai_conversations(id) ON DELETE CASCADE,
  token         text NOT NULL,
  kind          text NOT NULL CHECK (kind IN ('PARTY','GSTIN','PAN','PHONE','BANK','AADHAAR','EMAIL','PERSON')),
  real_value    text NOT NULL,
  PRIMARY KEY (conversation_id, token),
  UNIQUE (conversation_id, kind, real_value)
);

-- the model only proposes; a confirm token is minted for the user and spent once
CREATE TABLE ai_confirm_tokens (
  token         text PRIMARY KEY,
  user_id       bigint NOT NULL REFERENCES users(id),
  conversation_id bigint REFERENCES ai_conversations(id),
  action        text NOT NULL,
  payload       jsonb NOT NULL,
  risk          text NOT NULL DEFAULT 'normal' CHECK (risk IN ('normal','high')),
  expires_at    timestamptz NOT NULL,
  used_at       timestamptz,
  result        jsonb
);

-- what the agent must remember about each deal without the whole chat
CREATE TABLE deal_memory (
  po_id         bigint PRIMARY KEY REFERENCES purchase_orders(id) ON DELETE CASCADE,
  summary       text NOT NULL,
  facts         jsonb NOT NULL DEFAULT '{}',
  updated_at    timestamptz NOT NULL DEFAULT now()
);

-- ── Wallet (prepaid, append-only ledger) ────────────────────────────────────
CREATE TABLE wallet (
  id            smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),
  balance_inr   numeric(14,4) NOT NULL DEFAULT 0,
  reserved_inr  numeric(14,4) NOT NULL DEFAULT 0,
  low_alert_inr numeric(12,2) NOT NULL DEFAULT 200,
  usd_to_inr    numeric(8,4) NOT NULL DEFAULT 88.0,
  margin_pct    numeric(6,2) NOT NULL DEFAULT 20,
  CONSTRAINT wallet_reserve_ok CHECK (reserved_inr >= 0)
);

CREATE TABLE wallet_ledger (
  id            bigserial PRIMARY KEY,
  at            timestamptz NOT NULL DEFAULT now(),
  kind          text NOT NULL CHECK (kind IN ('topup','ai_charge','refund','adjustment')),
  amount_inr    numeric(14,4) NOT NULL,  -- + in, - out
  balance_after numeric(14,4) NOT NULL,
  call_id       bigint REFERENCES ai_model_calls(id),
  topup_id      bigint,
  note          text,
  by_user       bigint REFERENCES users(id)
);
CREATE FUNCTION wallet_ledger_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'wallet ledger rows are never changed or deleted'; END $$;
CREATE TRIGGER wallet_ledger_frozen BEFORE UPDATE OR DELETE ON wallet_ledger FOR EACH ROW EXECUTE FUNCTION wallet_ledger_append_only();

CREATE TABLE wallet_topups (
  id            bigserial PRIMARY KEY,
  method        text NOT NULL CHECK (method IN ('manual','razorpay')),
  amount_inr    numeric(12,2) NOT NULL CHECK (amount_inr > 0),
  status        text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','paid','failed')),
  receipt_no    text,                   -- manual: our receipt / UTR
  rzp_order_id  text UNIQUE,
  rzp_payment_id text UNIQUE,
  entered_by    bigint REFERENCES users(id),
  created_at    timestamptz NOT NULL DEFAULT now(),
  paid_at       timestamptz
);
