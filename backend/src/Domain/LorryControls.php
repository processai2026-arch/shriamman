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
 * Yard security & lorry operational controls:
 * - Problem Creating Box (incident log + owner ignore/watchlist + arrival auto-alerts)
 * - Lorry Ultra Scanner sign-off
 * - Origin vs Theni Empty (Tare) & Loaded (Gross) +-50 kg weight cross-check + mandatory explanation
 * - 4 Mandatory GPS photo/video controls (with legacy gps_photo alias)
 */
final class LorryControls
{
    public const INCIDENT_CATEGORIES = [
        'torn_tarpaulin', 'rain_wet', 'damaged_bags', 'late_arrival', 'drunk_driver', 'theft_suspicion', 'other',
    ];
    public const INCIDENT_LABELS = [
        'torn_tarpaulin' => 'Torn tarpaulin',
        'rain_wet' => 'Rain wet cargo',
        'damaged_bags' => 'Damaged bags',
        'late_arrival' => 'Late arrival',
        'drunk_driver' => 'Drunk driver',
        'theft_suspicion' => 'Theft suspicion',
        'other' => 'Other problem',
    ];
    public const GPS_SLOTS = [
        'gps_arrival_tarpaulin' => 'Arrival with tarpaulin intact',
        'gps_unloading' => 'During unloading (GPS)',
        'gps_empty_lorry' => 'Empty lorry after unloading',
        'gps_clean_area' => 'Clean swept area (photo or video)',
    ];

    public static function isStrictYardGate(): bool
    {
        $v = Rules::get('enforce_strict_yard_gate', false);
        return $v === true || $v === 'true' || $v === 1 || $v === '1';
    }

    // ── Problem Creating Box & Watchlist ─────────────────────────────────────

    public static function reportIncident(array $in, array $user, string $via = 'screen'): array
    {
        if (!Auth::is('manager', 'mill', 'store', 'qc')) {
            throw new HttpError('You cannot log lorry incidents.', 403);
        }
        $loadId = V::int($in, 'load_id', false);
        $loadRow = null;
        if ($loadId !== null) {
            $loadRow = DB::one('SELECT id, vehicle_no, transporter_id, po_id FROM loads WHERE id = ?', [$loadId])
                ?? throw new HttpError('Lorry not found.', 404);
        }
        $vehicleRaw = $in['vehicle_no'] ?? ($loadRow['vehicle_no'] ?? null);
        $vehicleNo = V::vehicle(is_string($vehicleRaw) ? $vehicleRaw : null)
            ?? throw new HttpError('Lorry registration number is required.', 422);
        $category = V::oneOf($in, 'category', self::INCIDENT_CATEGORIES)
            ?? throw new HttpError('Choose an incident category.', 422);
        $description = V::str($in, 'description', true, 2000);
        $driverName = V::str($in, 'driver_name', false, 120);
        $transporterId = V::int($in, 'transporter_id', false)
            ?? (!empty($loadRow['transporter_id']) ? (int)$loadRow['transporter_id'] : null);
        $docIds = [];
        if (isset($in['document_ids']) && is_array($in['document_ids'])) {
            $docIds = array_values(array_unique(array_filter(array_map('intval', $in['document_ids']), fn($v) => $v > 0)));
        }

        $row = DB::tx(function () use ($vehicleNo, $loadId, $transporterId, $driverName, $category, $description, $docIds, $user, $via) {
            DB::exec('INSERT INTO vehicles (regn_no) VALUES (?) ON CONFLICT DO NOTHING', [$vehicleNo]);
            $id = DB::insert('lorry_incidents', [
                'vehicle_no' => $vehicleNo,
                'load_id' => $loadId,
                'transporter_id' => $transporterId,
                'driver_name' => $driverName,
                'category' => $category,
                'description' => $description,
                'document_ids' => $docIds,
                'reported_by' => (int)$user['id'],
            ]);
            Audit::log('report_incident', 'lorry_incident', $id, null, [
                'vehicle_no' => $vehicleNo, 'load_id' => $loadId, 'category' => $category,
            ], $via, $description);

            $label = self::INCIDENT_LABELS[$category] ?? $category;
            $link = $loadId ? "/purchase/lorries/$loadId" : '/purchase/incidents';
            Notify::send(
                'lorry_incident',
                "Problem Box: $vehicleNo · $label",
                "$description" . ($driverName ? " (Driver: $driverName)" : ''),
                'alert',
                $link,
                'owner'
            );
            return DB::one(
                'SELECT i.*, u.name AS reported_by_name, t.name AS transporter_name, v.watchlisted
                   FROM lorry_incidents i
                   JOIN users u ON u.id = i.reported_by
                   LEFT JOIN transporters t ON t.id = i.transporter_id
                   LEFT JOIN vehicles v ON v.regn_no = i.vehicle_no
                  WHERE i.id = ?',
                [$id]
            );
        });
        $row['document_ids'] = json_decode((string)($row['document_ids'] ?? '[]'), true) ?: [];
        return $row;
    }

