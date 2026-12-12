-- Owner requests for something the Kynetropo Agent cannot do yet ("note it down: the agent should create stock
-- items, asking ..."). They share the correction queue, so the Codex worker builds them on staging.
ALTER TABLE agent_corrections
  ADD COLUMN kind text NOT NULL DEFAULT 'fix' CHECK (kind IN ('fix', 'capability')),
  ADD COLUMN title text CHECK (title IS NULL OR length(title) <= 120);
