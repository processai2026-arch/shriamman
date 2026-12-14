<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Notify;
use App\Core\Rules;
use App\Core\V;

/**
 * One lorry of a deal. Documents are read into fields; these checks are plain PHP (never AI):
 * lorry number, 194C declaration, commodity, bill vs proforma, travel time, GPS photo, Theni weight, rate.
 */
final class Loads
{
    public const CHECKABLE = ['arriving', 'reading', 'needs_you', 'accepted'];
    private const DOCUMENT_LABELS = [
        'bill_of_supply' => 'Bill of Supply', 'tax_invoice' => 'Tax Invoice', 'proforma' => 'Proforma',
        'origin_weighbridge' => 'Origin slip', 'theni_weighbridge' => 'Theni slip', 'lorry_receipt' => 'Lorry Receipt',
        'declaration_194c' => '194C declaration', 'rc' => 'Registration Certificate', 'gps_photo' => 'GPS photo',
        'gps_arrival_tarpaulin' => 'GPS tarpaulin arrival', 'gps_unloading' => 'GPS unloading',
        'gps_empty_lorry' => 'GPS empty lorry', 'gps_clean_area' => 'GPS clean area',
        'mill_voucher' => 'Mill Voucher', 'bank_page' => 'Bank page', 'material_report' => 'Material Report',
        'purchase_register' => 'Purchase Register', 'settlement_sheet' => 'Settlement sheet',
        'bank_statement' => 'Bank statement', 'other' => 'Other document',
    ];
    private const CHECK_LABELS = [
        'lorry_number' => 'Lorry number', 'declaration' => '194C declaration', 'commodity' => 'Commodity',
        'bill_vs_proforma' => 'Bill against proforma', 'travel_time' => 'Travel time', 'gps_photo' => 'GPS photo',
        'theni_weight' => 'Theni weight', 'rate' => 'Bill rate', 'reading_confidence' => 'Document readings',
        'scanner_check' => 'Lorry Ultra Scanner', 'weight_variance' => 'Tare/Gross weight check',
        'yard_gps_arrival_tarpaulin' => 'GPS tarpaulin arrival', 'yard_gps_empty_lorry' => 'GPS empty lorry',
        'yard_gps_clean_area' => 'GPS clean area',
    ];
    private const EXCEPTION_LABELS = [
        'weight_shortage' => 'Weight shortage', 'rate_difference' => 'Rate difference', 'gps_missing' => 'GPS photo',
        'quality' => 'Quality', 'yield' => 'Yield', 'duplicate_freight' => 'Duplicate freight', 'other' => 'Other exception',
    ];

    public static function create(int $poId, array $in, string $via = 'screen'): array
    {
        self::checkEditPermissions($in, $via === 'screen');
        $vehicle = V::vehicle($in['vehicle_no'] ?? null) ?? throw new HttpError('Lorry number is required', 422);
        return DB::tx(function () use ($poId, $vehicle, $in, $via) {
            $po = DB::one('SELECT status, delivery_place FROM purchase_orders WHERE id = ? FOR UPDATE', [$poId]) ?? throw new HttpError('Deal not found', 404);
            if (!in_array($po['status'], ['open', 'draft'], true)) throw new HttpError('Choose an open deal to add a lorry', 409);
            $no = (int)DB::value('SELECT COALESCE(MAX(load_no),0)+1 FROM loads WHERE po_id = ?', [$poId]);
            // Start full evidence checklist for every operational channel; preserve legacy pre-tracking only for opening imports.
            $tracked = $via !== 'import';
            $delivery = V::oneOf($in, 'arrival_delivery_place', ['theni', 'spot']);
            $policy = V::oneOf($in, 'approval_policy', ['auto', 'manual']);
            $manualPost = !empty($in['require_manual_post']) || $policy === 'manual';
            $policy = $policy ?? ($manualPost ? 'manual' : null);
            $creator = Auth::user();
            $opId = V::int($in, 'operator_user_id', false);
            if ($opId === null && $creator && in_array($creator['role'] ?? '', ['mill', 'store'], true)) {
                $opId = (int)$creator['id'];
            }
            $seqToday = (int)DB::value(
                "SELECT COALESCE(MAX(lorry_sequence_of_day), 0) + 1 FROM loads
                 WHERE (created_at AT TIME ZONE 'Asia/Kolkata')::date = (now() AT TIME ZONE 'Asia/Kolkata')::date"
            );
            $bagsIn = V::int($in, 'bags', false);
            $theniNetIn = V::num($in, 'theni_net_kg', false, 0);
            $id = DB::insert('loads', ['po_id' => $poId, 'load_no' => $no, 'vehicle_no' => $vehicle,
                'proforma_no' => V::str($in, 'proforma_no', false, 120),
                'arrival_delivery_place' => $delivery,
                'bags' => $bagsIn, 'origin_net_kg' => V::num($in, 'origin_net_kg', false, 0),
                'theni_net_kg' => $theniNetIn, 'bill_no' => V::str($in, 'bill_no', false),
                'bill_rate_per_kg' => V::num($in, 'bill_rate_per_kg', false, 0), 'bill_amount' => V::num($in, 'bill_amount', false, 0),
                'evidence_started_at' => $tracked ? date('c') : null,
                'require_manual_post' => $manualPost,
                'approval_policy' => $policy,
                'operator_user_id' => $opId,
                'lorry_sequence_of_day' => $seqToday,
                'evidence_derived' => $via === 'auto' && isset($in['origin_net_kg']) ? ['origin_net_kg' => 'auto'] : '{}']);
            DB::exec('UPDATE purchase_orders SET last_activity_at = now() WHERE id = ?', [$poId]);
            DB::exec('INSERT INTO vehicles (regn_no) VALUES (?) ON CONFLICT DO NOTHING', [$vehicle]);
            Audit::log('create', 'load', $id, null, ['po_id' => $poId, 'vehicle_no' => $vehicle, 'require_manual_post' => $manualPost], $via);
            if ($delivery !== null) self::auditArrivalDelivery($id, null, $po['delivery_place'], $delivery);
            if ($tracked) {
                QualityControl::notifyArrival(['id' => $id, 'po_id' => $poId, 'vehicle_no' => $vehicle, 'bags' => $bagsIn, 'theni_net_kg' => $theniNetIn]);
                LorryControls::checkWatchlistOnArrival($vehicle, $id, $poId);
            }
            return $tracked ? self::crossCheck($id, false) : self::get($id);
        });
    }

