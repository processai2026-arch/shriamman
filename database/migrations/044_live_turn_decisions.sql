-- Durable per-turn decisions for Live Talk (prevents retries from approving the next card) and
-- monotonic sequence / idempotency identifiers on browser-uploaded live events.
CREATE TABLE ai_live_turn_decisions (
  session_id    uuid NOT NULL REFERENCES ai_live_sessions(id) ON DELETE CASCADE,
  turn_id       text NOT NULL,
  card_token    text,
  question_step text,
  text          text NOT NULL,
  status        smallint NOT NULL DEFAULT 200,
  response      jsonb,
  error_message text,
  created_at    timestamptz NOT NULL DEFAULT clock_timestamp(),
  PRIMARY KEY (session_id, turn_id)
);

ALTER TABLE ai_live_events
  ADD COLUMN event_id text,
  ADD COLUMN seq integer;

CREATE UNIQUE INDEX ai_live_events_session_event_id
  ON ai_live_events (session_id, event_id)
  WHERE event_id IS NOT NULL;

CREATE INDEX ai_live_events_session_seq
  ON ai_live_events (session_id, seq, id);
