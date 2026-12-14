<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Notify;
use App\Core\Rules;
use App\Core\V;

/**
 * Quality Controller (qc) inspection reports and arrival alerts.
 * Strictly zero price visibility for non-money roles (qc, mill, store).
 */
final class QualityControl
{
    public const DEFECT_LABELS = [
        'small_grain' => 'Small grain (Podi)',
        'mud' => 'Mud (Mannu)',
        'dust' => 'Dust (Thoosi)',
        'damaged_bags' => 'Damaged bags',
        'foreign_matter' => 'Foreign matter',
    ];

    /** Alert the QC role once when a lorry arrives, with physical details only (zero prices). */
    public static function notifyArrival(array $load): void
    {
        $loadId = (int)($load['id'] ?? 0);
        $vehicleNo = (string)($load['vehicle_no'] ?? '');
        if ($loadId <= 0 || $vehicleNo === '') return;

        $link = "/purchase/lorries/$loadId";
        if (DB::value("SELECT 1 FROM notifications WHERE kind = 'qc_arrival' AND link = ? LIMIT 1", [$link])) return;

        $meta = DB::one(
            'SELECT p.ref_no, i.name AS item_name FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id JOIN stock_items i ON i.id = p.item_id WHERE ld.id = ?',
            [$loadId]
        );
        $refNo = $load['ref_no'] ?? ($meta['ref_no'] ?? '');
        $itemName = (string)($meta['item_name'] ?? 'Raw pulse');
        $parts = array_filter([
            $refNo ? "Ref $refNo" : null,
            $itemName,
            !empty($load['bags']) ? "{$load['bags']} bags" : null,
            !empty($load['theni_net_kg']) ? number_format((float)$load['theni_net_kg']) . ' kg' : null,
        ]);
        $body = "Lorry $vehicleNo arrived (" . implode(' · ', $parts) . '). Inspect and submit QC details.';
        Notify::send('qc_arrival', "Provide quality details for lorry $vehicleNo", $body, 'info', $link, 'qc');
    }

    /** Pending & recent QC inspections. Zero price fields for non-money roles. */
    public static function queue(): array
    {
        if (!Auth::is('qc', 'mill', 'manager')) {
            throw new HttpError('You do not have access to the QC queue.', 403);
        }
        $rows = DB::all(
            "SELECT ld.id AS load_id, ld.load_no, ld.vehicle_no, ld.po_id, p.ref_no, i.name AS item,
                    l.name AS party, ld.bags, ld.origin_net_kg, ld.theni_net_kg, ld.shortage_kg,
                    ld.status AS load_status, ld.quality_checked_at, ld.created_at, ld.lorry_sequence_of_day,
                    q.id AS qc_report_id, COALESCE(q.status, 'pending') AS qc_status, q.inspected_at,
                    u.name AS inspected_by_name, q.shortage_kg AS qc_shortage_kg,
                    q.permissible_shortage_kg, q.claimable_shortage_kg, q.defects_json,
                    q.suggested_deduction_per_kg, q.notes, q.owner_reviewed_at, q.claim_exception_id
               FROM loads ld
               JOIN purchase_orders p ON p.id = ld.po_id
               JOIN stock_items i ON i.id = p.item_id
               JOIN ledgers l ON l.id = p.party_ledger_id
               LEFT JOIN LATERAL (
                   SELECT r.* FROM qc_reports r WHERE r.load_id = ld.id ORDER BY r.id DESC LIMIT 1
               ) q ON true
               LEFT JOIN users u ON u.id = q.inspected_by
              WHERE ld.status <> 'rejected'
              ORDER BY (q.id IS NULL) DESC, ld.id DESC
              LIMIT 150"
        );
        $seesMoney = Auth::seesMoney();
        foreach ($rows as &$r) {
            $r['defects_json'] = $r['defects_json'] ? json_decode((string)$r['defects_json'], true) : [];
            $r['has_suggested_deduction'] = $r['suggested_deduction_per_kg'] !== null;
            if (!$seesMoney) {
                unset($r['suggested_deduction_per_kg']);
                $r = Purchase::withoutMoney($r);
            }
        }
        return $rows;
    }

