ALTER TABLE bank_statements
    ADD COLUMN review_required boolean NOT NULL DEFAULT false,
    ADD COLUMN source_name text,
    ADD COLUMN source_fingerprint text;

ALTER TABLE bank_lines
    ADD COLUMN source_page integer CHECK (source_page > 0),
    ADD COLUMN review_po_id bigint REFERENCES purchase_orders(id),
    ADD COLUMN review_ledger_id bigint REFERENCES ledgers(id),
    ADD COLUMN review_record jsonb;

CREATE INDEX bank_statements_ledger_review ON bank_statements (bank_ledger_id);
CREATE INDEX voucher_entries_voucher_ledger_review ON voucher_entries (voucher_id, ledger_id);
CREATE INDEX bank_lines_voucher_review ON bank_lines (voucher_id) WHERE voucher_id IS NOT NULL;

CREATE TABLE bank_reconciliation_locks (
    bank_ledger_id bigint NOT NULL REFERENCES ledgers(id),
    lock_date date NOT NULL,
    granularity text NOT NULL CHECK (granularity IN ('day', 'month')),
    PRIMARY KEY (bank_ledger_id, lock_date, granularity),
    CHECK (granularity = 'day' OR EXTRACT(DAY FROM lock_date) = 1)
);
