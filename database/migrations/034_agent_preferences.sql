-- How the Kynetropo Agent speaks, chosen by the owner in Settings → AI assistant: the reply language (Tanglish by
-- default) and the Gemini Live voice (empty = Google's default voice). The choices are listed in Metadata/agent.json.
INSERT INTO rules (key, value, label) VALUES
  ('agent_reply_language', '"tanglish"', 'Agent reply language'),
  ('live_voice_name', '""', 'Live Talk voice')
ON CONFLICT (key) DO NOTHING;
