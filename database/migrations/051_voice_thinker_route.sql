-- Dedicated ModelRouter route for complex Live Voice Thinker escalations (used only for required complex tasks in Smart router / Talker modes).
ALTER TABLE ai_routes DROP CONSTRAINT IF EXISTS ai_routes_task_check;
ALTER TABLE ai_routes ADD CONSTRAINT ai_routes_task_check CHECK (task IN (
  'agent_chat', 'extract_entities', 'ocr_document', 'voice_transcribe', 'digest', 'bank_categorise', 'compact', 'voice_live', 'voice_thinker'
));

INSERT INTO ai_routes (task, label, model_ids, max_tokens, mode, effort)
SELECT 'voice_thinker',
       'Live voice thinker',
       r.model_ids,
       1024,
       r.mode,
       'low'
FROM ai_routes r
WHERE r.task = 'agent_chat'
ON CONFLICT (task) DO NOTHING;
