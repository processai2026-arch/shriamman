-- Sales: GST invoice lines (the voucher carries the accounting; lines carry qty, rate and tax for the invoice print and GST returns).
ALTER TABLE vouchers ADD COLUMN vehicle_no text, ADD COLUMN due_date date;

CREATE TABLE sales_lines (
  id          bigserial PRIMARY KEY,
  voucher_id  bigint NOT NULL REFERENCES vouchers(id) ON DELETE CASCADE,
  item_id     bigint NOT NULL REFERENCES stock_items(id),
  hsn         text,
  bags        numeric(12,3) NOT NULL CHECK (bags >= 0),
  kg          numeric(14,3) NOT NULL CHECK (kg > 0),
  rate_per_kg numeric(12,4) NOT NULL CHECK (rate_per_kg >= 0),
  taxable     numeric(16,2) NOT NULL,
  gst_rate    numeric(5,2) NOT NULL DEFAULT 0,
  cgst        numeric(14,2) NOT NULL DEFAULT 0,
  sgst        numeric(14,2) NOT NULL DEFAULT 0,
  igst        numeric(14,2) NOT NULL DEFAULT 0,
  sort        smallint NOT NULL DEFAULT 0
);
CREATE INDEX sales_lines_voucher ON sales_lines (voucher_id);
DO $$ BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'amman_ai_ro') THEN EXECUTE 'GRANT SELECT ON sales_lines TO amman_ai_ro'; END IF;
END $$;