    public static function listIncidents(array|string|null $filters = []): array
    {
        if (!Auth::is('manager', 'mill', 'store', 'qc')) {
            throw new HttpError('You do not have access to lorry incidents.', 403);
        }
        if (is_string($filters) || $filters === null) {
            $filters = ['status' => $filters];
        }
        $rawStatus = $filters['owner_action'] ?? $filters['status'] ?? null;
        $status = $rawStatus !== null && $rawStatus !== '' ? V::oneOf(['s' => $rawStatus], 's', ['pending', 'ignored', 'watchlisted']) : null;
        $vehicleNo = $filters['vehicle_no'] ?? null;
        $normVeh = $vehicleNo !== null && trim((string)$vehicleNo) !== '' ? V::vehicle((string)$vehicleNo) : null;
        $loadId = isset($filters['load_id']) && $filters['load_id'] !== '' ? (int)$filters['load_id'] : null;
        $rows = DB::all(
            "SELECT i.*, u.name AS reported_by_name, d.name AS decided_by_name,
                    t.name AS transporter_name, ld.load_no, p.ref_no,
                    COALESCE(v.watchlisted, false) AS vehicle_watchlisted, v.watchlist_reason
               FROM lorry_incidents i
               JOIN users u ON u.id = i.reported_by
               LEFT JOIN users d ON d.id = i.decided_by
               LEFT JOIN transporters t ON t.id = i.transporter_id
               LEFT JOIN loads ld ON ld.id = i.load_id
               LEFT JOIN purchase_orders p ON p.id = ld.po_id
               LEFT JOIN vehicles v ON v.regn_no = i.vehicle_no
              WHERE (?::text IS NULL OR i.owner_action = ?::text)
                AND (?::text IS NULL OR i.vehicle_no = ?::text)
                AND (?::bigint IS NULL OR i.load_id = ?::bigint)
              ORDER BY (i.owner_action = 'pending') DESC, i.id DESC
              LIMIT 200",
            [$status, $status, $normVeh, $normVeh, $loadId, $loadId]
        );
        foreach ($rows as &$r) {
            $r['document_ids'] = json_decode((string)($r['document_ids'] ?? '[]'), true) ?: [];
        }
        return $rows;
    }

