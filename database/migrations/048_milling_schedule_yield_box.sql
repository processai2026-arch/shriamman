-- 048: Silent remaining PO balance tracking, wait-N-days processing timer,
-- 48-hour milling timer, and interactive yield breakdown box support.

INSERT INTO rules (key, value, label) VALUES
  ('po_silent_remaining_tracking', 'true', 'Track remaining balance on partially delivered purchase orders without daily nagging'),
  ('milling_alert_hours', '48', 'Hours after starting a milling batch before alerting that output is ready')
ON CONFLICT (key) DO NOTHING;

ALTER TABLE purchase_load_plans
  ADD COLUMN IF NOT EXISTS mode text CHECK (mode IS NULL OR mode IN ('immediate', 'wait', 'storage', 'production')),
  ADD COLUMN IF NOT EXISTS wait_days int CHECK (wait_days IS NULL OR wait_days >= 0),
  ADD COLUMN IF NOT EXISTS remind_at timestamptz,
  ADD COLUMN IF NOT EXISTS reminded_at timestamptz,
  ADD COLUMN IF NOT EXISTS milling_batch_id bigint REFERENCES milling_batches(id) ON DELETE SET NULL;

CREATE INDEX IF NOT EXISTS purchase_load_plans_remind_due
  ON purchase_load_plans (remind_at)
  WHERE completed_at IS NULL AND remind_at IS NOT NULL;

ALTER TABLE milling_batches
  ADD COLUMN IF NOT EXISTS alert_hours int NOT NULL DEFAULT 48,
  ADD COLUMN IF NOT EXISTS ready_alerted_at timestamptz,
  ADD COLUMN IF NOT EXISTS ready_snoozed_until timestamptz,
  ADD COLUMN IF NOT EXISTS load_id bigint REFERENCES loads(id) ON DELETE SET NULL;

CREATE INDEX IF NOT EXISTS milling_batches_ready_watch
  ON milling_batches (expected_end)
  WHERE status = 'running';
