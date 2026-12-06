-- 003 vouchers (double entry, bill-wise), stock with zero floor, freight lock, TDS, milling, bank

CREATE TABLE vouchers (
  id              bigserial PRIMARY KEY,
  voucher_type_id integer NOT NULL REFERENCES voucher_types(id),
  voucher_no      text NOT NULL,
  voucher_date    date NOT NULL,
  party_ledger_id bigint REFERENCES ledgers(id),
  po_id           bigint REFERENCES purchase_orders(id),
  load_id         bigint REFERENCES loads(id),
  supplier_inv_no text,
  supplier_inv_date date,
  narration       text,
  status          text NOT NULL DEFAULT 'active' CHECK (status IN ('active','cancelled')),
  via             text NOT NULL DEFAULT 'screen' CHECK (via IN ('screen','agent','auto','import')),
  created_by      bigint REFERENCES users(id),
  created_at      timestamptz NOT NULL DEFAULT now(),
  UNIQUE (voucher_type_id, voucher_no)
);
CREATE INDEX vouchers_date ON vouchers (voucher_date);
CREATE INDEX vouchers_party ON vouchers (party_ledger_id);

-- amount: + Dr, - Cr. Every active voucher must balance (checked at commit).
CREATE TABLE voucher_entries (
  id            bigserial PRIMARY KEY,
  voucher_id    bigint NOT NULL REFERENCES vouchers(id) ON DELETE CASCADE,
  ledger_id     bigint NOT NULL REFERENCES ledgers(id),
  amount        numeric(16,2) NOT NULL CHECK (amount <> 0),
  bill_ref_kind text CHECK (bill_ref_kind IN ('new','agst','advance','on_account')),
  bill_ref_no   text,
  sort          smallint NOT NULL DEFAULT 0
);
CREATE INDEX voucher_entries_ledger ON voucher_entries (ledger_id);
CREATE INDEX voucher_entries_billref ON voucher_entries (ledger_id, bill_ref_no) WHERE bill_ref_no IS NOT NULL;

CREATE FUNCTION check_voucher_balanced() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE v_id bigint; total numeric;
BEGIN
  v_id := COALESCE(NEW.voucher_id, OLD.voucher_id);
  SELECT COALESCE(SUM(amount), 0) INTO total FROM voucher_entries WHERE voucher_id = v_id;
  IF total <> 0 AND EXISTS (SELECT 1 FROM vouchers WHERE id = v_id AND status = 'active') THEN
    RAISE EXCEPTION 'VOUCHER_NOT_BALANCED: voucher % is off by %', v_id, total USING ERRCODE = 'check_violation';
  END IF;
  RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER voucher_balanced AFTER INSERT OR UPDATE OR DELETE ON voucher_entries
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_voucher_balanced();

-- ── Stock ───────────────────────────────────────────────────────────────────
CREATE TABLE stock_balances (
  item_id     bigint NOT NULL REFERENCES stock_items(id),
  godown_id   integer NOT NULL REFERENCES godowns(id),
  state       text NOT NULL CHECK (state IN ('raw','wip','finished')),
  bags        numeric(14,3) NOT NULL DEFAULT 0,
  kg          numeric(16,3) NOT NULL DEFAULT 0,
  value       numeric(16,2) NOT NULL DEFAULT 0,
  PRIMARY KEY (item_id, godown_id, state),
  -- BRD FR-4.2: zero floor enforced by the database itself
  CONSTRAINT stock_never_negative CHECK (bags >= 0 AND kg >= 0)
);

-- Inventory lines of any voucher: purchase in, sales out, processing, repacking (Stock Journal)
CREATE TABLE stock_moves (
  id          bigserial PRIMARY KEY,
  voucher_id  bigint NOT NULL REFERENCES vouchers(id) ON DELETE CASCADE,
  item_id     bigint NOT NULL REFERENCES stock_items(id),
  godown_id   integer NOT NULL REFERENCES godowns(id),
  state       text NOT NULL CHECK (state IN ('raw','wip','finished')),
  direction   smallint NOT NULL CHECK (direction IN (1, -1)),
  bags        numeric(14,3) NOT NULL DEFAULT 0 CHECK (bags >= 0),
  kg          numeric(16,3) NOT NULL CHECK (kg >= 0),
  rate_per_kg numeric(12,4),
  value       numeric(16,2) NOT NULL DEFAULT 0
);
CREATE INDEX stock_moves_item ON stock_moves (item_id, godown_id, state);

