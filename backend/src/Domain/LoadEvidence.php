<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Rules;
use App\Core\V;

final class LoadEvidence
{
    private const LABELS = [
        'proforma' => 'Proforma', 'lorry_receipt' => 'Lorry receipt (LR)', 'origin_weighbridge' => 'Origin weighbridge',
        'theni_weighbridge' => 'Theni weighbridge', 'mill_voucher' => 'Freight voucher', 'gps_photo' => 'GPS unloading photo',
        'declaration_194c' => 'Dated transporter declaration', 'tax_invoice' => 'Original final tax invoice', 'rc' => 'Registration certificate (RC)',
    ];
    private const WAIVABLE = [
        'gps_photo', 'mill_voucher', 'rc',
        'gps_arrival_tarpaulin', 'gps_unloading', 'gps_empty_lorry', 'gps_clean_area',
    ];
    private const FIELDS = [
        'proforma' => ['proforma_no', 'date', 'vehicle_no', 'seller', 'item', 'bags', 'qty', 'qty_unit', 'handwritten_kg', 'rate', 'rate_unit', 'amount', 'handwritten_amount'],
        'lorry_receipt' => ['lr_no', 'date', 'vehicle_no', 'transporter', 'from', 'to', 'weight_ton', 'freight', 'advance'],
        'origin_weighbridge' => ['vehicle_no', 'material', 'gross', 'tare', 'net', 'at', 'bags', 'bridge'],
        'theni_weighbridge' => ['vehicle_no', 'material', 'gross', 'tare', 'net', 'at', 'bags', 'bridge'],
        'mill_voucher' => ['voucher_no', 'date', 'vehicle_no', 'payee', 'purpose', 'amount', 'lr_no', 'reported_weight', 'weight_unit', 'weight_basis'],
        'gps_photo' => ['plate', 'at', 'place', 'lat', 'lng'],
        'declaration_194c' => ['declarant', 'transporter', 'signed_on', 'fy', 'vehicles'],
        'tax_invoice' => ['bill_no', 'bill_date', 'vehicle_no', 'seller', 'item', 'bags', 'kg', 'rate_per_kg', 'amount', 'is_original',
            'proforma_no', 'taxable_amount', 'tax_amount', 'round_off', 'hsn'],
        'rc' => ['vehicle_no', 'owner_name', 'regn_date'],
    ];
    private const EXTRA_FIELDS = ['seller_gstin', 'broker', 'grade', 'po_ref'];
    private const NUMERIC = ['bags', 'qty', 'handwritten_kg', 'rate', 'amount', 'handwritten_amount', 'weight_ton', 'freight',
        'advance', 'gross', 'tare', 'net', 'lat', 'lng', 'kg', 'rate_per_kg', 'taxable_amount', 'tax_amount', 'round_off', 'reported_weight'];
    private const DATES = ['date', 'bill_date', 'signed_on', 'regn_date'];
    private const FREIGHT_WEIGHT_FIELDS = ['reported_weight', 'weight_unit', 'weight_basis'];
    private const FREIGHT_WEIGHT_BASES = ['origin_net', 'origin_gross', 'origin_tare', 'receiving_net', 'receiving_gross', 'receiving_tare'];

