ALTER TABLE loads
  ADD COLUMN approved_by bigint REFERENCES users(id),
  ADD COLUMN approved_at timestamptz,
  ADD COLUMN approval_note text,
  ADD COLUMN purchase_voucher_id bigint UNIQUE REFERENCES vouchers(id),
  ADD COLUMN posting_error text;

ALTER TABLE tds_entries ADD COLUMN source_voucher_id bigint REFERENCES vouchers(id);
CREATE INDEX tds_entries_source_voucher ON tds_entries (source_voucher_id);

ALTER TABLE documents
  ADD COLUMN match_status text CHECK (match_status IN ('matched', 'unmatched')),
  ADD COLUMN match_reason text;
UPDATE documents SET match_status = 'matched' WHERE load_id IS NOT NULL;
UPDATE documents SET match_status = 'unmatched', match_reason = 'This document has no lorry. Choose its deal and lorry.'
 WHERE load_id IS NULL AND status = 'read' AND fields IS NOT NULL AND doc_type <> 'voice_note';
CREATE INDEX documents_unmatched ON documents (id) WHERE match_status = 'unmatched';

ALTER TABLE freight_bookings ALTER COLUMN po_id DROP NOT NULL;
ALTER TABLE exceptions DROP CONSTRAINT exceptions_status_check;
ALTER TABLE exceptions ADD CONSTRAINT exceptions_status_check CHECK (status IN ('open', 'yes', 'no', 'alter', 'cleared'));

-- Records accepted by the old checks need a fresh check before posting.
UPDATE loads SET status = 'needs_you', accepted_by = NULL WHERE status = 'accepted';

-- Recover links for lorries already in the books. Only backfill unambiguous links.
WITH purchases AS (
    SELECT v.load_id, COALESCE(MIN(v.id) FILTER (WHERE v.status = 'active'), MIN(v.id)) AS voucher_id
      FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
     WHERE v.load_id IS NOT NULL AND t.base_type = 'Purchase'
     GROUP BY v.load_id HAVING COUNT(*) FILTER (WHERE v.status = 'active') = 1 OR COUNT(*) = 1
)
UPDATE loads l SET purchase_voucher_id = p.voucher_id
  FROM purchases p WHERE l.id = p.load_id AND l.status = 'posted';

WITH candidates AS (
    SELECT e.id AS tds_id, p.id AS source_id, p.load_id, j.id AS journal_id,
           COUNT(*) OVER (PARTITION BY e.id) AS sources
      FROM tds_entries e JOIN vouchers j ON j.id = e.voucher_id AND j.status = 'active'
      JOIN vouchers p ON p.po_id = j.po_id AND p.party_ledger_id = j.party_ledger_id
                     AND p.voucher_date = j.voucher_date AND p.id < j.id
      JOIN loads l ON l.purchase_voucher_id = p.id
     WHERE e.section = '194Q' AND j.load_id IS NULL
       AND j.narration = 'TDS 194Q ' || trim(trailing '.' FROM trim(trailing '0' FROM e.rate_pct::text)) || '% For Bill Number ' || COALESCE(p.supplier_inv_no, '')
       AND EXISTS (SELECT 1 FROM voucher_entries v WHERE v.voucher_id = j.id AND v.ledger_id = e.party_ledger_id
                   AND v.bill_ref_kind = 'agst' AND v.bill_ref_no IS NOT DISTINCT FROM p.supplier_inv_no)
), linked AS (
    UPDATE tds_entries e SET source_voucher_id = c.source_id FROM candidates c
     WHERE e.id = c.tds_id AND c.sources = 1 RETURNING c.journal_id, c.load_id
)
UPDATE vouchers j SET load_id = l.load_id FROM linked l WHERE j.id = l.journal_id;

CREATE OR REPLACE VIEW po_progress AS
SELECT p.id AS po_id, p.ref_no, p.qty_kg,
       COUNT(ld.id) FILTER (WHERE ld.status = 'posted') AS loads,
       COALESCE(SUM(ld.origin_net_kg) FILTER (WHERE ld.status = 'posted'), 0) AS billed_kg,
       COALESCE(SUM(ld.theni_net_kg) FILTER (WHERE ld.status = 'posted'), 0) AS received_kg,
       COALESCE(SUM(ld.shortage_kg) FILTER (WHERE ld.status = 'posted' AND ld.shortage_kg > 0), 0) AS short_kg,
       COALESCE(SUM(ld.bill_amount) FILTER (WHERE ld.status = 'posted'), 0) AS billed_amount,
       COUNT(ld.id) FILTER (WHERE ld.status <> 'posted') AS pending_loads,
       COALESCE(SUM(ld.origin_net_kg) FILTER (WHERE ld.status <> 'posted'), 0) AS pending_kg,
       COALESCE(SUM(ld.bill_amount) FILTER (WHERE ld.status <> 'posted'), 0) AS pending_amount
  FROM purchase_orders p LEFT JOIN loads ld ON ld.po_id = p.id AND ld.status <> 'rejected'
 GROUP BY p.id;

INSERT INTO rules (key, value, label) VALUES
 ('proforma_kg_tolerance_kg', '0', 'Weight difference allowed between bill and proforma (kg)'),
 ('mill_lat', '""', 'Mill latitude'),
 ('mill_lng', '""', 'Mill longitude'),
 ('gps_max_km_from_mill', '2', 'Maximum photo distance from the mill (km)'),
 ('ocr_min_confidence', '0.7', 'Minimum document reading confidence');
