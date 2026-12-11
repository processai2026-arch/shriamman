CREATE TABLE purchase_load_plans (
    load_id bigint PRIMARY KEY REFERENCES loads(id),
    disposition text NOT NULL CHECK (disposition IN ('production', 'storage')),
    planned_on date,
    notes text,
    completed_at timestamptz,
    updated_by bigint NOT NULL REFERENCES users(id),
    updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE agent_purchase_rules (
    id bigserial PRIMARY KEY,
    stage text NOT NULL CHECK (stage IN ('order', 'arrival', 'evidence', 'payment', 'planning', 'reporting')),
    category text NOT NULL CHECK (category IN ('approval', 'question', 'task')),
    instruction text NOT NULL CHECK (char_length(instruction) BETWEEN 1 AND 650),
    enabled boolean NOT NULL DEFAULT true,
    updated_by bigint NOT NULL REFERENCES users(id),
    updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX purchase_rules_stage ON agent_purchase_rules (stage, id) WHERE enabled;

INSERT INTO rules (key, value, label) VALUES
    ('purchase_tds_applicable', 'true', 'Apply purchase TDS for the mill')
ON CONFLICT (key) DO NOTHING;

ALTER TABLE documents DROP CONSTRAINT documents_doc_type_check;
ALTER TABLE documents ADD CONSTRAINT documents_doc_type_check CHECK (doc_type IN (
    'unknown','bill_of_supply','tax_invoice','proforma','origin_weighbridge','theni_weighbridge',
    'lorry_receipt','declaration_194c','rc','gps_photo','mill_voucher','bank_page','material_report',
    'purchase_register','settlement_sheet','bank_statement','supplier_payment_voucher','voice_note','other'));

CREATE TABLE purchase_payment_evidence (
    document_id bigint PRIMARY KEY REFERENCES documents(id),
    voucher_id bigint NOT NULL UNIQUE REFERENCES vouchers(id)
);
