<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Notify;
use App\Core\V;

/**
 * Staff compliance evaluation, ranked KPI leaderboard (including 1st vs 2nd/3rd+ lorry score),
 * and owner approval/waiver of Rs 200 batta deduction recommendations.
 */
final class StaffKpi
{
    public const CHECK_LABELS = [
        'gps_arrival_tarpaulin' => 'GPS tarpaulin arrival photo',
        'gps_unloading' => 'GPS unloading photo',
        'gps_empty_lorry' => 'GPS empty lorry photo',
        'gps_clean_area' => 'GPS clean swept area photo/video',
        'scanner_check' => 'Lorry Ultra Scanner sign-off',
        'weight_variance_explanation' => 'Tare/Gross variance explanation',
    ];

    /** Evaluate a lorry across all 6 yard compliance checks and upsert operator_compliance_logs. */
    public static function evaluateLoad(int $loadId): array
    {
        $load = DB::one('SELECT * FROM loads WHERE id = ?', [$loadId])
            ?? throw new HttpError('Lorry not found', 404);
        $yard = LorryControls::summary($load);
        $slots = array_column($yard['gps_slots'], null, 'kind');

        $tarpOk = in_array($slots['gps_arrival_tarpaulin']['status'] ?? 'missing', ['verified', 'waived'], true);
        $unloadOk = in_array($slots['gps_unloading']['status'] ?? 'missing', ['verified', 'waived'], true);
        $emptyOk = in_array($slots['gps_empty_lorry']['status'] ?? 'missing', ['verified', 'waived'], true);
        $cleanOk = in_array($slots['gps_clean_area']['status'] ?? 'missing', ['verified', 'waived'], true);
        $scannerOk = in_array($load['scanner_status'] ?? 'pending', ['ok', 'waived'], true);
        $weightOk = empty($yard['weights']['explanation_required']);

        $flags = [
            'gps_arrival_tarpaulin' => $tarpOk,
            'gps_unloading' => $unloadOk,
            'gps_empty_lorry' => $emptyOk,
            'gps_clean_area' => $cleanOk,
            'scanner_check' => $scannerOk,
            'weight_variance_explanation' => $weightOk,
        ];
        $passed = count(array_filter($flags));
        $score = round(($passed / 6) * 100, 2);
        $missed = array_keys(array_filter($flags, fn($ok) => !$ok));

        $opId = !empty($load['operator_user_id']) ? (int)$load['operator_user_id'] : null;
        $seq = max(1, (int)($load['lorry_sequence_of_day'] ?? 1));

        DB::exec(
            'INSERT INTO operator_compliance_logs
                (load_id, operator_user_id, lorry_sequence_of_day, gps_tarpaulin_ok, gps_unloading_ok,
                 gps_empty_ok, gps_clean_ok, scanner_ok, weight_explanation_ok, score, missed_items, evaluated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, now())
             ON CONFLICT (load_id) DO UPDATE SET
                operator_user_id = EXCLUDED.operator_user_id,
                lorry_sequence_of_day = EXCLUDED.lorry_sequence_of_day,
                gps_tarpaulin_ok = EXCLUDED.gps_tarpaulin_ok,
                gps_unloading_ok = EXCLUDED.gps_unloading_ok,
                gps_empty_ok = EXCLUDED.gps_empty_ok,
                gps_clean_ok = EXCLUDED.gps_clean_ok,
                scanner_ok = EXCLUDED.scanner_ok,
                weight_explanation_ok = EXCLUDED.weight_explanation_ok,
                score = EXCLUDED.score,
                missed_items = EXCLUDED.missed_items,
                evaluated_at = now()',
            [
                $loadId,
                $opId,
                $seq,
                $tarpOk ? 't' : 'f',
                $unloadOk ? 't' : 'f',
                $emptyOk ? 't' : 'f',
                $cleanOk ? 't' : 'f',
                $scannerOk ? 't' : 'f',
                $weightOk ? 't' : 'f',
                $score,
                json_encode($missed, JSON_THROW_ON_ERROR),
            ]
        );

        $row = DB::one('SELECT * FROM operator_compliance_logs WHERE load_id = ?', [$loadId]);
        $row['missed_items'] = json_decode((string)$row['missed_items'], true) ?: [];
        return $row;
    }