    /** Get QC report + history for one lorry, strictly stripped for non-money roles. */
    public static function getForLoad(int $loadId): array
    {
        if (!Auth::is('qc', 'mill', 'manager')) {
            throw new HttpError('You do not have access to QC reports.', 403);
        }
        $load = DB::one(
            'SELECT ld.id, ld.load_no, ld.vehicle_no, ld.po_id, ld.bags, ld.origin_net_kg, ld.theni_net_kg,
                    ld.shortage_kg, ld.status, ld.quality_checked_at, p.ref_no, i.name AS item, l.name AS party
               FROM loads ld
               JOIN purchase_orders p ON p.id = ld.po_id
               JOIN stock_items i ON i.id = p.item_id
               JOIN ledgers l ON l.id = p.party_ledger_id
              WHERE ld.id = ?',
            [$loadId]
        ) ?? throw new HttpError('Lorry not found', 404);

        $reports = DB::all(
            'SELECT q.*, u.name AS inspected_by_name, rev.name AS owner_reviewed_by_name
               FROM qc_reports q
               JOIN users u ON u.id = q.inspected_by
               LEFT JOIN users rev ON rev.id = q.owner_reviewed_by
              WHERE q.load_id = ?
              ORDER BY q.id DESC',
            [$loadId]
        );
        $reports = array_map([self::class, 'formatReport'], $reports);
        return [
            'load' => $load,
            'permissible_shortage_kg' => Rules::num('qc_permissible_shortage_kg', 50),
            'latest' => $reports[0] ?? null,
            'reports' => $reports,
        ];
    }

