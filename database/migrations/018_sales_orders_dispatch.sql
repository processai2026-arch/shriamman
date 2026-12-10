ALTER TABLE ledgers ADD COLUMN credit_limit numeric(16,2) CHECK (credit_limit >= 0);

CREATE TABLE sales_order_numbers (
  financial_year text PRIMARY KEY,
  last_no         bigint NOT NULL CHECK (last_no > 0)
);

CREATE TABLE sales_orders (
  id                 bigserial PRIMARY KEY,
  financial_year     text NOT NULL,
  order_no           bigint NOT NULL CHECK (order_no > 0),
  order_date         date NOT NULL,
  customer_ledger_id bigint NOT NULL REFERENCES ledgers(id),
  delivery_date      date CHECK (delivery_date >= order_date),
  delivery_place     text,
  status             text NOT NULL DEFAULT 'draft'
                     CHECK (status IN ('draft','confirmed','part_dispatched','dispatched','cancelled')),
  taken_by           bigint NOT NULL REFERENCES users(id),
  note               text,
  UNIQUE (financial_year, order_no)
);
CREATE INDEX sales_orders_taken_by ON sales_orders (taken_by, id DESC);

CREATE TABLE sales_order_lines (
  id            bigserial PRIMARY KEY,
  order_id      bigint NOT NULL REFERENCES sales_orders(id),
  item_id       bigint NOT NULL REFERENCES stock_items(id),
  bags          numeric(12,3) NOT NULL CHECK (bags >= 0),
  kg            numeric(14,3) NOT NULL CHECK (kg > 0),
  rate_per_kg   numeric(12,4) NOT NULL CHECK (rate_per_kg >= 0),
  note          text
);
CREATE INDEX sales_order_lines_order ON sales_order_lines (order_id, id);

CREATE TABLE customer_visits (
  id                 bigserial PRIMARY KEY,
  visit_date         date NOT NULL,
  customer_ledger_id bigint NOT NULL REFERENCES ledgers(id),
  visited_by         bigint NOT NULL REFERENCES users(id),
  note               text NOT NULL,
  next_visit         date CHECK (next_visit >= visit_date),
  latitude           numeric(9,6) CHECK (latitude BETWEEN -90 AND 90),
  longitude          numeric(9,6) CHECK (longitude BETWEEN -180 AND 180),
  CHECK ((latitude IS NULL) = (longitude IS NULL))
);
CREATE INDEX customer_visits_visited_by ON customer_visits (visited_by, visit_date DESC);

CREATE TABLE dispatches (
  id               bigserial PRIMARY KEY,
  order_id         bigint NOT NULL REFERENCES sales_orders(id),
  dispatch_date    date NOT NULL,
  vehicle_no       text NOT NULL,
  driver_phone     text,
  bag_count_source text NOT NULL DEFAULT 'manual' CHECK (bag_count_source IN ('manual','cctv')),
  status           text NOT NULL DEFAULT 'loaded' CHECK (status IN ('loaded','invoiced','cancelled')),
  loaded_by        bigint NOT NULL REFERENCES users(id),
  stock_voucher_id bigint NOT NULL UNIQUE REFERENCES vouchers(id)
);
CREATE INDEX dispatches_order ON dispatches (order_id, id);

CREATE TABLE dispatch_lines (
  id            bigserial PRIMARY KEY,
  dispatch_id   bigint NOT NULL REFERENCES dispatches(id),
  order_line_id bigint NOT NULL REFERENCES sales_order_lines(id),
  bags          numeric(12,3) NOT NULL CHECK (bags >= 0),
  kg            numeric(14,3) NOT NULL CHECK (kg > 0),
  UNIQUE (dispatch_id, order_line_id)
);
CREATE INDEX dispatch_lines_order_line ON dispatch_lines (order_line_id);

ALTER TABLE vouchers ADD COLUMN dispatch_id bigint REFERENCES dispatches(id);
CREATE UNIQUE INDEX vouchers_active_dispatch ON vouchers (dispatch_id) WHERE status = 'active' AND dispatch_id IS NOT NULL;

DO $$ BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'amman_ai_ro') THEN
    EXECUTE 'GRANT SELECT ON sales_order_numbers, sales_orders, sales_order_lines, dispatches, dispatch_lines, customer_visits TO amman_ai_ro';
  END IF;
END $$;
