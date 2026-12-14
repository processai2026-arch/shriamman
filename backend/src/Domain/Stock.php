<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Rules;
use App\Core\V;

/** Stock summary, milling (Processing voucher) with 4-output yield, repacking (Stock Journal). */
final class Stock
{
    /** Rupee keys of the stock summary: shown to money roles only. */
    private const MONEY_KEYS = ['value', 'rate_per_kg', 'avg_rate'];

    /**
     * The stock summary as this user may see it: quantities for everyone, rupee values for money roles only. Every
     * place that shows stock (screen, dashboard, agent) goes through here, so no total carries a value it should not.
     */
    public static function visible(bool $withEmpty = false): array
    {
        return self::forRole(self::summary($withEmpty));
    }

    /** Removes the rupee keys anywhere in stock data for a user who does not see money. */
    public static function forRole(array $data): array
    {
        if (Auth::seesMoney()) return $data;
        $strip = function (array $a) use (&$strip): array {
            foreach ($a as $k => $v) {
                if (is_string($k) && in_array($k, self::MONEY_KEYS, true)) unset($a[$k]);
                elseif (is_array($v)) $a[$k] = $strip($v);
            }
            return $a;
        };
        return $strip($data);
    }

    public static function summary(bool $withEmpty = false): array
    {
        $rows = DB::all("SELECT i.id, i.name, i.kind, i.commodity, i.brand, i.pack_kg, b.state, g.name AS godown,
                                COALESCE(b.bags,0) AS bags, COALESCE(b.kg,0) AS kg, COALESCE(b.value,0) AS value
                           FROM stock_items i LEFT JOIN stock_balances b ON b.item_id = i.id LEFT JOIN godowns g ON g.id = b.godown_id
                          WHERE i.is_active " . ($withEmpty ? '' : 'AND COALESCE(b.kg,0) > 0') . "
                          ORDER BY CASE i.kind WHEN 'raw' THEN 1 WHEN 'finished' THEN 2 WHEN 'byproduct' THEN 3 ELSE 4 END, i.name");
        $tot = ['raw' => 0, 'wip' => 0, 'finished' => 0, 'value' => 0];
        foreach ($rows as $r) { if ($r['state']) $tot[$r['state']] += (float)$r['kg']; $tot['value'] += (float)$r['value']; }
        return ['rows' => $rows, 'totals' => $tot,
                'below_reorder' => (int)DB::value('SELECT COUNT(*) FROM stock_items i WHERE reorder_bags IS NOT NULL AND (SELECT COALESCE(SUM(bags),0) FROM stock_balances WHERE item_id = i.id) < reorder_bags')];
    }

    public static function available(int $itemId, ?int $godownId = null, string $state = 'finished'): array
    {
        $q = 'SELECT COALESCE(SUM(bags),0) AS bags, COALESCE(SUM(kg),0) AS kg FROM stock_balances WHERE item_id = ? AND state = ?';
        $p = [$itemId, $state];
        if ($godownId) { $q .= ' AND godown_id = ?'; $p[] = $godownId; }
        return DB::one($q, $p);
    }

    /** Start a milling batch: raw urad moves to work in progress. */
    public static function startMilling(array $in, string $via = 'screen'): array
    {
        return DB::tx(function () use ($in, $via) {
            self::lockMilling();
            $standard = (float)DB::value("SELECT pct FROM yield_standards WHERE output_kind = 'dal'");
            $selected = $in['lots'] ?? null;
            $loads = [];
            $sources = [];
            $basis = [];
            if ($selected !== null) {
                if (!is_array($selected) || !$selected) throw new HttpError('Select at least one lorry lot.', 422);
                foreach ($selected as $line) {
                    if (!is_array($line)) throw new HttpError('Enter a weight for each selected lorry.', 422);
                    $loadId = filter_var($line['load_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if (!$loadId || isset($loads[$loadId])) throw new HttpError('Select each lorry lot once.', 422);
                    $loads[$loadId] = self::weight($line, 'kg', 0.001);
                }
                $lotQuery = 'SELECT * FROM raw_lots WHERE load_id = ANY(?::bigint[]) AND (?::int IS NULL OR godown_id = ?::int) ORDER BY item_id, godown_id, load_id';
                $requestedGodown = V::int($in, 'godown_id', false);
                $params = [DB::arr(array_keys($loads)), $requestedGodown, $requestedGodown];
                $lots = DB::all($lotQuery, $params);
                if (count($lots) !== count($loads) || count(array_unique(array_column($lots, 'load_id'))) !== count($loads)) {
                    throw new HttpError('Refresh the lot list and select available lorries and their godown.', 422);
                }
                foreach ($lots as $lot) self::lockRawBalance((int)$lot['item_id'], (int)$lot['godown_id']);
                $lots = DB::all($lotQuery, $params);
                if (count($lots) !== count($loads)) throw new HttpError('A lorry lot changed. Refresh the list and try again.', 409);
                foreach ($lots as $lot) {
                    $kg = $loads[$lot['load_id']];
                    if ($kg > (float)$lot['kg_left']) {
                        throw new HttpError(sprintf('Only %s kg remains for lorry %s. Reduce the weight and try again.', $lot['kg_left'], $lot['vehicle_no']), 422);
                    }
                    $min = $lot['outturn_min'];
                    $max = $lot['outturn_max'];
                    $hasReport = $min !== null && $max !== null && $min > 0 && $max >= $min && $max <= 100;
                    $pct = $hasReport ? ((float)$min + (float)$max) / 2 : $standard;
                    $basis[] = ($hasReport ? sprintf('Material Report %g–%g %%', $min, $max) : sprintf('Standard %g %%', $standard)) . " ({$lot['vehicle_no']})";
                    $sources[] = ['item' => (int)$lot['item_id'], 'godown' => (int)$lot['godown_id'], 'kg' => $kg,
                        'bags' => round((float)$lot['bags_left'] * $kg / (float)$lot['kg_left'], 3),
                        'rate' => (float)$lot['cost_per_kg'],
                        'value' => $kg === (float)$lot['kg_left'] ? (float)$lot['value_left'] : round($kg * (float)$lot['cost_per_kg'], 2),
                        'load' => (int)$lot['load_id'], 'min' => $hasReport ? $min : null, 'max' => $hasReport ? $max : null, 'pct' => $pct];
                }
            } else {
                $item = V::int($in, 'input_item_id');
                $kg = self::weight($in, 'input_kg', 0.001);
                $godown = V::int($in, 'godown_id', false) ?? (int)DB::value("SELECT id FROM godowns WHERE name = 'Raw store'");
                self::lockRawBalance($item, $godown);
                $opening = self::unassignedRaw($item, $godown)[0] ?? null;
                if (!$opening || $kg > (float)$opening['kg']) {
                    throw new HttpError('There is not enough opening stock in this godown. Select lorry lots or reduce the weight.', 422);
                }
                $rate = (float)$opening['value'] / (float)$opening['kg'];
                $override = V::num($in, 'expected_dal_pct', false, 0);
                if ($override !== null && (!is_finite($override) || $override > 100)) throw new HttpError('Enter an expected yield from 0 to 100 percent.', 422);
                $pct = $override ?? $standard;
                $basis[] = sprintf('%s %g %% (opening stock)', $override === null ? 'Standard' : 'Entered yield', $pct);
                $sources[] = ['item' => $item, 'godown' => $godown, 'kg' => $kg,
                    'bags' => round((float)$opening['bags'] * $kg / (float)$opening['kg'], 3), 'rate' => $rate,
                    'value' => round($kg * $rate, 2), 'load' => null, 'pct' => $pct];
            }

            $moves = [];
            $issued = [];
            $input = 0.0;
            $weighted = 0.0;
            foreach ($sources as $s) {
                $key = $s['item'] . '/' . $s['godown'];
                $issued[$key] ??= ['kg' => 0, 'bags' => 0];
                $issued[$key]['kg'] += $s['kg'];
                $issued[$key]['bags'] += $s['bags'];
                $balance = self::available($s['item'], $s['godown'], 'raw');
                if (round($issued[$key]['kg'], 3) > (float)$balance['kg'] || round($issued[$key]['bags'], 3) > (float)$balance['bags']) {
                    throw new HttpError('The selected weights exceed raw stock in the godown. Reduce the weight and try again.', 422);
                }
                $input += $s['kg'];
                $weighted += $s['kg'] * $s['pct'];
                $moves[] = [$s['item'], $s['godown'], 'raw', -1, $s['bags'], $s['kg'], $s['rate'], $s['value'], $s['load']];
                $moves[] = [$s['item'], $s['godown'], 'wip', 1, $s['bags'], $s['kg'], $s['rate'], $s['value']];
            }
            $now = time();
            $alertHours = (int)max(1, round(Rules::num('milling_alert_hours', 48)));
            $planId = V::int($in, 'plan_id', false);
            $primaryLoadId = V::int($in, 'load_id', false) ?? ($sources[0]['load'] ?? null);
            $startedAt = (string)DB::value('SELECT clock_timestamp()');
            $startedEpoch = strtotime($startedAt) ?: $now;
            $vid = Books::post(['type' => 'Processing', 'date' => date('Y-m-d', $now), 'narration' => 'Milling issue', 'created_by' => Auth::id()], [], $moves, $via);
            $id = DB::insert('milling_batches', ['batch_no' => 'MB-' . date('ymd', $now) . '-' . strtoupper(bin2hex(random_bytes(4))),
                'input_item_id' => $sources[0]['item'], 'input_godown_id' => $sources[0]['godown'], 'input_kg' => round($input, 3),
                'load_id' => $primaryLoadId,
                'load_ids' => DB::arr(array_keys($loads)), 'started_at' => $startedAt,
                'alert_hours' => $alertHours, 'expected_end' => date('c', $startedEpoch + $alertHours * 3600),
                'expected_dal_pct' => round($weighted / $input, 2), 'expected_basis' => implode('; ', $basis),
                'issue_voucher_id' => $vid, 'created_by' => Auth::id()]);
            foreach ($sources as $s) {
                if ($s['load'] === null) continue;
                DB::insert('milling_batch_lots', ['batch_id' => $id, 'load_id' => $s['load'], 'kg' => $s['kg'],
                    'outturn_min' => $s['min'], 'outturn_max' => $s['max'], 'expected_pct' => $s['pct']], false);
            }
            $linkLoadIds = array_values(array_unique(array_filter([$planId, $primaryLoadId, ...array_keys($loads)])));
            if ($linkLoadIds) {
                DB::exec(
                    'UPDATE purchase_load_plans SET milling_batch_id = ?, completed_at = COALESCE(completed_at, clock_timestamp()), updated_at = now(), updated_by = ?
                     WHERE load_id = ANY(?::bigint[]) AND (milling_batch_id IS NULL OR milling_batch_id = ?)',
                    [$id, Auth::id(), DB::arr($linkLoadIds), $id]
                );
            }
            $batch = DB::one('SELECT * FROM milling_batches WHERE id = ?', [$id]);
            Audit::log('start', 'milling_batch', $id, null, $batch, $via);
            return $batch;
        });
    }

    private static function lockMilling(): void
    {
        DB::value('SELECT pg_advisory_xact_lock(15, 1)');
    }

    private static function lockRawBalance(int $item, int $godown): void
    {
        DB::one("SELECT item_id FROM stock_balances WHERE item_id = ? AND godown_id = ? AND state = 'raw' FOR UPDATE", [$item, $godown]);
    }

    private static function weight(array $in, string $key, float $min): float
    {
        $kg = V::num($in, $key, true, $min);
        if (!is_finite($kg) || $kg > 99999999999.999 || abs($kg - round($kg, 3)) > 0.0000001) {
            throw new HttpError('Enter a quantity with up to three decimal places.', 422);
        }
        return round($kg, 3);
    }

    private static function unassignedRaw(?int $item = null, ?int $godown = null): array
    {
        return DB::all("SELECT b.item_id, i.name AS item, b.godown_id, g.name AS godown,
                               GREATEST(b.bags - COALESCE(l.bags, 0), 0) AS bags,
                               b.kg - COALESCE(l.kg, 0) AS kg, b.value - COALESCE(l.value, 0) AS value
                          FROM stock_balances b JOIN stock_items i ON i.id = b.item_id JOIN godowns g ON g.id = b.godown_id
                          LEFT JOIN (SELECT item_id, godown_id, SUM(bags_left) AS bags, SUM(kg_left) AS kg, SUM(value_left) AS value
                                       FROM raw_lots GROUP BY item_id, godown_id) l USING (item_id, godown_id)
                         WHERE b.state = 'raw' AND b.kg > COALESCE(l.kg, 0)
                           AND (?::bigint IS NULL OR b.item_id = ?) AND (?::int IS NULL OR b.godown_id = ?)
                         ORDER BY i.name, g.name", [$item, $item, $godown, $godown]);
    }

    public static function millingSources(): array
    {
        $lots = DB::all('SELECT l.load_id, l.item_id, i.name AS item, l.godown_id, g.name AS godown, l.vehicle_no, l.party,
                               l.received_date, l.bill_no, l.kg_left, l.outturn_min, l.outturn_max, l.cost_per_kg
                          FROM raw_lots l JOIN stock_items i ON i.id = l.item_id JOIN godowns g ON g.id = l.godown_id
                         WHERE l.kg_left > 0 ORDER BY l.received_date, l.load_id');
        $opening = self::unassignedRaw();
        if (!Auth::seesMoney()) {
            foreach ($lots as &$lot) unset($lot['cost_per_kg']);
            foreach ($opening as &$row) unset($row['value']);
        }
        return ['lots' => $lots, 'opening' => $opening];
    }

    private const YIELD_ORDER = ['dal', 'split', 'kurunai', 'dust', 'husk', 'loss'];
    private const YIELD_TAMIL = [
        'dal' => 'பருப்பு',
        'split' => 'உடைசல் / அரைப் பருப்பு',
        'kurunai' => 'குருணை',
        'dust' => 'பொடி / தவிடு',
        'husk' => 'உமி',
        'loss' => 'சேதாரம்',
    ];

    /** Pre-filled interactive milling yield breakdown based on batch input_kg, lot expectation, and yield_standards. */
    public static function yieldProposal(int $batchId): array
    {
        $b = DB::one('SELECT b.*, i.name AS item, g.name AS godown,
            EXTRACT(EPOCH FROM (clock_timestamp() - b.started_at)) / 3600.0 AS elapsed_hours
            FROM milling_batches b JOIN stock_items i ON i.id = b.input_item_id JOIN godowns g ON g.id = b.input_godown_id
            WHERE b.id = ?', [$batchId]) ?? throw new HttpError('Batch not found.', 404);
        $fgGodownId = (int)(DB::value("SELECT id FROM godowns WHERE name = 'FG store'") ?? $b['input_godown_id']);
        $stds = DB::all('SELECT y.*, i.name AS item_name, i.pack_kg FROM yield_standards y LEFT JOIN stock_items i ON i.id = y.item_id');
        $byKind = array_column($stds, null, 'output_kind');

        // Resolve fallback stock_items if yield_standards.item_id is not linked yet in a dev DB.
        $fallbackItems = [];
        foreach (DB::all("SELECT id, name, kind, commodity, pack_kg FROM stock_items WHERE is_active AND kind IN ('finished','byproduct') ORDER BY id") as $si) {
            $fallbackItems[] = $si;
        }
        $resolveItem = static function (string $kind, array $stdRow) use ($fallbackItems): ?array {
            if (!empty($stdRow['item_id'])) {
                return ['id' => (int)$stdRow['item_id'], 'name' => $stdRow['item_name'], 'pack_kg' => $stdRow['pack_kg']];
            }
            if ($kind === 'loss') return null;
            $needles = match ($kind) {
                'dal' => ['orid', 'urad', 'dal', 'ghota'],
                'split' => ['split'],
                'kurunai' => ['kurunai'],
                'dust' => ['dust'],
                'husk' => ['husk'],
                default => [$kind],
            };
            foreach ($fallbackItems as $si) {
                $nameLower = mb_strtolower($si['name']);
                foreach ($needles as $needle) {
                    if (str_contains($nameLower, $needle)) {
                        return ['id' => (int)$si['id'], 'name' => $si['name'], 'pack_kg' => $si['pack_kg']];
                    }
                }
            }
            return null;
        };

        $input = round((float)$b['input_kg'], 3);
        $stdDalPct = (float)($byKind['dal']['pct'] ?? 76);
        $dalPct = $b['expected_dal_pct'] !== null ? (float)$b['expected_dal_pct'] : $stdDalPct;
        $otherKinds = array_values(array_filter(self::YIELD_ORDER, fn($k) => $k !== 'dal' && isset($byKind[$k])));
        $stdOtherSum = array_sum(array_map(fn($k) => (float)$byKind[$k]['pct'], $otherKinds));
        $targetOtherPct = max(0.0, 100.0 - $dalPct);

        $pcts = [];
        foreach (self::YIELD_ORDER as $k) {
            if (!isset($byKind[$k])) continue;
            if ($k === 'dal') {
                $pcts[$k] = round($dalPct, 2);
            } elseif ($stdOtherSum > 0) {
                $pcts[$k] = round(((float)$byKind[$k]['pct'] / $stdOtherSum) * $targetOtherPct, 2);
            } else {
                $pcts[$k] = 0.0;
            }
        }

        $defaults = [];
        $runningSum = 0.0;
        $kindsPresent = array_keys($pcts);
        $lastKind = end($kindsPresent) ?: 'loss';
        foreach ($kindsPresent as $k) {
            if ($k === $lastKind) {
                $defaults[$k] = max(0.0, round($input - $runningSum, 3));
            } else {
                $kg = round($input * ($pcts[$k] / 100), 3);
                $defaults[$k] = $kg;
                $runningSum = round($runningSum + $kg, 3);
            }
        }

        $rows = [];
        foreach ($kindsPresent as $k) {
            $stdRow = $byKind[$k];
            $item = $resolveItem($k, $stdRow);
            $packKg = $item && $item['pack_kg'] !== null ? (float)$item['pack_kg'] : 0.0;
            $kg = $defaults[$k];
            $rows[] = [
                'output_kind' => $k,
                'label' => $stdRow['label'],
                'tamil_hint' => self::YIELD_TAMIL[$k] ?? null,
                'stock_item_id' => $item ? $item['id'] : null,
                'stock_item_name' => $item ? $item['name'] : null,
                'bag_kg' => $packKg > 0 ? round($packKg, 3) : null,
                'standard_pct' => $pcts[$k],
                'suggested_kg' => $kg,
                'suggested_bags' => $packKg > 0 ? (int)floor($kg / $packKg) : null,
                'loose_kg' => $packKg > 0 ? round($kg - floor($kg / $packKg) * $packKg, 3) : null,
                'tolerance_pct' => round((float)$stdRow['tolerance_pct'], 2),
                'tolerance_kg' => round($input * (float)$stdRow['tolerance_pct'] / 100, 3),
                'editable' => true,
            ];
        }

        $alertHours = (int)($b['alert_hours'] ?? Rules::num('milling_alert_hours', 48));
        $elapsedHours = round(max(0.0, (float)$b['elapsed_hours']), 1);
        $dueEpoch = $b['expected_end'] ? strtotime((string)$b['expected_end']) : (strtotime((string)$b['started_at']) + $alertHours * 3600);
        $isReady = $b['status'] === 'running' && ($elapsedHours >= $alertHours || ($dueEpoch !== false && $dueEpoch <= time()));
        return [
            'batch' => $b,
            'batch_id' => (int)$b['id'],
            'batch_no' => $b['batch_no'],
            'status' => $b['status'],
            'input_item' => $b['item'],
            'godown' => $b['godown'],
            'fg_godown_id' => $fgGodownId,
            'fg_godown_name' => 'FG store',
            'input_kg' => $input,
            'expected_dal_pct' => round($dalPct, 2),
            'expected_basis' => $b['expected_basis'],
            'alert_hours' => $alertHours,
            'elapsed_hours' => $elapsedHours,
            'is_ready' => $isReady,
            'started_at' => $b['started_at'],
            'expected_end' => $b['expected_end'],
            'ready_alerted_at' => $b['ready_alerted_at'] ?? null,
            'ready_snoozed_until' => $b['ready_snoozed_until'] ?? null,
            'rows' => $rows,
            'defaults' => $defaults,
            'total_suggested_kg' => round(array_sum($defaults), 3),
            'unaccounted_kg' => round($input - array_sum($defaults), 3),
        ];
    }

    /** Snooze a ready-to-finish milling batch alert for N hours (1..72). */
    public static function snoozeMillingReady(int $batchId, int $hours = 6, array $user = [], string $via = 'screen'): array
    {
        if (!Auth::is('manager', 'mill')) {
            throw new HttpError('Only mill supervisors or managers can snooze milling alerts.', 403);
        }
        $hours = max(1, min(72, $hours));
        return DB::tx(function () use ($batchId, $hours, $via) {
            self::lockMilling();
            $before = DB::one('SELECT * FROM milling_batches WHERE id = ? FOR UPDATE', [$batchId]) ?? throw new HttpError('Batch not found.', 404);
            if ($before['status'] !== 'running') {
                throw new HttpError('Only running batches can be snoozed.', 409);
            }
            $after = DB::one(
                'UPDATE milling_batches SET ready_alerted_at = NULL, ready_snoozed_until = clock_timestamp() + make_interval(hours => ?::int) WHERE id = ? RETURNING *',
                [$hours, $batchId]
            );
            Audit::log('snooze', 'milling_batch', $batchId, $before, $after, $via);
            return [
                'batch' => $after,
                'ready_snoozed_until' => $after['ready_snoozed_until'],
                'hours' => $hours,
                'noted_message' => "Snoozed batch {$after['batch_no']} reminder for {$hours} " . ($hours === 1 ? 'hour' : 'hours') . '.',
            ];
        });
    }

    /** Close a batch and carry the raw and production costs into the outputs by weight. */
    public static function finishMilling(int $batchId, array $outputs, string $via = 'screen', array $options = []): array
    {
        return DB::tx(function () use ($batchId, $outputs, $via, $options) {
            self::lockMilling();
            $b = DB::one('SELECT * FROM milling_batches WHERE id = ? FOR UPDATE', [$batchId]) ?? throw new HttpError('Batch not found.', 404);
            if ($b['status'] !== 'running') throw new HttpError('This batch is already closed. Open a running batch.', 409);
            $issue = DB::one('SELECT status FROM vouchers WHERE id = ? FOR UPDATE', [$b['issue_voucher_id']]);
            if (($issue['status'] ?? null) !== 'active') throw new HttpError('The milling issue voucher was cancelled. Start a new batch.', 409);

            if (!$outputs) throw new HttpError('Enter weighed milling outputs before closing this batch.', 422);
            if (!array_key_exists('loss', $outputs) || $outputs['loss'] === '' || $outputs['loss'] === null) {
                throw new HttpError('Enter the weighed process loss (enter 0 if none) to reconcile the batch.', 422);
            }
            $std = array_column(DB::all('SELECT y.*, i.pack_kg FROM yield_standards y LEFT JOIN stock_items i ON i.id = y.item_id'), null, 'output_kind');
            $weights = [];
            $saleable = 0.0;
            foreach ($outputs as $kind => $weight) {
                if (!isset($std[$kind])) throw new HttpError('Select a listed milling output.', 422);
                if ($weight === '' || $weight === null || !is_numeric($weight)) {
                    throw new HttpError('Enter numeric weights (0 if none) for all provided output fields.', 422);
                }
                $kg = self::weight(['kg' => $weight], 'kg', 0);
                $weights[$kind] = $kg;
                if ($kind === 'loss' || $kg <= 0) continue;
                if (!$std[$kind]['item_id']) throw new HttpError('Ask the owner to link a stock item for ' . $std[$kind]['label'] . ' before closing the batch.', 422);
                $saleable += $kg;
            }
            $total = round(array_sum($weights), 3);
            $input = (float)$b['input_kg'];
            if ($total > $input * 1.001) throw new HttpError(sprintf('Outputs (%s kg) exceed the input (%s kg). Check the weights.', number_format($total, 3), number_format($input, 3)), 422);
            $unaccounted = round($input - $total, 3);
            $maxUnaccounted = max(1.0, round($input * 0.005, 3));
            $totalLossApproved = !empty($options['total_loss_approved']);
            $lossReason = V::str($options, 'loss_reason', false, 500);
            if ($saleable <= 0) {
                if ($totalLossApproved && !Auth::is('owner')) {
                    throw new HttpError('Only the owner can approve a total-loss milling batch.', 403);
                }
                if (!$totalLossApproved || $lossReason === null || !Auth::is('owner')) {
                    throw new HttpError('Measured saleable output must be greater than zero, or obtain owner total-loss approval with a reason.', 422);
                }
            }
            $needsVarianceOverride = $unaccounted > $maxUnaccounted;
            if ($needsVarianceOverride) {
                if ($totalLossApproved && !Auth::is('owner')) {
                    throw new HttpError('Only the owner can approve a milling batch with unaccounted weight variance.', 403);
                }
                if (!($totalLossApproved && $lossReason !== null && Auth::is('owner'))) {
                    throw new HttpError(sprintf('Outputs and process loss (%s kg) leave %s kg unaccounted against %s kg input. Reconcile weights or obtain owner approval.',
                        number_format($total, 3), number_format($unaccounted, 3), number_format($input, 3)), 422);
                }
            }

            $endedAt = (string)DB::value('SELECT clock_timestamp()');
            $day = substr($endedAt, 0, 10);
            $expense = self::allocateExpenses($b, $day);
            $issued = DB::all("SELECT item_id, godown_id, SUM(bags) AS bags, SUM(kg) AS kg, SUM(value) AS value
                                 FROM stock_moves WHERE voucher_id = ? AND state = 'wip' AND direction = 1
                                GROUP BY item_id, godown_id ORDER BY item_id, godown_id", [$b['issue_voucher_id']]);
            if (!$issued) throw new HttpError('The milling issue has no stock to finish. Check the issue voucher.', 409);
            $moves = [];
            if ($expense != 0.0) {
                $moves[] = [(int)$issued[0]['item_id'], (int)$issued[0]['godown_id'], 'wip', 1, 0, 0, null, $expense];
            }
            $cost = $expense;
            foreach ($issued as $i => $m) {
                $cost += (float)$m['value'];
                $moves[] = [(int)$m['item_id'], (int)$m['godown_id'], 'wip', -1, $m['bags'], $m['kg'], null, (float)$m['value'] + ($i === 0 ? $expense : 0)];
            }
            $godown = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
            $dalCost = null;
            $distributed = 0.0;
            $distributedKg = 0.0;
            foreach ($weights as $kind => $kg) {
                $item = $std[$kind];
                DB::exec('INSERT INTO milling_outputs (batch_id, output_kind, item_id, kg) VALUES (?,?,?,?)', [$batchId, $kind, $item['item_id'], $kg]);
                if ($kind === 'loss' || $kg <= 0) continue;
                $distributedKg += $kg;
                $share = round($cost * $distributedKg / $saleable, 2);
                $value = round($share - $distributed, 2);
                $distributed = $share;
                $pack = (float)$item['pack_kg'];
                $moves[] = [(int)$item['item_id'], $godown, 'finished', 1, $pack > 0 ? round($kg / $pack, 3) : 0, $kg, null, $value];
                if ($kind === 'dal') $dalCost = round($value / $kg, 4);
            }
            $vid = Books::post(['type' => 'Processing', 'date' => $day, 'narration' => 'Milling output ' . $b['batch_no'], 'created_by' => Auth::id()], [], $moves, $via);
            $batchUpdate = ['status' => 'done', 'ended_at' => $endedAt, 'output_voucher_id' => $vid,
                'expense_value' => $expense, 'cost_per_kg_dal' => $dalCost];
            $overrideUsed = ($saleable <= 0 || $needsVarianceOverride) && $totalLossApproved;
            if ($overrideUsed) {
                $batchUpdate += ['total_loss_approved' => true, 'loss_reason' => $lossReason, 'loss_approved_by' => Auth::id()];
            }
            DB::update('milling_batches', $batchId, $batchUpdate);
            $dal = $weights['dal'] ?? 0;
            $dalPct = round($dal / $input * 100, 2);
            $expected = (float)($b['expected_dal_pct'] ?? $std['dal']['pct']);
            $variance = round($dalPct - $expected, 2);
            if ($overrideUsed) {
                DB::insert('exceptions', ['kind' => 'yield', 'status' => 'yes', 'decided_by' => Auth::id(), 'decided_at' => date('c'),
                    'decision_note' => $lossReason,
                    'detail' => ['batch_id' => $batchId, 'dal_pct' => $dalPct, 'expected' => $expected, 'variance' => $variance,
                        'total_loss_approved' => $saleable <= 0, 'variance_override_approved' => $needsVarianceOverride,
                        'unaccounted_kg' => $unaccounted]]);
            } elseif (abs($variance) > (float)$std['dal']['tolerance_pct']) {
                DB::insert('exceptions', ['kind' => 'yield', 'detail' => ['batch_id' => $batchId, 'dal_pct' => $dalPct, 'expected' => $expected, 'variance' => $variance]]);
            }
            $batch = DB::one('SELECT * FROM milling_batches WHERE id = ?', [$batchId]);
            Audit::log('finish', 'milling_batch', $batchId, null, [
                'outputs' => $weights, 'expense_value' => $expense, 'cost_per_kg_dal' => $dalCost,
                'unaccounted_kg' => $unaccounted, 'loss_override' => $overrideUsed, 'loss_reason' => $overrideUsed ? $lossReason : null,
            ], $via, $overrideUsed ? $lossReason : null);
            return ['batch' => $batch, 'dal_pct' => $dalPct, 'expected' => $expected, 'variance' => $variance,
                'hidden_kg' => round($dal - $input * $expected / 100, 1), 'unaccounted_kg' => round($input - $total, 1)];
        });
    }

    /** Atomically reverse a running or completed milling batch, its stock vouchers, expense allocations, lots, and yield exceptions. */
    public static function cancelMillingBatch(int $batchId, string $reason, string $via = 'screen'): array
    {
        if (!Auth::seesMoney()) {
            throw new HttpError('Ask the owner or accounts team to cancel this milling batch.', 403);
        }
        $reason = V::str(['reason' => $reason], 'reason', true, 500);
        return DB::tx(function () use ($batchId, $reason, $via) {
            self::lockMilling();
            $b = DB::one('SELECT * FROM milling_batches WHERE id = ? FOR UPDATE', [$batchId]) ?? throw new HttpError('Batch not found.', 404);
            if ($b['status'] === 'cancelled') {
                throw new HttpError('This milling batch is already cancelled.', 409);
            }
            $outputId = $b['output_voucher_id'] ? (int)$b['output_voucher_id'] : null;
            $issueId = $b['issue_voucher_id'] ? (int)$b['issue_voucher_id'] : null;
            $outputActive = $outputId && DB::value('SELECT status FROM vouchers WHERE id = ? FOR UPDATE', [$outputId]) === 'active';
            $issueActive = $issueId && DB::value('SELECT status FROM vouchers WHERE id = ? FOR UPDATE', [$issueId]) === 'active';

            if ($outputActive) {
                $produced = DB::all(
                    'SELECT item_id, godown_id, state, SUM(bags) AS bags, SUM(kg) AS kg
                     FROM stock_moves WHERE voucher_id = ? AND direction = 1
                     GROUP BY item_id, godown_id, state ORDER BY item_id, godown_id, state',
                    [$outputId]
                );
                foreach ($produced as $m) {
                    $bal = DB::one(
                        'SELECT bags, kg FROM stock_balances WHERE item_id = ? AND godown_id = ? AND state = ? FOR UPDATE',
                        [$m['item_id'], $m['godown_id'], $m['state']]
                    );
                    if (!$bal || (float)$bal['kg'] + 0.0001 < (float)$m['kg'] || (float)$bal['bags'] + 0.0001 < (float)$m['bags']) {
                        throw new HttpError('Cannot cancel this milling batch because its output stock has already been sold, dispatched, or moved.', 409);
                    }
                }
                Books::cancel($outputId, $reason, true);
            }
            if ($issueActive) {
                $wip = DB::all(
                    "SELECT item_id, godown_id, state, SUM(bags) AS bags, SUM(kg) AS kg
                     FROM stock_moves WHERE voucher_id = ? AND direction = 1 AND state = 'wip'
                     GROUP BY item_id, godown_id, state ORDER BY item_id, godown_id, state",
                    [$issueId]
                );
                foreach ($wip as $m) {
                    $bal = DB::one(
                        'SELECT bags, kg FROM stock_balances WHERE item_id = ? AND godown_id = ? AND state = ? FOR UPDATE',
                        [$m['item_id'], $m['godown_id'], $m['state']]
                    );
                    if (!$bal || (float)$bal['kg'] + 0.0001 < (float)$m['kg'] || (float)$bal['bags'] + 0.0001 < (float)$m['bags']) {
                        throw new HttpError('Cannot cancel this milling batch because its work-in-progress stock changed.', 409);
                    }
                }
                Books::cancel($issueId, $reason, true);
            }

            DB::exec('DELETE FROM milling_expense_allocations WHERE batch_id = ?', [$batchId]);
            DB::exec('DELETE FROM milling_batch_lots WHERE batch_id = ?', [$batchId]);
            DB::exec('DELETE FROM milling_outputs WHERE batch_id = ?', [$batchId]);
            DB::exec('UPDATE purchase_load_plans SET milling_batch_id = NULL, completed_at = NULL, updated_at = now() WHERE milling_batch_id = ?', [$batchId]);

            foreach (DB::all("SELECT * FROM exceptions WHERE kind = 'yield' AND detail->>'batch_id' = ? AND status <> 'cleared' FOR UPDATE", [(string)$batchId]) as $ex) {
                DB::update('exceptions', (int)$ex['id'], [
                    'status' => 'cleared', 'decided_at' => date('c'), 'decision_note' => "Batch cancelled: $reason",
                ]);
                Claims::event((int)$ex['id'], 'clear', "Batch cancelled: $reason", $ex, ['status' => 'cleared']);
            }

            DB::update('milling_batches', $batchId, [
                'status' => 'cancelled', 'ended_at' => null, 'expense_value' => null, 'cost_per_kg_dal' => null,
            ]);
            $after = DB::one('SELECT * FROM milling_batches WHERE id = ?', [$batchId]);
            Audit::log('cancel', 'milling_batch', $batchId, $b, ['status' => 'cancelled'], $via, $reason);
            return $after;
        });
    }

    /** Deduct frozen shares before splitting a dated expense among the remaining eligible batches. */
    private static function allocateExpenses(array $batch, string $day): float
    {
        $expenses = DB::all("WITH boundary AS (
                SELECT MAX(ended_at) FILTER (WHERE status = 'done') AS last_finish,
                       MAX(ended_at) FILTER (WHERE status = 'done' AND expense_value IS NULL) AS legacy_finish
                  FROM milling_batches
            ), running AS (
                SELECT b.id, b.input_kg, b.started_at FROM milling_batches b
                  JOIN vouchers issue ON issue.id = b.issue_voucher_id AND issue.status = 'active'
                 WHERE b.status = 'running'
            )
            SELECT e.id, e.amount - COALESCE(a.amount, 0) AS remaining, shares.kg,
                   COALESCE(shares.has_batch, false) AS has_batch
              FROM voucher_entries e JOIN vouchers v ON v.id = e.voucher_id AND v.status = 'active'
              JOIN ledgers l ON l.id = e.ledger_id JOIN ledger_groups g ON g.id = l.group_id
              CROSS JOIN boundary p
              LEFT JOIN LATERAL (
                   SELECT SUM(a.amount) AS amount, MIN(b.ended_at) AS first_finish
                     FROM milling_expense_allocations a JOIN milling_batches b ON b.id = a.batch_id
                    WHERE a.voucher_entry_id = e.id
              ) a ON true
              CROSS JOIN LATERAL (
                   WITH eligible AS (SELECT * FROM running WHERE a.first_finish IS NULL OR started_at <= a.first_finish)
                   SELECT SUM(b.input_kg) AS kg, bool_or(b.id = ?) AS has_batch FROM eligible b
                    WHERE b.started_at::date <= v.voucher_date
                       OR (NOT EXISTS (SELECT 1 FROM eligible active WHERE active.started_at::date <= v.voucher_date)
                           AND b.started_at = (SELECT MIN(started_at) FROM eligible))
              ) shares
             WHERE g.name = 'Direct Expenses' AND v.voucher_date <= ?::date
               AND (v.voucher_date >= LEAST(?::date, p.last_finish::date) OR v.created_at > p.last_finish)
               AND (p.legacy_finish IS NULL OR v.voucher_date > p.legacy_finish::date OR v.created_at > p.legacy_finish)
               AND e.amount <> COALESCE(a.amount, 0)
               AND l.name <> 'Lorry Freight Inward'
               AND NOT EXISTS (SELECT 1 FROM freight_bookings f WHERE f.voucher_id = v.id)
             ORDER BY e.id", [$batch['id'], $day, $batch['started_at']]);
        $total = 0.0;
        foreach ($expenses as $expense) {
            if (!$expense['has_batch']) continue;
            $share = round((float)$expense['remaining'] * (float)$batch['input_kg'] / (float)$expense['kg'], 2);
            if ($share == 0.0) continue;
            DB::insert('milling_expense_allocations', ['batch_id' => $batch['id'], 'voucher_entry_id' => $expense['id'], 'amount' => $share], false);
            $total += $share;
        }
        return round($total, 2);
    }

    /** Repack in the FG store and retain the unbagged balance as loose stock. */
    public static function repack(int $fromItem, float $fromBags, int $toItem, string $via = 'screen'): array
    {
        if ($fromItem === $toItem || !is_finite($fromBags) || $fromBags <= 0) {
            throw new HttpError('Choose different source and destination bags and enter a positive quantity.', 422);
        }
        try {
            return DB::tx(function () use ($fromItem, $fromBags, $toItem, $via) {
                $from = DB::one('SELECT * FROM stock_items WHERE id = ?', [$fromItem]) ?? throw new HttpError('Choose a source item.', 404);
                $to = DB::one('SELECT * FROM stock_items WHERE id = ?', [$toItem]) ?? throw new HttpError('Choose a destination item.', 404);
                if ((float)$from['pack_kg'] <= 0 || (float)$to['pack_kg'] <= 0) throw new HttpError('Choose two items with bag sizes.', 422);
                // H24: Restrict repacking to pack variants of the same product kind, commodity, and compatible grade.
                $fromCommodity = strtolower(trim((string)($from['commodity'] ?? '')));
                $toCommodity = strtolower(trim((string)($to['commodity'] ?? '')));
                if ($from['kind'] !== $to['kind'] || $fromCommodity === '' || $fromCommodity !== $toCommodity) {
                    throw new HttpError('Source and destination items must belong to the same commodity and stock family to repack.', 422);
                }
                $fromGrade = strtolower(trim((string)($from['grade'] ?? '')));
                $toGrade = strtolower(trim((string)($to['grade'] ?? '')));
                if ($fromGrade !== $toGrade) {
                    throw new HttpError('Source and destination items must have the same grade to repack.', 422);
                }

                $fromBags = self::weight(['bags' => $fromBags], 'bags', 0.001);
                $kg = round($fromBags * (float)$from['pack_kg'], 3);
                if ($kg <= 0) throw new HttpError('Enter a quantity that weighs at least 0.001 kg.', 422);
                $godown = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
                $balances = DB::all("SELECT item_id, bags, kg, value FROM stock_balances
                                      WHERE item_id IN (?, ?) AND godown_id = ? AND state = 'finished' ORDER BY item_id FOR UPDATE", [$fromItem, $toItem, $godown]);
                $have = array_column($balances, null, 'item_id')[$fromItem] ?? null;
                if (!$have || $kg > (float)$have['kg'] || $fromBags > (float)$have['bags']) {
                    throw new HttpError('Reduce the quantity to the bags and weight available in the FG store.', 422);
                }
                $toBags = intdiv((int)round($kg * 1000), (int)round((float)$to['pack_kg'] * 1000));
                $packedKg = round($toBags * (float)$to['pack_kg'], 3);
                $rest = round($kg - $packedKg, 3);
                $rate = (float)$have['value'] / (float)$have['kg'];
                $value = round($kg * $rate, 2);
                $packedValue = round($packedKg * $rate, 2);
                $moves = [[$fromItem, $godown, 'finished', -1, $fromBags, $kg, $rate, $value]];
                if ($toBags > 0) $moves[] = [$toItem, $godown, 'finished', 1, $toBags, $packedKg, $rate, $packedValue];

                $narration = "Repack {$fromBags} x {$from['name']} into {$toBags} x {$to['name']} ({$packedKg} kg)";
                $loose = null;
                if ($rest > 0) {
                    $loose = self::looseItem($from, $via);
                    $moves[] = [(int)$loose['id'], $godown, 'finished', 1, 0, $rest, $rate, round($value - $packedValue, 2)];
                    $narration .= " + {$rest} kg {$loose['name']}";
                }
                $vid = Books::post(['type' => 'Stock Journal', 'date' => date('Y-m-d'), 'created_by' => Auth::id(), 'narration' => $narration], [], $moves, $via);
                return ['voucher_id' => $vid, 'to_bags' => $toBags, 'packed_kg' => $packedKg,
                    'loose_kg' => $rest, 'loose_item_id' => $loose['id'] ?? null, 'loose_item' => $loose['name'] ?? null];
            });
        } catch (\PDOException $e) {
            throw new HttpError(DB::friendly($e) ?? 'Repacking could not be posted. Check the stock and try again.', 422);
        }
    }

    private static function looseItem(array $source, string $via): array
    {
        $baseName = trim(preg_replace('/^\s*\d+(?:\.\d+)?\s*(?:kilograms?|kilos?|kgs?)\s*[-–]?\s*/iu', '', $source['name']));
        $baseName = $baseName === '' ? $source['name'] : $baseName;
        $name = 'Loose ' . $baseName;
        // Different pack sizes of the same item can create the same loose master concurrently.
        DB::value('SELECT pg_advisory_xact_lock(15, hashtext(lower(?)))', [$name]);
        $match = DB::one('SELECT id, name FROM stock_items
                          WHERE pack_kg IS NULL AND kind = ? AND lower(commodity) = lower(?) AND lower(name) IN (lower(?), lower(?))
                          ORDER BY is_active DESC, CASE WHEN lower(name) = lower(?) THEN 0 ELSE 1 END, id LIMIT 1',
            [$source['kind'], $source['commodity'], $baseName, $name, $name]);
        if ($match) return $match;
        if (DB::value('SELECT id FROM stock_items WHERE name = ?', [$name])) {
            throw new HttpError('The loose item name is already used for a different item. Check the item masters before repacking.', 409);
        }
        $new = array_intersect_key($source, array_flip(['stock_group_id', 'kind', 'commodity', 'grade', 'brand', 'hsn', 'gst_rate']));
        $new['name'] = $name;
        $new['unit_id'] = (int)DB::value("SELECT id FROM units WHERE symbol = 'kgs'");
        $id = DB::insert('stock_items', $new);
        Audit::log('create', 'stock_item', $id, null, $new, $via);
        return ['id' => $id, 'name' => $name];
    }

    public static function itemLedger(int $itemId, ?int $godownId = null, ?string $from = null, ?string $to = null): array
    {
        if (!DB::value('SELECT id FROM stock_items WHERE id = ?', [$itemId])) throw new HttpError('Item not found.', 404);
        if ($from !== null && $to !== null && $from > $to) throw new HttpError('Choose an end date on or after the start date.', 422);
        // The book less all voucher movements gives any opening balance imported directly into stock.
        $rows = DB::all("WITH filters AS (
                SELECT ?::bigint AS item_id, ?::int AS godown_id, ?::date AS from_date, ?::date AS to_date
            ), moves AS (
                SELECT m.id, m.godown_id, m.state, m.direction, m.bags, m.kg, v.id AS voucher_id,
                       v.voucher_date, v.voucher_no, t.name AS type, l.name AS party,
                       SUM(m.direction * m.bags) OVER w AS bags_moved, SUM(m.direction * m.kg) OVER w AS kg_moved
                  FROM stock_moves m JOIN vouchers v ON v.id = m.voucher_id AND v.status = 'active'
                  JOIN voucher_types t ON t.id = v.voucher_type_id LEFT JOIN ledgers l ON l.id = v.party_ledger_id
                  CROSS JOIN filters f WHERE m.item_id = f.item_id AND (f.godown_id IS NULL OR m.godown_id = f.godown_id)
                WINDOW w AS (PARTITION BY m.godown_id ORDER BY v.voucher_date, m.id ROWS UNBOUNDED PRECEDING)
            ), moved AS (
                SELECT moves.godown_id, SUM(direction * bags) AS bags, SUM(direction * kg) AS kg,
                       SUM(direction * bags) FILTER (WHERE voucher_date < f.from_date) AS prior_bags,
                       SUM(direction * kg) FILTER (WHERE voucher_date < f.from_date) AS prior_kg
                  FROM moves CROSS JOIN filters f GROUP BY moves.godown_id
            ), book AS (
                SELECT b.godown_id, SUM(b.bags) AS bags, SUM(b.kg) AS kg
                  FROM stock_balances b CROSS JOIN filters f
                 WHERE b.item_id = f.item_id AND (f.godown_id IS NULL OR b.godown_id = f.godown_id)
                 GROUP BY b.godown_id
            ), opening AS (
                SELECT godown_id, COALESCE(b.bags, 0) - COALESCE(m.bags, 0) AS bags, COALESCE(b.kg, 0) - COALESCE(m.kg, 0) AS kg,
                       COALESCE(m.prior_bags, 0) AS prior_bags, COALESCE(m.prior_kg, 0) AS prior_kg
                  FROM book b FULL JOIN moved m USING (godown_id)
            ), running AS (
                SELECT m.id, m.godown_id, m.state, m.direction, m.bags, m.kg, m.voucher_id, m.voucher_date,
                       m.voucher_no, m.type, m.party, o.bags + m.bags_moved AS running_bags, o.kg + m.kg_moved AS running_kg
                  FROM moves m JOIN opening o USING (godown_id)
            ), ledger AS (
                SELECT r.*, bool_or(running_bags < 0 OR running_kg < 0) OVER (PARTITION BY r.godown_id, r.voucher_date) AS negative_day
                  FROM running r CROSS JOIN filters f
                 WHERE (f.from_date IS NULL OR r.voucher_date >= f.from_date) AND (f.to_date IS NULL OR r.voucher_date <= f.to_date)
                UNION ALL
                SELECT NULL, godown_id, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, bags + prior_bags, kg + prior_kg,
                       bags + prior_bags < 0 OR kg + prior_kg < 0 FROM opening
            )
            SELECT r.*, g.name AS godown FROM ledger r JOIN godowns g ON g.id = r.godown_id
             ORDER BY r.voucher_date NULLS FIRST, r.id, g.name", [$itemId, $godownId, $from, $to]);
        $ledger = ['opening' => [], 'moves' => []];
        $seesMoney = Auth::seesMoney();
        foreach ($rows as $r) {
            if ($r['id'] === null) {
                $ledger['opening'][] = $r;
                continue;
            }
            $r['voucher_link'] = $seesMoney ? '/vouchers/' . $r['voucher_id'] : null;
            $ledger['moves'][] = $r;
        }
        return $ledger;
    }
}