    /** Ranked operator KPI leaderboard (owner/manager only). */
    public static function leaderboard(?string $from = null, ?string $to = null): array
    {
        if (!Auth::is('manager')) {
            throw new HttpError('Only the owner or manager can view staff KPI rankings.', 403);
        }
        $fromDate = $from ? V::date(['from' => $from], 'from') : null;
        $toDate = $to ? V::date(['to' => $to], 'to') : null;

        // Refresh logs for any recent active loads that have an operator assigned but no log yet
        $missing = DB::all(
            "SELECT ld.id FROM loads ld
              WHERE ld.operator_user_id IS NOT NULL AND ld.status <> 'rejected'
                AND NOT EXISTS (SELECT 1 FROM operator_compliance_logs o WHERE o.load_id = ld.id)"
        );
        foreach ($missing as $m) self::evaluateLoad((int)$m['id']);

        $rows = DB::all(
            "SELECT u.id AS user_id, u.name, u.role,
                    COUNT(o.id)::int AS lorries_handled,
                    COALESCE(ROUND(AVG(o.score), 2), 0)::float AS avg_score,
                    COUNT(*) FILTER (WHERE o.score = 100)::int AS perfect_lorries,
                    (COUNT(*) FILTER (WHERE NOT o.gps_tarpaulin_ok)
                     + COUNT(*) FILTER (WHERE NOT o.gps_unloading_ok)
                     + COUNT(*) FILTER (WHERE NOT o.gps_empty_ok)
                     + COUNT(*) FILTER (WHERE NOT o.gps_clean_ok))::int AS missed_gps_count,
                    COUNT(*) FILTER (WHERE NOT o.scanner_ok)::int AS missed_scanner_count,
                    COUNT(*) FILTER (WHERE NOT o.weight_explanation_ok)::int AS missed_weight_explanations,
                    ROUND(AVG(o.score) FILTER (WHERE o.lorry_sequence_of_day = 1), 2)::float AS first_lorry_score,
                    ROUND(AVG(o.score) FILTER (WHERE o.lorry_sequence_of_day >= 2), 2)::float AS later_lorry_score,
                    COALESCE(b.pending_cuts, 0)::int AS pending_batta_cuts,
                    COALESCE(b.approved_inr, 0)::float AS approved_batta_cuts_inr
               FROM users u
               JOIN operator_compliance_logs o ON o.operator_user_id = u.id
               JOIN loads ld ON ld.id = o.load_id AND ld.status <> 'rejected'
               LEFT JOIN LATERAL (
                   SELECT COUNT(*) FILTER (WHERE r.status = 'pending') AS pending_cuts,
                          COALESCE(SUM(r.recommended_amount) FILTER (WHERE r.status = 'approved'), 0) AS approved_inr
                     FROM staff_batta_recommendations r
                     JOIN loads l2 ON l2.id = r.load_id
                    WHERE r.operator_user_id = u.id
                      AND (?::date IS NULL OR COALESCE(l2.theni_at, l2.created_at)::date >= ?::date)
                      AND (?::date IS NULL OR COALESCE(l2.theni_at, l2.created_at)::date <= ?::date)
               ) b ON true
              WHERE (?::date IS NULL OR COALESCE(ld.theni_at, ld.created_at)::date >= ?::date)
                AND (?::date IS NULL OR COALESCE(ld.theni_at, ld.created_at)::date <= ?::date)
              GROUP BY u.id, u.name, u.role, b.pending_cuts, b.approved_inr
              ORDER BY avg_score DESC, perfect_lorries DESC, lorries_handled DESC, u.id ASC",
            [$fromDate, $fromDate, $toDate, $toDate, $fromDate, $fromDate, $toDate, $toDate]
        );

        foreach ($rows as $i => &$r) {
            $r['rank'] = $i + 1;
            $r['avg_score'] = (float)$r['avg_score'];
            $r['first_lorry_score'] = $r['first_lorry_score'] !== null ? (float)$r['first_lorry_score'] : null;
            $r['later_lorry_score'] = $r['later_lorry_score'] !== null ? (float)$r['later_lorry_score'] : null;
            $r['approved_batta_cuts_inr'] = (float)$r['approved_batta_cuts_inr'];
        }
        return $rows;
    }

