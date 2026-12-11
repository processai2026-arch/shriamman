ALTER TABLE ai_live_sessions
  ADD COLUMN purpose text NOT NULL DEFAULT 'talk' CHECK (purpose IN ('talk', 'correction'));
