CREATE TABLE purchase_bank_allocations (
    voucher_id bigint NOT NULL REFERENCES vouchers(id),
    source_voucher_id bigint NOT NULL REFERENCES vouchers(id),
    po_id bigint NOT NULL REFERENCES purchase_orders(id),
    amount numeric(15,2) NOT NULL CHECK (amount > 0),
    PRIMARY KEY (voucher_id, source_voucher_id)
);

CREATE INDEX purchase_bank_allocations_source ON purchase_bank_allocations (source_voucher_id);
