
-- Opening bills allocate an existing ledger opening balance; they do not post it again.
CREATE TABLE opening_bills (
  ledger_id bigint NOT NULL REFERENCES ledgers(id),
  bill_no text NOT NULL,
  bill_date date NOT NULL,
  due_date date NOT NULL CHECK (due_date >= bill_date),
  amount numeric(16,2) NOT NULL CHECK (amount <> 0),
  PRIMARY KEY (ledger_id, bill_no)
);

CREATE VIEW bill_allocations AS
SELECT e.ledger_id, e.bill_ref_no AS bill, e.amount, v.voucher_date AS effective_date,
       CASE WHEN e.bill_ref_kind = 'new' THEN v.voucher_date END AS bill_date,
       CASE WHEN e.bill_ref_kind = 'new' THEN v.due_date END AS due_date
  FROM voucher_entries e JOIN vouchers v ON v.id = e.voucher_id
 WHERE v.status = 'active' AND e.bill_ref_no IS NOT NULL
UNION ALL
SELECT ledger_id, bill_no, amount, bill_date, bill_date, due_date FROM opening_bills;

INSERT INTO voucher_types (name, base_type, is_inventory) VALUES ('Opening Stock', 'Stock Journal', true);

CREATE TABLE opening_stock_import (
  id integer PRIMARY KEY CHECK (id = 1),
  voucher_id bigint NOT NULL REFERENCES vouchers(id),
  movement_seen boolean NOT NULL DEFAULT false
);

-- Retain the fact that stock moved even if that voucher is later cancelled.
CREATE FUNCTION mark_stock_moved_after_opening() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  UPDATE opening_stock_import SET movement_seen = true
   WHERE id = 1 AND NOT movement_seen AND voucher_id <> CASE WHEN TG_OP = 'DELETE' THEN OLD.voucher_id ELSE NEW.voucher_id END;
  RETURN NULL;
END $$;
CREATE TRIGGER stock_moves_mark_after_opening AFTER INSERT OR DELETE ON stock_moves
FOR EACH ROW EXECUTE FUNCTION mark_stock_moved_after_opening();

CREATE TABLE tally_exports (
  id bigserial PRIMARY KEY,
  exported_at timestamptz NOT NULL DEFAULT now(),
  exported_by bigint REFERENCES users(id),
  date_from date NOT NULL,
  date_to date NOT NULL CHECK (date_to >= date_from),
  mode text NOT NULL CHECK (mode IN ('full', 'changes'))
);
CREATE TABLE tally_export_vouchers (
  export_id bigint NOT NULL REFERENCES tally_exports(id),
  voucher_id bigint NOT NULL REFERENCES vouchers(id),
  action text NOT NULL CHECK (action IN ('Create', 'Cancel')),
  PRIMARY KEY (export_id, voucher_id)
);
CREATE INDEX tally_export_voucher_action ON tally_export_vouchers (voucher_id, action);

CREATE TABLE customer_followup_log (
  ledger_id bigint NOT NULL REFERENCES ledgers(id),
  sent_on date NOT NULL,
  PRIMARY KEY (ledger_id, sent_on)
);

INSERT INTO rules (key, value, label) VALUES
  ('customer_credit_days', '30', 'Default customer credit days'),
  ('customer_followup_every_days', '3', 'Days between customer follow-ups')
ON CONFLICT (key) DO NOTHING;

DO $$ BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'amman_ai_ro') THEN
    GRANT SELECT ON opening_bills, bill_allocations, opening_stock_import,
      tally_exports, tally_export_vouchers, customer_followup_log TO amman_ai_ro;
  END IF;
END $$;
