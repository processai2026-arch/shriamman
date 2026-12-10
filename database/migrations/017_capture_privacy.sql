INSERT INTO rules (key, value, label)
VALUES ('document_ai_privacy', '{}', 'Reading documents with AI');

INSERT INTO ai_providers (key, label, kind, base_url)
VALUES ('gemini_paid', 'Google Gemini (paid)', 'gemini', 'https://generativelanguage.googleapis.com/v1beta');

ALTER TABLE documents
    ADD COLUMN upload_category text CHECK (upload_category IN ('general', 'bank_page', 'rc', 'purchase_register', 'store_only')),
    ADD COLUMN reading_started_at timestamptz;

ALTER TABLE purchase_orders
    ADD COLUMN capture_document_id bigint REFERENCES documents(id),
    ADD COLUMN capture_row_no integer CHECK (capture_row_no >= 0),
    ALTER COLUMN delivery_place DROP NOT NULL,
    ALTER COLUMN payment_terms DROP NOT NULL,
    ALTER COLUMN cd_percent DROP NOT NULL,
    ADD CHECK (capture_document_id IS NOT NULL OR
        (delivery_place IS NOT NULL AND payment_terms IS NOT NULL AND cd_percent IS NOT NULL)),
    ADD CHECK (status IN ('draft', 'cancelled') OR
        (delivery_place IS NOT NULL AND payment_terms IS NOT NULL AND cd_percent IS NOT NULL)),
    ADD UNIQUE (capture_document_id, capture_row_no);

UPDATE ai_routes SET max_tokens = GREATEST(max_tokens, 32768) WHERE task = 'voice_transcribe';