    /** Submit structured QC inspection report. Triggers owner alert & quality review item on issues_found. */
    public static function submit(int $loadId, array $in, string $via = 'screen'): array
    {
        if (!Auth::is('qc', 'mill', 'manager')) {
            throw new HttpError('Only Quality Control, Mill Manager, Manager or Owner can submit QC reports.', 403);
        }
        $status = V::oneOf($in, 'status', ['ok', 'issues_found']);
        if ($status === null) throw new HttpError('Choose QC status (ok or issues_found).', 422);

        $originIn = array_key_exists('origin_weight_kg', $in) && $in['origin_weight_kg'] !== '' && $in['origin_weight_kg'] !== null
            ? V::num($in, 'origin_weight_kg', true, 0) : null;
        $theniIn = array_key_exists('theni_weight_kg', $in) && $in['theni_weight_kg'] !== '' && $in['theni_weight_kg'] !== null
            ? V::num($in, 'theni_weight_kg', true, 0) : null;
        $shortageKey = self::presentKey($in, ['shortage_kg', 'weight_shortage_kg']);
        $shortageIn = $shortageKey !== null ? V::num($in, $shortageKey, true, 0) : null;
        $dedKey = self::presentKey($in, ['suggested_deduction_per_kg', 'suggested_claim_rate_per_kg']);
        $suggestedDed = $dedKey !== null ? V::num($in, $dedKey, true, 0) : null;
        $notes = V::str($in, 'notes', false, 2000) ?? V::str($in, 'claim_note', false, 2000);
        $defects = self::cleanDefects($in);

        $photoIds = [];
        if (isset($in['photo_doc_ids']) && is_array($in['photo_doc_ids'])) {
            $photoIds = array_values(array_unique(array_filter(array_map('intval', $in['photo_doc_ids']), fn($v) => $v > 0)));
        }

        $report = DB::tx(function () use ($loadId, $status, $originIn, $theniIn, $shortageIn, $suggestedDed, $notes, $defects, $photoIds, $via) {
            Loads::lockDeal($loadId);
            $load = DB::one(
                'SELECT ld.*, p.ref_no, p.party_ledger_id, i.name AS item_name
                   FROM loads ld
                   JOIN purchase_orders p ON p.id = ld.po_id
                   JOIN stock_items i ON i.id = p.item_id
                  WHERE ld.id = ? FOR UPDATE OF ld',
                [$loadId]
            ) ?? throw new HttpError('Lorry not found', 404);
            if ($load['status'] === 'rejected') {
                throw new HttpError('Cannot submit QC report for a rejected lorry.', 409);
            }

            if ($photoIds) {
                $docs = DB::all('SELECT id, load_id, doc_type FROM documents WHERE id = ANY(?::bigint[])', [DB::arr($photoIds)]);
                if (count($docs) !== count($photoIds)) {
                    throw new HttpError('One or more attached QC photo documents were not found.', 422);
                }
                foreach ($docs as $d) {
                    if ($d['load_id'] !== null && (int)$d['load_id'] !== $loadId) {
                        throw new HttpError('Attached photo belongs to a different lorry.', 409);
                    }
                    if ($d['load_id'] === null) {
                        DB::update('documents', (int)$d['id'], [
                            'load_id' => $loadId, 'po_id' => (int)$load['po_id'],
                            'match_status' => 'matched', 'match_reason' => null,
                        ]);
                    }
                }
            }

            $originKg = $originIn ?? ($load['origin_net_kg'] !== null ? (float)$load['origin_net_kg'] : null);
            $theniKg = $theniIn ?? ($load['theni_net_kg'] !== null ? (float)$load['theni_net_kg'] : null);
            $permissible = Rules::num('qc_permissible_shortage_kg', 50);
            $computedShortage = ($originKg !== null && $theniKg !== null) ? round(max(0.0, $originKg - $theniKg), 3) : 0.0;
            // Use explicitly reported shortage when both origin and Theni weights were not supplied in this submission.
            $shortage = ($shortageIn !== null && ($originIn === null || $theniIn === null))
                ? round($shortageIn, 3)
                : $computedShortage;
            $claimable = round(max(0.0, $shortage - $permissible), 3);

            $reportId = DB::insert('qc_reports', [
                'load_id' => $loadId,
                'inspected_by' => Auth::id(),
                'status' => $status,
                'origin_weight_kg' => $originKg,
                'theni_weight_kg' => $theniKg,
                'shortage_kg' => $shortage,
                'permissible_shortage_kg' => $permissible,
                'claimable_shortage_kg' => $claimable,
                'defects_json' => $defects,
                'suggested_deduction_per_kg' => $suggestedDed,
                'notes' => $notes,
                'photo_doc_ids' => $photoIds,
            ]);

            $openQualityEx = DB::one(
                "SELECT * FROM exceptions WHERE load_id = ? AND kind = 'quality' AND status IN ('open', 'deferred') ORDER BY id DESC LIMIT 1 FOR UPDATE",
                [$loadId]
            );

            if ($status === 'ok') {
                if (!$openQualityEx) {
                    DB::exec('UPDATE loads SET quality_checked_by = ?, quality_checked_at = now() WHERE id = ?', [Auth::id(), $loadId]);
                }
            } else {
                $defectNames = [];
                foreach (self::DEFECT_LABELS as $k => $lbl) {
                    if (!empty($defects[$k])) $defectNames[] = $lbl;
                }
                if (isset($defects['moisture_pct'])) $defectNames[] = 'Moisture ' . $defects['moisture_pct'] . '%';
                if (isset($defects['mesh6_g'])) $defectNames[] = '6-mesh ' . $defects['mesh6_g'] . 'g';
                if (isset($defects['mesh4_g'])) $defectNames[] = '4-mesh ' . $defects['mesh4_g'] . 'g';

                $basisParts = [];
                if ($shortage > 0) {
                    $basisParts[] = sprintf('Shortage %.0f kg (permissible %.0f kg -> %.0f kg claimable)', $shortage, $permissible, $claimable);
                }
                if ($defectNames) $basisParts[] = 'Defects: ' . implode(', ', $defectNames);
                if ($suggestedDed !== null && $suggestedDed > 0) {
                    $basisParts[] = 'QC suggested deduction: ₹' . number_format($suggestedDed, 2) . '/kg';
                }
                if ($notes) $basisParts[] = $notes;
                $basis = $basisParts ? implode(' · ', $basisParts) : 'QC flagged quality/weight issues for owner review.';

                $detail = [
                    'reason' => !empty($defects['damaged_bags']) ? 'damaged' : (!empty($defects['moisture_pct']) ? 'moisture' : (!empty($defects['foreign_matter']) || !empty($defects['mud']) || !empty($defects['dust']) ? 'foreign_matter' : 'inferior_quality')),
                    'reason_label' => 'QC Inspection',
                    'note' => $notes ?: 'QC issues found',
                    'basis' => $basis,
                    'qc_report_id' => $reportId,
                    'shortage_kg' => $shortage,
                    'permissible_shortage_kg' => $permissible,
                    'claimable_shortage_kg' => $claimable,
                    'defects' => $defects,
                    'suggested_deduction_per_kg' => $suggestedDed,
                ];

                if ($openQualityEx) {
                    $exId = (int)$openQualityEx['id'];
                    DB::update('exceptions', $exId, ['detail' => $detail]);
                    Claims::event($exId, 'qc_updated', $basis, $openQualityEx, DB::one('SELECT * FROM exceptions WHERE id = ?', [$exId]));
                } else {
                    $exId = DB::insert('exceptions', [
                        'po_id' => (int)$load['po_id'],
                        'load_id' => $loadId,
                        'kind' => 'quality',
                        'amount' => null,
                        'detail' => $detail,
                    ]);
                    $afterEx = DB::one('SELECT * FROM exceptions WHERE id = ?', [$exId]);
                    Claims::event($exId, 'raised', $notes ?: 'QC issues found', null, $afterEx);
                    Purchase::recomputeStatus((int)$load['po_id'], false);
                }

                $alertBody = "Lorry {$load['vehicle_no']} (Ref {$load['ref_no']} · {$load['item_name']}). $basis";
                Notify::send('qc_issue_alert', "QC issues found on lorry {$load['vehicle_no']}", $alertBody, 'alert', "/purchase/lorries/$loadId", 'owner');
                DB::exec('UPDATE qc_reports SET claim_exception_id = ?, owner_notified_at = now() WHERE id = ?', [$exId, $reportId]);
            }

            Audit::log('qc_report', 'load', $loadId, null, ['qc_report_id' => $reportId, 'status' => $status], $via, $notes);

            if ($load['evidence_started_at'] && in_array($load['status'], Loads::CHECKABLE, true)) {
                Loads::crossCheck($loadId, false);
            }
            return DB::one(
                'SELECT q.*, u.name AS inspected_by_name, rev.name AS owner_reviewed_by_name
                   FROM qc_reports q
                   JOIN users u ON u.id = q.inspected_by
                   LEFT JOIN users rev ON rev.id = q.owner_reviewed_by
                  WHERE q.id = ?',
                [$reportId]
            );
        });

        return self::formatReport($report);
    }

