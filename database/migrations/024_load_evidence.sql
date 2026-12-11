-- Evidence collection is enabled per arrival. Existing lorries retain their workflow.
ALTER TABLE loads
    ADD COLUMN evidence_started_at timestamptz,
    ADD COLUMN evidence_derived jsonb NOT NULL DEFAULT '{}',
    ADD COLUMN quality_checked_by bigint REFERENCES users(id),
    ADD COLUMN quality_checked_at timestamptz;

ALTER TABLE documents ADD COLUMN evidence_superseded_at timestamptz;

CREATE TABLE load_evidence (
    load_id bigint NOT NULL REFERENCES loads(id) ON DELETE CASCADE,
    kind text NOT NULL CHECK (kind IN ('lorry_receipt','mill_voucher','origin_weighbridge','theni_weighbridge',
        'proforma','gps_photo','declaration_194c','tax_invoice','rc')),
    status text NOT NULL CHECK (status IN ('missing','optional','review','verified','mismatch','waived','on_file')),
    required boolean NOT NULL,
    document_id bigint REFERENCES documents(id),
    issues jsonb NOT NULL DEFAULT '[]',
    reviewed_document_id bigint REFERENCES documents(id),
    reviewed_fields jsonb,
    reviewed_by bigint REFERENCES users(id),
    reviewed_at timestamptz,
    waived_by bigint REFERENCES users(id),
    waived_at timestamptz,
    waiver_reason text,
    PRIMARY KEY (load_id, kind),
    CHECK (status <> 'waived' OR waived_by IS NOT NULL),
    CHECK ((waived_by IS NULL AND waived_at IS NULL AND waiver_reason IS NULL)
        OR (kind IN ('gps_photo','mill_voucher','rc') AND waived_by IS NOT NULL AND waived_at IS NOT NULL
            AND waiver_reason IS NOT NULL AND length(trim(waiver_reason)) > 0))
);

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'amman_ai_ro') THEN
        GRANT SELECT (load_id, kind, status, required, document_id) ON load_evidence TO amman_ai_ro;
    END IF;
END $$;
