-- How Live Talk decides that the user has finished speaking, chosen by the owner in Settings → AI assistant:
-- quiet office (default), noisy mill, headset, or hold to talk. The profiles are listed in Metadata/agent.json.
INSERT INTO rules (key, value, label) VALUES ('live_listening', '"office"', 'Live Talk listening')
ON CONFLICT (key) DO NOTHING;