CREATE FUNCTION apply_stock_move() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF TG_OP IN ('INSERT') THEN
    INSERT INTO stock_balances AS b (item_id, godown_id, state, bags, kg, value)
    VALUES (NEW.item_id, NEW.godown_id, NEW.state, NEW.direction * NEW.bags, NEW.direction * NEW.kg, NEW.direction * NEW.value)
    ON CONFLICT (item_id, godown_id, state) DO UPDATE
      SET bags = b.bags + EXCLUDED.bags, kg = b.kg + EXCLUDED.kg, value = b.value + EXCLUDED.value;
    RETURN NEW;
  ELSIF TG_OP = 'DELETE' THEN
    UPDATE stock_balances SET bags = bags - OLD.direction * OLD.bags, kg = kg - OLD.direction * OLD.kg,
                              value = value - OLD.direction * OLD.value
     WHERE item_id = OLD.item_id AND godown_id = OLD.godown_id AND state = OLD.state;
    RETURN OLD;
  END IF;
  RETURN NULL;
END $$;
CREATE TRIGGER stock_moves_apply AFTER INSERT OR DELETE ON stock_moves FOR EACH ROW EXECUTE FUNCTION apply_stock_move();
CREATE FUNCTION stock_moves_no_update() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'stock moves are never edited: cancel the voucher and enter it again'; END $$;
CREATE TRIGGER stock_moves_frozen BEFORE UPDATE ON stock_moves FOR EACH ROW EXECUTE FUNCTION stock_moves_no_update();

