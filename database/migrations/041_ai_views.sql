-- Charts and tables the agent put on screen (show_view): the request is kept so focus_view can highlight a row or
-- switch the measure on the same view. Every figure is computed again from the ERP; the model never writes numbers.
CREATE TABLE ai_views (
  id               text PRIMARY KEY,
  conversation_id  bigint NOT NULL REFERENCES ai_conversations(id) ON DELETE CASCADE,
  request          jsonb NOT NULL,
  created_at       timestamptz NOT NULL DEFAULT now()
);
