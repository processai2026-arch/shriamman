-- A second free model that answers when Gemini 3.5 Flash-Lite is busy. On the free tier Gemini 3.5 Flash refused or timed
-- out on most requests (16 Dec 2026), so a busy Flash-Lite went straight to "The AI models are busy". Gemini 3.1
-- Flash-Lite has its own free capacity on the same key. It goes right after 3.5 Flash-Lite in the free chains only.
INSERT INTO ai_models (provider_id, model_id, label, vision, audio, tools, cache, context_tokens, in_usd, out_usd, cache_write_usd, cache_read_usd, is_free_tier)
SELECT p.id, 'gemini-3.1-flash-lite', 'Gemini 3.1 Flash-Lite', true, true, true, true, 272000, 0, 0, 0, 0, true
  FROM ai_providers p WHERE p.key = 'gemini'
   AND NOT EXISTS (SELECT 1 FROM ai_models m WHERE m.provider_id = p.id AND m.model_id = 'gemini-3.1-flash-lite');

UPDATE ai_routes r
   SET model_ids = r.model_ids[1:array_position(r.model_ids, lite.id)] || backup.id || r.model_ids[array_position(r.model_ids, lite.id) + 1:],
       updated_at = now()
  FROM ai_models lite JOIN ai_models backup ON backup.provider_id = lite.provider_id AND backup.model_id = 'gemini-3.1-flash-lite'
  JOIN ai_providers p ON p.id = lite.provider_id AND p.key = 'gemini'
 WHERE lite.model_id = 'gemini-3.5-flash-lite' AND r.mode = 'test' AND r.task <> 'voice_live'
   AND lite.id = ANY(r.model_ids) AND NOT backup.id = ANY(r.model_ids);
