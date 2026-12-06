-- 001 core: company, users, audit, rules, notifications, jobs, masters (Tally terms)

CREATE EXTENSION IF NOT EXISTS pg_trgm;

CREATE TABLE company (
  id            smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),
  name          text NOT NULL,
  address       text,
  gstin         text,
  pan           text,
  fssai         text,
  state_name    text DEFAULT 'Tamil Nadu',
  state_code    text DEFAULT '33',
  email         text,
  phone         text,
  fy_start      date NOT NULL DEFAULT '2026-04-01',
  books_from    date NOT NULL DEFAULT '2026-04-01',
  updated_at    timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE users (
  id            bigserial PRIMARY KEY,
  name          text NOT NULL,
  login         text NOT NULL UNIQUE,
  password_hash text NOT NULL,
  role          text NOT NULL CHECK (role IN ('owner','manager','accountant','mill','store','sales','super_admin')),
  phone         text,
  email         text,
  is_active     boolean NOT NULL DEFAULT true,
  token_version integer NOT NULL DEFAULT 1,
  created_at    timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE audit_log (
  id          bigserial PRIMARY KEY,
  at          timestamptz NOT NULL DEFAULT now(),
  user_id     bigint REFERENCES users(id),
  via         text NOT NULL DEFAULT 'screen' CHECK (via IN ('screen','agent','auto','import','system')),
  action      text NOT NULL,
  entity      text NOT NULL,
  entity_id   bigint,
  before      jsonb,
  after       jsonb,
  note        text
);
CREATE INDEX audit_log_entity ON audit_log (entity, entity_id);
CREATE INDEX audit_log_at ON audit_log (at DESC);

-- Tolerances and defaults the owner can change without a code change (BRD FR-2.1)
CREATE TABLE rules (
  key         text PRIMARY KEY,
  value       jsonb NOT NULL,
  label       text NOT NULL,
  updated_by  bigint REFERENCES users(id),
  updated_at  timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE notifications (
  id          bigserial PRIMARY KEY,
  user_id     bigint REFERENCES users(id),
  role        text,
  kind        text NOT NULL,
  title       text NOT NULL,
  body        text,
  link        text,
  severity    text NOT NULL DEFAULT 'info' CHECK (severity IN ('info','warn','alert')),
  read_at     timestamptz,
  created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX notifications_unread ON notifications (user_id, read_at);

CREATE TABLE jobs (
  id          bigserial PRIMARY KEY,
  kind        text NOT NULL,
  payload     jsonb NOT NULL DEFAULT '{}',
  status      text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','running','done','failed')),
  attempts    integer NOT NULL DEFAULT 0,
  run_after   timestamptz NOT NULL DEFAULT now(),
  last_error  text,
  created_at  timestamptz NOT NULL DEFAULT now(),
  finished_at timestamptz
);
CREATE INDEX jobs_pick ON jobs (status, run_after);

-- ── Masters ──────────────────────────────────────────────────────────────────
CREATE TABLE ledger_groups (
  id          serial PRIMARY KEY,
  name        text NOT NULL UNIQUE,
  parent_id   integer REFERENCES ledger_groups(id),
  nature      text NOT NULL CHECK (nature IN ('assets','liabilities','income','expenses')),
  is_reserved boolean NOT NULL DEFAULT false
);

CREATE TABLE ledgers (
  id              bigserial PRIMARY KEY,
  name            text NOT NULL UNIQUE,          -- Tally name, e.g. "Chennai - Mach Impex"
  place           text,
  party_name      text,
  group_id        integer NOT NULL REFERENCES ledger_groups(id),
  gstin           text,
  pan             text,
  phone           text,
  email           text,
  address         text,
  state_name      text,
  credit_days     integer,
  is_broker       boolean NOT NULL DEFAULT false,
  bill_wise       boolean NOT NULL DEFAULT false,
  opening_balance numeric(16,2) NOT NULL DEFAULT 0, -- + = Dr, - = Cr
  is_active       boolean NOT NULL DEFAULT true,
  created_at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ledgers_name_trgm ON ledgers USING gin (name gin_trgm_ops);
CREATE INDEX ledgers_pan ON ledgers (pan);

CREATE TABLE units (
  id          serial PRIMARY KEY,
  symbol      text NOT NULL UNIQUE,      -- Bag, kgs, Qtl, MT
  name        text NOT NULL,
  decimals    smallint NOT NULL DEFAULT 2
);

CREATE TABLE stock_groups (
  id          serial PRIMARY KEY,
  name        text NOT NULL UNIQUE,
  parent_id   integer REFERENCES stock_groups(id)
);

CREATE TABLE godowns (
  id          serial PRIMARY KEY,
  name        text NOT NULL UNIQUE,
  is_active   boolean NOT NULL DEFAULT true
);

-- kind: raw (urad in), finished (dal), byproduct (split, husk/pattai, kurunai, dust), packing, trading
CREATE TABLE stock_items (
  id            bigserial PRIMARY KEY,
  name          text NOT NULL UNIQUE,        -- Tally name, e.g. "50kgs Faq Orid", "30kgs Orid Dhall (Split)"
  stock_group_id integer REFERENCES stock_groups(id),
  kind          text NOT NULL CHECK (kind IN ('raw','finished','byproduct','packing','trading')),
  commodity     text NOT NULL,               -- Urad / Orid, Toor, Moong ...
  grade         text,                        -- FAQ, SQ, Nadu, Machine cleaned
  brand         text,                        -- Dolphin, Camel, White Bag
  pack_kg       numeric(8,3),                -- 50, 30, 25; null = loose
  unit_id       integer NOT NULL REFERENCES units(id),
  alt_unit_id   integer REFERENCES units(id), -- kgs
  hsn           text,
  gst_rate      numeric(5,2) NOT NULL DEFAULT 0 CHECK (gst_rate BETWEEN 0 AND 40),
  reorder_bags  numeric(12,2),
  is_active     boolean NOT NULL DEFAULT true,
  created_at    timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX stock_items_name_trgm ON stock_items USING gin (name gin_trgm_ops);

CREATE TABLE voucher_types (
  id          serial PRIMARY KEY,
  name        text NOT NULL UNIQUE,         -- "GST PURCHASE", "Payment", "Processing" ...
  base_type   text NOT NULL CHECK (base_type IN (
                'Purchase','Sales','Payment','Receipt','Journal','Contra','Debit Note','Credit Note',
                'Stock Journal','Physical Stock','Receipt Note','Delivery Note','Rejections In','Rejections Out',
                'Memorandum','Reversing Journal')),
  shortcut    text,                         -- F9, Alt+F7 ...
  is_inventory boolean NOT NULL DEFAULT false,
  prefix      text,
  next_no     integer NOT NULL DEFAULT 1,
  is_active   boolean NOT NULL DEFAULT true
);

-- Transporters, their yearly 194C(6) declarations and the vehicles listed on them
CREATE TABLE transporters (
  id          bigserial PRIMARY KEY,
  name        text NOT NULL,
  owner_name  text,
  pan         text,
  phone       text,
  ledger_id   bigint REFERENCES ledgers(id),
  bank_name   text,
  bank_ifsc   text,
  bank_acct_last4 text,                      -- full number never stored in clear
  bank_acct_enc   bytea,
  created_at  timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE vehicles (
  id            bigserial PRIMARY KEY,
  regn_no       text NOT NULL UNIQUE CHECK (regn_no = upper(regexp_replace(regn_no, '\s', '', 'g'))),
  owner_name    text,
  transporter_id bigint REFERENCES transporters(id),
  regn_date     date,
  created_at    timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE tds_declarations_194c (
  id            bigserial PRIMARY KEY,
  transporter_id bigint NOT NULL REFERENCES transporters(id),
  fy            text NOT NULL,               -- "2026-27"
  declarant     text,
  pan           text NOT NULL,
  max_vehicles  smallint,
  vehicles      text[] NOT NULL DEFAULT '{}', -- normalised regn nos
  signed_on     date,
  document_id   bigint,
  created_at    timestamptz NOT NULL DEFAULT now(),
  UNIQUE (transporter_id, fy)
);
