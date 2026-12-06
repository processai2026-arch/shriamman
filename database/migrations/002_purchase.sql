-- 002 purchase deals (Ref ID), checklist, lorries (loads), documents, cross-checks, exceptions, quality

CREATE SEQUENCE purchase_ref_seq START 3001;

CREATE TABLE purchase_orders (
  id              bigserial PRIMARY KEY,
  ref_no          integer NOT NULL UNIQUE DEFAULT nextval('purchase_ref_seq'),   -- "Ref 3777"
  order_date      date NOT NULL DEFAULT CURRENT_DATE,
  party_ledger_id bigint NOT NULL REFERENCES ledgers(id),
  broker_ledger_id bigint REFERENCES ledgers(id),
  item_id         bigint NOT NULL REFERENCES stock_items(id),
  qty_kg          numeric(14,3) NOT NULL CHECK (qty_kg > 0),
  rate_per_kg     numeric(12,4) NOT NULL CHECK (rate_per_kg > 0),
  rate_input      numeric(14,4),                     -- as said: 9060
  rate_unit       text NOT NULL DEFAULT 'kg' CHECK (rate_unit IN ('kg','qtl','mt')),
  delivery_place  text NOT NULL DEFAULT 'theni' CHECK (delivery_place IN ('theni','spot')),  -- Theni delivery: supplier pays freight
  spot_location   text,                              -- "Chennai camp"
  delivery_mode   text CHECK (delivery_mode IN ('break_bulk','container','direct_godown')),
  payment_terms   text NOT NULL DEFAULT 'advance' CHECK (payment_terms IN ('advance','against_lr','cad','credit')),
  credit_days     integer,
  delivery_from   date,
  delivery_to     date,
  cd_percent      numeric(5,2) NOT NULL DEFAULT 0 CHECK (cd_percent BETWEEN 0 AND 10),
  status          text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','open','complete','settled','cancelled')),
  source          text NOT NULL DEFAULT 'form' CHECK (source IN ('form','voice','photo','agent','import')),
  voice_document_id bigint,
  note            text,
  last_activity_at timestamptz NOT NULL DEFAULT now(),
  created_by      bigint REFERENCES users(id),
  created_at      timestamptz NOT NULL DEFAULT now(),
  CHECK (delivery_to IS NULL OR delivery_from IS NULL OR delivery_to >= delivery_from)
);
CREATE INDEX purchase_orders_party ON purchase_orders (party_ledger_id, status);

-- Every change of rate / qty / dates up to settlement (BRD FR-1.2): rate 92 → 91, +25 MT ...
CREATE TABLE po_revisions (
  id          bigserial PRIMARY KEY,
  po_id       bigint NOT NULL REFERENCES purchase_orders(id) ON DELETE CASCADE,
  field       text NOT NULL,
  old_value   text,
  new_value   text,
  reason      text,
  by_user     bigint REFERENCES users(id),
  at          timestamptz NOT NULL DEFAULT now()
);

-- The permanent 10-12 point checklist attached to each deal (from the video)
CREATE TABLE checklist_templates (
  key         text PRIMARY KEY,
  label       text NOT NULL,
  hint        text,
  sort        smallint NOT NULL,
  is_active   boolean NOT NULL DEFAULT true
);
CREATE TABLE po_checklist (
  po_id       bigint NOT NULL REFERENCES purchase_orders(id) ON DELETE CASCADE,
  key         text NOT NULL REFERENCES checklist_templates(key),
  label       text NOT NULL,
  value       text,
  status      text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','ok','issue','na')),
  PRIMARY KEY (po_id, key)
);

CREATE TABLE loads (
  id              bigserial PRIMARY KEY,
  po_id           bigint NOT NULL REFERENCES purchase_orders(id),
  load_no         smallint NOT NULL,                 -- Load 4 of Ref 3777
  vehicle_no      text NOT NULL CHECK (vehicle_no = upper(regexp_replace(vehicle_no, '\s', '', 'g'))),
  transporter_id  bigint REFERENCES transporters(id),
  bill_no         text,
  bill_date       date,
  proforma_no     text,
  bags            integer CHECK (bags >= 0),
  origin_net_kg   numeric(14,3) CHECK (origin_net_kg >= 0),
  origin_at       timestamptz,
  theni_net_kg    numeric(14,3) CHECK (theni_net_kg >= 0),
  theni_at        timestamptz,
  shortage_kg     numeric(14,3) GENERATED ALWAYS AS (origin_net_kg - theni_net_kg) STORED,
  bill_rate_per_kg numeric(12,4),
  bill_amount     numeric(16,2),
  freight_amount  numeric(14,2),
  lr_no           text,
  bag_count_source text NOT NULL DEFAULT 'manual' CHECK (bag_count_source IN ('manual','document','cctv')),
  godown_id       integer REFERENCES godowns(id),
  status          text NOT NULL DEFAULT 'arriving' CHECK (status IN ('arriving','reading','needs_you','accepted','posted','rejected')),
  accepted_by     text CHECK (accepted_by IN ('auto','owner')),
  created_at      timestamptz NOT NULL DEFAULT now(),
  UNIQUE (po_id, load_no)
);
CREATE INDEX loads_vehicle ON loads (vehicle_no);

