-- 050: Cap large model context windows to 272k tokens to keep working memory bounded alongside KV/prefix caching.
UPDATE ai_models
   SET context_tokens = LEAST(context_tokens, 272000)
 WHERE context_tokens > 272000;
