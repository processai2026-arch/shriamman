-- 045 ERP accounting, evidence, settlement, freight, stock & document integrity fixes

-- H11: Persist manual posting policy on the load so background/quality checks never auto-post it.
ALTER TABLE loads
  ADD COLUMN require_manual_post boolean NOT NULL DEFAULT false,
  ADD COLUMN approval_policy text CHECK (approval_policy IS NULL OR approval_policy IN ('auto', 'manual')),
  ADD COLUMN bill_tax_amount numeric(14,2) CHECK (bill_tax_amount IS NULL OR bill_tax_amount >= 0);

-- H14: Track explicit owner short-closure and settled timestamp on purchase orders.
ALTER TABLE purchase_orders
  ADD COLUMN short_closed_at timestamptz,
  ADD COLUMN short_closed_by bigint REFERENCES users(id),
  ADD COLUMN short_close_reason text,
  ADD COLUMN settled_at timestamptz,
  ADD CONSTRAINT purchase_orders_short_close_check CHECK (
    (short_closed_at IS NULL AND short_closed_by IS NULL AND short_close_reason IS NULL)
    OR (short_closed_at IS NOT NULL AND short_closed_by IS NOT NULL
        AND short_close_reason IS NOT NULL AND length(trim(short_close_reason)) > 0)
  );

-- H12: Support multiple logical documents on the same photo/page via item_no (versioned on re-read).
ALTER TABLE documents ADD COLUMN item_no smallint NOT NULL DEFAULT 1 CHECK (item_no >= 1);
DROP INDEX IF EXISTS documents_same_file;
CREATE UNIQUE INDEX documents_same_file ON documents (sha256, coalesce(page_no, 0)) WHERE parent_id IS NULL;
CREATE UNIQUE INDEX documents_child_item ON documents (parent_id, coalesce(page_no, 0), item_no)
  WHERE parent_id IS NOT NULL AND evidence_superseded_at IS NULL;

-- H20: Key active freight duplicates by load_id and normalized (vehicle_no, lr_no), not (vehicle_no, po_id).
DROP INDEX IF EXISTS freight_once_per_lorry_per_deal;
DROP INDEX IF EXISTS freight_lr_once;
CREATE UNIQUE INDEX freight_once_per_load ON freight_bookings (load_id) WHERE status = 'active' AND load_id IS NOT NULL;
CREATE UNIQUE INDEX freight_lr_once ON freight_bookings (upper(trim(vehicle_no)), upper(trim(lr_no)))
  WHERE status = 'active' AND lr_no IS NOT NULL AND trim(lr_no) <> '';

-- H22: Allow unlinking payment evidence on voucher cancellation while keeping audit history.
ALTER TABLE purchase_payment_evidence DROP CONSTRAINT IF EXISTS purchase_payment_evidence_pkey;
ALTER TABLE purchase_payment_evidence DROP CONSTRAINT IF EXISTS purchase_payment_evidence_voucher_id_key;
ALTER TABLE purchase_payment_evidence
  ADD COLUMN id bigserial PRIMARY KEY,
  ADD COLUMN active boolean NOT NULL DEFAULT true,
  ADD COLUMN unlinked_at timestamptz,
  ADD COLUMN unlinked_reason text;
CREATE UNIQUE INDEX purchase_payment_evidence_active_doc ON purchase_payment_evidence (document_id) WHERE active;
CREATE UNIQUE INDEX purchase_payment_evidence_active_voucher ON purchase_payment_evidence (voucher_id) WHERE active;

ALTER TABLE bank_lines
  ADD COLUMN unwind_note text,
  ADD COLUMN last_voucher_id bigint REFERENCES vouchers(id);

-- H19: Auditable 194Q TDS adjustment notices when an earlier purchase voucher is cancelled or opening basis changes.
CREATE TABLE purchase_tds_adjustments (
  id bigserial PRIMARY KEY,
  cancelled_source_voucher_id bigint REFERENCES vouchers(id),
  affected_source_voucher_id bigint NOT NULL REFERENCES vouchers(id),
  po_id bigint NOT NULL REFERENCES purchase_orders(id),
  supplier_key text NOT NULL,
  fiscal_year text NOT NULL,
  previous_tax_due numeric(16,2) NOT NULL,
  recalculated_tax_due numeric(16,2) NOT NULL,
  excess_tds numeric(16,2) NOT NULL,
  status text NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'adjusted', 'waived', 'superseded')),
  note text NOT NULL,
  adjustment_voucher_id bigint REFERENCES vouchers(id),
  resolved_by bigint REFERENCES users(id),
  resolved_at timestamptz,
  resolution_note text,
  created_by bigint REFERENCES users(id),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX purchase_tds_adjustments_supplier_fy ON purchase_tds_adjustments (supplier_key, fiscal_year, status);

-- C7: Explicit owner total-loss exception fields for milling batches.
ALTER TABLE milling_batches
  ADD COLUMN total_loss_approved boolean NOT NULL DEFAULT false,
  ADD COLUMN loss_reason text,
  ADD COLUMN loss_approved_by bigint REFERENCES users(id),
  ADD CONSTRAINT milling_batches_total_loss_check CHECK (
    (NOT total_loss_approved AND loss_approved_by IS NULL)
    OR (total_loss_approved AND loss_approved_by IS NOT NULL
        AND loss_reason IS NOT NULL AND length(trim(loss_reason)) > 0)
  );

-- H24: Track physical count adjustments against raw lots for 100% reconciliation.
CREATE TABLE stock_count_lot_allocations (
  id bigserial PRIMARY KEY,
  count_id bigint NOT NULL REFERENCES stock_counts(id) ON DELETE CASCADE,
  item_id bigint NOT NULL REFERENCES stock_items(id),
  load_id bigint REFERENCES loads(id),
  direction smallint NOT NULL CHECK (direction IN (-1, 1)),
  bags numeric(12,3) NOT NULL DEFAULT 0,
  kg numeric(14,3) NOT NULL CHECK (kg > 0)
);
CREATE INDEX stock_count_lot_allocations_count ON stock_count_lot_allocations (count_id, item_id);

-- H23: Standard Input GST ledgers for taxable inward purchase bills.
INSERT INTO ledgers (name, group_id)
SELECT n, g.id FROM (VALUES ('Input CGST'), ('Input SGST'), ('Input IGST')) AS x(n)
JOIN ledger_groups g ON g.name = 'Duties & Taxes'
ON CONFLICT (name) DO NOTHING;

DO $$
BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'amman_ai_ro') THEN
    GRANT SELECT ON purchase_tds_adjustments, stock_count_lot_allocations TO amman_ai_ro;
  END IF;
END $$;