    public static function decideIncident(int $id, array $in, array $user, string $via = 'screen'): array
    {
        if (!Auth::is('owner')) {
            throw new HttpError('Only the owner can decide lorry incidents or watchlist vehicles.', 403);
        }
        $action = V::oneOf($in, 'action', ['ignored', 'watchlisted'])
            ?? throw new HttpError('Choose ignored or watchlisted.', 422);
        $note = V::str($in, 'note', false, 1000) ?? V::str($in, 'decision_note', false, 1000);

        return DB::tx(function () use ($id, $action, $note, $user, $via) {
            $inc = DB::one('SELECT * FROM lorry_incidents WHERE id = ? FOR UPDATE', [$id])
                ?? throw new HttpError('Incident not found.', 404);
            if ($inc['owner_action'] !== 'pending') {
                throw new HttpError('This incident has already been decided.', 409);
            }
            DB::update('lorry_incidents', $id, [
                'owner_action' => $action,
                'decided_by' => (int)$user['id'],
                'decided_at' => date('c'),
                'decision_note' => $note,
            ]);
            Audit::log('decide_incident', 'lorry_incident', $id, ['owner_action' => $inc['owner_action']], [
                'owner_action' => $action, 'decision_note' => $note,
            ], $via, $note);

            if ($action === 'watchlisted') {
                $reason = $note ?: ((self::INCIDENT_LABELS[$inc['category']] ?? $inc['category']) . ': ' . mb_substr($inc['description'], 0, 200));
                DB::exec(
                    'INSERT INTO vehicles (regn_no, transporter_id, watchlisted, watchlist_reason, watchlisted_by, watchlisted_at)
                     VALUES (?, ?, TRUE, ?, ?, now())
                     ON CONFLICT (regn_no) DO UPDATE SET
                       watchlisted = TRUE,
                       watchlist_reason = EXCLUDED.watchlist_reason,
                       watchlisted_by = EXCLUDED.watchlisted_by,
                       watchlisted_at = now()',
                    [$inc['vehicle_no'], $inc['transporter_id'], $reason, (int)$user['id']]
                );
                $vid = (int)DB::value('SELECT id FROM vehicles WHERE regn_no = ?', [$inc['vehicle_no']]);
                Audit::log('watchlist_vehicle', 'vehicle', $vid, null, [
                    'regn_no' => $inc['vehicle_no'], 'reason' => $reason,
                ], $via, $reason);
            }

            $after = DB::one(
                'SELECT i.*, u.name AS reported_by_name, d.name AS decided_by_name,
                        t.name AS transporter_name, COALESCE(v.watchlisted, false) AS vehicle_watchlisted, v.watchlist_reason
                   FROM lorry_incidents i
                   JOIN users u ON u.id = i.reported_by
                   LEFT JOIN users d ON d.id = i.decided_by
                   LEFT JOIN transporters t ON t.id = i.transporter_id
                   LEFT JOIN vehicles v ON v.regn_no = i.vehicle_no
                  WHERE i.id = ?',
                [$id]
            );
            $after['document_ids'] = json_decode((string)($after['document_ids'] ?? '[]'), true) ?: [];
            return $after;
        });
    }

    public static function listWatchlist(): array
    {
        if (!Auth::is('manager', 'mill', 'store')) {
            throw new HttpError('You do not have access to the watchlist.', 403);
        }
        return DB::all(
            "SELECT v.id, v.regn_no, v.owner_name, v.transporter_id, t.name AS transporter_name,
                    v.watchlisted, v.watchlist_reason, v.watchlisted_by, u.name AS watchlisted_by_name, v.watchlisted_at,
                    (SELECT COUNT(*) FROM lorry_incidents i WHERE i.vehicle_no = v.regn_no) AS incident_count,
                    (SELECT i.category FROM lorry_incidents i WHERE i.vehicle_no = v.regn_no ORDER BY i.id DESC LIMIT 1) AS latest_category
               FROM vehicles v
               LEFT JOIN transporters t ON t.id = v.transporter_id
               LEFT JOIN users u ON u.id = v.watchlisted_by
              WHERE v.watchlisted = TRUE
              ORDER BY v.watchlisted_at DESC NULLS LAST, v.regn_no"
        );
    }

    public static function clearWatchlist(string $vehicleNo, array $user, string $via = 'screen'): array
    {
        if (!Auth::is('owner')) {
            throw new HttpError('Only the owner can clear a watchlisted lorry.', 403);
        }
        $norm = V::vehicle($vehicleNo) ?? throw new HttpError('Lorry registration number is required.', 422);
        return DB::tx(function () use ($norm, $via) {
            $before = DB::one('SELECT * FROM vehicles WHERE regn_no = ? FOR UPDATE', [$norm])
                ?? throw new HttpError('Vehicle not found.', 404);
            DB::exec(
                'UPDATE vehicles SET watchlisted = FALSE, watchlist_reason = NULL, watchlisted_by = NULL, watchlisted_at = NULL WHERE id = ?',
                [$before['id']]
            );
            Audit::log('clear_watchlist', 'vehicle', (int)$before['id'], [
                'watchlisted' => $before['watchlisted'], 'watchlist_reason' => $before['watchlist_reason'],
            ], ['watchlisted' => false], $via);
            return DB::one('SELECT id, regn_no, watchlisted FROM vehicles WHERE id = ?', [$before['id']]);
        });
    }

