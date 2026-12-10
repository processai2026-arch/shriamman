ALTER TABLE ai_routes DROP CONSTRAINT ai_routes_task_check;
ALTER TABLE ai_routes ADD CONSTRAINT ai_routes_task_check CHECK (task IN (
  'agent_chat', 'extract_entities', 'ocr_document', 'voice_transcribe', 'digest', 'bank_categorise', 'compact', 'voice_live'
));
INSERT INTO ai_routes (task, label, model_ids) VALUES ('voice_live', 'Live voice', '{}');
INSERT INTO rules (key, value, label) VALUES ('live_voice_enabled', 'false', 'Live voice');

ALTER TABLE ai_models
  ADD COLUMN audio_in_usd numeric(10,4) NOT NULL DEFAULT 0 CHECK (audio_in_usd >= 0),
  ADD COLUMN audio_out_usd numeric(10,4) NOT NULL DEFAULT 0 CHECK (audio_out_usd >= 0);
ALTER TABLE ai_conversations ADD COLUMN channel text NOT NULL DEFAULT 'chat' CHECK (channel IN ('chat', 'voice'));

-- Private agent state. Tool records can contain personal details and confirmation tokens.
CREATE TABLE ai_live_sessions (
  id              uuid PRIMARY KEY,
  conversation_id bigint NOT NULL REFERENCES ai_conversations(id) ON DELETE CASCADE,
  model_id        integer NOT NULL REFERENCES ai_models(id),
  prices          jsonb NOT NULL,
  user_role       text NOT NULL,
  started_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
  expires_at      timestamptz NOT NULL,
  ended_at        timestamptz,
  tool_calls      jsonb NOT NULL DEFAULT '{}'
);
CREATE INDEX ai_live_sessions_conversation ON ai_live_sessions (conversation_id, started_at DESC);

ALTER TABLE ai_model_calls
  ADD COLUMN live_session_id uuid REFERENCES ai_live_sessions(id) ON DELETE SET NULL,
  ADD COLUMN live_report_id text,
  ADD COLUMN audio_input_tokens integer NOT NULL DEFAULT 0,
  ADD COLUMN audio_output_tokens integer NOT NULL DEFAULT 0,
  ADD UNIQUE (live_session_id, live_report_id);