CREATE TABLE documents (
  id            bigserial PRIMARY KEY,
  po_id         bigint REFERENCES purchase_orders(id),
  load_id       bigint REFERENCES loads(id),
  doc_type      text NOT NULL DEFAULT 'unknown' CHECK (doc_type IN (
                  'unknown','bill_of_supply','tax_invoice','proforma','origin_weighbridge','theni_weighbridge',
                  'lorry_receipt','declaration_194c','rc','gps_photo','mill_voucher','bank_page','material_report',
                  'purchase_register','settlement_sheet','bank_statement','voice_note','other')),
  file_path     text NOT NULL,          -- under storage/, never public
  original_name text,
  mime          text NOT NULL,
  size_bytes    bigint,
  page_no       smallint,               -- page of a bundle PDF
  parent_id     bigint REFERENCES documents(id),
  sha256        text NOT NULL,
  source        text NOT NULL DEFAULT 'upload' CHECK (source IN ('upload','share','camera','email','agent')),
  status        text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','reading','read','failed','redacted')),
  fields        jsonb,                  -- extracted values (sensitive ids already redacted)
  confidence    numeric(4,3),
  error         text,
  uploaded_by   bigint REFERENCES users(id),
  created_at    timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX documents_load ON documents (load_id);
CREATE UNIQUE INDEX documents_same_file ON documents (sha256, coalesce(page_no, 0));

CREATE TABLE cross_checks (
  id          bigserial PRIMARY KEY,
  load_id     bigint NOT NULL REFERENCES loads(id) ON DELETE CASCADE,
  check_key   text NOT NULL,            -- lorry_number, declaration, commodity, bill_vs_proforma, travel_time, gps_photo, theni_weight, rate
  found       text,
  result      text NOT NULL CHECK (result IN ('match','warn','mismatch','missing')),
  detail      jsonb,
  checked_at  timestamptz NOT NULL DEFAULT now(),
  UNIQUE (load_id, check_key)
);

-- Yes / No / Alter decisions (BRD FR-2.2), with undo through audit_log
CREATE TABLE exceptions (
  id            bigserial PRIMARY KEY,
  po_id         bigint REFERENCES purchase_orders(id),
  load_id       bigint REFERENCES loads(id),
  kind          text NOT NULL CHECK (kind IN ('weight_shortage','rate_difference','gps_missing','quality','yield','duplicate_freight','other')),
  amount        numeric(16,2),
  detail        jsonb,
  status        text NOT NULL DEFAULT 'open' CHECK (status IN ('open','yes','no','alter')),
  decided_by    bigint REFERENCES users(id),
  decided_at    timestamptz,
  decision_note text,
  alter_values  jsonb,
  created_at    timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX exceptions_open ON exceptions (status) WHERE status = 'open';

-- Material Report (mill's quality sheet)
CREATE TABLE quality_checks (
  id            bigserial PRIMARY KEY,
  load_id       bigint REFERENCES loads(id),
  check_date    date NOT NULL,
  party_ledger_id bigint REFERENCES ledgers(id),
  bill_no       text,
  material_from text,
  vehicle_no    text,
  origin_kg     numeric(14,3),
  theni_kg      numeric(14,3),
  mesh6_g       numeric(8,2),           -- per 1 kg sample
  mesh4_g       numeric(8,2),
  mesh_size_alt smallint,               -- 5 when "5 no mesh" was used
  moisture_pct  numeric(5,2),
  quality_notes text,                   -- often Tamil
  flour_note    text,
  outturn_min   numeric(5,2),
  outturn_max   numeric(5,2),
  document_id   bigint REFERENCES documents(id),
  created_at    timestamptz NOT NULL DEFAULT now()
);

-- Deductions chart before payment (BRD FR-2.3)
CREATE TABLE deduction_charts (
  id            bigserial PRIMARY KEY,
  po_id         bigint NOT NULL REFERENCES purchase_orders(id),
  party_ledger_id bigint NOT NULL REFERENCES ledgers(id),
  status        text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','approved','cancelled')),
  approved_by   bigint REFERENCES users(id),
  approved_at   timestamptz,
  debit_note_voucher_id bigint,
  created_at    timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE deduction_lines (
  id            bigserial PRIMARY KEY,
  chart_id      bigint NOT NULL REFERENCES deduction_charts(id) ON DELETE CASCADE,
  kind          text NOT NULL CHECK (kind IN ('cash_discount','lorry_freight','weight_shortage','quality','advance_adjust','tds','other')),
  label         text NOT NULL,
  basis         text,
  amount        numeric(16,2) NOT NULL CHECK (amount >= 0),
  applied       boolean NOT NULL DEFAULT true,
  source_ref    jsonb
);
