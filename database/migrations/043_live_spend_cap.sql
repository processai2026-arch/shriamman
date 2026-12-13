-- A daily Live Talk spending cap per user (₹), checked by the server from what it has charged, not from what the
-- browser says: a session does not start, and a running one is told to stop, once a user's Live charges today reach it.
-- 0 turns the cap off. The owner changes it under Settings → Checks & limits.
INSERT INTO rules (key, value, label) VALUES ('live_daily_cap_inr', '500', 'Live Talk daily limit per user (₹, 0 = no limit)')
ON CONFLICT (key) DO NOTHING;