    public static function recordArrival(array $in): array
    {
        return DB::tx(function () use ($in) {
            $poId = (int)$in['po_id'];
            $po = DB::one('SELECT status, delivery_place FROM purchase_orders WHERE id = ? FOR UPDATE', [$poId]);
            if (($po['status'] ?? null) !== 'open') throw new HttpError('Choose an open purchase Ref for this arrival.', 409);

            $matchedId = $in['load_id'] ?? null;
            $rows = DB::all("SELECT id, vehicle_no, proforma_no, theni_net_kg, status, evidence_started_at, arrival_delivery_place, operator_user_id FROM loads
                WHERE po_id = ? AND (id = ? OR (?::bigint IS NULL AND (lower(proforma_no) = lower(?) OR
                    (vehicle_no = ? AND proforma_no IS NULL AND status IN ('arriving','reading','needs_you','accepted')))))
                ORDER BY id FOR UPDATE", [$poId, $matchedId, $matchedId, $in['proforma_no'], $in['vehicle_no']]);
            if (!$rows && $matchedId !== null) throw new HttpError('The matched lorry changed. Ask for a fresh arrival card.', 409);
            if (!$rows) return self::create($poId, $in, 'agent');
            $load = $rows[0];
            if (count($rows) > 1 || $load['vehicle_no'] !== $in['vehicle_no']
                || (isset($in['proforma_no'], $load['proforma_no']) && strcasecmp($load['proforma_no'], $in['proforma_no']) !== 0)
                || (isset($in['theni_net_kg'], $load['theni_net_kg']) && abs((float)$load['theni_net_kg'] - $in['theni_net_kg']) >= 0.0005)) {
                throw new HttpError('This arrival conflicts with an existing lorry. Review the lorry on the purchase screen.', 409);
            }
            $id = (int)$load['id'];
            $checkable = in_array($load['status'], self::CHECKABLE, true);
            $delivery = V::oneOf($in, 'arrival_delivery_place', ['theni', 'spot']);
            $recorded = $load['arrival_delivery_place'];
            $termsChanged = $delivery !== null && $delivery !== $recorded;
            if ($termsChanged && !$checkable && $delivery !== ($recorded ?? $po['delivery_place'])) {
                throw new HttpError('This lorry is closed. Review its posting before changing the delivery terms.', 409);
            }
            if ($termsChanged && $checkable) {
                if (array_key_exists('expected_arrival_delivery_place', $in) && $in['expected_arrival_delivery_place'] !== $recorded) {
                    throw new HttpError('Delivery terms changed after review. Ask for a fresh arrival card.', 409);
                }
                DB::update('loads', $id, ['arrival_delivery_place' => $delivery]);
                DB::exec('UPDATE purchase_orders SET last_activity_at = now() WHERE id = ?', [$poId]);
                self::auditArrivalDelivery($id, $recorded, $po['delivery_place'], $delivery);
            }
            if (!empty($in['await']) || ($load['proforma_no'] !== null && $load['theni_net_kg'] !== null && ($load['evidence_started_at'] || !$checkable))) {
                QualityControl::notifyArrival($load);
                LorryControls::checkWatchlistOnArrival($load['vehicle_no'], $id, $poId);
                return $termsChanged && $checkable && $load['evidence_started_at'] ? self::crossCheck($id, false) : self::get($id);
            }
            if (!$checkable) {
                throw new HttpError('This lorry can no longer be edited.', 409);
            }
            $fields = ['proforma_no' => $load['proforma_no'] ?? $in['proforma_no'], 'theni_net_kg' => $in['theni_net_kg']];
            if (!$load['evidence_started_at']) $fields['evidence_started_at'] = date('c');
            if ($load['operator_user_id'] === null) {
                $creator = Auth::user();
                if ($creator && in_array($creator['role'] ?? '', ['mill', 'store'], true)) {
                    $fields['operator_user_id'] = (int)$creator['id'];
                }
            }
            DB::update('loads', $id, $fields);
            DB::exec("UPDATE loads SET evidence_derived = evidence_derived - 'theni_net_kg' - 'proforma_no' WHERE id = ?", [$load['id']]);
            DB::exec('UPDATE purchase_orders SET last_activity_at = now() WHERE id = ?', [$poId]);
            Audit::log('update', 'load', $id, array_intersect_key($load, $fields), $fields, 'agent');
            QualityControl::notifyArrival(array_replace($load, $fields));
            LorryControls::checkWatchlistOnArrival($load['vehicle_no'], $id, $poId);
            return self::crossCheck($id, false);
        });
    }

    private static function auditArrivalDelivery(int $id, ?string $previous, ?string $orderDelivery, string $confirmed): void
    {
        Audit::log('confirm arrival delivery', 'load', $id,
            ['arrival_delivery_place' => $previous, 'order_delivery_place' => $orderDelivery],
            ['arrival_delivery_place' => $confirmed], 'agent');
    }

    public static function get(int $id): array
    {
        $l = self::row($id);
        $l['documents'] = DB::all('SELECT id, doc_type, original_name, mime, status, error, fields, confidence, page_no, created_at, upload_category FROM documents WHERE load_id = ? AND evidence_superseded_at IS NULL ORDER BY id', [$id]);
        if ((Auth::user()['role'] ?? '') === 'qc') {
            $l['documents'] = array_values(array_filter($l['documents'], fn($d) => !\App\Ai\Documents::isCommercialRow($d)));
            unset($l['bill_no']);
        }
        foreach ($l['documents'] as &$d) $d['fields'] = $d['fields'] ? json_decode($d['fields'], true) : null;
        $l['checks'] = DB::all('SELECT check_key, found, result, detail FROM cross_checks WHERE load_id = ? ORDER BY id', [$id]);
        foreach ($l['checks'] as &$c) $c['detail'] = $c['detail'] ? json_decode($c['detail'], true) : null;
        $l['exceptions'] = DB::all('SELECT id, kind, amount, status, detail, decision_note FROM exceptions WHERE load_id = ? ORDER BY id', [$id]);
        foreach ($l['exceptions'] as &$e) $e['detail'] = $e['detail'] ? json_decode($e['detail'], true) : null;
        $l['evidence'] = LoadEvidence::summary($l);
        $l['yard_controls'] = $l['evidence']['yard_controls'] ?? LorryControls::summary($l);
        $watch = DB::one(
            'SELECT v.watchlisted, v.watchlist_reason, v.watchlisted_at, u.name AS watchlisted_by
               FROM vehicles v LEFT JOIN users u ON u.id = v.watchlisted_by
              WHERE v.regn_no = ? AND v.watchlisted = TRUE',
            [$l['vehicle_no']]
        );
        $l['watchlist_alert'] = $watch ? [
            'watchlisted' => true,
            'reason' => $watch['watchlist_reason'],
            'watchlisted_at' => $watch['watchlisted_at'],
            'watchlisted_by' => $watch['watchlisted_by'],
        ] : null;
        $latestQc = DB::one(
            'SELECT q.*, u.name AS inspected_by_name, rev.name AS owner_reviewed_by_name
               FROM qc_reports q
               JOIN users u ON u.id = q.inspected_by
               LEFT JOIN users rev ON rev.id = q.owner_reviewed_by
              WHERE q.load_id = ? ORDER BY q.id DESC LIMIT 1',
            [$id]
        );
        $l['qc_report'] = QualityControl::formatReport($latestQc ?: null);
        $eligible = in_array($l['status'], self::CHECKABLE, true);
        if (!Auth::seesMoney()) {
            unset($l['evidence_derived']);
            $l['checks'] = array_values(array_filter($l['checks'], fn($c) => $c['check_key'] !== 'rate'));
            $l['exceptions'] = [];
            return Purchase::withoutMoney($l);
        }
        $l['posting_blocks'] = $eligible ? self::postingProblems($l) : [];
        $l['can_post'] = $l['status'] === 'accepted' && !$l['posting_blocks'];
        $l['can_approve'] = Auth::is() && $l['status'] === 'needs_you' && !$l['posting_blocks'];
        $l['check_failures'] = $eligible && $l['status'] !== 'accepted' ? self::checkReasons($l['checks']) : [];
        unset($l['evidence_derived']);
        return $l;
    }

    /** Serialize evidence, posting and claim updates on the purchase order before locking its lorry. */
    public static function lockDeal(int $id): void
    {
        DB::value('SELECT p.id FROM purchase_orders p JOIN loads ld ON ld.po_id = p.id WHERE ld.id = ? FOR UPDATE OF p', [$id]);
    }

    private static function row(int $id, bool $lock = false): array
    {
        if ($lock) self::lockDeal($id);
        return DB::one('SELECT ld.*, p.ref_no, p.rate_per_kg AS po_rate, COALESCE(ld.arrival_delivery_place, p.delivery_place) AS delivery_place,
            p.party_ledger_id, l.name AS party
            FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id JOIN ledgers l ON l.id = p.party_ledger_id WHERE ld.id = ?'
            . ($lock ? ' FOR UPDATE OF ld' : ''), [$id]) ?? throw new HttpError('Lorry not found', 404);
    }

    private static function checkEditPermissions(array $input, bool $screen = true): void
    {
        if ($screen && !Auth::seesMoney() && (array_filter(array_keys($input), [Purchase::class, 'isMoneyField'])
            || array_key_exists('require_manual_post', $input) || array_key_exists('approval_policy', $input))) {
            throw new HttpError('Only the owner, manager or accountant can change amounts', 403);
        }
    }

    /** Persist manual posting requirement on the lorry so later checks never auto-post it. */
    public static function requireManualPost(int $loadId, string $via = 'auto'): void
    {
        if (DB::exec("UPDATE loads SET require_manual_post = true, approval_policy = 'manual'
            WHERE id = ? AND (NOT require_manual_post OR approval_policy IS DISTINCT FROM 'manual')", [$loadId])) {
            Audit::log('require_manual_post', 'load', $loadId, null, ['require_manual_post' => true, 'approval_policy' => 'manual'], $via);
        }
    }

    public static function update(int $id, array $in): array
    {
        self::checkEditPermissions($in);
        $row = array_filter(['bags' => V::int($in, 'bags', false), 'origin_net_kg' => V::num($in, 'origin_net_kg', false, 0),
            'theni_net_kg' => V::num($in, 'theni_net_kg', false, 0), 'bill_no' => V::str($in, 'bill_no', false),
            'bill_rate_per_kg' => V::num($in, 'bill_rate_per_kg', false, 0), 'bill_amount' => V::num($in, 'bill_amount', false, 0),
            'freight_amount' => V::num($in, 'freight_amount', false, 0), 'lr_no' => V::str($in, 'lr_no', false),
            'proforma_no' => V::str($in, 'proforma_no', false), 'bill_date' => V::date($in, 'bill_date', false)], fn($v) => $v !== null);
        if (array_key_exists('approval_policy', $in)) {
            $policy = V::oneOf($in, 'approval_policy', ['auto', 'manual']);
            if ($policy !== null) {
                $row['approval_policy'] = $policy;
                $row['require_manual_post'] = $policy === 'manual';
            }
        } elseif (array_key_exists('require_manual_post', $in)) {
            $manual = (bool)$in['require_manual_post'];
            $row['require_manual_post'] = $manual;
            $row['approval_policy'] = $manual ? 'manual' : 'auto';
        }
        foreach (['origin_at', 'theni_at'] as $field) {
            if (empty($in[$field])) continue;
            if (self::timestamp($in[$field]) === null) throw new HttpError('Enter a weighment date and time (YYYY-MM-DD HH:MM).', 422);
            $row[$field] = $in[$field];
        }
        return DB::tx(function () use ($id, $row) {
            $before = self::row($id, true);
            if (!in_array($before['status'], self::CHECKABLE, true)) throw new HttpError('Cancel the posting before changing a posted lorry. Rejected lorries cannot be changed.', 409);
            if ($row) {
                $update = $row;
                if ($before['evidence_started_at']) {
                    $derived = array_diff_key(json_decode($before['evidence_derived'], true), $row);
                    $update['evidence_derived'] = json_encode($derived, JSON_THROW_ON_ERROR);
                }
                DB::update('loads', $id, $update);
                Audit::log('update', 'load', $id, array_intersect_key($before, $row), $row);
            }
            return self::crossCheck($id);
        });
    }

    /** Recheck with the same lock as posting, so a posted lorry's inputs cannot change. */
    public static function crossCheck(int $loadId, bool $allowAuto = true): array
    {
        return DB::tx(function () use ($loadId, $allowAuto) {
            $load = self::row($loadId, true);
            if (!in_array($load['status'], self::CHECKABLE, true)) return self::get($loadId);
            return self::runChecks($load, $allowAuto);
        });
    }

    public static function proformaKg(array $f): ?float
    {
        if (is_numeric($f['handwritten_kg'] ?? null)) return (float)$f['handwritten_kg'];
        if (!is_numeric($f['qty'] ?? null)) return null;
        $factor = ['qtl' => 100, 'mt' => 1000, 'kg' => 1][strtolower(trim((string)($f['qty_unit'] ?? '')))] ?? null;
        return $factor === null ? null : (float)$f['qty'] * $factor;
    }

    public static function timestamp(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/\d{1,2}:\d{2}/', $value)) return null;
        $parts = date_parse($value);
        if (!$parts['year'] || !$parts['month'] || !$parts['day'] || $parts['warning_count'] || $parts['error_count']) return null;
        $at = strtotime($value);
        return $at === false ? null : $at;
    }

    private static function runChecks(array $load, bool $allowAuto, bool $forceReview = false): array
    {
        if ($load['evidence_started_at']) {
            $po = DB::one('SELECT p.*, l.name AS party, l.party_name, l.gstin, i.name AS item, i.commodity, i.grade, i.hsn,
                b.name AS broker, b.party_name AS broker_party FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id
                JOIN stock_items i ON i.id = p.item_id LEFT JOIN ledgers b ON b.id = p.broker_ledger_id WHERE p.id = ?', [$load['po_id']]);
            [$load, $checks, $conditions, $incomplete] = LoadEvidence::evaluate($load, $po);
            return self::saveChecks($load, $checks, $conditions, $allowAuto, $forceReview, $incomplete);
        }
        $loadId = (int)$load['id'];
        $docs = $confidence = [];
        foreach (DB::all("SELECT doc_type, fields, confidence, status FROM documents WHERE load_id = ?
            AND evidence_superseded_at IS NULL AND ((status = 'read' AND fields IS NOT NULL) OR doc_type IN ('gps_photo', 'gps_unloading')) ORDER BY id", [$loadId]) as $d) {
            $read = $d['status'] === 'read';
            $key = $d['doc_type'] === 'gps_unloading' && !isset($docs['gps_photo']) ? 'gps_photo' : $d['doc_type'];
            $docs[$key] = $read ? (json_decode((string)$d['fields'], true) ?: []) : [];
            $confidence[$key] = $read ? $d['confidence'] : null;
        }
        $v = $load['vehicle_no'];
        $checks = [];
        $norm = fn($s) => is_string($s) ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $s)) : null;

        // Fill load values from documents where still empty
        $billType = isset($docs['bill_of_supply']) ? 'bill_of_supply' : 'tax_invoice';
        $bill = $docs[$billType] ?? null;
        $origin = $docs['origin_weighbridge'] ?? null;
        $theni = $docs['theni_weighbridge'] ?? null;
        $lr = $docs['lorry_receipt'] ?? null;
        $billDate = $load['bill_date'];
        if (!$billDate && is_string($bill['bill_date'] ?? null)) {
            try { $billDate = V::date($bill, 'bill_date', false); } catch (HttpError) {}
        }
        $fill = array_filter([
            'bill_no' => $load['bill_no'] ?: ($bill['bill_no'] ?? null),
            'bill_date' => $billDate,
            'bags' => $load['bags'] ?: ($bill['bags'] ?? $origin['bags'] ?? null),
            'origin_net_kg' => $load['origin_net_kg'] ?: ($origin['net'] ?? $bill['kg'] ?? null),
            'origin_at' => $load['origin_at'] ?: (self::timestamp($origin['at'] ?? null) !== null ? $origin['at'] : null),
            'theni_net_kg' => $load['theni_net_kg'] ?: ($theni['net'] ?? null),
            'theni_at' => $load['theni_at'] ?: (self::timestamp($theni['at'] ?? null) !== null ? $theni['at'] : null),
            'bill_rate_per_kg' => $load['bill_rate_per_kg'] ?: ($bill['rate_per_kg'] ?? null),
            'bill_amount' => $load['bill_amount'] ?: ($bill['amount'] ?? null),
            'freight_amount' => $load['freight_amount'] ?? $lr['freight'] ?? null,
            'lr_no' => $load['lr_no'] ?: ($lr['lr_no'] ?? null),
            'proforma_no' => $load['proforma_no'] ?: ($docs['proforma']['proforma_no'] ?? null),
        ], fn($x) => $x !== null && $x !== '');
        if ($fill) { DB::update('loads', $loadId, $fill); $load = array_merge($load, $fill); }

        // 1 lorry number on every document
        $seen = []; $other = [];
        $used = [$billType, 'proforma', 'origin_weighbridge', 'theni_weighbridge', 'gps_photo'];
        if ($lr !== null && isset($lr['freight'])) $used[] = 'lorry_receipt';
        foreach ($docs as $type => $f) {
            $n = $norm($f['vehicle_no'] ?? $f['plate'] ?? null);
            if (!$n || $type === 'gps_photo') continue;
            $used[] = $type;
            $n === $v ? $seen[] = $type : $other[self::DOCUMENT_LABELS[$type] ?? 'Document'] = $n;
        }
        $checks['lorry_number'] = [$other ? 'mismatch' : ($seen ? 'match' : 'missing'),
            $other ? 'Different lorry number on ' . implode(', ', array_keys($other)) : ($seen ? "$v appears on " . count($seen) . ' documents' : 'No document shows the lorry number'),
            ['other' => $other]];

        // 2 194C declaration for the bill's financial year
        if ((float)$load['freight_amount'] <= 0) {
            $checks['declaration'] = ['match', 'No freight on this lorry'];
        } elseif (!$load['bill_date']) {
            $checks['declaration'] = ['missing', 'Bill date is needed to check the declaration year'];
        } else {
            $fy = Books::fy($load['bill_date']);
            $registered = array_column(DB::all('SELECT fy FROM tds_declarations_194c WHERE ? = ANY(vehicles) ORDER BY fy DESC', [$v]), 'fy');
            $decl = $docs['declaration_194c'] ?? null;
            if (!in_array($fy, $registered, true) && $decl !== null) $used[] = 'declaration_194c';
            $docYear = in_array($v, array_map($norm, (array)($decl['vehicles'] ?? [])), true) ? ($decl['fy'] ?? null) : null;
            if (in_array($fy, $registered, true) || $docYear === $fy) {
                $checks['declaration'] = ['match', "Declaration covers this lorry for $fy", ['no_tds_on_freight' => true]];
            } else {
                $otherYear = $docYear ?? $registered[0] ?? null;
                $checks['declaration'] = ['missing', $otherYear ? "Declaration is for $otherYear, bill is $fy" : "No 194C declaration covers this lorry for $fy"];
            }
        }

        // 3 commodity
        $names = array_filter([$bill['item'] ?? null, $docs['proforma']['item'] ?? null, $docs['origin_weighbridge']['material'] ?? null]);
        $isUrad = fn($s) => (bool)preg_match('/urad|orid|black\s*(?:mat|gram)|ulund|dhall|dal/i', (string)$s);
        $checks['commodity'] = [$names ? (count(array_filter($names, $isUrad)) === count($names) ? 'match' : 'warn') : 'missing', implode(' / ', $names) ?: 'Commodity was not read'];

        // 4 bill vs proforma (bags, kg)
        $pf = $docs['proforma'] ?? null;
        if ($bill !== null && $pf !== null) {
            $billBags = $bill['bags'] ?? null;
            $pfBags = $pf['bags'] ?? null;
            $billKg = is_numeric($bill['kg'] ?? null) ? (float)$bill['kg'] : null;
            $pfKg = self::proformaKg($pf);
            $sameBags = is_numeric($billBags) && is_numeric($pfBags) && (float)$billBags === (float)$pfBags;
            $sameKg = $billKg !== null && $pfKg !== null && round(abs($billKg - $pfKg), 3) <= Rules::num('proforma_kg_tolerance_kg', 0);
            $kg = fn(?float $n) => $n === null ? 'weight not read' : rtrim(rtrim(number_format($n, 3), '0'), '.') . ' kg';
            $bags = $sameBags ? "$billBags bags both" : 'Bill bags ' . ($billBags ?? 'not read') . ' vs proforma bags ' . ($pfBags ?? 'not read');
            $checks['bill_vs_proforma'] = [$sameBags && $sameKg ? 'match' : 'mismatch', "$bags; bill " . $kg($billKg) . ' vs proforma ' . $kg($pfKg)];
        } else {
            $checks['bill_vs_proforma'] = ['missing', $bill === null && $pf === null ? 'Final bill and proforma missing' : ($bill === null ? 'Final bill missing' : 'Proforma missing')];
        }

        // 5 travel time
        if (!empty($load['origin_at']) && !empty($load['theni_at'])) {
            $h = (strtotime($load['theni_at']) - strtotime($load['origin_at'])) / 3600;
            $checks['travel_time'] = [$h > 4 && $h < 120 ? 'match' : 'warn', sprintf('%s -> %s (%dh)', date('d/m g:i A', strtotime($load['origin_at'])), date('d/m g:i A', strtotime($load['theni_at'])), (int)round($h))];
        } else {
            $checks['travel_time'] = ['missing', 'weighment times not read'];
        }

        // 6 GPS unloading photo
        $checks['gps_photo'] = self::gpsCheck($docs['gps_photo'] ?? null, $load, $norm);

        // 7 Theni weight vs origin
        $short = null;
        if (!empty($load['origin_net_kg']) && !empty($load['theni_net_kg'])) {
            $short = (float)$load['origin_net_kg'] - (float)$load['theni_net_kg'];
            $tolKg = max(Rules::num('weight_shortage_tolerance_kg', 50), (float)$load['origin_net_kg'] * Rules::num('weight_shortage_tolerance_pct', 0.5) / 100);
            $res = $short <= 0 ? 'match' : ($short <= $tolKg ? 'warn' : 'mismatch');
            $checks['theni_weight'] = [$res, number_format((float)$load['theni_net_kg']) . ' vs ' . number_format((float)$load['origin_net_kg']) . ' kg' . ($short > 0 ? " - {$short} kg short" : ($short < 0 ? ' - ' . abs($short) . ' kg excess' : '')),
                ['short_kg' => $short, 'tolerance_kg' => $tolKg]];
        } else {
            $checks['theni_weight'] = ['missing', 'Theni weighbridge slip not read'];
        }

        // 8 rate: bill vs agreed
        if (!empty($load['bill_rate_per_kg'])) {
            $diff = round((float)$load['bill_rate_per_kg'] - (float)$load['po_rate'], 4);
            $res = abs($diff) <= Rules::num('rate_tolerance_per_kg', 0) ? 'match' : 'mismatch';
            $adjustment = self::rateAdjustment($load);
            $checks['rate'] = $adjustment ? ['match', $adjustment['note'], ['adjustment_id' => $adjustment['id']]]
                : [$res, '₹' . $load['bill_rate_per_kg'] . '/kg billed vs ₹' . (float)$load['po_rate'] . ' agreed', ['diff_per_kg' => $diff]];
        } else $checks['rate'] = ['missing', 'Bill rate was not read'];

        $low = [];
        foreach (array_unique($used) as $type) {
            if (isset($confidence[$type]) && (float)$confidence[$type] < Rules::num('ocr_min_confidence', 0.7)) {
                $low[] = self::DOCUMENT_LABELS[$type] ?? 'Document';
            }
        }
        if ($low) $checks['reading_confidence'] = ['warn', 'Low reading confidence for ' . implode(', ', $low) . '. Please check the figures'];

        $conditions = [];
        if ($short > 0) {
            $agreedRate = (float)$load['po_rate'];
            $billedRate = (float)($load['bill_rate_per_kg'] ?: $agreedRate);
            $rate = ($billedRate > 0 && $billedRate < $agreedRate) ? $billedRate : $agreedRate;
            $conditions['weight_shortage'] = ['amount' => round($short * $rate, 2),
                'detail' => ['short_kg' => $short, 'rate' => $rate, 'agreed_rate' => $agreedRate, 'billed_rate' => $billedRate]];
        }
        if ($checks['rate'][0] === 'mismatch') {
            $diff = $checks['rate'][2]['diff_per_kg'];
            $billedKg = (float)$load['origin_net_kg'];
            $conditions['rate_difference'] = ['amount' => round($diff * $billedKg, 2),
                'detail' => ['diff_per_kg' => $diff, 'billed' => (float)$load['bill_rate_per_kg'], 'agreed' => (float)$load['po_rate'], 'kg' => $billedKg]];
        }
        if ($checks['gps_photo'][0] !== 'match') {
            $conditions['gps_missing'] = ['amount' => null, 'detail' => ['why' => $checks['gps_photo'][1]]];
        }
        return self::saveChecks($load, $checks, $conditions, $allowAuto, $forceReview);
    }

    private static function saveChecks(array $load, array $checks, array $conditions, bool $allowAuto, bool $forceReview, bool $incomplete = false): array
    {
        $loadId = (int)$load['id'];
        $v = $load['vehicle_no'];
        $prior = self::checkReasons(DB::all('SELECT check_key, result, found FROM cross_checks WHERE load_id = ? ORDER BY id', [$loadId]));
        if ($load['posting_error']) $prior[] = $load['posting_error'];
        DB::exec('DELETE FROM cross_checks WHERE load_id = ?', [$loadId]);
        $results = [];
        foreach ($checks as $key => [$result, $found]) {
            $row = ['load_id' => $loadId, 'check_key' => $key, 'result' => $result, 'found' => $found, 'detail' => $checks[$key][2] ?? null];
            DB::insert('cross_checks', $row);
            $results[] = $row;
        }
        if ($load['evidence_started_at']) self::syncEvidenceExceptions($load, $conditions);
        else self::syncExceptions($load, $conditions);

        $reasons = self::checkReasons($results);
        $openClaim = $load['evidence_started_at'] && DB::value(
            "SELECT 1 FROM exceptions WHERE load_id = ? AND status IN ('open','deferred') LIMIT 1", [$loadId]);
        $status = $incomplete ? 'arriving' : ($reasons || $forceReview || $openClaim ? 'needs_you' : 'accepted');
        DB::update('loads', $loadId, ['status' => $status, 'accepted_by' => $status === 'accepted' ? 'auto' : null, 'posting_error' => null]);
        DB::exec('UPDATE purchase_orders SET last_activity_at = now() WHERE id = ?', [$load['po_id']]);
        Audit::log('check', 'load', $loadId, ['status' => $load['status']], ['status' => $status, 'checks' => array_column($results, 'result', 'check_key')]);
        $manualRequired = !empty($load['require_manual_post']) || ($load['approval_policy'] ?? null) === 'manual';
        if ($status === 'accepted' && $allowAuto && !$manualRequired && Rules::get('auto_accept_when_all_match', true)) {
            DB::exec('SAVEPOINT auto_post_load');
            try {
                $posted = self::post($loadId, 'auto');
                Notify::send('lorry_posted', "Lorry $v posted automatically", 'The purchase Voucher and stock receipt are in the books.', 'info', "/purchase/lorries/$loadId");
                DB::exec('RELEASE SAVEPOINT auto_post_load');
                return $posted;
            } catch (HttpError | \PDOException $e) {
                DB::exec('ROLLBACK TO SAVEPOINT auto_post_load');
                DB::exec('RELEASE SAVEPOINT auto_post_load');
                $why = $e instanceof HttpError ? $e->getMessage() : (DB::friendly($e) ?? 'The books could not be updated. Open the lorry and try posting again.');
                DB::update('loads', $loadId, ['status' => 'needs_you', 'accepted_by' => null, 'posting_error' => $why]);
                $reasons = [$why];
            }
        }
        if ($status === 'needs_you' && ($reasons || $openClaim) && !$forceReview && ($load['status'] !== 'needs_you' || $reasons !== $prior)) {
            $message = $reasons ? implode("\n", $reasons) : 'Review the open lorry claims with the supplier.';
            Notify::send('needs_you', "Lorry $v needs you", $message . "\nOpen the lorry to review the checks.", 'warn', "/purchase/lorries/$loadId");
        }
        return self::get($loadId);
    }

    public static function gpsCheck(?array $gps, array $load, callable $norm): array
    {
        if ($gps === null) return ['missing', 'GPS unloading photo not uploaded'];
        $plate = $norm($gps['plate'] ?? $gps['vehicle_no'] ?? null);
        if ($plate !== $load['vehicle_no']) return ['mismatch', $plate ? "Photo shows lorry $plate" : 'Lorry number was not read on the photo'];
        $at = self::timestamp($gps['at'] ?? null);
        if ($at === null) return ['mismatch', 'Photo time was not readable'];
        if ($load['origin_at'] && $at < strtotime($load['origin_at'])) return ['mismatch', 'Photo was taken before origin weighment'];
        if ($load['theni_at'] && $at - strtotime($load['theni_at']) > 60 * Rules::num('gps_photo_max_minutes_after_theni', 720)) {
            return ['mismatch', 'Photo was taken too long after the Theni weighment'];
        }
        $millLat = Rules::get('mill_lat', '');
        $millLng = Rules::get('mill_lng', '');
        if (is_numeric($millLat) && is_numeric($millLng)) {
            $lat = $gps['lat'] ?? null;
            $lng = $gps['lng'] ?? null;
            if (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180) {
                return ['warn', 'Photo place was not readable'];
            }
            $a = sin(deg2rad((float)$lat - (float)$millLat) / 2) ** 2
                + cos(deg2rad((float)$millLat)) * cos(deg2rad((float)$lat)) * sin(deg2rad((float)$lng - (float)$millLng) / 2) ** 2;
            $km = 6371 * 2 * asin(sqrt(min(1, max(0, $a))));
            if ($km > Rules::num('gps_max_km_from_mill', 2)) return ['mismatch', 'Photo was taken ' . number_format($km, 2) . ' km from the mill'];
        }
        return ['match', "Photo shows $plate at " . date('d/m g:i A', $at)];
    }

    /** Keep the open row and its history. Clear disappeared conditions and void any unbooked earlier approvals. */
    private static function syncExceptions(array $load, array $conditions): void
    {
        $existing = DB::all("SELECT id, kind, status, amount, voucher_id FROM exceptions WHERE load_id = ?
            AND kind IN ('weight_shortage', 'rate_difference', 'gps_missing') AND status <> 'cleared' FOR UPDATE", [$load['id']]);
        foreach ($existing as $e) {
            if (isset($conditions[$e['kind']])) {
                if ($e['status'] === 'open') DB::update('exceptions', (int)$e['id'], $conditions[$e['kind']]);
                continue;
            }
            if (in_array($e['status'], ['open', 'deferred', 'yes', 'alter'], true)) {
                if ($e['voucher_id'] && DB::value("SELECT status FROM vouchers WHERE id = ?", [$e['voucher_id']]) === 'active') {
                    throw new HttpError('Cancel the posted recovery Debit Note before clearing this resolved claim.', 409);
                }
                $note = $e['status'] === 'open' ? 'No longer applies after re-check' : 'Superseded: underlying discrepancy no longer applies after re-check';
                DB::exec("UPDATE exceptions SET status = 'cleared', decided_at = now(), decision_note = ?, alter_values = NULL, follow_up_on = NULL, follow_up_note = NULL WHERE id = ?", [$note, $e['id']]);
                Audit::log('clear', 'exception', (int)$e['id'], $e, ['status' => 'cleared'], 'auto', $note);
            }
        }
        foreach (array_diff_key($conditions, array_column($existing, 'id', 'kind')) as $kind => $row) {
            DB::insert('exceptions', ['po_id' => $load['po_id'], 'load_id' => $load['id'], 'kind' => $kind] + $row);
        }
    }

    private static function syncEvidenceExceptions(array $load, array $conditions): void
    {
        $existing = DB::all("SELECT id, kind, status, amount, voucher_id, detail FROM exceptions WHERE load_id = ? AND status <> 'cleared'
            AND (kind IN ('weight_shortage','rate_difference','gps_missing') OR (kind = 'other' AND detail->>'evidence_financial' = 'true'))
            ORDER BY id FOR UPDATE", [$load['id']]);
        $latest = array_column($existing, null, 'kind');
        foreach ($conditions as $kind => $row) {
            $prior = $latest[$kind] ?? null;
            $before = json_decode($prior['detail'] ?? 'null', true);
            $fingerprint = hash('sha256', json_encode($row['detail'], JSON_THROW_ON_ERROR));
            $row['detail']['evidence_fingerprint'] = $fingerprint;
            if ($prior && in_array($prior['status'], ['open','deferred'], true)) {
                if (($before['evidence_fingerprint'] ?? null) !== $fingerprint) DB::update('exceptions', (int)$prior['id'], $row);
            } elseif (!$prior) {
                $id = DB::insert('exceptions', ['po_id' => $load['po_id'], 'load_id' => $load['id'], 'kind' => $kind] + $row);
                Claims::event($id, 'raised', null, null, $row + ['kind' => $kind]);
            } elseif (($before['evidence_fingerprint'] ?? null) !== $fingerprint) {
                $change = $row + ['status' => 'open', 'decided_by' => null, 'decided_at' => null, 'decision_note' => null,
                    'alter_values' => null, 'follow_up_on' => null, 'follow_up_note' => null];
                DB::update('exceptions', (int)$prior['id'], $change);
                Claims::event((int)$prior['id'], 'reopen', 'The evidence changed after the decision.', $prior, $change);
            }
        }
        // Reconcile any previously active exception whose originating discrepancy disappeared after evidence update.
        foreach ($existing as $e) {
            if (isset($conditions[$e['kind']])) continue;
            if ($e['kind'] === 'gps_missing') {
                if (in_array($e['status'], ['open', 'deferred'], true) && DB::value(
                    "SELECT 1 FROM load_evidence WHERE load_id = ? AND kind IN ('gps_photo', 'gps_unloading') AND status IN ('verified', 'waived')", [$load['id']])) {
                    DB::exec("UPDATE exceptions SET status = 'cleared', decided_at = now(), decision_note = 'GPS evidence resolved', follow_up_on = NULL, follow_up_note = NULL WHERE id = ?", [$e['id']]);
                    Claims::event((int)$e['id'], 'clear', 'GPS evidence resolved', $e, ['status' => 'cleared']);
                }
                continue;
            }
            if ($e['voucher_id'] && DB::value('SELECT status FROM vouchers WHERE id = ?', [$e['voucher_id']]) === 'active') {
                throw new HttpError('Cancel the posted recovery Debit Note before clearing this resolved claim.', 409);
            }
            $note = 'Superseded: underlying discrepancy disappeared after updated evidence.';
            DB::update('exceptions', (int)$e['id'], ['status' => 'cleared', 'decided_at' => date('c'), 'decision_note' => $note,
                'alter_values' => null, 'follow_up_on' => null, 'follow_up_note' => null]);
            $after = DB::one('SELECT * FROM exceptions WHERE id = ?', [$e['id']]);
            Claims::event((int)$e['id'], 'supersede', $note, $e, $after);
            Audit::log('supersede', 'exception', (int)$e['id'], ['status' => $e['status'], 'amount' => $e['amount']], ['status' => 'cleared'], 'auto', $note);
        }
    }

    private static function checkReasons(array $checks): array
    {
        $reasons = [];
        foreach ($checks as $c) {
            if ($c['result'] === 'match') continue;
            if ($c['result'] === 'warn' && (
                in_array($c['check_key'], ['theni_weight', 'weight_variance', 'scanner_check'], true)
                || str_starts_with($c['check_key'], 'yard_gps_')
            )) continue;
            $label = self::CHECK_LABELS[$c['check_key']] ?? null;
            $reasons[] = $label ? "$label — {$c['found']}" : $c['found'];
        }
        return $reasons;
    }

    private static function rateAdjustment(array $load): ?array
    {
        $rate = (float)$load['bill_rate_per_kg'];
        if ($rate <= 0 || $rate >= (float)$load['po_rate']) return null;
        $fields = $load['evidence_started_at'] ? LoadEvidence::verifiedBillFields((int)$load['id']) : null;
        return PurchaseAdjustments::matchingAdjustment((int)$load['po_id'], $rate,
            (float)($fields['kg'] ?? $load['origin_net_kg']), (int)$load['id']);
    }

    private static function postingProblems(array $load): array
    {
        $problems = LoadEvidence::postingProblems($load);
        foreach (['bill_amount' => 'Bill amount', 'origin_net_kg' => 'Origin weight', 'theni_net_kg' => 'Theni weight', 'bill_rate_per_kg' => 'Bill rate'] as $key => $label) {
            if ((float)$load[$key] <= 0) $problems[] = "$label was not read. Enter it before posting.";
        }
        if ($load['status'] === 'accepted' && (float)$load['bill_rate_per_kg'] > 0
            && round(abs((float)$load['bill_rate_per_kg'] - (float)$load['po_rate']), 4) > Rules::num('rate_tolerance_per_kg', 0)
            && !self::rateAdjustment($load)) {
            $problems[] = 'The bill rate differs from the current deal rate. Check the lorry again.';
        }
        $terms = Purchase::checklistBlocks((int)$load['po_id']);
        if ($terms) $problems[] = 'Confirm these deal terms before posting — ' . implode(', ', $terms) . '.';
        $open = DB::all("SELECT DISTINCT kind FROM exceptions WHERE load_id = ? AND status IN ('open', 'deferred') ORDER BY kind", [$load['id']]);
        if ($open) $problems[] = 'Decide these exceptions before posting — ' . implode(', ', array_map(fn($e) => self::EXCEPTION_LABELS[$e['kind']], $open)) . '.';
        return $problems;
    }

    public static function post(int $loadId, string $via = 'screen'): array
    {
        if ($via !== 'auto' && !Auth::seesMoney()) throw new HttpError('Only the owner, manager or accountant can post lorries', 403);
        return DB::tx(function () use ($loadId, $via) {
            $load = self::row($loadId, true);
            if ($via !== 'auto' && $load['evidence_started_at'] && $load['status'] === 'accepted') {
                self::runChecks($load, false);
                $load = self::row($loadId);
            }
            return self::postLocked($load, $via);
        });
    }

    public static function approve(int $loadId, string $reason, string $via = 'screen'): array
    {
        if (!Auth::is()) throw new HttpError('Only the owner can approve a lorry', 403);
        $reason = V::str(['reason' => $reason], 'reason');
        return DB::tx(function () use ($loadId, $reason, $via) {
            $l = self::row($loadId, true);
            if ($l['status'] !== 'needs_you') throw new HttpError('Only a lorry waiting for review can be approved. Check the lorry status.', 409);
            self::runChecks($l, false, true);
            return self::postLocked(self::row($loadId), $via, $reason);
        });
    }

    private static function postLocked(array $l, string $via, ?string $approval = null): array
    {
        if ($l['status'] === 'posted') throw new HttpError('This lorry is already posted', 409);
        $loadId = (int)$l['id'];
        $po = DB::one('SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE', [$l['po_id']]);
        $l['po_rate'] = $po['rate_per_kg'];
        $problems = self::postingProblems($l);
        if ($l['status'] !== 'accepted' && $approval === null) {
            $problems[] = match ($l['status']) {
                'needs_you' => 'The owner must approve this lorry or the checks must pass on a re-check.',
                'rejected' => 'This lorry was rejected.',
                default => 'Run the lorry checks before posting.',
            };
            array_push($problems, ...self::checkReasons(DB::all('SELECT check_key, result, found FROM cross_checks WHERE load_id = ? ORDER BY id', [$loadId])));
            if ($l['posting_error'] && !in_array($l['posting_error'], $problems, true)) $problems[] = $l['posting_error'];
        }
        if ($problems) throw new HttpError(implode(' ', $problems), 409);
        $adjustment = self::rateAdjustment($l);
        if ($adjustment && !Auth::seesMoney()) throw new HttpError('Ask accounts to post this purchase credit.', 403);
        if ($approval !== null) {
            $approvalRow = ['approved_by' => Auth::id(), 'approved_at' => date('c'), 'approval_note' => $approval, 'accepted_by' => 'owner'];
            DB::update('loads', $loadId, $approvalRow);
            Audit::log('approve', 'load', $loadId, ['status' => $l['status']], $approvalRow, $via, $approval);
        }
        $party = (int)$po['party_ledger_id'];
        $date = $l['bill_date'] ?: date('Y-m-d');
        $purchaseLedger = Books::ledgerId('Purchase - ' . DB::value('SELECT commodity FROM stock_items WHERE id = ?', [$po['item_id']]), 'Purchase Accounts');
        $godown = (int)DB::value("SELECT id FROM godowns WHERE name = 'Raw store'");
        $amount = round((float)$l['bill_amount'], 2);
        $billFields = LoadEvidence::verifiedBillFields($loadId);
        $taxAmount = round((float)($billFields['tax_amount'] ?? $l['bill_tax_amount'] ?? 0), 2);
        if ($taxAmount > 0) {
            $taxableAmount = round($amount - $taxAmount, 2);
            if ($taxableAmount <= 0) throw new HttpError('Invoice tax amount must be smaller than the bill total.', 422);
            $supplier = DB::one('SELECT gstin, state_name FROM ledgers WHERE id = ?', [$party]) ?? [];
            $home = (string)DB::value('SELECT state_code FROM company WHERE id = 1') ?: '33';
            $interState = Gst::stateCode($supplier['gstin'] ?? null, $supplier['state_name'] ?? null, $home) !== $home;
            $entries = [[$purchaseLedger, $taxableAmount]];
            if ($interState) {
                $entries[] = [Books::ledgerId('Input IGST', 'Duties & Taxes'), $taxAmount];
            } else {
                $cgst = round($taxAmount / 2, 2);
                $sgst = round($taxAmount - $cgst, 2);
                if ($cgst > 0) $entries[] = [Books::ledgerId('Input CGST', 'Duties & Taxes'), $cgst];
                if ($sgst > 0) $entries[] = [Books::ledgerId('Input SGST', 'Duties & Taxes'), $sgst];
            }
            $entries[] = [$party, -$amount, 'new', $l['bill_no']];
            $stockValue = $taxableAmount;
            $stockRate = (float)$l['theni_net_kg'] > 0 ? round($taxableAmount / (float)$l['theni_net_kg'], 4) : (float)$l['bill_rate_per_kg'];
        } else {
            $entries = [[$purchaseLedger, $amount], [$party, -$amount, 'new', $l['bill_no']]];
            $stockValue = $amount;
            $stockRate = (float)$l['bill_rate_per_kg'];
        }
        $vid = Books::post(
            ['type' => 'GST PURCHASE', 'date' => $date, 'party_ledger_id' => $party, 'po_id' => $po['id'], 'load_id' => $loadId,
             'supplier_inv_no' => $l['bill_no'], 'supplier_inv_date' => $l['bill_date'], 'created_by' => Auth::id(),
             'narration' => "Ref {$po['ref_no']} - Load {$l['load_no']} - {$l['vehicle_no']}"],
            $entries,
            [[(int)$po['item_id'], $godown, 'raw', 1, (float)$l['bags'], (float)$l['theni_net_kg'], $stockRate, $stockValue]],
            $via
        );
        $tds = self::tds194q($party, $vid, $amount, $date, $l['bill_no']);
        if ((float)$l['freight_amount'] > 0) self::bookFreight($po, $l, $via);
        $changed = DB::exec("UPDATE loads SET status = 'posted', godown_id = ?, purchase_voucher_id = ?, bill_tax_amount = COALESCE(bill_tax_amount, ?), posting_error = NULL
            WHERE id = ? AND status = ? AND purchase_voucher_id IS NULL", [$godown, $vid, $taxAmount > 0 ? $taxAmount : null, $loadId, $l['status']]);
        if ($changed !== 1) throw new HttpError('The lorry status changed. Refresh it before posting.', 409);
        if ($adjustment) {
            PurchaseAdjustments::markApplied((int)$adjustment['id'], $loadId, $adjustment['credit_used_inr']);
        }
        foreach (DB::all("SELECT id FROM exceptions WHERE load_id = ? AND status IN ('yes','alter') AND voucher_id IS NULL", [$loadId]) as $e) {
            self::bookRecovery((int)$e['id'], $via);
        }
        self::maybeComplete((int)$po['id']);
        Audit::log('post', 'load', $loadId, ['status' => $l['status']], ['status' => 'posted', 'purchase_voucher_id' => $vid], $via);
        $result = ['voucher_id' => $vid] + self::get($loadId);
        if (Auth::seesMoney()) $result['tds'] = $tds;
        return $result;
    }

    public static function cancelPosting(int $loadId, string $reason): array
    {
        if (!Auth::is()) throw new HttpError('Only the owner can cancel a lorry posting', 403);
        $reason = V::str(['reason' => $reason], 'reason');
        return DB::tx(function () use ($loadId, $reason) {
            $l = self::row($loadId, true);
            if ($l['status'] !== 'posted') throw new HttpError('Only a posted lorry can be cancelled', 409);
            if (!$l['purchase_voucher_id']) throw new HttpError('The active purchase Voucher could not be identified. Check the lorry’s Vouchers before cancelling.', 409);
            DB::one('SELECT id FROM purchase_orders WHERE id = ? FOR UPDATE', [$l['po_id']]);
            $unlinkedTds = DB::value("SELECT 1 FROM vouchers p
                JOIN vouchers j ON j.po_id = p.po_id AND j.party_ledger_id = p.party_ledger_id
                    AND j.voucher_date = p.voucher_date AND j.status = 'active' AND j.load_id IS NULL AND j.id > p.id
                JOIN tds_entries t ON t.voucher_id = j.id AND t.section = '194Q' AND t.source_voucher_id IS NULL
                JOIN voucher_entries e ON e.voucher_id = j.id AND e.ledger_id = t.party_ledger_id
                    AND e.bill_ref_kind = 'agst' AND e.bill_ref_no IS NOT DISTINCT FROM p.supplier_inv_no
                WHERE p.id = ? LIMIT 1", [$l['purchase_voucher_id']]);
            if ($unlinkedTds) throw new HttpError('An older TDS Journal could belong to this lorry. Check its Voucher links before cancelling.', 409);
            // H18: Atomically reverse any active settlement approval & adjustment vouchers before cancelling load vouchers.
            if (DB::value("SELECT 1 FROM deduction_charts WHERE po_id = ? AND status = 'approved' LIMIT 1", [$l['po_id']])) {
                Settlement::cancel((int)$l['po_id'], "Cancelled with lorry {$l['vehicle_no']} posting: $reason");
            }
            $ids = DB::all("SELECT v.id FROM vouchers v
                WHERE v.status = 'active' AND (v.id = ? OR EXISTS (
                    SELECT 1 FROM tds_entries t WHERE t.voucher_id = v.id AND (t.source_voucher_id = ? OR v.load_id = ?)
                ) OR (v.load_id = ? AND EXISTS (SELECT 1 FROM freight_bookings f WHERE f.voucher_id = v.id AND f.load_id = ?))
                OR EXISTS (SELECT 1 FROM exceptions e WHERE e.load_id = ? AND e.voucher_id = v.id)
                OR EXISTS (SELECT 1 FROM deduction_lines dl JOIN deduction_charts dc ON dc.id = dl.chart_id
                    WHERE dc.status = 'approved' AND dl.approval_voucher_id = v.id
                      AND ((dl.source_ref->>'exception_id') IN (SELECT id::text FROM exceptions WHERE load_id = ?)
                        OR (dl.source_ref->>'freight_id') IN (SELECT id::text FROM freight_bookings WHERE load_id = ?)
                        OR (dl.source_ref->>'voucher_id') = ?::text)))
                ORDER BY v.id", [$l['purchase_voucher_id'], $l['purchase_voucher_id'], $loadId, $loadId, $loadId, $loadId,
                    $loadId, $loadId, $l['purchase_voucher_id']]);
            foreach ($ids as $v) Books::cancel((int)$v['id'], $reason);
            PurchaseAdjustments::restoreForLoad($loadId, $reason);
            PurchaseTax::onCancelPurchase((int)$l['purchase_voucher_id'], $reason);
            DB::exec('UPDATE exceptions SET voucher_id = NULL WHERE load_id = ? AND voucher_id IS NOT NULL', [$loadId]);
            DB::update('loads', $loadId, ['status' => 'needs_you', 'purchase_voucher_id' => null, 'godown_id' => null,
                'accepted_by' => null, 'approved_by' => null, 'approved_at' => null, 'approval_note' => null, 'posting_error' => null]);
            Purchase::recomputeStatus((int)$l['po_id'], true);
            self::runChecks(self::row($loadId), false, true);
            Audit::log('cancel posting', 'load', $loadId, ['purchase_voucher_id' => $l['purchase_voucher_id'], 'status' => 'posted'],
                ['status' => 'needs_you', 'cancelled_vouchers' => array_column($ids, 'id')], 'screen', $reason);
            return self::get($loadId);
        });
    }

    /**
     * Debit Note for a recovery the owner agreed to: Dr party against the bill, Cr purchase. Only for a posted
     * lorry (the bill must be in the books first); a decision taken earlier is booked when the lorry is posted.
     */
    public static function bookRecovery(int $exceptionId, string $via = 'screen', ?float $approvedAmount = null): ?int
    {
        return DB::tx(function () use ($exceptionId, $via, $approvedAmount) {
            // Same lock order as posting (lorry, then exception) so the two never wait on each other.
            $lockLoad = DB::value('SELECT load_id FROM exceptions WHERE id = ?', [$exceptionId]);
            if ($lockLoad) DB::one('SELECT id FROM loads WHERE id = ? FOR UPDATE', [$lockLoad]);
            $ex = DB::one('SELECT * FROM exceptions WHERE id = ? FOR UPDATE', [$exceptionId]);
            if (!$ex || !in_array($ex['status'], ['yes', 'alter'], true) || !in_array($ex['kind'], ['weight_shortage', 'rate_difference', 'quality'], true)) return null;
            if ($ex['voucher_id'] && DB::value('SELECT status FROM vouchers WHERE id = ?', [$ex['voucher_id']]) === 'active') return null;
            $amount = round($approvedAmount ?? (float)$ex['amount'], 2);
            if ($amount <= 0) return null;
            $load = $ex['load_id'] ? DB::one('SELECT * FROM loads WHERE id = ?', [$ex['load_id']]) : null;
            if ($load && $load['status'] !== 'posted') return null;
            if (!$load && ($approvedAmount === null || !$ex['po_id'])) return null;
            $po = DB::one('SELECT * FROM purchase_orders WHERE id = ?', [$load['po_id'] ?? $ex['po_id']]);
            // C4: Verify the originating condition still exists on the load before booking any recovery Debit Note.
            if ($load && in_array($ex['kind'], ['weight_shortage', 'rate_difference'], true)) {
                $stillExists = $ex['kind'] === 'weight_shortage'
                    ? ((float)$load['origin_net_kg'] > 0 && (float)$load['theni_net_kg'] > 0 && round((float)$load['origin_net_kg'] - (float)$load['theni_net_kg'], 3) > 0)
                    : ((float)$load['bill_rate_per_kg'] > 0 && abs(round((float)$load['bill_rate_per_kg'] - (float)$po['rate_per_kg'], 4)) > Rules::num('rate_tolerance_per_kg', 0));
                if (!$stillExists) {
                    $note = 'Superseded at posting: underlying discrepancy no longer exists.';
                    DB::update('exceptions', $exceptionId, ['status' => 'cleared', 'decided_at' => date('c'), 'decision_note' => $note,
                        'alter_values' => null, 'follow_up_on' => null, 'follow_up_note' => null]);
                    Claims::event($exceptionId, 'supersede', $note, $ex, DB::one('SELECT * FROM exceptions WHERE id = ?', [$exceptionId]));
                    return null;
                }
                // C5: Enforce non-double-counting reconciliation identity when both shortage & rate_difference recover on the same load.
                $otherKind = $ex['kind'] === 'weight_shortage' ? 'rate_difference' : 'weight_shortage';
                $sibling = DB::one("SELECT id, status, amount FROM exceptions WHERE load_id = ? AND kind = ? AND status IN ('yes','alter') AND id <> ? FOR UPDATE",
                    [$load['id'], $otherKind, $exceptionId]);
                if ($sibling && (float)$load['theni_net_kg'] > 0 && (float)$load['origin_net_kg'] > 0 && (float)$load['bill_rate_per_kg'] > 0) {
                    $billFields = LoadEvidence::verifiedBillFields((int)$load['id']);
                    $billedKg = (float)($billFields['kg'] ?? $load['origin_net_kg']);
                    $billedRate = (float)$load['bill_rate_per_kg'];
                    $agreedRate = (float)$po['rate_per_kg'];
                    $receivedKg = (float)$load['theni_net_kg'];
                    if ($billedKg > 0 && $billedRate > $agreedRate && $agreedRate > 0) {
                        $billedExTax = round($billedKg * $billedRate, 2);
                        $receivedAgreed = round($receivedKg * $agreedRate, 2);
                        $combined = round($amount + (float)$sibling['amount'], 2);
                        $expectedMax = max(0.0, round($billedExTax - $receivedAgreed, 2));
                        if ($combined > $expectedMax + 0.05) {
                            throw new HttpError('Shortage and rate recoveries exceed reconciled net liability (' . Fmt::inr($receivedAgreed, 2) . '); recheck exceptions before posting.', 409);
                        }
                        if ($ex['status'] === 'yes' && $sibling['status'] === 'yes'
                            && round((float)$billedKg, 3) === round((float)$load['origin_net_kg'], 3)
                            && abs(($billedExTax - $combined) - $receivedAgreed) > 0.05) {
                            throw new HttpError('Shortage and rate recoveries fail the net reconciliation check; recheck exceptions before posting.', 409);
                        }
                    }
                }
            }
            if (!DB::value("SELECT 1 FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                            WHERE v.po_id = ? AND v.status = 'active' AND t.base_type = 'Purchase'
                              AND (?::bigint IS NULL OR v.load_id = ?) LIMIT 1", [$po['id'], $load['id'] ?? null, $load['id'] ?? null])) return null;
            $d = json_decode((string)$ex['detail'], true) ?: [];
            $what = match ($ex['kind']) {
                'weight_shortage' => 'Weight shortage',
                'rate_difference' => 'Rate difference',
                default => $d['reason_label'] ?? 'Quality deduction',
            };
            $bill = $load['bill_no'] ?? null;
            $lorry = $load ? " - {$load['vehicle_no']}" : '';
            $purchase = Books::ledgerId('Purchase - ' . DB::value('SELECT commodity FROM stock_items WHERE id = ?', [$po['item_id']]), 'Purchase Accounts');
            $party = (int)$po['party_ledger_id'];
            $vid = Books::post(['type' => 'Debit Note', 'date' => date('Y-m-d'), 'party_ledger_id' => $party, 'po_id' => $po['id'],
                'load_id' => $load['id'] ?? null, 'supplier_inv_no' => $bill, 'supplier_inv_date' => $load['bill_date'] ?? null,
                'narration' => "$what$lorry - Ref {$po['ref_no']}" . ($ex['status'] === 'alter' ? ' (altered)' : ''), 'created_by' => Auth::id()],
                [[$party, $amount, $bill ? 'agst' : null, $bill], [$purchase, -$amount]], [], $via);
            DB::update('exceptions', $exceptionId, ['voucher_id' => $vid]);
            Claims::event($exceptionId, 'recovery_booked', null, ['voucher_id' => $ex['voucher_id']], ['voucher_id' => $vid, 'amount' => $amount]);
            return $vid;
        });
    }

    /** 194Q: 0.1 % on purchase value above ₹50 L per PAN per financial year. */
    public static function tds194q(int $party, int $voucherId, float $amount, string $date, ?string $billNo): ?array
    {
        return PurchaseTax::postBill($party, $voucherId, $amount, $date, $billNo);
    }

    /** Freight is booked once per lorry per deal (database-enforced). Spot delivery = our cost; Theni delivery = recover from supplier. */
    private static function bookFreight(array $po, array $l, string $via): int
    {
        $amount = (float)$l['freight_amount'];
        $paidBy = $l['delivery_place'] === 'spot' ? 'mill_cost' : 'mill_for_supplier';
        $freightPayable = Books::ledgerId('Lorry Freight Payable', 'Current Liabilities');
        $debit = $paidBy === 'mill_cost' ? Books::ledgerId('Lorry Freight Inward', 'Direct Expenses') : (int)$po['party_ledger_id'];
        $jid = Books::post(['type' => 'Journal', 'date' => $l['bill_date'] ?: date('Y-m-d'), 'po_id' => $po['id'], 'load_id' => $l['id'],
                            'narration' => "Freight LR {$l['lr_no']} - {$l['vehicle_no']} - Ref {$po['ref_no']}"],
            [[$debit, $amount], [$freightPayable, -$amount]], [], $via);
        Books::bookFreight($jid, $l['vehicle_no'], $l['lr_no'], $amount, $paidBy, (int)$po['id'], (int)$l['id']);
        return $jid;
    }

    public static function maybeComplete(int $poId): void
    {
        Purchase::recomputeStatus($poId, true);
    }

    /** Yes / No / Alter on an exception (FR-2.2). Alter = new values, e.g. split a shortage 50/50. */
    public static function decide(int $exceptionId, string $decision, ?array $alter, ?string $note): array
    {
        if (!in_array($decision, ['yes', 'no', 'alter'], true)) throw new HttpError('Choose Yes, No or Alter.', 422);
        return DB::tx(function () use ($exceptionId, $decision, $alter, $note) {
            $ex = Claims::lock($exceptionId);
            if (!in_array($ex['status'], ['open', 'deferred'], true)) throw new HttpError('Reopen this claim before deciding it again.', 409);
            if ($decision === 'yes' && ($ex['amount'] === null || (float)$ex['amount'] <= 0)) {
                throw new HttpError('This claim has no agreed positive recovery amount yet. Use Alter to enter an agreed amount first.', 422);
            }
            $amount = $decision === 'alter' ? Settlement::money($alter ?? [], 'amount') : $ex['amount'];
            if ($decision === 'alter' && ($amount === null || $amount <= 0)) {
                throw new HttpError('Enter a positive recovery amount greater than zero.', 422);
            }
            DB::update('exceptions', $exceptionId, ['status' => $decision, 'decided_by' => Auth::id(), 'decided_at' => date('c'),
                'decision_note' => $note, 'alter_values' => $alter ?: null, 'amount' => $amount, 'follow_up_on' => null, 'follow_up_note' => null]);
            Claims::event($exceptionId, 'decide', $note, $ex, DB::one('SELECT * FROM exceptions WHERE id = ?', [$exceptionId]));
            self::bookRecovery($exceptionId);
            QualityControl::markReviewedByException($exceptionId, Auth::id());
            return DB::one('SELECT * FROM exceptions WHERE id = ?', [$exceptionId]);
        });
    }
}
