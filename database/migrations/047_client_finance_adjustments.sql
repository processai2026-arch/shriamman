-- A supplier may give back a credit on one or more later purchase bills.
CREATE TABLE po_rate_adjustments (
    id                   bigserial PRIMARY KEY,
    po_id                bigint NOT NULL REFERENCES purchase_orders(id) ON DELETE CASCADE,
    party_ledger_id      bigint NOT NULL REFERENCES ledgers(id),
    kind                 text NOT NULL DEFAULT 'resale_profit_credit'
                         CHECK (kind IN ('resale_profit_credit','rate_credit','quality_offset','other')),
    resold_kg            numeric(14,3) CHECK (resold_kg > 0),
    resale_rate          numeric(12,4) CHECK (resale_rate > 0),
    profit_credit_inr    numeric(14,2) NOT NULL CHECK (profit_credit_inr > 0),
    target_kg            numeric(14,3) CHECK (target_kg > 0),
    adjusted_rate_per_kg numeric(12,4) CHECK (adjusted_rate_per_kg > 0),
    remaining_credit_inr numeric(14,2) NOT NULL CHECK (remaining_credit_inr BETWEEN 0 AND profit_credit_inr),
    applied_load_id      bigint REFERENCES loads(id) ON DELETE SET NULL,
    reason               text NOT NULL CHECK (length(trim(reason)) > 0),
    status               text NOT NULL DEFAULT 'active'
                         CHECK (status IN ('active','partially_applied','applied','cancelled')),
    created_by           bigint REFERENCES users(id),
    approved_by          bigint REFERENCES users(id),
    approved_at          timestamptz,
    created_at           timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX po_rate_adjustments_deal ON po_rate_adjustments (po_id, status);
CREATE INDEX po_rate_adjustments_supplier ON po_rate_adjustments (party_ledger_id);

-- Keep each part separately so cancelling any one lorry restores just its share.
CREATE TABLE po_rate_adjustment_applications (
    load_id         bigint PRIMARY KEY REFERENCES loads(id),
    adjustment_id   bigint NOT NULL REFERENCES po_rate_adjustments(id) ON DELETE CASCADE,
    credit_used_inr numeric(14,2) NOT NULL CHECK (credit_used_inr > 0),
    applied_at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX po_rate_applications_credit ON po_rate_adjustment_applications (adjustment_id);

ALTER TABLE bank_lines
    ADD COLUMN tranche_kg numeric(14,3) CHECK (tranche_kg > 0),
    ADD COLUMN allocation_note text,
    ADD COLUMN prompted_at timestamptz;
ALTER TABLE vouchers ADD COLUMN tranche_kg numeric(14,3) CHECK (tranche_kg > 0);
CREATE INDEX bank_lines_pending_supplier ON bank_lines (line_date, id)
    WHERE debit > 0 AND status IN ('unmatched','suggested');

-- Agreed, unbooked recoveries. A receipt / adjustment is recorded in the books separately.
CREATE TABLE supplier_disputes (
    id                    bigserial PRIMARY KEY,
    party_ledger_id       bigint NOT NULL REFERENCES ledgers(id),
    po_id                 bigint REFERENCES purchase_orders(id),
    load_id               bigint REFERENCES loads(id),
    exception_id          bigint REFERENCES exceptions(id),
    amount_inr            numeric(14,2) NOT NULL CHECK (amount_inr > 0),
    settled_amount_inr    numeric(14,2) NOT NULL DEFAULT 0 CHECK (settled_amount_inr BETWEEN 0 AND amount_inr),
    reason                text NOT NULL CHECK (length(trim(reason)) > 0),
    status                text NOT NULL DEFAULT 'agreed_pending_receipt'
                          CHECK (status IN ('agreed_pending_receipt','partially_settled','settled','cancelled')),
    last_reminded_at      timestamptz,
    settled_at            timestamptz,
    settlement_voucher_id bigint REFERENCES vouchers(id),
    settlement_note       text,
    created_by            bigint REFERENCES users(id),
    created_at            timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX supplier_disputes_party ON supplier_disputes (party_ledger_id, status);
CREATE INDEX supplier_disputes_po ON supplier_disputes (po_id) WHERE po_id IS NOT NULL;
CREATE UNIQUE INDEX supplier_dispute_claim ON supplier_disputes (exception_id)
    WHERE exception_id IS NOT NULL AND status <> 'cancelled';

-- One dispute can be paid in instalments. Reversing a linked voucher reopens just that instalment.
CREATE TABLE supplier_dispute_settlements (
    id          bigserial PRIMARY KEY,
    dispute_id  bigint NOT NULL REFERENCES supplier_disputes(id),
    voucher_id  bigint REFERENCES vouchers(id),
    amount_inr  numeric(14,2) NOT NULL CHECK (amount_inr > 0),
    method      text NOT NULL CHECK (method IN ('receipt','next_bill_offset')),
    note        text,
    created_by  bigint NOT NULL REFERENCES users(id),
    created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX supplier_settlements_dispute ON supplier_dispute_settlements (dispute_id);
CREATE UNIQUE INDEX supplier_settlements_voucher ON supplier_dispute_settlements (dispute_id, voucher_id)
    WHERE voucher_id IS NOT NULL;

-- A ledger can have a receivable even when there is no dispute to timestamp.
CREATE TABLE supplier_receivable_reminders (
    party_ledger_id  bigint PRIMARY KEY REFERENCES ledgers(id) ON DELETE CASCADE,
    last_reminded_at timestamptz NOT NULL
);

INSERT INTO rules (key, value, label) VALUES
    ('advance_safety_holdback_pct', '0', 'Suggested safety holdback on supplier advances, %'),
    ('dispute_followup_interval_hours', '24', 'Supplier receivable follow-up interval, hours')
ON CONFLICT (key) DO NOTHING;

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'amman_ai_ro') THEN
        GRANT SELECT ON po_rate_adjustments, po_rate_adjustment_applications, supplier_disputes,
            supplier_dispute_settlements, supplier_receivable_reminders TO amman_ai_ro;
    END IF;
END $$;