    public static function listBattaRecommendations(?string $status = null): array
    {
        if (!Auth::is('owner')) {
            throw new HttpError('Only the owner can view batta deduction recommendations.', 403);
        }
        $status = $status !== null && $status !== '' ? V::oneOf(['s' => $status], 's', ['pending', 'approved', 'waived']) : null;
        $rows = DB::all(
            "SELECT r.*, u.name AS operator_name, u.role AS operator_role,
                    d.name AS decided_by_name, ld.vehicle_no, ld.load_no, ld.lorry_sequence_of_day, p.ref_no
               FROM staff_batta_recommendations r
               LEFT JOIN users u ON u.id = r.operator_user_id
               LEFT JOIN users d ON d.id = r.decided_by
               JOIN loads ld ON ld.id = r.load_id
               JOIN purchase_orders p ON p.id = ld.po_id
              WHERE (?::text IS NULL OR r.status = ?::text)
              ORDER BY (r.status = 'pending') DESC, r.id DESC
              LIMIT 200",
            [$status, $status]
        );
        foreach ($rows as &$r) {
            $r['missed_items'] = json_decode((string)$r['missed_items'], true) ?: [];
            $r['recommended_amount'] = (float)$r['recommended_amount'];
        }
        return $rows;
    }

    public static function decideBatta(int $id, array $in, array $user, string $via = 'screen'): array
    {
        if (!Auth::is('owner')) {
            throw new HttpError('Only the owner can approve or waive batta deductions.', 403);
        }
        $raw = $in['decision'] ?? $in['status'] ?? $in['action'] ?? null;
        if ($raw === 'approve') $raw = 'approved';
        if ($raw === 'waive') $raw = 'waived';
        $decision = V::oneOf(['d' => $raw], 'd', ['approved', 'waived'])
            ?? throw new HttpError('Choose approved or waived.', 422);
        $note = V::str($in, 'note', false, 500) ?? V::str($in, 'decision_note', false, 500);

        return DB::tx(function () use ($id, $decision, $note, $user, $via) {
            $rec = DB::one('SELECT * FROM staff_batta_recommendations WHERE id = ? FOR UPDATE', [$id])
                ?? throw new HttpError('Batta recommendation not found.', 404);
            if ($rec['status'] !== 'pending') {
                throw new HttpError('This batta recommendation has already been decided.', 409);
            }
            DB::update('staff_batta_recommendations', $id, [
                'status' => $decision,
                'decided_by' => (int)$user['id'],
                'decided_at' => date('c'),
                'decision_note' => $note,
            ]);
            Audit::log('decide_batta', 'staff_batta_recommendation', $id, ['status' => $rec['status']], [
                'status' => $decision, 'decision_note' => $note, 'amount' => (float)$rec['recommended_amount'],
            ], $via, $note);

            $load = DB::one('SELECT vehicle_no FROM loads WHERE id = ?', [(int)$rec['load_id']]);
            $vNo = $load['vehicle_no'] ?? ('Load #' . $rec['load_id']);
            if ($rec['operator_user_id']) {
                $verb = $decision === 'approved' ? "Approved ₹{$rec['recommended_amount']} batta cut" : "Waived ₹{$rec['recommended_amount']} batta cut";
                Notify::send(
                    'batta_decision',
                    "$verb on $vNo",
                    $note ?: $rec['reason'],
                    $decision === 'approved' ? 'warn' : 'info',
                    "/purchase/lorries/{$rec['load_id']}",
                    null,
                    (int)$rec['operator_user_id']
                );
            }

            $after = DB::one(
                'SELECT r.*, u.name AS operator_name, d.name AS decided_by_name, ld.vehicle_no, p.ref_no
                   FROM staff_batta_recommendations r
                   LEFT JOIN users u ON u.id = r.operator_user_id
                   LEFT JOIN users d ON d.id = r.decided_by
                   JOIN loads ld ON ld.id = r.load_id
                   JOIN purchase_orders p ON p.id = ld.po_id
                  WHERE r.id = ?',
                [$id]
            );
            $after['missed_items'] = json_decode((string)$after['missed_items'], true) ?: [];
            $after['recommended_amount'] = (float)$after['recommended_amount'];
            return $after;
        });
    }
}
