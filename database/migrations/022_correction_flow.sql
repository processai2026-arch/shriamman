CREATE TABLE agent_corrections (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_id bigint NOT NULL REFERENCES users(id),
  request_id uuid NOT NULL,
  conversation_id bigint REFERENCES ai_conversations(id) ON DELETE SET NULL,
  source text NOT NULL CHECK (source IN ('chat', 'live_talk')),
  screen text NOT NULL,
  observed text NOT NULL,
  expected text,
  diagnostics jsonb NOT NULL DEFAULT '{}',
  status text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'working', 'needs_input', 'staged', 'failed')),
  summary text,
  staging_url text,
  release_id text,
  attempts integer NOT NULL DEFAULT 0,
  lease_token uuid,
  lease_until timestamptz,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  UNIQUE (user_id, request_id)
);

CREATE INDEX agent_corrections_queue ON agent_corrections (id) WHERE status IN ('queued', 'working');
CREATE INDEX agent_corrections_owner ON agent_corrections (user_id, id DESC);

CREATE TABLE agent_correction_notes (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  correction_id bigint NOT NULL REFERENCES agent_corrections(id) ON DELETE CASCADE,
  kind text NOT NULL CHECK (kind IN ('question', 'answer')),
  body text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX agent_correction_notes_thread ON agent_correction_notes (correction_id, id);