    /** Check whether an arriving lorry is watchlisted and send a high-priority alert to the owner. */
    public static function checkWatchlistOnArrival(string $vehicleNo, int $loadId, ?int $poId = null): ?array
    {
        $v = DB::one(
            'SELECT v.regn_no, v.watchlisted, v.watchlist_reason, v.watchlisted_at, u.name AS watchlisted_by_name
               FROM vehicles v
               LEFT JOIN users u ON u.id = v.watchlisted_by
              WHERE v.regn_no = ? AND v.watchlisted = TRUE',
            [$vehicleNo]
        );
        if (!$v) return null;

        $link = "/purchase/lorries/$loadId";
        if (!DB::value("SELECT 1 FROM notifications WHERE kind = 'watchlist_lorry_arrival' AND link = ? LIMIT 1", [$link])) {
            $refNo = $poId ? DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$poId]) : null;
            $body = "Watchlisted lorry {$vehicleNo}" . ($refNo ? " (Ref $refNo)" : '') . ' arrived. Reason: '
                . ($v['watchlist_reason'] ?: 'Flagged on Problem Box watchlist.');
            Notify::send('watchlist_lorry_arrival', "Watchlist alert: Lorry $vehicleNo arrived", $body, 'alert', $link, 'owner');
        }
        return [
            'watchlisted' => true,
            'reason' => $v['watchlist_reason'],
            'watchlisted_at' => $v['watchlisted_at'],
            'watchlisted_by' => $v['watchlisted_by_name'],
        ];
    }

    // ── Lorry Ultra Scanner Check ────────────────────────────────────────────

    public static function recordScannerCheck(int $loadId, array $in, array $user, string $via = 'screen'): array
    {
        if (!Auth::is('manager', 'accountant', 'mill', 'store')) {
            throw new HttpError('You cannot record Lorry Ultra Scanner checks.', 403);
        }
        $status = V::oneOf($in, 'status', ['ok', 'issue', 'waived'])
            ?? throw new HttpError('Choose scanner status: ok, issue, or waived.', 422);
        if ($status === 'waived' && !Auth::is('owner')) {
            throw new HttpError('Only the owner can waive the Lorry Ultra Scanner check.', 403);
        }
        $notes = V::str($in, 'notes', $status === 'issue', 1000);
        $reason = $status === 'waived' ? (V::str($in, 'reason', false, 500) ?? $notes) : null;
        if ($status === 'waived' && ($reason === null || trim($reason) === '')) {
            throw new HttpError('Enter a reason to waive the scanner check.', 422);
        }

        DB::tx(function () use ($loadId, $status, $notes, $reason, $in, $user, $via) {
            Loads::lockDeal($loadId);
            $load = DB::one('SELECT * FROM loads WHERE id = ? FOR UPDATE', [$loadId])
                ?? throw new HttpError('Lorry not found', 404);
            if ($load['status'] === 'rejected') {
                throw new HttpError('Cannot update scanner check on a rejected lorry.', 409);
            }
            $patch = [
                'scanner_status' => $status,
                'scanner_checked_by' => (int)$user['id'],
                'scanner_checked_at' => date('c'),
                'scanner_notes' => $status === 'waived' ? $reason : $notes,
                'scanner_waived_by' => $status === 'waived' ? (int)$user['id'] : null,
                'scanner_waive_reason' => $status === 'waived' ? $reason : null,
            ];
            DB::update('loads', $loadId, $patch);
            Audit::log('scanner_check', 'load', $loadId, ['scanner_status' => $load['scanner_status']], $patch, $via, $notes ?? $reason);

            if ($status === 'issue') {
                Notify::send(
                    'lorry_scanner_issue',
                    "Ultra Scanner anomaly on {$load['vehicle_no']}",
                    "Lorry Ultra Scanner flagged an issue on {$load['vehicle_no']}: $notes",
                    'alert',
                    "/purchase/lorries/$loadId",
                    'owner'
                );
                if (!empty($in['create_incident'])) {
                    self::reportIncident([
                        'vehicle_no' => $load['vehicle_no'],
                        'load_id' => $loadId,
                        'transporter_id' => $load['transporter_id'],
                        'category' => 'theft_suspicion',
                        'description' => "Ultra Scanner flagged anomaly: $notes",
                    ], $user, $via);
                }
            }
            StaffKpi::evaluateLoad($loadId);
        });

        $current = DB::one('SELECT status, evidence_started_at FROM loads WHERE id = ?', [$loadId]);
        if ($current && $current['evidence_started_at'] && in_array($current['status'], Loads::CHECKABLE, true)) {
            return Loads::crossCheck($loadId, false);
        }
        return Loads::get($loadId);
    }

    // ── Tare & Gross +-50 kg Weight Check & Operator Explanation ─────────────

    public static function recordWeights(int $loadId, array $in, array $user, string $via = 'screen'): array
    {
        if (!Auth::is('manager', 'accountant', 'mill', 'store')) {
            throw new HttpError('You cannot update lorry weighment figures.', 403);
        }
        $fields = [];
        foreach (['origin_gross_kg', 'origin_tare_kg', 'origin_net_kg', 'theni_gross_kg', 'theni_tare_kg', 'theni_net_kg'] as $k) {
            if (array_key_exists($k, $in) && $in[$k] !== null && $in[$k] !== '') {
                $fields[$k] = V::num($in, $k, true, 0);
            }
        }
        if (!$fields) throw new HttpError('Enter at least one weighment figure.', 422);

        DB::tx(function () use ($loadId, $fields, $via) {
            Loads::lockDeal($loadId);
            $before = DB::one('SELECT * FROM loads WHERE id = ? FOR UPDATE', [$loadId])
                ?? throw new HttpError('Lorry not found', 404);
            if (!in_array($before['status'], Loads::CHECKABLE, true)) {
                throw new HttpError('Cancel the posting before changing weighment figures on a closed lorry.', 409);
            }
            $update = $fields;
            if ($before['evidence_started_at']) {
                $derived = array_diff_key(json_decode((string)$before['evidence_derived'], true) ?: [], $fields);
                $update['evidence_derived'] = json_encode($derived, JSON_THROW_ON_ERROR);
            }
            $merged = array_replace($before, $fields);
            $w = self::evaluateWeights($merged);
            $update['tare_diff_kg'] = $w['tare_diff_kg'];
            $update['gross_diff_kg'] = $w['gross_diff_kg'];
            DB::update('loads', $loadId, $update);
            Audit::log('update_weights', 'load', $loadId, array_intersect_key($before, $fields), $fields, $via);
            self::notifyWeightVarianceIfNeeded(array_replace($before, $update), $w);
            StaffKpi::evaluateLoad($loadId);
        });

        $current = DB::one('SELECT status, evidence_started_at FROM loads WHERE id = ?', [$loadId]);
        if ($current && $current['evidence_started_at'] && in_array($current['status'], Loads::CHECKABLE, true)) {
            return Loads::crossCheck($loadId, false);
        }
        return Loads::get($loadId);
    }

    public static function recordWeightExplanation(int $loadId, array $in, array $user, string $via = 'screen'): array
    {
        if (!Auth::is('manager', 'accountant', 'mill', 'store')) {
            throw new HttpError('You cannot submit a weight variance explanation.', 403);
        }
        $explanation = V::str($in, 'explanation', true, 1000);

        DB::tx(function () use ($loadId, $explanation, $user, $via) {
            Loads::lockDeal($loadId);
            $load = DB::one('SELECT * FROM loads WHERE id = ? FOR UPDATE', [$loadId])
                ?? throw new HttpError('Lorry not found', 404);
            if ($load['status'] === 'rejected') {
                throw new HttpError('Cannot update a rejected lorry.', 409);
            }
            $patch = [
                'weight_variance_explanation' => $explanation,
                'weight_variance_explained_by' => (int)$user['id'],
                'weight_variance_explained_at' => date('c'),
            ];
            DB::update('loads', $loadId, $patch);
            Audit::log('weight_variance_explanation', 'load', $loadId,
                ['weight_variance_explanation' => $load['weight_variance_explanation']], $patch, $via, $explanation);
            Notify::send(
                'weight_variance_explained',
                "Weight variance explained for {$load['vehicle_no']}",
                "{$user['name']} explained the tare/gross weight difference for {$load['vehicle_no']}: $explanation",
                'info',
                "/purchase/lorries/$loadId",
                'owner'
            );
            StaffKpi::evaluateLoad($loadId);
        });

        $current = DB::one('SELECT status, evidence_started_at FROM loads WHERE id = ?', [$loadId]);
        if ($current && $current['evidence_started_at'] && in_array($current['status'], Loads::CHECKABLE, true)) {
            return Loads::crossCheck($loadId, false);
        }
        return Loads::get($loadId);
    }

    public static function evaluateWeights(array $load): array
    {
        $tareTol = Rules::num('tare_diff_tolerance_kg', 50);
        $grossTol = Rules::num('gross_diff_tolerance_kg', 50);
        $oGross = isset($load['origin_gross_kg']) && $load['origin_gross_kg'] !== '' ? (float)$load['origin_gross_kg'] : null;
        $oTare = isset($load['origin_tare_kg']) && $load['origin_tare_kg'] !== '' ? (float)$load['origin_tare_kg'] : null;
        $tGross = isset($load['theni_gross_kg']) && $load['theni_gross_kg'] !== '' ? (float)$load['theni_gross_kg'] : null;
        $tTare = isset($load['theni_tare_kg']) && $load['theni_tare_kg'] !== '' ? (float)$load['theni_tare_kg'] : null;

        $tareDiff = ($oTare !== null && $tTare !== null) ? round($tTare - $oTare, 3) : null;
        $grossDiff = ($oGross !== null && $tGross !== null) ? round($tGross - $oGross, 3) : null;
        $tareVar = $tareDiff !== null && abs($tareDiff) > $tareTol;
        $grossVar = $grossDiff !== null && abs($grossDiff) > $grossTol;
        $hasVar = $tareVar || $grossVar;
        $explanation = trim((string)($load['weight_variance_explanation'] ?? ''));
        $explained = $explanation !== '';

        return [
            'origin_gross_kg' => $oGross,
            'origin_tare_kg' => $oTare,
            'theni_gross_kg' => $tGross,
            'theni_tare_kg' => $tTare,
            'tare_diff_kg' => $tareDiff,
            'gross_diff_kg' => $grossDiff,
            'tare_tolerance_kg' => $tareTol,
            'gross_tolerance_kg' => $grossTol,
            'tare_weight_variance' => $tareVar,
            'gross_weight_variance' => $grossVar,
            'variance_detected' => $hasVar,
            'explanation_required' => $hasVar && !$explained,
            'explained' => $explained,
            'explanation' => $explained ? $explanation : null,
            'explained_at' => $load['weight_variance_explained_at'] ?? null,
        ];
    }

    public static function notifyWeightVarianceIfNeeded(array $load, array $weights): void
    {
        if (!$weights['explanation_required']) return;
        $loadId = (int)$load['id'];
        $v = $load['vehicle_no'];
        $link = "/purchase/lorries/$loadId";
        $parts = [];
        if ($weights['tare_weight_variance']) {
            $parts[] = sprintf('Tare (empty): Origin %.0f kg vs Theni %.0f kg (diff %+.0f kg > +-%.0f kg)',
                $weights['origin_tare_kg'], $weights['theni_tare_kg'], $weights['tare_diff_kg'], $weights['tare_tolerance_kg']);
        }
        if ($weights['gross_weight_variance']) {
            $parts[] = sprintf('Gross (loaded): Origin %.0f kg vs Theni %.0f kg (diff %+.0f kg > +-%.0f kg)',
                $weights['origin_gross_kg'], $weights['theni_gross_kg'], $weights['gross_diff_kg'], $weights['gross_tolerance_kg']);
        }
        $body = implode(' | ', $parts) . '. Mandatory loading-operator explanation required.';
        $recent = DB::value(
            "SELECT 1 FROM notifications WHERE kind = 'weight_variance_alert' AND link = ? AND body = ? AND created_at > now() - interval '6 hours' LIMIT 1",
            [$link, $body]
        );
        if ($recent) return;

        Notify::send('weight_variance_alert', "Weight variance > 50 kg on $v", $body, 'alert', $link, 'owner');
        $opId = !empty($load['operator_user_id']) ? (int)$load['operator_user_id'] : null;
        Notify::send('weight_variance_alert', "Explain weight variance on $v", $body, 'alert', $link, $opId ? null : 'mill', $opId);
    }

    // ── 4 GPS Slots & Yard Controls Summary ──────────────────────────────────

    /** Evaluate the 4 GPS slots (with gps_photo alias for gps_unloading) and sync non-legacy rows in load_evidence. */
    public static function evaluateGpsSlots(array $load, array $evidenceRows, bool $syncDb = true): array
    {
        $loadId = (int)$load['id'];
        $strict = self::isStrictYardGate();
        $docs = DB::all(
            "SELECT d.id, d.doc_type, d.mime, d.status, d.fields, d.confidence
               FROM documents d
              WHERE d.load_id = ? AND d.evidence_superseded_at IS NULL
                AND d.doc_type IN ('gps_arrival_tarpaulin','gps_unloading','gps_photo','gps_empty_lorry','gps_clean_area')
              ORDER BY d.id DESC",
            [$loadId]
        );
        $latestByType = [];
        foreach ($docs as $d) {
            $latestByType[$d['doc_type']] ??= $d;
        }

        $slots = [];
        foreach (self::GPS_SLOTS as $slot => $label) {
            $doc = $latestByType[$slot] ?? ($slot === 'gps_unloading' ? ($latestByType['gps_photo'] ?? null) : null);
            $evRow = $evidenceRows[$slot] ?? ($slot === 'gps_unloading' ? ($evidenceRows['gps_photo'] ?? []) : []);
            $waived = !empty($evRow['waived_by']) && $doc === null;

            $issues = [];
            $fields = ($doc && !empty($doc['fields'])) ? (json_decode((string)$doc['fields'], true) ?: []) : [];
            if ($doc !== null) {
                $isVideo = str_starts_with((string)$doc['mime'], 'video/') || (($fields['media'] ?? null) === 'video');
                if ($doc['status'] !== 'read' && $doc['doc_type'] !== 'gps_photo') {
                    $status = 'review';
                    $issues[] = 'Waiting for file check.';
                } elseif ($slot === 'gps_unloading' && $doc['doc_type'] === 'gps_photo' && isset($evidenceRows['gps_photo'])) {
                    $status = $evidenceRows['gps_photo']['status'];
                    $issues = json_decode((string)($evidenceRows['gps_photo']['issues'] ?? '[]'), true) ?: [];
                } else {
                    $gpsIssues = self::validateYardGpsMeta($fields, $load, $isVideo);
                    if ($gpsIssues) {
                        $status = 'mismatch';
                        $issues = $gpsIssues;
                    } else {
                        $status = 'verified';
                    }
                }
            } elseif ($waived) {
                $status = 'waived';
            } else {
                $status = 'missing';
            }

            if ($syncDb && $slot !== 'gps_unloading') {
                DB::exec(
                    'INSERT INTO load_evidence (load_id, kind, status, required, document_id, issues, waived_by, waived_at, waiver_reason)
                     VALUES (?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?)
                     ON CONFLICT (load_id, kind) DO UPDATE
                     SET status = EXCLUDED.status, required = EXCLUDED.required, document_id = EXCLUDED.document_id, issues = EXCLUDED.issues',
                    [
                        $loadId, $slot, $status, $strict ? 't' : 'f', $doc['id'] ?? null,
                        json_encode($issues, JSON_THROW_ON_ERROR),
                        $evRow['waived_by'] ?? null, $evRow['waived_at'] ?? null, $evRow['waiver_reason'] ?? null,
                    ]
                );
            }

            $seesMoney = Auth::seesMoney();
            $slots[$slot] = [
                'kind' => $slot,
                'label' => $label,
                'status' => $status,
                'required' => $strict,
                'document_id' => $doc ? (int)$doc['id'] : null,
                'media' => $doc ? (str_starts_with((string)$doc['mime'], 'video/') || ($fields['media'] ?? null) === 'video' ? 'video' : 'photo') : null,
                'lat' => isset($fields['lat']) && is_numeric($fields['lat']) ? (float)$fields['lat'] : null,
                'lng' => isset($fields['lng']) && is_numeric($fields['lng']) ? (float)$fields['lng'] : null,
                'captured_at' => $fields['captured_at'] ?? $fields['at'] ?? null,
                'issues' => $issues,
                'can_waive' => Auth::is() && !$doc && $status === 'missing',
                'waiver' => $status === 'waived' ? [
                    'actor' => $evRow['waiver_actor'] ?? null,
                    'reason' => $seesMoney ? ($evRow['waiver_reason'] ?? null) : null,
                    'at' => $evRow['waived_at'] ?? null,
                ] : null,
            ];
        }
        return $slots;
    }

    private static function validateYardGpsMeta(array $fields, array $load, bool $isVideo): array
    {
        $issues = [];
        $millLat = Rules::get('mill_lat', '');
        $millLng = Rules::get('mill_lng', '');
        if (is_numeric($millLat) && is_numeric($millLng) && isset($fields['lat'], $fields['lng']) && is_numeric($fields['lat']) && is_numeric($fields['lng'])) {
            $lat = (float)$fields['lat'];
            $lng = (float)$fields['lng'];
            $a = sin(deg2rad($lat - (float)$millLat) / 2) ** 2
                + cos(deg2rad((float)$millLat)) * cos(deg2rad($lat)) * sin(deg2rad($lng - (float)$millLng) / 2) ** 2;
            $km = 6371 * 2 * asin(sqrt(min(1, max(0, $a))));
            if ($km > Rules::num('gps_max_km_from_mill', 2)) {
                $issues[] = 'GPS location was ' . number_format($km, 2) . ' km from the mill.';
            }
        }
        if (!$isVideo && !empty($fields['plate'])) {
            $plate = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$fields['plate']));
            if ($plate !== '' && $plate !== $load['vehicle_no']) {
                $issues[] = "Photo shows lorry $plate instead of {$load['vehicle_no']}.";
            }
        }
        return $issues;
    }

    /** Full yard_controls summary for Loads::get() and LoadEvidence::summary(). */
    public static function summary(array $load, ?array $evidenceRows = null): array
    {
        $loadId = (int)$load['id'];
        if ($evidenceRows === null) {
            $evidenceRows = array_column(
                DB::all('SELECT e.*, u.name AS waiver_actor FROM load_evidence e LEFT JOIN users u ON u.id = e.waived_by WHERE e.load_id = ?', [$loadId]),
                null,
                'kind'
            );
        }
        $gpsSlots = self::evaluateGpsSlots($load, $evidenceRows, false);
        $completedGps = count(array_filter($gpsSlots, fn($s) => in_array($s['status'], ['verified', 'waived'], true)));
        $weights = self::evaluateWeights($load);

        $scannerActor = !empty($load['scanner_checked_by'])
            ? DB::value('SELECT name FROM users WHERE id = ?', [(int)$load['scanner_checked_by']]) : null;
        $explainedBy = !empty($load['weight_variance_explained_by'])
            ? DB::value('SELECT name FROM users WHERE id = ?', [(int)$load['weight_variance_explained_by']]) : null;
        $opName = !empty($load['operator_user_id'])
            ? DB::value('SELECT name FROM users WHERE id = ?', [(int)$load['operator_user_id']]) : null;

        return [
            'strict_gate' => self::isStrictYardGate(),
            'gps_slots' => array_values($gpsSlots),
            'gps_completed_count' => $completedGps,
            'gps_total_count' => 4,
            'scanner' => [
                'status' => $load['scanner_status'] ?? 'pending',
                'checked_at' => $load['scanner_checked_at'] ?? null,
                'checked_by_name' => $scannerActor,
                'notes' => $load['scanner_notes'] ?? null,
                'waive_reason' => Auth::seesMoney() ? ($load['scanner_waive_reason'] ?? null) : null,
            ],
            'weights' => $weights + ['explained_by_name' => $explainedBy],
            'operator' => [
                'user_id' => !empty($load['operator_user_id']) ? (int)$load['operator_user_id'] : null,
                'name' => $opName,
                'lorry_sequence_of_day' => (int)($load['lorry_sequence_of_day'] ?? 1),
            ],
        ];
    }

    /** Assign or update the loading operator on a lorry and refresh Staff KPI compliance. */
    public static function assignOperator(int $loadId, array $in): array
    {
        if (!Auth::is('manager', 'mill', 'store')) {
            throw new HttpError('You cannot assign the lorry operator.', 403);
        }
        $opId = V::int($in, 'operator_user_id');
        $user = DB::one('SELECT id, name, role, is_active FROM users WHERE id = ?', [$opId]);
        if (!$user || !$user['is_active']) {
            throw new HttpError('Choose an active operator user.', 422);
        }
        DB::tx(function () use ($loadId, $opId) {
            Loads::lockDeal($loadId);
            $load = DB::one('SELECT id, operator_user_id FROM loads WHERE id = ? FOR UPDATE', [$loadId])
                ?? throw new HttpError('Lorry not found', 404);
            DB::update('loads', $loadId, ['operator_user_id' => $opId]);
            Audit::log('assign_operator', 'load', $loadId, ['operator_user_id' => $load['operator_user_id']], ['operator_user_id' => $opId]);
            StaffKpi::evaluateLoad($loadId);
        });
        return Loads::get($loadId);
    }
}
