CREATE TABLE purchase_stock_resolutions (
    source_voucher_id bigint NOT NULL REFERENCES vouchers(id),
    item_id bigint NOT NULL REFERENCES stock_items(id),
    godown_id integer NOT NULL REFERENCES godowns(id),
    state text NOT NULL CHECK (state IN ('raw','wip','finished')),
    correction_voucher_id bigint NOT NULL REFERENCES vouchers(id),
    resolution_note text NOT NULL CHECK (length(trim(resolution_note)) > 0),
    reviewed_by bigint NOT NULL REFERENCES users(id),
    reviewed_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (source_voucher_id, item_id, godown_id, state),
    CHECK (source_voucher_id <> correction_voucher_id)
);
