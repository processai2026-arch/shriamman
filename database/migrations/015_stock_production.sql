ALTER TABLE stock_moves ADD COLUMN load_id bigint REFERENCES loads(id);
CREATE INDEX stock_moves_load ON stock_moves (load_id, item_id, godown_id) WHERE state = 'raw' AND load_id IS NOT NULL;
CREATE INDEX quality_checks_load ON quality_checks (load_id, check_date DESC, id DESC);

-- Recover receipts posted after the last untracked raw issue for the item and godown.
ALTER TABLE stock_moves DISABLE TRIGGER stock_moves_frozen;
UPDATE stock_moves m SET load_id = v.load_id
  FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
 WHERE m.voucher_id = v.id AND m.state = 'raw' AND m.direction = 1
   AND v.status = 'active' AND t.base_type = 'Purchase' AND v.load_id IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM stock_moves older WHERE older.item_id = m.item_id
                    AND older.godown_id = m.godown_id AND older.state = 'raw' AND older.direction = -1 AND older.id > m.id);
ALTER TABLE stock_moves ENABLE TRIGGER stock_moves_frozen;

CREATE VIEW raw_lots AS
WITH balances AS (
  SELECT m.load_id, m.item_id, m.godown_id,
         MIN(v.voucher_date) FILTER (WHERE t.base_type = 'Purchase' AND m.direction = 1) AS received_date,
         SUM(m.kg) FILTER (WHERE t.base_type = 'Purchase' AND m.direction = 1) AS kg_in,
         SUM(m.value) FILTER (WHERE t.base_type = 'Purchase' AND m.direction = 1) AS purchase_value,
         COALESCE(SUM(m.kg) FILTER (WHERE t.name = 'Processing' AND m.direction = -1), 0) AS kg_issued,
         SUM(m.direction * m.kg) AS kg_left, SUM(m.direction * m.bags) AS bags_left,
         SUM(m.direction * m.value) AS value_left
    FROM stock_moves m JOIN vouchers v ON v.id = m.voucher_id AND v.status = 'active'
    JOIN voucher_types t ON t.id = v.voucher_type_id
   WHERE m.state = 'raw' AND m.load_id IS NOT NULL
   GROUP BY m.load_id, m.item_id, m.godown_id
)
SELECT b.*, b.purchase_value / NULLIF(b.kg_in, 0) AS cost_per_kg,
       ld.vehicle_no, ld.bill_no, ld.bill_date, p.id AS po_id, p.ref_no, l.name AS party,
       q.outturn_min, q.outturn_max
  FROM balances b JOIN loads ld ON ld.id = b.load_id JOIN purchase_orders p ON p.id = ld.po_id
  JOIN ledgers l ON l.id = p.party_ledger_id
  LEFT JOIN LATERAL (SELECT outturn_min, outturn_max FROM quality_checks WHERE load_id = ld.id
                      ORDER BY check_date DESC, id DESC LIMIT 1) q ON true
 WHERE b.kg_in > 0;

-- Stock moves already lock the shared balance row in stock_moves_apply before this trigger runs.
CREATE FUNCTION check_raw_lot_balance() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE movement stock_moves%ROWTYPE;
BEGIN
  IF TG_OP = 'DELETE' THEN
    movement := OLD;
    IF OLD.direction < 0 THEN RETURN NULL; END IF;
  ELSE
    movement := NEW;
    IF NEW.direction > 0 THEN RETURN NULL; END IF;
  END IF;
  IF movement.state = 'raw' AND movement.load_id IS NOT NULL AND EXISTS (
    SELECT 1 FROM stock_moves m
     WHERE m.load_id = movement.load_id AND m.item_id = movement.item_id
       AND m.godown_id = movement.godown_id AND m.state = 'raw'
     HAVING SUM(m.direction * m.kg) < 0 OR SUM(m.direction * m.bags) < 0
  ) THEN
    RAISE EXCEPTION 'stock_never_negative: the raw lot has already been used' USING ERRCODE = 'check_violation';
  END IF;
  RETURN NULL;
END $$;
CREATE TRIGGER stock_moves_check_raw_lot AFTER INSERT OR DELETE ON stock_moves
FOR EACH ROW EXECUTE FUNCTION check_raw_lot_balance();

ALTER TABLE milling_batches ADD COLUMN expected_basis text,
  ADD COLUMN expense_value numeric(16,2), ADD COLUMN cost_per_kg_dal numeric(16,4);

CREATE TABLE milling_batch_lots (
  batch_id bigint NOT NULL REFERENCES milling_batches(id),
  load_id bigint NOT NULL REFERENCES loads(id),
  kg numeric(14,3) NOT NULL CHECK (kg > 0),
  outturn_min numeric(5,2),
  outturn_max numeric(5,2),
  expected_pct numeric(5,2) NOT NULL,
  PRIMARY KEY (batch_id, load_id)
);

CREATE TABLE milling_expense_allocations (
  batch_id bigint NOT NULL REFERENCES milling_batches(id),
  voucher_entry_id bigint NOT NULL REFERENCES voucher_entries(id),
  amount numeric(16,2) NOT NULL CHECK (amount <> 0),
  PRIMARY KEY (batch_id, voucher_entry_id)
);
CREATE INDEX milling_expense_allocations_entry ON milling_expense_allocations (voucher_entry_id);

CREATE TABLE stock_counts (
  id bigserial PRIMARY KEY,
  count_date date NOT NULL,
  godown_id integer NOT NULL REFERENCES godowns(id),
  status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','approved','cancelled')),
  counted_by bigint NOT NULL REFERENCES users(id),
  approved_by bigint REFERENCES users(id),
  note text,
  approval_note text,
  stock_voucher_id bigint UNIQUE REFERENCES vouchers(id),
  journal_voucher_id bigint UNIQUE REFERENCES vouchers(id)
);
CREATE TABLE stock_count_lines (
  count_id bigint NOT NULL REFERENCES stock_counts(id),
  item_id bigint NOT NULL REFERENCES stock_items(id),
  counted_bags numeric(14,3) NOT NULL CHECK (counted_bags >= 0),
  counted_kg numeric(16,3) NOT NULL CHECK (counted_kg >= 0),
  book_bags numeric(14,3) NOT NULL CHECK (book_bags >= 0),
  book_kg numeric(16,3) NOT NULL CHECK (book_kg >= 0),
  diff_bags numeric(14,3) GENERATED ALWAYS AS (counted_bags - book_bags) STORED,
  diff_kg numeric(16,3) GENERATED ALWAYS AS (counted_kg - book_kg) STORED,
  note text,
  PRIMARY KEY (count_id, item_id)
);

INSERT INTO voucher_types (name, base_type, shortcut, is_inventory)
VALUES ('Physical Stock', 'Physical Stock', 'Ctrl+F7', true) ON CONFLICT (name) DO NOTHING;

DO $$ BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'amman_ai_ro') THEN
    GRANT SELECT ON raw_lots, milling_batch_lots, milling_expense_allocations, stock_counts, stock_count_lines TO amman_ai_ro;
  END IF;
END $$;
