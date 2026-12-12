-- Gemini 3.8 Flash on the paid Google key (a Google Cloud Vertex AI key or a paid AI Studio key), used for every task in
-- Best quality mode. Live Talk keeps Gemini 4 Live on the free key. Prices are Google's list price per 1M tokens until
-- 31 Dec 2026; Google lists $1.50 input and $7.50 output from 1 Jan 2027 (change it in Settings → AI assistant → Advanced).
INSERT INTO ai_models (provider_id, model_id, label, vision, audio, tools, cache, context_tokens, in_usd, out_usd, is_free_tier)
SELECT id, 'gemini-3.8-flash', 'Gemini 3.8 Flash', true, true, true, false, 1048576, 0.75, 3.75, false
FROM ai_providers WHERE key = 'gemini_paid'
ON CONFLICT (provider_id, model_id) DO NOTHING;
