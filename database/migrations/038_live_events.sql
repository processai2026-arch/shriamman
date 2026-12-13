-- Every Live Talk event as it happens, so a call that went wrong can be seen afterwards: the user's and the agent's
-- turns, tool calls and their results, confirmations, ERP updates, interruptions, refusals, reconnects and any
-- "saved" the agent said without a save. The server writes tool calls and confirmations; the browser writes the rest.
-- Text is stored masked (Masker). Read with backend/scripts/live_report.php.
CREATE TABLE ai_live_events (
  id          bigserial PRIMARY KEY,
  session_id  uuid NOT NULL REFERENCES ai_live_sessions(id) ON DELETE CASCADE,
  at          timestamptz NOT NULL DEFAULT clock_timestamp(),
  client_at   timestamptz,
  source      text NOT NULL CHECK (source IN ('server', 'browser')),
  kind        text NOT NULL CHECK (kind IN ('user_turn', 'agent_turn', 'tool_call', 'confirm', 'update', 'interrupted',
                'barge_in', 'refusal', 'claim', 'claim_unbacked', 'error', 'reconnect', 'go_away', 'turn_fallback')),
  data        jsonb NOT NULL DEFAULT '{}'
);
CREATE INDEX ai_live_events_session ON ai_live_events (session_id, id);
