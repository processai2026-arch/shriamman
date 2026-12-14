-- 049 Lorry controls, QC zero-price role, Problem Box + Watchlist, Ultra Scanner, Tare/Gross +-50 kg, 4 GPS & Staff KPI

-- 1. Allow 'qc' role on users
ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check;
ALTER TABLE users ADD CONSTRAINT users_role_check
  CHECK (role IN ('owner','manager','accountant','mill','store','sales','qc','super_admin'));

-- 2. Structured QC inspection reports (zero price visibility for QC role)
CREATE TABLE qc_reports (
  id BIGSERIAL PRIMARY KEY,
  load_id BIGINT NOT NULL REFERENCES loads(id) ON DELETE CASCADE,
  inspected_by BIGINT NOT NULL REFERENCES users(id),
  inspected_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  status TEXT NOT NULL CHECK (status IN ('ok','issues_found')),
  origin_weight_kg NUMERIC(14,3),
  theni_weight_kg NUMERIC(14,3),
  shortage_kg NUMERIC(14,3) NOT NULL DEFAULT 0,
  permissible_shortage_kg NUMERIC(14,3) NOT NULL DEFAULT 50,
  claimable_shortage_kg NUMERIC(14,3) NOT NULL DEFAULT 0,
  defects_json JSONB NOT NULL DEFAULT '{}'::jsonb,
  suggested_deduction_per_kg NUMERIC(10,2),
  notes TEXT,
  photo_doc_ids JSONB NOT NULL DEFAULT '[]'::jsonb,
  owner_notified_at TIMESTAMPTZ,
  owner_reviewed_by BIGINT REFERENCES users(id),
  owner_reviewed_at TIMESTAMPTZ,
  claim_exception_id BIGINT REFERENCES exceptions(id) ON DELETE SET NULL
);
CREATE INDEX qc_reports_load ON qc_reports (load_id, id DESC);

-- 3. Problem Creating Box (lorry incidents) & Watchlist flags on vehicles
CREATE TABLE lorry_incidents (
  id BIGSERIAL PRIMARY KEY,
  vehicle_no TEXT NOT NULL CHECK (vehicle_no = upper(regexp_replace(vehicle_no, '\s', '', 'g'))),
  load_id BIGINT REFERENCES loads(id) ON DELETE SET NULL,
  transporter_id BIGINT REFERENCES transporters(id) ON DELETE SET NULL,
  driver_name TEXT,
  category TEXT NOT NULL CHECK (category IN ('torn_tarpaulin','rain_wet','damaged_bags','late_arrival','drunk_driver','theft_suspicion','other')),
  description TEXT NOT NULL,
  document_ids JSONB NOT NULL DEFAULT '[]'::jsonb,
  reported_by BIGINT NOT NULL REFERENCES users(id),
  reported_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  owner_action TEXT NOT NULL DEFAULT 'pending' CHECK (owner_action IN ('pending','ignored','watchlisted')),
  decided_by BIGINT REFERENCES users(id),
  decided_at TIMESTAMPTZ,
  decision_note TEXT
);
CREATE INDEX lorry_incidents_vehicle ON lorry_incidents (vehicle_no, id DESC);
CREATE INDEX lorry_incidents_action ON lorry_incidents (owner_action, id DESC);

ALTER TABLE vehicles
  ADD COLUMN IF NOT EXISTS watchlisted BOOLEAN NOT NULL DEFAULT FALSE,
  ADD COLUMN IF NOT EXISTS watchlist_reason TEXT,
  ADD COLUMN IF NOT EXISTS watchlisted_by BIGINT REFERENCES users(id),
  ADD COLUMN IF NOT EXISTS watchlisted_at TIMESTAMPTZ;

-- 4. Lorry Ultra Scanner, Origin vs Theni Gross/Tare weights, operator assignment & daily sequence
ALTER TABLE loads
  ADD COLUMN IF NOT EXISTS scanner_status TEXT NOT NULL DEFAULT 'pending' CHECK (scanner_status IN ('pending','ok','issue','waived')),
  ADD COLUMN IF NOT EXISTS scanner_checked_by BIGINT REFERENCES users(id),
  ADD COLUMN IF NOT EXISTS scanner_checked_at TIMESTAMPTZ,
  ADD COLUMN IF NOT EXISTS scanner_notes TEXT,
  ADD COLUMN IF NOT EXISTS scanner_waived_by BIGINT REFERENCES users(id),
  ADD COLUMN IF NOT EXISTS scanner_waive_reason TEXT,
  ADD COLUMN IF NOT EXISTS origin_gross_kg NUMERIC(14,3),
  ADD COLUMN IF NOT EXISTS origin_tare_kg NUMERIC(14,3),
  ADD COLUMN IF NOT EXISTS theni_gross_kg NUMERIC(14,3),
  ADD COLUMN IF NOT EXISTS theni_tare_kg NUMERIC(14,3),
  ADD COLUMN IF NOT EXISTS tare_diff_kg NUMERIC(14,3),
  ADD COLUMN IF NOT EXISTS gross_diff_kg NUMERIC(14,3),
  ADD COLUMN IF NOT EXISTS weight_variance_explanation TEXT,
  ADD COLUMN IF NOT EXISTS weight_variance_explained_by BIGINT REFERENCES users(id),
  ADD COLUMN IF NOT EXISTS weight_variance_explained_at TIMESTAMPTZ,
  ADD COLUMN IF NOT EXISTS operator_user_id BIGINT REFERENCES users(id),
  ADD COLUMN IF NOT EXISTS lorry_sequence_of_day INT NOT NULL DEFAULT 1;

