-- The agent now works in several tool steps per message. Gemini Flash chains tool calls more reliably than
-- Flash-Lite, so Flash answers first and Flash-Lite stays as the next fallback. Only the untouched free preset
-- changes; an order the owner chose stays as it is.
UPDATE ai_routes r
SET model_ids = ARRAY(
        SELECT u.id FROM unnest(r.model_ids) WITH ORDINALITY u(id, ord) JOIN ai_models m ON m.id = u.id
        ORDER BY array_position(ARRAY['gemini-3.5-flash', 'gemini-3.5-flash-lite', 'openai/gpt-oss-120b', 'scripted-v1'], m.model_id), u.ord),
    updated_at = now()
WHERE r.task = 'agent_chat'
  AND (SELECT array_agg(m.model_id ORDER BY u.ord) FROM unnest(r.model_ids) WITH ORDINALITY u(id, ord) JOIN ai_models m ON m.id = u.id)
      = ARRAY['gemini-3.5-flash-lite', 'gemini-3.5-flash', 'openai/gpt-oss-120b', 'scripted-v1'];
