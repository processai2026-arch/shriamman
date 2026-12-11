ALTER TABLE documents ADD COLUMN live_conversation_id bigint REFERENCES ai_conversations(id) ON DELETE SET NULL;

ALTER TABLE ai_live_sessions ADD COLUMN arrival_follow_up jsonb;
