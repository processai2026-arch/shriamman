ALTER TABLE purchase_orders
    ADD COLUMN cash_discount_mode text NOT NULL DEFAULT 'deal'
    CHECK (cash_discount_mode IN ('deal','payment','off'));

CREATE TABLE purchase_payment_discounts (
    payment_voucher_id bigint PRIMARY KEY REFERENCES vouchers(id),
    discount_voucher_id bigint UNIQUE NOT NULL REFERENCES vouchers(id),
    basis_amount numeric(16,2) NOT NULL CHECK (basis_amount > 0),
    rate_pct numeric(6,3) NOT NULL CHECK (rate_pct > 0 AND rate_pct <= 10),
    amount numeric(16,2) NOT NULL CHECK (amount > 0),
    approved_by bigint NOT NULL REFERENCES users(id)
);

ALTER TABLE deduction_lines DROP CONSTRAINT deduction_lines_kind_check;
ALTER TABLE deduction_lines ADD CONSTRAINT deduction_lines_kind_check
    CHECK (kind IN ('bill','cash_discount','payment_discount','lorry_freight','weight_shortage','rate_difference',
        'quality','advance_adjust','payment','receipt','tds','other'));

CREATE TABLE purchase_tds_openings (
    supplier_key text NOT NULL,
    fiscal_year text NOT NULL,
    party_ledger_id bigint NOT NULL REFERENCES ledgers(id),
    purchase_basis numeric(16,2) NOT NULL CHECK (purchase_basis >= 0),
    deducted numeric(16,2) NOT NULL CHECK (deducted >= 0),
    note text NOT NULL,
    updated_by bigint NOT NULL REFERENCES users(id),
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (supplier_key, fiscal_year)
);

CREATE TABLE purchase_tds_events (
    source_voucher_id bigint PRIMARY KEY REFERENCES vouchers(id),
    po_id bigint NOT NULL REFERENCES purchase_orders(id),
    supplier_key text NOT NULL,
    fiscal_year text NOT NULL,
    event_date date NOT NULL,
    gross numeric(16,2) NOT NULL CHECK (gross > 0),
    purchase_basis numeric(16,2) NOT NULL CHECK (purchase_basis >= 0 AND purchase_basis <= gross),
    tax_due numeric(16,2) NOT NULL CHECK (tax_due >= 0),
    journal_id bigint UNIQUE REFERENCES vouchers(id)
);

CREATE INDEX purchase_tds_events_fiscal ON purchase_tds_events (supplier_key, fiscal_year);