-- 5. Extend load_evidence & documents for 4 GPS slots (preserving gps_photo as legacy alias for gps_unloading)
DO $$
DECLARE c record;
BEGIN
  FOR c IN
    SELECT conname FROM pg_constraint
    WHERE conrelid = 'load_evidence'::regclass
      AND contype = 'c'
      AND (pg_get_constraintdef(oid) LIKE '%gps_photo%' OR conname IN ('load_evidence_kind_check','load_evidence_waive_check'))
  LOOP
    EXECUTE format('ALTER TABLE load_evidence DROP CONSTRAINT %I', c.conname);
  END LOOP;
END $$;

ALTER TABLE load_evidence
  ADD CONSTRAINT load_evidence_kind_check CHECK (kind IN (
    'lorry_receipt','mill_voucher','origin_weighbridge','theni_weighbridge',
    'proforma','gps_photo','gps_arrival_tarpaulin','gps_unloading','gps_empty_lorry','gps_clean_area',
    'declaration_194c','tax_invoice','rc')),
  ADD CONSTRAINT load_evidence_waive_check CHECK (
    (waived_by IS NULL AND waived_at IS NULL AND waiver_reason IS NULL)
    OR (kind IN ('gps_photo','gps_arrival_tarpaulin','gps_unloading','gps_empty_lorry','gps_clean_area','mill_voucher','rc')
        AND waived_by IS NOT NULL AND waived_at IS NOT NULL
        AND waiver_reason IS NOT NULL AND length(trim(waiver_reason)) > 0)
  );

ALTER TABLE documents DROP CONSTRAINT IF EXISTS documents_doc_type_check;
ALTER TABLE documents ADD CONSTRAINT documents_doc_type_check CHECK (doc_type IN (
  'unknown','bill_of_supply','tax_invoice','proforma','origin_weighbridge','theni_weighbridge',
  'lorry_receipt','declaration_194c','rc','gps_photo','gps_arrival_tarpaulin','gps_unloading','gps_empty_lorry','gps_clean_area',
  'mill_voucher','bank_page','material_report','purchase_register','settlement_sheet','bank_statement',
  'supplier_payment_voucher','voice_note','other'));

-- 6. Staff KPI compliance logs & Rs 200 batta deduction recommendations
CREATE TABLE operator_compliance_logs (
  id BIGSERIAL PRIMARY KEY,
  load_id BIGINT NOT NULL UNIQUE REFERENCES loads(id) ON DELETE CASCADE,
  operator_user_id BIGINT REFERENCES users(id),
  lorry_sequence_of_day INT NOT NULL DEFAULT 1,
  gps_tarpaulin_ok BOOLEAN NOT NULL DEFAULT FALSE,
  gps_unloading_ok BOOLEAN NOT NULL DEFAULT FALSE,
  gps_empty_ok BOOLEAN NOT NULL DEFAULT FALSE,
  gps_clean_ok BOOLEAN NOT NULL DEFAULT FALSE,
  scanner_ok BOOLEAN NOT NULL DEFAULT FALSE,
  weight_explanation_ok BOOLEAN NOT NULL DEFAULT TRUE,
  score NUMERIC(5,2) NOT NULL DEFAULT 0,
  missed_items JSONB NOT NULL DEFAULT '[]'::jsonb,
  reminded_count INT NOT NULL DEFAULT 0,
  last_reminded_at TIMESTAMPTZ,
  evaluated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX operator_compliance_operator ON operator_compliance_logs (operator_user_id, evaluated_at DESC);

CREATE TABLE staff_batta_recommendations (
  id BIGSERIAL PRIMARY KEY,
  load_id BIGINT NOT NULL UNIQUE REFERENCES loads(id) ON DELETE CASCADE,
  operator_user_id BIGINT REFERENCES users(id),
  recommended_amount NUMERIC(10,2) NOT NULL DEFAULT 200,
  missed_items JSONB NOT NULL DEFAULT '[]'::jsonb,
  reason TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','waived')),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  decided_by BIGINT REFERENCES users(id),
  decided_at TIMESTAMPTZ,
  decision_note TEXT
);
CREATE INDEX staff_batta_status ON staff_batta_recommendations (status, id DESC);

-- 7. Seed configurable rules
INSERT INTO rules (key, value, label) VALUES
  ('qc_permissible_shortage_kg', '50', 'Permissible weight shortage before QC claimable excess (kg)'),
  ('tare_diff_tolerance_kg', '50', 'Empty (tare) weight tolerance between origin and Theni (kg)'),
  ('gross_diff_tolerance_kg', '50', 'Loaded (gross) weight tolerance between origin and Theni (kg)'),
  ('enforce_strict_yard_gate', 'false', 'Require 4 GPS photos/video, Ultra Scanner, and weight variance explanation before posting'),
  ('operator_batta_deduction_inr', '200', 'Recommended batta deduction for unresolved operator yard check misses (₹)'),
  ('operator_check_grace_hours', '2', 'Grace hours after arrival before recommending operator batta deduction')
ON CONFLICT (key) DO NOTHING;

DO $$
BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'amman_ai_ro') THEN
    GRANT SELECT ON qc_reports, lorry_incidents, operator_compliance_logs, staff_batta_recommendations TO amman_ai_ro;
  END IF;
END $$;