    /** A proforma, tax invoice or bill of supply starts the incremental workflow for an active unstarted lorry regardless of upload order. */
    public static function startFromRead(int $id): void
    {
        Loads::lockDeal($id);
        if (DB::exec("UPDATE loads SET evidence_started_at = now()
            WHERE id = ? AND evidence_started_at IS NULL AND status IN ('arriving','reading','needs_you','accepted')", [$id])) {
            Audit::log('start evidence', 'load', $id, null, null, 'auto');
        }
    }

    /** Actions for the lorry evidence panel. Document review records what a person read from the attached file. */
    public static function change(int $id, array $in): array
    {
        $action = V::oneOf($in, 'action', ['start', 'review', 'waive', 'quality_ok']);
        if ($action === null) throw new HttpError('Choose an evidence action.', 422);
        if ($action === 'waive' && !Auth::is()) throw new HttpError('Only the owner can waive evidence.', 403);
        if ($action === 'review' && !Auth::seesMoney()) throw new HttpError('Ask the accounts team to verify the document fields.', 403);

        return DB::tx(function () use ($id, $in, $action) {
            Loads::lockDeal($id);
            $load = DB::one('SELECT * FROM loads WHERE id = ? FOR UPDATE', [$id]) ?? throw new HttpError('Lorry not found', 404);
            if (!in_array($load['status'], Loads::CHECKABLE, true)) throw new HttpError('This lorry is closed for evidence changes.', 409);
            if (!$load['evidence_started_at'] && $action !== 'start') throw new HttpError('Start the arrival evidence checklist first.', 409);
            if ($action === 'start' && !$load['evidence_started_at']) {
                DB::exec('UPDATE loads SET evidence_started_at = now() WHERE id = ?', [$id]);
                Audit::log('start evidence', 'load', $id);
            }
            if ($action === 'quality_ok') {
                if (DB::value("SELECT 1 FROM exceptions WHERE load_id = ? AND kind = 'quality' AND status IN ('open','deferred')", [$id])) {
                    throw new HttpError('Review the open quality claim in Decisions.', 409);
                }
                // Recording arrival quality is a physical observation only; commercial posting stays separate and never auto-posts here.
                DB::exec('UPDATE loads SET quality_checked_by = ?, quality_checked_at = now() WHERE id = ?', [Auth::id(), $id]);
                Audit::log('confirm arrival quality', 'load', $id);
            }
            if ($action === 'review' || $action === 'waive') {
                $allowedKinds = $action === 'waive'
                    ? array_keys(self::LABELS + LorryControls::GPS_SLOTS)
                    : array_keys(self::LABELS);
                $kind = V::oneOf($in, 'kind', $allowedKinds);
                if ($kind === null) throw new HttpError('Choose an arrival document.', 422);
                $targetKind = $action === 'waive' && $kind === 'gps_unloading' ? 'gps_photo' : $kind;
                $rows = self::rows($id);
                if ($action === 'waive' && !isset($rows[$targetKind]) && isset(LorryControls::GPS_SLOTS[$kind])) {
                    DB::exec(
                        'INSERT INTO load_evidence (load_id, kind, status, required) VALUES (?, ?, ?, ?) ON CONFLICT (load_id, kind) DO NOTHING',
                        [$id, $targetKind, 'missing', LorryControls::isStrictYardGate() ? 't' : 'f']
                    );
                    $rows = self::rows($id);
                }
                $row = $rows[$targetKind] ?? throw new HttpError('Refresh the checklist and try again.', 409);
                if ($action === 'waive') self::waive($id, $targetKind, $row, $in);
                else self::review($id, $targetKind, $row, $in);
            }
            return Loads::crossCheck($id, false);
        });
    }

    private static function waive(int $id, string $kind, array $row, array $in): void
    {
        if (!self::canWaive($kind, $row)) {
            throw new HttpError('Only missing, waivable evidence can be waived. Review any uploaded document or discrepancy.', 409);
        }
        $reason = V::str($in, 'reason', true, 500);
        DB::exec('UPDATE load_evidence SET waived_by = ?, waived_at = now(), waiver_reason = ? WHERE load_id = ? AND kind = ?',
            [Auth::id(), $reason, $id, $kind]);
        Audit::log('waive evidence', 'load', $id, null, ['kind' => $kind], 'screen', $reason);
    }

    private static function review(int $id, string $kind, array $row, array $in): void
    {
        $docId = V::int($in, 'document_id');
        $doc = DB::one('SELECT id, doc_type, mime, fields, status, upload_category FROM documents WHERE load_id = ? AND id = ? AND evidence_superseded_at IS NULL', [$id, $docId]);
        $fields = $in['fields'] ?? null;
        if (!$doc || !self::canReviewDocument($doc, $kind)) {
            throw new HttpError('Choose a matching photo or PDF already attached to this lorry.', 422);
        }
        if ((int)$row['document_id'] > $docId) throw new HttpError('Verify the latest attached document for this class.', 409);
        if (!is_array($fields)) throw new HttpError('Enter the fields you can read on the attached document.', 422);
        $raw = $fields;
        $fields = self::cleanFields($kind, $raw);
        if ($kind === 'mill_voucher') {
            $extracted = json_decode($doc['fields'] ?? 'null', true) ?: [];
            if (self::freightWeightReported($extracted) && !self::freightWeightReported($raw)) {
                throw new HttpError('Verify the freight weight or confirm that the voucher has no printed weight.', 422);
            }
            if ($problem = self::freightWeightProblem($raw, $fields, true)) throw new HttpError($problem, 422);
        }
        if ($missing = self::missing($kind, $fields)) {
            throw new HttpError('Complete the fields from the document — ' . implode(', ', $missing) . '. Re-upload if they cannot be read.', 422);
        }
        DB::exec('UPDATE load_evidence SET reviewed_document_id = ?, reviewed_fields = ?::jsonb, reviewed_by = ?, reviewed_at = now()
            WHERE load_id = ? AND kind = ?', [$docId, json_encode($fields, JSON_THROW_ON_ERROR), Auth::id(), $id, $kind]);
        Audit::log('review evidence', 'load', $id, ['document_id' => $row['document_id']], ['kind' => $kind, 'document_id' => $docId]);
    }

    private static function canReviewDocument(array $doc, string $kind): bool
    {
        if (!in_array($doc['mime'], ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true) || $doc['status'] === 'reading') return false;
        if (($doc['upload_category'] ?? null) === 'rc') return $kind === 'rc';
        return $doc['doc_type'] === $kind
            || ($kind === 'tax_invoice' && $doc['doc_type'] === 'bill_of_supply')
            || ($kind === 'gps_photo' && $doc['doc_type'] === 'gps_unloading')
            || in_array($doc['doc_type'], ['unknown', 'other'], true);
    }

    /**
     * What a lorry still needs, by name: documents not uploaded, uploaded but not yet verified, and mismatches to decide.
     * Optional, waived and verified documents are left out.
     * @return array{missing: string[], review: string[], mismatch: string[]}
     */
    public static function pending(int $loadId): array
    {
        $out = ['missing' => [], 'review' => [], 'mismatch' => []];
        foreach (self::rows($loadId) as $kind => $row) {
            if (!isset(self::LABELS[$kind]) || !isset($out[$row['status']]) || ($row['status'] === 'missing' && !$row['required'])) continue;
            $out[$row['status']][] = self::LABELS[$kind];
        }
        return $out;
    }

    /** "not uploaded: …; to verify: …; mismatch to decide: …", or '' when nothing is pending. */
    public static function pendingText(int $loadId): string
    {
        $p = self::pending($loadId);
        return implode('; ', array_filter([
            $p['missing'] ? 'not uploaded: ' . implode(', ', $p['missing']) : null,
            $p['review'] ? 'to verify: ' . implode(', ', $p['review']) : null,
            $p['mismatch'] ? 'mismatch to decide: ' . implode(', ', $p['mismatch']) : null,
        ]));
    }

    private static function rows(int $id): array
    {
        return array_column(DB::all('SELECT e.*, u.name AS waiver_actor FROM load_evidence e LEFT JOIN users u ON u.id = e.waived_by WHERE e.load_id = ?', [$id]), null, 'kind');
    }

    private static function canWaive(string $kind, array $row): bool
    {
        return !$row['document_id'] && in_array($row['status'], ['missing', 'optional'], true)
            && in_array($kind, self::WAIVABLE, true)
            && (in_array($kind, ['gps_photo', 'mill_voucher', 'gps_arrival_tarpaulin', 'gps_unloading', 'gps_empty_lorry', 'gps_clean_area'], true) || !$row['required']);
    }

    public static function summary(array $load): ?array
    {
        if (!$load['evidence_started_at']) return null;
        $rows = self::rows((int)$load['id']);
        $items = [];
        $counts = array_fill_keys(['received', 'verified', 'waived', 'remaining', 'mismatch'], 0);
        $money = Auth::seesMoney();
        foreach (self::LABELS as $kind => $label) {
            $row = $rows[$kind] ?? ['status' => 'missing', 'required' => true, 'document_id' => null];
            $status = $row['status'];
            $counts['received'] += (int)($row['document_id'] !== null);
            $counts['verified'] += (int)in_array($status, ['verified', 'on_file'], true);
            $counts['waived'] += (int)($status === 'waived');
            $counts['remaining'] += (int)in_array($status, ['missing', 'review', 'mismatch'], true);
            $counts['mismatch'] += (int)($status === 'mismatch');
            $issues = json_decode($row['issues'] ?? '[]', true);
            $items[] = ['kind' => $kind, 'label' => $label, 'status' => $status, 'required' => (bool)$row['required'],
                'document_id' => $row['document_id'], 'issues' => $money || !$issues ? $issues : ['Ask accounts to review this document.'],
                'can_waive' => Auth::is() && self::canWaive($kind, $row),
                'waiver' => $status === 'waived' ? ['actor' => $row['waiver_actor'], 'reason' => $money ? $row['waiver_reason'] : null, 'at' => $row['waived_at']] : null,
                'review_keys' => $money ? self::keys($kind) : [],
                'verified_fields' => $money && ($row['reviewed_document_id'] ?? null) === $row['document_id']
                    ? json_decode($row['reviewed_fields'] ?? 'null', true) : null];
        }
        $quality = self::qualityRecorded($load);
        return ['items' => $items, 'counts' => $counts, 'quality_recorded' => $quality,
            'yard_controls' => LorryControls::summary($load, $rows),
            'stage' => match (true) {
                $load['status'] === 'posted' => 'posted',
                $load['status'] === 'rejected' => 'rejected',
                $load['status'] === 'accepted' => 'verified',
                $load['status'] === 'needs_you' => 'review',
                default => 'draft',
            }];
    }

    public static function qualityRecorded(array $load): bool
    {
        return $load['quality_checked_at'] !== null || (bool)DB::value(
            "SELECT 1 FROM exceptions WHERE load_id = ? AND kind = 'quality' AND status <> 'cleared' LIMIT 1", [$load['id']]);
    }

    public static function postingProblems(array $load): array
    {
        if (!$load['evidence_started_at']) return [];
        $rows = self::rows((int)$load['id']);
        $problems = [];
        foreach (self::LABELS as $kind => $label) {
            if (!isset($rows[$kind]) || in_array($rows[$kind]['status'], ['missing', 'review'], true)) {
                $problems[] = "Complete or verify $label.";
            }
        }
        if (!self::qualityRecorded($load)) $problems[] = 'Record the arrival quality check or raise a quality claim.';
        if (($load['scanner_status'] ?? 'pending') === 'issue') {
            $problems[] = 'Resolve the Lorry Ultra Scanner anomaly or obtain an owner waiver.';
        }
        if (LorryControls::isStrictYardGate()) {
            foreach (LorryControls::evaluateGpsSlots($load, $rows, false) as $slot => $info) {
                if ($slot === 'gps_unloading') continue;
                if (in_array($info['status'], ['missing', 'review', 'mismatch'], true)) {
                    $problems[] = "Complete or waive {$info['label']}.";
                }
            }
            if (($load['scanner_status'] ?? 'pending') === 'pending') {
                $problems[] = 'Record the Lorry Ultra Scanner check or obtain an owner waiver.';
            }
            $weights = LorryControls::evaluateWeights($load);
            if ($weights['explanation_required']) {
                $problems[] = 'Submit the mandatory operator explanation for > 50 kg tare/gross weight difference.';
            }
        }
        return $problems;
    }

    private static function keys(string $kind): array
    {
        return in_array($kind, ['tax_invoice', 'proforma'], true) ? [...self::FIELDS[$kind], ...self::EXTRA_FIELDS] : self::FIELDS[$kind];
    }

    /** Restrict saved manual fields to the document schema. Identity numbers are never collected here. */
    private static function cleanFields(string $kind, array $fields): array
    {
        $clean = [];
        foreach (self::keys($kind) as $key) {
            $value = $fields[$key] ?? null;
            if ($key === 'vehicles') {
                if (is_string($value)) $value = preg_split('/[,;\n]+/', $value);
                $value = is_array($value) ? array_values(array_filter(array_map([self::class, 'plate'], $value))) : null;
            } elseif ($key === 'is_original') {
                $value = $value === true || $value === false ? $value : null;
            } elseif (in_array($key, self::NUMERIC, true)) {
                $value = is_numeric($value) && is_finite((float)$value) && abs((float)$value) < 100000000 ? (float)$value : null;
                if ($key === 'bags' && $value !== null && floor($value) !== $value) $value = null;
                if ($value < 0 && !in_array($key, ['lat', 'lng', 'round_off'], true)) $value = null;
            } elseif (in_array($key, self::DATES, true)) {
                $value = self::date($value);
            } elseif (in_array($key, ['vehicle_no', 'plate'], true)) {
                $value = self::plate($value);
            } elseif (is_string($value)) {
                $value = trim($value);
                if (strlen($value) > 200 || preg_match('/\b\d{4}[\s-]?\d{4}[\s-]?\d{4}\b|\b[A-Z]{5}\d{4}[A-Z]\b/i', $value)) $value = null;
            } elseif ($key === 'po_ref' && is_int($value)) {
                $value = (string)$value;
            } else {
                $value = null;
            }
            if ($value !== null && $value !== '' && $value !== []) $clean[$key] = $value;
        }
        return $clean;
    }

    private static function plate(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        try { return V::vehicle($value); } catch (HttpError) { return null; }
    }

    private static function date(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        try { return V::date(['date' => $value], 'date'); } catch (HttpError) { return null; }
    }

    private static function missing(string $kind, array $f): array
    {
        $required = match ($kind) {
            'proforma' => ['proforma_no', 'date', 'vehicle_no', 'seller', 'item', 'bags'],
            'lorry_receipt' => ['lr_no', 'date', 'vehicle_no', 'transporter', 'freight'],
            'origin_weighbridge' => ['vehicle_no', 'material', 'net', 'at'],
            'theni_weighbridge' => ['vehicle_no', 'net', 'at'],
            'mill_voucher' => ['date', 'vehicle_no', 'payee', 'purpose', 'amount'],
            'gps_photo' => ['plate', 'at'],
            'declaration_194c' => ['declarant', 'signed_on', 'fy', 'vehicles'],
            'tax_invoice' => ['bill_no', 'bill_date', 'vehicle_no', 'seller', 'item', 'bags', 'kg', 'rate_per_kg', 'amount'],
            'rc' => ['vehicle_no', 'owner_name'],
        };
        $missing = array_values(array_diff($required, array_keys($f)));
        foreach (['bags', 'net', 'kg', 'rate_per_kg'] as $key) {
            if (isset($f[$key]) && $f[$key] <= 0) $missing[] = $key;
        }
        if (in_array($kind, ['mill_voucher', 'tax_invoice'], true) && ($f['amount'] ?? 0) <= 0) $missing[] = 'amount';
        if ($kind === 'proforma') {
            if (Loads::proformaKg($f) <= 0) $missing[] = 'weight in kg';
            if (self::proformaRate($f) <= 0) $missing[] = 'rate with unit';
            if (($f['handwritten_amount'] ?? $f['amount'] ?? 0) <= 0) $missing[] = 'amount';
        }
        if (isset($f['at']) && Loads::timestamp($f['at']) === null) $missing[] = 'date and time';
        if ($kind === 'tax_invoice' && ($f['is_original'] ?? null) !== true) {
            $missing[] = 'original invoice confirmation (tax invoice or bill of supply)';
        }
        if ($kind === 'mill_voucher' && isset($f['purpose']) && !self::isFreightVoucher($f)) $missing[] = 'freight purpose';
        if ($kind === 'gps_photo' && (!isset($f['lat'], $f['lng']) || abs($f['lat']) > 90 || abs($f['lng']) > 180)) {
            $missing[] = 'GPS coordinates';
        }
        return array_map(fn($field) => str_replace('_', ' ', $field), array_unique($missing));
    }

    private static function proformaRate(array $f): ?float
    {
        $unit = strtolower((string)($f['rate_unit'] ?? ''));
        return isset($f['rate']) && in_array($unit, ['kg', 'qtl', 'mt'], true) ? Fmt::ratePerKg($f['rate'], $unit) : null;
    }

    private static function isFreightVoucher(array $fields): bool
    {
        return (bool)preg_match('/\b(freight|lorry hire|transport charges?)\b/i', (string)($fields['purpose'] ?? ''));
    }

    private static function freightWeightReported(array $fields): bool
    {
        foreach (self::FREIGHT_WEIGHT_FIELDS as $key) {
            if (isset($fields[$key]) && $fields[$key] !== '') return true;
        }
        return false;
    }

    public static function freightWeightKg(array $fields): ?float
    {
        $factor = match (strtolower($fields['weight_unit'] ?? '')) {
            'kg', 'kgs' => 1,
            'tonne', 'tonnes', 'ton', 'tons', 'mt', 't' => 1000,
            'qtl', 'quintal', 'quintals' => 100,
            default => null,
        };
        $weight = $fields['reported_weight'] ?? 0;
        return $factor !== null && $weight > 0 ? $weight * $factor : null;
    }

    private static function freightWeightProblem(array $raw, array $fields, bool $manual): ?string
    {
        if (!self::freightWeightReported($raw)) return null;
        $basis = $fields['weight_basis'] ?? '';
        if ($manual && $basis === 'not_printed' && !self::freightWeightReported(array_diff_key($raw, ['weight_basis' => true]))) return null;
        if (self::freightWeightKg($fields) === null || !in_array($basis, self::FREIGHT_WEIGHT_BASES, true)) {
            return 'Verify the freight weight, its unit (kg, tonnes or qtl) and its measurement basis (origin or receiving, net, gross or tare).';
        }
        return null;
    }

    private static function compareFreightWeight(array $voucher, array $origin, array $theni, array $lr, string $plate, float $tolerance): array
    {
        [$site, $measurement] = explode('_', $voucher['weight_basis']);
        $bridge = $site === 'origin' ? $origin : $theni;
        $weight = self::freightWeightKg($voucher);
        $issues = [];
        $review = [];
        if (($bridge['vehicle_no'] ?? null) !== $plate || !isset($bridge[$measurement])) {
            $review[] = "Verify the $site $measurement weight on the matching weighbridge slip.";
        } elseif (self::differs($weight, $bridge[$measurement], $tolerance)) {
            $issues[] = "Freight voucher weight differs from the $site $measurement weighbridge weight ($weight kg vs {$bridge[$measurement]} kg).";
        }
        if ($voucher['weight_basis'] === 'origin_net' && isset($lr['weight_ton']) && $lr['vehicle_no'] === $plate
            && ($voucher['lr_no'] ?? $lr['lr_no']) === $lr['lr_no'] && self::differs($weight, $lr['weight_ton'] * 1000, $tolerance)) {
            $lrKg = $lr['weight_ton'] * 1000;
            $issues[] = "Freight voucher origin net weight differs from the LR weight ($weight kg vs $lrKg kg).";
        }
        return [$issues, $review];
    }

    /** Choose the latest received page for each class. Previous reads and their files remain attached. */
    private static function sources(int $id, array $rows): array
    {
        $docs = array_column(DB::all("SELECT d.id, d.doc_type, d.fields, d.confidence,
            CASE WHEN p.status IN ('queued','reading','failed') THEN p.status ELSE d.status END AS status
            FROM documents d LEFT JOIN documents p ON p.id = d.parent_id
            WHERE d.load_id = ? AND d.evidence_superseded_at IS NULL ORDER BY d.id", [$id]), null, 'id');
        $sources = [];
        foreach ($docs as $doc) {
            // Urad is nil-GST: the supplier's final bill is a Bill of Supply. It fills the final invoice slot and, like a
            // tax invoice, must be the original. Legacy gps_photo also aliases gps_unloading.
            $kind = match ($doc['doc_type']) {
                'bill_of_supply' => 'tax_invoice',
                'gps_unloading' => 'gps_photo',
                default => $doc['doc_type'],
            };
            if (!isset(self::LABELS[$kind])) continue;
            $fields = json_decode($doc['fields'] ?? 'null', true) ?: [];
            if ($kind === 'mill_voucher' && !empty($fields['purpose']) && !self::isFreightVoucher($fields)) continue;
            $sources[$kind] = $doc;
        }
        foreach ($rows as $kind => $row) {
            $id = $row['reviewed_document_id'];
            if (!$id || !isset($docs[$id]) || (int)($sources[$kind]['id'] ?? 0) > (int)$id) continue;
            $sources[$kind] = $docs[$id] + ['manual_fields' => $row['reviewed_fields']];
        }
        return $sources;
    }

    /** Evaluate and persist the checklist under the same lorry and PO locks used by posting. */
    public static function evaluate(array $load, array $po): array
    {
        $id = (int)$load['id'];
        $rows = self::rows($id);
        $sources = self::sources($id, $rows);
        $issues = $review = $usable = $conditions = $commercial = [];
        foreach ($sources as $kind => $doc) {
            $manual = isset($doc['manual_fields']);
            $raw = json_decode($doc['manual_fields'] ?? $doc['fields'] ?? 'null', true);
            $raw = is_array($raw) ? $raw : [];
            $fields = self::cleanFields($kind, $raw);
            if (!$manual && $doc['status'] !== 'read') $review[$kind][] = 'Read the file or upload a clearer copy.';
            if (!$manual && (!isset($doc['confidence']) || (float)$doc['confidence'] < Rules::num('ocr_min_confidence', 0.7))) {
                $review[$kind][] = 'Reading confidence is too low. Verify the fields or re-upload the document.';
            }
            if (!$manual && is_array($raw['_field_confidence'] ?? null)) {
                foreach (array_intersect_key($raw['_field_confidence'], $fields) as $field => $confidence) {
                    if (!is_numeric($confidence) || $confidence < Rules::num('ocr_min_confidence', 0.7)) {
                        $review[$kind][] = 'Verify the reading for ' . str_replace('_', ' ', $field) . '.';
                    }
                }
            }
            if ($missing = self::missing($kind, $fields)) $review[$kind][] = 'Verify ' . implode(', ', $missing) . '.';
            if ($kind === 'mill_voucher' && ($problem = self::freightWeightProblem($raw, $fields, $manual))) $review[$kind][] = $problem;
            if (!isset($review[$kind])) $usable[$kind] = $fields;
        }

        $bill = $usable['tax_invoice'] ?? [];
        $pf = $usable['proforma'] ?? [];
        $origin = $usable['origin_weighbridge'] ?? [];
        $theni = $usable['theni_weighbridge'] ?? [];
        $lr = $usable['lorry_receipt'] ?? [];
        $voucher = $usable['mill_voucher'] ?? [];
        $decl = $usable['declaration_194c'] ?? [];
        $rc = $usable['rc'] ?? [];

        // Positive freight booked by the mill must be backed by a voucher and a declaration.
        $derived = json_decode($load['evidence_derived'], true);
        $recordedFreight = isset($derived['freight_amount']) ? 0 : (float)$load['freight_amount'];
        $freight = max((float)($lr['freight'] ?? 0), (float)($voucher['amount'] ?? 0), $recordedFreight);
        $needsFreight = $freight > 0;
        $vehicle = DB::one('SELECT owner_name, regn_date, transporter_id FROM vehicles WHERE regn_no = ?', [$load['vehicle_no']]) ?? [];
        $registered = self::registeredDeclaration($load, $lr, $bill, $vehicle);
        $required = array_fill_keys(array_keys(self::LABELS), true);
        $required['mill_voucher'] = $needsFreight;
        $required['declaration_194c'] = $needsFreight;
        $required['rc'] = $needsFreight || $decl !== [];
        $onFile = ['declaration_194c' => $registered !== null, 'rc' => !empty($vehicle['owner_name']) && !empty($vehicle['regn_date'])];

        $fill = self::fill($load, $usable, $review);
        $load = array_replace($load, $fill);
        $weightTol = Rules::num('proforma_kg_tolerance_kg', 0);
        $rateTol = Rules::num('rate_tolerance_per_kg', 0);
        $norm = [self::class, 'name'];

        foreach ($usable as $kind => $f) {
            $plate = $f['vehicle_no'] ?? $f['plate'] ?? $load['vehicle_no'];
            if ($plate !== $load['vehicle_no']) $issues[$kind][] = 'The plate differs from the lorry record.';
            if (isset($f['item']) || isset($f['material'])) {
                if (!self::matchesItem($f, $po)) $issues[$kind][] = 'Commodity or grade differs from the purchase order.';
            }
            if (isset($f['seller']) && !in_array($norm($f['seller']), array_map($norm, [$po['party'], $po['party_name']]), true)) {
                $issues[$kind][] = 'Supplier differs from the purchase order.';
            }
            if (isset($f['seller_gstin']) && $po['gstin'] && $norm($f['seller_gstin']) !== $norm($po['gstin'])) {
                $issues[$kind][] = 'Supplier GSTIN differs from the purchase order.';
            }
            if (isset($f['broker']) && !in_array($norm($f['broker']), array_map($norm, [$po['broker'], $po['broker_party']]), true)) {
                $issues[$kind][] = 'Broker differs from the purchase order.';
            }
            if (isset($f['po_ref']) && preg_replace('/^ref[\s#-]*/i', '', $f['po_ref']) !== (string)$po['ref_no']) {
                $issues[$kind][] = 'Purchase Ref differs from this lorry’s deal.';
            }
            if (isset($f['gross'], $f['tare'], $f['net']) && (self::differs($f['gross'] - $f['tare'], $f['net'], $weightTol) || $f['gross'] <= $f['tare'])) {
                $issues[$kind][] = 'Gross less tare does not match net weight.';
            }
        }
        $agreedRate = (float)$po['rate_per_kg'];
        $adjustment = $bill && $bill['rate_per_kg'] < $agreedRate
            ? PurchaseAdjustments::matchingAdjustment((int)$po['id'], (float)$bill['rate_per_kg'], (float)$bill['kg'], $id) : null;
        if ($pf) {
            $pfRate = self::proformaRate($pf);
            $originalRate = !self::differs($pfRate, $agreedRate, $rateTol, 4);
            $pfCredit = !$originalRate && $pfRate < $agreedRate
                ? PurchaseAdjustments::matchingAdjustment((int)$po['id'], $pfRate, Loads::proformaKg($pf), $id) : null;
            if (!$originalRate && !$pfCredit) {
                $commercial['proforma_rate'] = [self::proformaRate($pf), (float)$po['rate_per_kg']];
                $issues['proforma'][] = 'Proforma rate differs from the agreed rate.';
            }
            $pfAmount = $pf['handwritten_amount'] ?? $pf['amount'];
            if (self::moneyDiffers($pfAmount, Loads::proformaKg($pf) * self::proformaRate($pf))) {
                $commercial['proforma_total'] = [$pfAmount, Loads::proformaKg($pf) * self::proformaRate($pf)];
                $issues['proforma'][] = 'Proforma value differs from its weight × rate.';
            }
        }
        if ($bill) {
            $billedRate = (float)$bill['rate_per_kg'];
            $billedKg = (float)$bill['kg'];
            $rateDelta = round($billedRate - $agreedRate, 4);
            if (!$adjustment && abs($rateDelta) > $rateTol) {
                $issues['tax_invoice'][] = 'Billed rate differs from the agreed rate.';
                $conditions['rate_difference'] = ['amount' => round($rateDelta * $billedKg, 2),
                    'detail' => ['diff_per_kg' => $rateDelta, 'billed' => $billedRate, 'agreed' => $agreedRate, 'kg' => $billedKg]];
            }
            $tax = $bill['tax_amount'] ?? 0;
            $rounding = $bill['round_off'] ?? 0;
            $basis = $bill['taxable_amount'] ?? ($bill['amount'] - $tax - $rounding);
            if (self::moneyDiffers($basis, $bill['kg'] * $bill['rate_per_kg']) || self::moneyDiffers($bill['amount'], $basis + $tax + $rounding)) {
                $commercial['invoice_total'] = [$basis, $bill['amount'], $bill['kg'], $bill['rate_per_kg'], $tax, $rounding];
                $issues['tax_invoice'][] = 'Invoice weight × rate, taxes, round-off and total do not reconcile.';
            }
            if ($pf) {
                if ($bill['bags'] !== $pf['bags'] || self::differs($bill['kg'], Loads::proformaKg($pf), $weightTol)) {
                    $commercial['invoice_quantity'] = [$bill['bags'], $pf['bags'], $bill['kg'], Loads::proformaKg($pf)];
                    $issues['tax_invoice'][] = 'Invoice bags or billed weight differ from the proforma.';
                }
                // A proforma at the original rate may precede the credit. Still reconcile each document's own total.
                if (!($adjustment && $originalRate)
                    && (self::differs($billedRate, $pfRate, $rateTol, 4) || self::moneyDiffers($basis, $pfAmount))) {
                    $commercial['invoice_proforma_value'] = [$bill['rate_per_kg'], self::proformaRate($pf), $basis, $pfAmount];
                    $issues['tax_invoice'][] = 'Invoice rate or pre-tax value differs from the proforma.';
                }
                if (($bill['proforma_no'] ?? $pf['proforma_no']) !== $pf['proforma_no'] || $bill['bill_date'] < $pf['date']) {
                    $issues['tax_invoice'][] = 'Invoice proforma number or date differs from the proforma record.';
                }
            }
            if ($origin && (self::differs($bill['kg'], $origin['net'], $weightTol) || (isset($origin['bags']) && $bill['bags'] !== $origin['bags']))) {
                $commercial['invoice_origin'] = [$bill['kg'], $origin['net'], $bill['bags'], $origin['bags'] ?? null];
                $issues['tax_invoice'][] = 'Billed weight or bags differ from the origin weighbridge.';
            }
            if (isset($bill['hsn']) && $po['hsn'] && $bill['hsn'] !== $po['hsn']) $issues['tax_invoice'][] = 'HSN differs from the purchase item.';
        }

        if ($lr && $origin) {
            if (isset($lr['weight_ton']) && self::differs($lr['weight_ton'] * 1000, $origin['net'], $weightTol)) {
                $issues['lorry_receipt'][] = 'LR weight differs from the origin weighbridge.';
            }
            if ($lr['date'] > substr($origin['at'], 0, 10)) $issues['lorry_receipt'][] = 'LR date is after the origin weighment.';
        }
        if ($lr && ($lr['advance'] ?? 0) > $lr['freight']) {
            $commercial['freight_advance'] = [$lr['freight'], $lr['advance']];
            $issues['lorry_receipt'][] = 'The freight advance exceeds the LR freight.';
        }
        if ($lr && $voucher) {
            if (self::moneyDiffers($lr['freight'], $voucher['amount'])) {
                $commercial['freight'] = [$lr['freight'], $voucher['amount']];
                $issues['mill_voucher'][] = 'Freight voucher and LR freight differ.';
            }
            if ($norm($lr['transporter']) !== $norm($voucher['payee']) || $voucher['date'] < $lr['date']
                || ($voucher['lr_no'] ?? $lr['lr_no']) !== $lr['lr_no']) {
                $issues['mill_voucher'][] = 'Payee, date or LR number differs from the lorry receipt.';
            }
        }
        if (isset($voucher['reported_weight'])) {
            [$weightIssues, $weightReview] = self::compareFreightWeight($voucher, $origin, $theni, $lr, $load['vehicle_no'], $weightTol);
            if ($weightIssues) $issues['mill_voucher'] = [...($issues['mill_voucher'] ?? []), ...$weightIssues];
            if ($weightReview) $review['mill_voucher'] = [...($review['mill_voucher'] ?? []), ...$weightReview];
        }
        if ($origin && $theni) {
            $duration = Loads::timestamp($theni['at']) - Loads::timestamp($origin['at']);
            if ($duration <= 4 * 3600 || $duration >= 120 * 3600) $issues['theni_weighbridge'][] = 'Review travel time between the weighments.';
            $arrivalDate = substr($theni['at'], 0, 10);
            if (($po['delivery_from'] && $arrivalDate < $po['delivery_from']) || ($po['delivery_to'] && $arrivalDate > $po['delivery_to'])) {
                $issues['theni_weighbridge'][] = 'Arrival is outside the agreed delivery window.';
            }
            $shortage = round($origin['net'] - $theni['net'], 3);
            $tolerance = max(Rules::num('weight_shortage_tolerance_kg', 50), $origin['net'] * Rules::num('weight_shortage_tolerance_pct', 0.5) / 100);
            if ($shortage > 0) {
                $agreedRate = (float)$po['rate_per_kg'];
                $billedRate = isset($bill['rate_per_kg']) ? (float)$bill['rate_per_kg'] : $agreedRate;
                // Value shortage at the agreed PO rate (or lower billed rate) so rate_difference on billed kg never double-counts missing kg.
                $rate = ($billedRate > 0 && $billedRate < $agreedRate) ? $billedRate : $agreedRate;
                $conditions['weight_shortage'] = ['amount' => round($shortage * $rate, 2),
                    'detail' => ['short_kg' => $shortage, 'rate' => $rate, 'agreed_rate' => $agreedRate, 'billed_rate' => $billedRate]];
                if ($shortage > $tolerance) $issues['theni_weighbridge'][] = 'The weight shortage exceeds the configured tolerance.';
            } elseif (abs($shortage) > $tolerance) {
                $issues['theni_weighbridge'][] = 'Theni weight exceeds the origin weight by more than the configured tolerance.';
            }
            $dispatchBags = $bill['bags'] ?? $origin['bags'] ?? $pf['bags'] ?? null;
            if (isset($theni['bags']) && $dispatchBags !== null && $theni['bags'] !== $dispatchBags) {
                $issues['theni_weighbridge'][] = 'Arrival bag count differs from the dispatch documents.';
            }
        }
        if (isset($usable['gps_photo'])) {
            [$result, $found] = Loads::gpsCheck($usable['gps_photo'], $load, fn($value) => self::plate($value));
            if ($result === 'match' && (!is_numeric(Rules::get('mill_lat', '')) || !is_numeric(Rules::get('mill_lng', '')))) {
                $place = self::name($usable['gps_photo']['place'] ?? null);
                if ($place === '') $review['gps_photo'][] = 'Verify the stamped location when mill coordinates are unset.';
                elseif (!preg_match('/\b(?:theni|teni)\b/u', $place)) {
                    $result = 'mismatch';
                    $found = 'The stamped location differs from Theni.';
                }
            }
            if ($result !== 'match') {
                $issues['gps_photo'][] = $found;
                $conditions['gps_missing'] = ['amount' => null, 'detail' => ['why' => $found]];
            }
        }
        $owner = $rc['owner_name'] ?? $vehicle['owner_name'] ?? null;
        if ($decl || $registered) {
            $declaration = $decl ?: $registered;
            $fy = $bill ? Books::fy($bill['bill_date']) : null;
            if (!in_array($load['vehicle_no'], $declaration['vehicles'], true) || Books::fy($declaration['signed_on']) !== $declaration['fy']
                || ($fy && ($declaration['fy'] !== $fy || $declaration['signed_on'] > $bill['bill_date']))) {
                $review['declaration_194c'][] = 'Provide a signed declaration covering this lorry and invoice financial year.';
            }
            if ($decl && $lr && $norm($lr['transporter']) !== $norm($decl['transporter'] ?? $decl['declarant'])) {
                $issues['declaration_194c'][] = 'The declaration transporter differs from the lorry receipt.';
            }
            if ($owner && $norm($owner) !== $norm($declaration['declarant'])) {
                $issues['rc'][] = 'Registration owner differs from the declaration.';
            }
        }
        if ($rc && !empty($vehicle['owner_name']) && $norm($rc['owner_name']) !== $norm($vehicle['owner_name'])) {
            $issues['rc'][] = 'Registration owner differs from the vehicle record.';
        }
        if ($rc && isset($rc['regn_date']) && $lr && $rc['regn_date'] > $lr['date']) $issues['rc'][] = 'Registration date is after the LR date.';

        if ($commercial) {
            $conditions['other'] = ['amount' => null, 'detail' => ['evidence_financial' => true, 'reason_label' => 'Invoice or freight difference',
                'basis' => 'Review the invoice, proforma and freight checks with the supplier.', 'differences' => $commercial]];
        }

        $checks = [];
        if ($adjustment) $checks['rate'] = ['match', $adjustment['note'], ['adjustment_id' => $adjustment['id']]];
        $hard = false;
        foreach (self::LABELS as $kind => $label) {
            $doc = $sources[$kind] ?? null;
            $previous = $rows[$kind] ?? [];
            $waived = !empty($previous['waived_by']) && !$doc && (in_array($kind, ['gps_photo', 'mill_voucher'], true) || !$required[$kind]);
            $why = [...($review[$kind] ?? []), ...($issues[$kind] ?? [])];
            $status = match (true) {
                isset($review[$kind]) => 'review',
                isset($issues[$kind]) => 'mismatch',
                $doc !== null => 'verified',
                $onFile[$kind] ?? false => 'on_file',
                $waived => 'waived',
                $required[$kind] => 'missing',
                default => 'optional',
            };
            $hard = $hard || in_array($status, ['missing', 'review'], true);
            DB::exec('INSERT INTO load_evidence (load_id,kind,status,required,document_id,issues,waived_by,waived_at,waiver_reason)
                VALUES (?,?,?,?,?,?::jsonb,?,?,?) ON CONFLICT (load_id,kind) DO UPDATE
                SET status = EXCLUDED.status, required = EXCLUDED.required, document_id = EXCLUDED.document_id, issues = EXCLUDED.issues,
                    reviewed_document_id = CASE WHEN load_evidence.document_id IS DISTINCT FROM EXCLUDED.document_id THEN NULL ELSE load_evidence.reviewed_document_id END,
                    reviewed_fields = CASE WHEN load_evidence.document_id IS DISTINCT FROM EXCLUDED.document_id THEN NULL ELSE load_evidence.reviewed_fields END,
                    reviewed_by = CASE WHEN load_evidence.document_id IS DISTINCT FROM EXCLUDED.document_id THEN NULL ELSE load_evidence.reviewed_by END,
                    reviewed_at = CASE WHEN load_evidence.document_id IS DISTINCT FROM EXCLUDED.document_id THEN NULL ELSE load_evidence.reviewed_at END',
                [$id, $kind, $status, $required[$kind] ? 't' : 'f', $doc['id'] ?? null, json_encode($why, JSON_THROW_ON_ERROR),
                    $previous['waived_by'] ?? null, $previous['waived_at'] ?? null, $previous['waiver_reason'] ?? null]);
            if (!empty($previous['waived_by']) && $status !== 'waived') {
                DB::exec('UPDATE load_evidence SET waived_by = NULL, waived_at = NULL, waiver_reason = NULL WHERE load_id = ? AND kind = ?', [$id, $kind]);
            }
            $checks['evidence_' . $kind] = match ($status) {
                'missing' => ['missing', "$label is missing."],
                'review' => ['warn', "$label — " . implode(' ', $why)],
                'mismatch' => ['mismatch', "$label — " . implode(' ', $why)],
                'waived' => ['match', "$label waived by the owner."],
                'on_file' => ['match', "$label on file."],
                'optional' => ['match', "$label is optional for this lorry."],
                default => ['match', "$label verified against the evidence received."],
            };
        }
        if (!self::qualityRecorded($load)) {
            $hard = true;
            $checks['arrival_quality'] = ['missing', 'Record the arrival quality check or raise a quality claim.'];
        }
        $strictYard = LorryControls::isStrictYardGate();
        foreach (LorryControls::evaluateGpsSlots($load, self::rows($id), true) as $slot => $info) {
            if ($slot === 'gps_unloading') continue;
            $checks['yard_' . $slot] = match ($info['status']) {
                'missing' => [$strictYard ? 'missing' : 'warn', "{$info['label']} is pending."],
                'review' => ['warn', "{$info['label']} — " . implode(' ', $info['issues'])],
                'mismatch' => ['mismatch', "{$info['label']} — " . implode(' ', $info['issues'])],
                'waived' => ['match', "{$info['label']} waived by the owner."],
                default => ['match', "{$info['label']} recorded."],
            };
            if ($strictYard && in_array($info['status'], ['missing', 'review', 'mismatch'], true)) {
                $hard = true;
            }
        }
        $scannerStatus = $load['scanner_status'] ?? 'pending';
        if ($scannerStatus === 'issue') {
            $checks['scanner_check'] = ['mismatch', 'Lorry Ultra Scanner flagged an anomaly: ' . ($load['scanner_notes'] ?: 'inspection required.')];
            $hard = true;
        } elseif ($scannerStatus === 'pending') {
            $checks['scanner_check'] = [$strictYard ? 'missing' : 'warn', 'Lorry Ultra Scanner check pending.'];
            if ($strictYard) $hard = true;
        } elseif ($scannerStatus === 'waived') {
            $checks['scanner_check'] = ['match', 'Lorry Ultra Scanner check waived by the owner.'];
        } else {
            $checks['scanner_check'] = ['match', 'Lorry Ultra Scanner check OK.'];
        }
        $weights = LorryControls::evaluateWeights($load);
        if ($weights['explanation_required']) {
            $parts = [];
            if ($weights['tare_weight_variance']) $parts[] = sprintf('tare diff %+.0f kg', $weights['tare_diff_kg']);
            if ($weights['gross_weight_variance']) $parts[] = sprintf('gross diff %+.0f kg', $weights['gross_diff_kg']);
            $checks['weight_variance'] = [$strictYard ? 'mismatch' : 'warn',
                'Tare/Gross weight difference exceeds +-50 kg (' . implode(', ', $parts) . '). Operator explanation required.'];
            LorryControls::notifyWeightVarianceIfNeeded($load, $weights);
            if ($strictYard) $hard = true;
        } elseif ($weights['variance_detected']) {
            $checks['weight_variance'] = ['match', 'Tare/Gross variance > 50 kg explained by operator.'];
        }
        StaffKpi::evaluateLoad($id);
        return [$load, $checks, $conditions, $hard];
    }

    /** Resolve the current version-aware tax invoice / bill of supply fields for a lorry, respecting matching review overrides only. */
    public static function verifiedBillFields(int $loadId): ?array
    {
        $row = DB::one("SELECT d.id, d.fields, le.reviewed_document_id, le.reviewed_fields
            FROM loads l
            LEFT JOIN load_evidence le ON le.load_id = l.id AND le.kind = 'tax_invoice'
            LEFT JOIN documents d ON d.id = COALESCE(
                CASE WHEN le.reviewed_document_id IS NOT NULL AND le.reviewed_document_id = le.document_id THEN le.reviewed_document_id ELSE le.document_id END,
                (SELECT d2.id FROM documents d2 WHERE d2.load_id = l.id AND d2.evidence_superseded_at IS NULL
                    AND d2.doc_type IN ('tax_invoice', 'bill_of_supply') AND d2.status = 'read' ORDER BY d2.id DESC LIMIT 1)
            )
            WHERE l.id = ?", [$loadId]);
        if (!$row || !$row['id']) return null;
        $raw = ($row['reviewed_document_id'] !== null && (int)$row['reviewed_document_id'] === (int)$row['id'])
            ? $row['reviewed_fields']
            : $row['fields'];
        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function fill(array $load, array $docs, array &$review): array
    {
        $bill = $docs['tax_invoice'] ?? [];
        $lr = $docs['lorry_receipt'] ?? [];
        $fields = [
            'bill_no' => ['tax_invoice', $bill['bill_no'] ?? null], 'bill_date' => ['tax_invoice', $bill['bill_date'] ?? null],
            'bags' => ['tax_invoice', $bill['bags'] ?? null], 'bill_rate_per_kg' => ['tax_invoice', $bill['rate_per_kg'] ?? null],
            'bill_amount' => ['tax_invoice', $bill['amount'] ?? null],
            'bill_tax_amount' => ['tax_invoice', isset($bill['tax_amount']) ? round((float)$bill['tax_amount'], 2) : null],
            'origin_net_kg' => ['origin_weighbridge', $docs['origin_weighbridge']['net'] ?? (($docs['proforma'] ?? []) ? Loads::proformaKg($docs['proforma']) : null)],
            'origin_gross_kg' => ['origin_weighbridge', $docs['origin_weighbridge']['gross'] ?? null],
            'origin_tare_kg' => ['origin_weighbridge', $docs['origin_weighbridge']['tare'] ?? null],
            'origin_at' => ['origin_weighbridge', $docs['origin_weighbridge']['at'] ?? null],
            'theni_net_kg' => ['theni_weighbridge', $docs['theni_weighbridge']['net'] ?? null],
            'theni_gross_kg' => ['theni_weighbridge', $docs['theni_weighbridge']['gross'] ?? null],
            'theni_tare_kg' => ['theni_weighbridge', $docs['theni_weighbridge']['tare'] ?? null],
            'theni_at' => ['theni_weighbridge', $docs['theni_weighbridge']['at'] ?? null],
            'proforma_no' => ['proforma', $docs['proforma']['proforma_no'] ?? null],
            'lr_no' => ['lorry_receipt', $lr['lr_no'] ?? null],
            'freight_amount' => ['lorry_receipt', $lr['freight'] ?? null],
        ];
        $derived = json_decode($load['evidence_derived'], true);
        $fill = $next = [];
        foreach ($fields as $key => [$kind, $value]) {
            if ($load[$key] === null || isset($derived[$key])) {
                if ($value !== null) {
                    $next[$key] = true;
                    $fill[$key] = $value;
                } elseif (($derived[$key] ?? null) === 'auto' && $load[$key] !== null) {
                    // Preserve initial auto-matched pending kg until an origin weighbridge or proforma overrides it.
                    $next[$key] = 'auto';
                } elseif ($load[$key] !== null) {
                    $fill[$key] = null;
                }
                continue;
            }
            if ($value === null || ($key === 'origin_net_kg' && !isset($docs['origin_weighbridge']))) continue;
            $same = match ($key) {
                'origin_at', 'theni_at' => strtotime($load[$key]) === strtotime($value),
                'origin_net_kg', 'theni_net_kg', 'origin_gross_kg', 'origin_tare_kg', 'theni_gross_kg', 'theni_tare_kg' => !self::differs((float)$load[$key], $value, 0),
                'bill_amount', 'freight_amount', 'bill_tax_amount' => !self::moneyDiffers((float)$load[$key], $value),
                'bill_rate_per_kg' => !self::differs((float)$load[$key], $value, 0, 4),
                'bags' => (float)$load[$key] === $value,
                default => strcasecmp((string)$load[$key], (string)$value) === 0,
            };
            if (!$same) $review[$kind][] = 'Correct the recorded lorry figure for ' . str_replace('_', ' ', $key) . ' to match the document.';
        }
        $mergedWeights = LorryControls::evaluateWeights(array_replace($load, $fill));
        $fill['tare_diff_kg'] = $mergedWeights['tare_diff_kg'];
        $fill['gross_diff_kg'] = $mergedWeights['gross_diff_kg'];
        $fill['evidence_derived'] = json_encode($next, JSON_THROW_ON_ERROR);
        DB::update('loads', (int)$load['id'], $fill);
        return $fill;
    }

    private static function registeredDeclaration(array $load, array $lr, array $bill, array $vehicle): ?array
    {
        if (!$bill || !$lr) return null;
        $rows = DB::all('SELECT d.declarant, d.fy, d.signed_on, d.vehicles, t.id, t.name, t.owner_name
            FROM tds_declarations_194c d JOIN transporters t ON t.id = d.transporter_id
            WHERE ? = ANY(d.vehicles) AND d.fy = ? AND d.signed_on <= ?', [$load['vehicle_no'], Books::fy($bill['bill_date']), $bill['bill_date']]);
        foreach ($rows as $row) {
            if (!$row['declarant'] || ($load['transporter_id'] && (int)$row['id'] !== (int)$load['transporter_id'])
                || (!empty($vehicle['transporter_id']) && (int)$row['id'] !== (int)$vehicle['transporter_id'])) continue;
            if (in_array(self::name($lr['transporter']), [self::name($row['name']), self::name($row['owner_name'])], true)) {
                $row['vehicles'] = DB::arrOut($row['vehicles']);
                return $row;
            }
        }
        return null;
    }

    private static function matchesItem(array $fields, array $po): bool
    {
        $read = self::name($fields['item'] ?? $fields['material']);
        $name = self::name($po['item']);
        $commodity = self::name($po['commodity']);
        $grade = self::name($po['grade']);
        if ($commodity === '' || (!str_contains(" $read ", " $commodity ") && $read !== $name)) return false;
        if (!empty($fields['grade']) && $grade !== '' && self::name($fields['grade']) !== $grade) return false;
        return $grade === '' || !preg_match('/\b(?:faq|sq|nadu)\b/', $read) || str_contains(" $read ", " $grade ");
    }

    private static function name(?string $value): string
    {
        $name = mb_strtolower((string)$value);
        $name = preg_replace('/\b(?:orid|urad|ulundu?|black\s+(?:matpe|gram))\b/u', 'urad', $name);
        // Word order does not matter: "A MANIKANDAN" on the RC is "MANIKANDAN.A" on the declaration.
        $words = preg_split('/[^\pL\pN]+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
        sort($words);
        return implode(' ', $words);
    }

    private static function differs(float $a, float $b, float $tolerance, int $precision = 3): bool
    {
        return round(abs($a - $b), $precision) > $tolerance;
    }

    private static function moneyDiffers(float $a, float $b): bool
    {
        return self::differs($a, $b, 0.01, 2);
    }
}