    /** Mark linked QC reports as owner-reviewed when the owner decides the quality exception. */
    public static function markReviewedByException(int $exceptionId, int $ownerId): void
    {
        DB::exec(
            'UPDATE qc_reports SET owner_reviewed_by = ?, owner_reviewed_at = COALESCE(owner_reviewed_at, now()) WHERE claim_exception_id = ?',
            [$ownerId, $exceptionId]
        );
    }

    /** Strictly strip commercial / price fields when returning QC report to non-money roles. */
    public static function formatReport(?array $row): ?array
    {
        if (!$row) return null;
        $row['defects_json'] = is_string($row['defects_json'] ?? null)
            ? (json_decode($row['defects_json'], true) ?: [])
            : ($row['defects_json'] ?? []);
        $row['photo_doc_ids'] = is_string($row['photo_doc_ids'] ?? null)
            ? (json_decode($row['photo_doc_ids'], true) ?: [])
            : ($row['photo_doc_ids'] ?? []);
        $row['has_suggested_deduction'] = $row['suggested_deduction_per_kg'] !== null;
        if (!Auth::seesMoney()) {
            unset($row['suggested_deduction_per_kg']);
            return Purchase::withoutMoney($row);
        }
        return $row;
    }

    private static function cleanDefects(array $in): array
    {
        $raw = is_array($in['defects_json'] ?? null) ? $in['defects_json']
            : (is_array($in['defects'] ?? null) ? $in['defects'] : []);
        $src = $raw + $in;
        $out = [];
        $toBool = static fn(mixed $v): bool => $v === true || $v === 1 || $v === '1'
            || (is_string($v) && in_array(strtolower(trim($v)), ['yes', 'true', 'y'], true));
        foreach (array_keys(self::DEFECT_LABELS) as $k) {
            if (array_key_exists($k, $src)) $out[$k] = $toBool($src[$k]);
        }
        foreach (['moisture_pct', 'mesh6_g', 'mesh4_g'] as $numKey) {
            if (isset($src[$numKey]) && $src[$numKey] !== '' && is_numeric($src[$numKey])) {
                $val = (float)$src[$numKey];
                if ($val >= 0) $out[$numKey] = round($val, 2);
            }
        }
        if (isset($src['severity']) && in_array($src['severity'], ['minor', 'moderate', 'severe'], true)) {
            $out['severity'] = $src['severity'];
        }
        return $out;
    }

    /** First non-empty input key among aliases. */
    private static function presentKey(array $in, array $keys): ?string
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $in) && $in[$k] !== '' && $in[$k] !== null) return $k;
        }
        return null;
    }
}