-- ── Freight lock (BRD FR-1.5): one freight booking per lorry per purchase deal ─────────────
CREATE TABLE freight_bookings (
  id          bigserial PRIMARY KEY,
  voucher_id  bigint REFERENCES vouchers(id),
  po_id       bigint NOT NULL REFERENCES purchase_orders(id),
  load_id     bigint REFERENCES loads(id),
  vehicle_no  text NOT NULL,
  lr_no       text,
  amount      numeric(14,2) NOT NULL CHECK (amount > 0),
  paid_by     text NOT NULL CHECK (paid_by IN ('mill_cost','mill_for_supplier','supplier')),
  status      text NOT NULL DEFAULT 'active' CHECK (status IN ('active','cancelled')),
  created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX freight_once_per_lorry_per_deal ON freight_bookings (vehicle_no, po_id) WHERE status = 'active';
CREATE UNIQUE INDEX freight_lr_once ON freight_bookings (vehicle_no, lr_no) WHERE status = 'active' AND lr_no IS NOT NULL;

-- ── TDS 194Q (0.1 % after ₹50 L per PAN per FY) ──────────────────────────────
CREATE TABLE tds_entries (
  id            bigserial PRIMARY KEY,
  section       text NOT NULL CHECK (section IN ('194Q','194C')),
  fy            text NOT NULL,
  party_ledger_id bigint NOT NULL REFERENCES ledgers(id),
  pan           text,
  voucher_id    bigint REFERENCES vouchers(id),
  base_amount   numeric(16,2) NOT NULL,
  rate_pct      numeric(6,3) NOT NULL,
  tds_amount    numeric(14,2) NOT NULL,
  created_at    timestamptz NOT NULL DEFAULT now()
);

-- ── Milling (Processing voucher) ─────────────────────────────────────────────
CREATE TABLE yield_standards (
  output_kind   text PRIMARY KEY CHECK (output_kind IN ('dal','split','husk','kurunai','dust','loss')),
  label         text NOT NULL,
  pct           numeric(5,2) NOT NULL,
  tolerance_pct numeric(5,2) NOT NULL DEFAULT 2.5,
  item_id       bigint REFERENCES stock_items(id)
);

CREATE TABLE milling_batches (
  id            bigserial PRIMARY KEY,
  batch_no      text NOT NULL UNIQUE,
  input_item_id bigint NOT NULL REFERENCES stock_items(id),
  input_kg      numeric(14,3) NOT NULL CHECK (input_kg > 0),
  input_godown_id integer REFERENCES godowns(id),
  load_ids      bigint[] NOT NULL DEFAULT '{}',
  started_at    timestamptz NOT NULL DEFAULT now(),
  expected_end  timestamptz,
  ended_at      timestamptz,
  expected_dal_pct numeric(5,2),        -- from Material Report outturn or the standard
  status        text NOT NULL DEFAULT 'running' CHECK (status IN ('running','done','cancelled')),
  issue_voucher_id bigint REFERENCES vouchers(id),
  output_voucher_id bigint REFERENCES vouchers(id),
  created_by    bigint REFERENCES users(id)
);
CREATE TABLE milling_outputs (
  batch_id      bigint NOT NULL REFERENCES milling_batches(id) ON DELETE CASCADE,
  output_kind   text NOT NULL REFERENCES yield_standards(output_kind),
  item_id       bigint REFERENCES stock_items(id),
  kg            numeric(14,3) NOT NULL CHECK (kg >= 0),
  PRIMARY KEY (batch_id, output_kind)
);

-- ── Expenses feed unit cost ─────────────────────────────────────────────────
CREATE TABLE expense_heads (
  id          serial PRIMARY KEY,
  name        text NOT NULL UNIQUE,      -- Electricity, Oil, Labour, Lorry freight, Bank interest
  ledger_id   bigint REFERENCES ledgers(id),
  in_unit_cost boolean NOT NULL DEFAULT true
);

-- ── Bank statements ─────────────────────────────────────────────────────────
CREATE TABLE bank_statements (
  id            bigserial PRIMARY KEY,
  bank_ledger_id bigint NOT NULL REFERENCES ledgers(id),
  period_from   date,
  period_to     date,
  document_id   bigint REFERENCES documents(id),
  created_at    timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE bank_lines (
  id            bigserial PRIMARY KEY,
  statement_id  bigint NOT NULL REFERENCES bank_statements(id) ON DELETE CASCADE,
  line_date     date NOT NULL,
  description   text NOT NULL,
  ref_no        text,                    -- UTR / RTGS ref
  debit         numeric(16,2) NOT NULL DEFAULT 0,
  credit        numeric(16,2) NOT NULL DEFAULT 0,
  balance       numeric(16,2),
  category      text,
  status        text NOT NULL DEFAULT 'unmatched' CHECK (status IN ('unmatched','suggested','matched','ignored')),
  suggestion    jsonb,
  voucher_id    bigint REFERENCES vouchers(id),
  UNIQUE (statement_id, line_date, ref_no, debit, credit)
);

-- ── Views ───────────────────────────────────────────────────────────────────
CREATE VIEW ledger_balances AS
SELECT l.id AS ledger_id, l.name, l.group_id,
       l.opening_balance + COALESCE(SUM(e.amount) FILTER (WHERE v.status = 'active'), 0) AS balance
  FROM ledgers l
  LEFT JOIN voucher_entries e ON e.ledger_id = l.id
  LEFT JOIN vouchers v ON v.id = e.voucher_id
 GROUP BY l.id;

CREATE VIEW po_progress AS
SELECT p.id AS po_id, p.ref_no, p.qty_kg,
       COUNT(ld.id) AS loads,
       COALESCE(SUM(ld.origin_net_kg), 0) AS billed_kg,
       COALESCE(SUM(ld.theni_net_kg), 0) AS received_kg,
       COALESCE(SUM(ld.shortage_kg) FILTER (WHERE ld.shortage_kg > 0), 0) AS short_kg,
       COALESCE(SUM(ld.bill_amount), 0) AS billed_amount
  FROM purchase_orders p LEFT JOIN loads ld ON ld.po_id = p.id AND ld.status <> 'rejected'
 GROUP BY p.id;
