ALTER TABLE exceptions DROP CONSTRAINT exceptions_status_check;
ALTER TABLE exceptions ADD CONSTRAINT exceptions_status_check
  CHECK (status IN ('open','yes','no','alter','deferred','cleared'));
ALTER TABLE exceptions
  ADD COLUMN follow_up_on date,
  ADD COLUMN follow_up_note text,
  ADD COLUMN reopened_count integer NOT NULL DEFAULT 0;
CREATE INDEX exceptions_follow_up ON exceptions (follow_up_on) WHERE status = 'deferred';

CREATE TABLE exception_events (
  id bigserial PRIMARY KEY,
  exception_id bigint NOT NULL REFERENCES exceptions(id) ON DELETE CASCADE,
  at timestamptz NOT NULL DEFAULT now(),
  by_user bigint NOT NULL REFERENCES users(id),
  action text NOT NULL,
  note text,
  before jsonb,
  after jsonb
);
CREATE INDEX exception_events_history ON exception_events (exception_id, id);
DO $$
BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'amman_ai_ro') THEN
    GRANT SELECT ON exception_events TO amman_ai_ro;
  END IF;
END $$;

ALTER TABLE vouchers ADD COLUMN payment_kind text
  CHECK (payment_kind IN ('advance','final','on_account'));

INSERT INTO ledgers (name, group_id)
SELECT 'Cash Discount Received', id FROM ledger_groups WHERE name = 'Indirect Incomes'
ON CONFLICT (name) DO NOTHING;

ALTER TABLE deduction_charts ADD COLUMN approval_basis jsonb;
CREATE UNIQUE INDEX deduction_chart_current ON deduction_charts (po_id) WHERE status IN ('draft','approved');
ALTER TABLE deduction_lines DROP CONSTRAINT deduction_lines_kind_check;
ALTER TABLE deduction_lines ADD CONSTRAINT deduction_lines_kind_check
  CHECK (kind IN ('bill','cash_discount','lorry_freight','weight_shortage','rate_difference','quality','advance_adjust','payment','receipt','tds','other'));
ALTER TABLE deduction_lines
  ADD COLUMN source_amount numeric(16,2),
  ADD COLUMN edited_amount numeric(16,2),
  ADD COLUMN waiver_note text,
  ADD COLUMN voucher_id bigint REFERENCES vouchers(id),
  ADD COLUMN approval_voucher_id bigint REFERENCES vouchers(id);

CREATE UNIQUE INDEX follow_up_job_daily ON jobs ((payload->>'period'))
  WHERE kind = 'claim_follow_ups' AND status = 'done';
