-- How Live Talk works, chosen by the owner in Settings → AI assistant: "direct" (the voice model calls the ERP tools,
-- the default) or "talker" (a trial: the voice model only talks and sends every request to the chat agent, which does
-- the work). The choices are listed in Metadata/agent.json.
INSERT INTO rules (key, value, label) VALUES ('live_design', '"direct"', 'Live Talk design')
ON CONFLICT (key) DO NOTHING;
