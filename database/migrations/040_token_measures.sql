-- Measuring tokens per model call (thinking tokens, tools sent, which hop of a message) and a thinking level per task:
-- the route's effort is sent to Gemini 3 and 4 models as thinkingLevel. Light work thinks little; agent chat keeps
-- Google's balanced default, now stated.
ALTER TABLE ai_model_calls ADD COLUMN thinking_tokens integer, ADD COLUMN tools_sent smallint, ADD COLUMN hop smallint;
UPDATE ai_routes SET effort = 'low' WHERE effort IS NULL AND task IN ('ocr_document', 'extract_entities', 'digest', 'bank_categorise', 'compact', 'voice_transcribe');
UPDATE ai_routes SET effort = 'medium' WHERE effort IS NULL AND task = 'agent_chat';
