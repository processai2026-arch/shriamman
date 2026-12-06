<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

/** Stock summary, milling (Processing voucher) with 4-output yield, repacking (Stock Journal). */
final class Stock
{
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
        $item = V::int($in, 'input_item_id');
        $kg = V::num($in, 'input_kg', true, 1);
        $godown = V::int($in, 'godown_id', false) ?? (int)DB::value("SELECT id FROM godowns WHERE name = 'Raw store'");
        $have = self::available($item, $godown, 'raw');
        if ((float)$have['kg'] < $kg) throw new HttpError(sprintf('Only %s kg raw stock in this godown; cannot issue %s kg', number_format((float)$have['kg']), number_format($kg)), 422);
        return DB::tx(function () use ($item, $kg, $godown, $in, $via) {
            $avgRate = (float)DB::value("SELECT CASE WHEN SUM(kg) > 0 THEN SUM(value)/SUM(kg) ELSE 0 END FROM stock_balances WHERE item_id = ? AND state = 'raw'", [$item]);
            $value = round($avgRate * $kg, 2);
            $bags = round($kg / ((float)DB::value('SELECT COALESCE(pack_kg,50) FROM stock_items WHERE id = ?', [$item])), 2);
            $vid = Books::post(['type' => 'Processing', 'date' => date('Y-m-d'), 'narration' => 'Milling issue', 'created_by' => Auth::id()], [],
                [[$item, $godown, 'raw', -1, $bags, $kg, $avgRate, $value], [$item, $godown, 'wip', 1, $bags, $kg, $avgRate, $value]], $via);
            $expected = V::num($in, 'expected_dal_pct', false) ?? (float)DB::value("SELECT pct FROM yield_standards WHERE output_kind = 'dal'");
            $id = DB::insert('milling_batches', ['batch_no' => 'MB-' . date('ymd') . '-' . substr((string)hrtime(true), -4), 'input_item_id' => $item,
                'input_kg' => $kg, 'input_godown_id' => $godown, 'expected_end' => date('c', time() + 60 * 3600), 'expected_dal_pct' => $expected,
                'issue_voucher_id' => $vid, 'created_by' => Auth::id()]);
            return DB::one('SELECT * FROM milling_batches WHERE id = ?', [$id]);
        });
    }

    /** Close a batch with its outputs; WIP leaves, outputs enter at cost shared by weight (by-products carry real cost). */
    public static function finishMilling(int $batchId, array $outputs, string $via = 'screen'): array
    {
        $b = DB::one('SELECT * FROM milling_batches WHERE id = ?', [$batchId]) ?? throw new HttpError('Batch not found', 404);
        if ($b['status'] !== 'running') throw new HttpError('Batch is already ' . $b['status'], 409);
        $std = array_column(DB::all('SELECT * FROM yield_standards'), null, 'output_kind');
        $total = 0.0;
        foreach ($outputs as $k => $kg) {
            if (!isset($std[$k])) throw new HttpError("Unknown output $k", 422);
            if (!is_numeric($kg) || $kg < 0) throw new HttpError("$k must be a weight in kg", 422);
            $total += (float)$kg;
        }
        $in = (float)$b['input_kg'];
        if ($total > $in * 1.001) throw new HttpError(sprintf('Outputs (%s kg) are more than the input (%s kg)', number_format($total), number_format($in)), 422);
        return DB::tx(function () use ($b, $batchId, $outputs, $std, $in, $total, $via) {
            $wipValue = (float)DB::value("SELECT COALESCE(SUM(value),0) FROM stock_moves WHERE voucher_id = ? AND state = 'wip'", [$b['issue_voucher_id']]);
            $godown = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
            $bags = (float)DB::value("SELECT COALESCE(SUM(bags),0) FROM stock_moves WHERE voucher_id = ? AND state = 'wip'", [$b['issue_voucher_id']]);
            $moves = [[(int)$b['input_item_id'], (int)$b['input_godown_id'], 'wip', -1, $bags, $in, null, $wipValue]];
            $saleable = array_sum(array_map(fn($k) => $k === 'loss' ? 0 : (float)$outputs[$k], array_keys($outputs)));
            foreach ($outputs as $k => $kg) {
                DB::exec('INSERT INTO milling_outputs (batch_id, output_kind, item_id, kg) VALUES (?,?,?,?)', [$batchId, $k, $std[$k]['item_id'], $kg]);
                if ($k === 'loss' || (float)$kg <= 0 || !$std[$k]['item_id']) continue;
                $value = $saleable > 0 ? round($wipValue * (float)$kg / $saleable, 2) : 0;
                $pack = (float)(DB::value('SELECT pack_kg FROM stock_items WHERE id = ?', [$std[$k]['item_id']]) ?: 0);
                $moves[] = [(int)$std[$k]['item_id'], $godown, 'finished', 1, $pack > 0 ? round((float)$kg / $pack, 2) : 0, (float)$kg, null, $value];
            }
            $vid = Books::post(['type' => 'Processing', 'date' => date('Y-m-d'), 'narration' => 'Milling output ' . $b['batch_no'], 'created_by' => Auth::id()], [], $moves, $via);
            DB::exec("UPDATE milling_batches SET status = 'done', ended_at = now(), output_voucher_id = ? WHERE id = ?", [$vid, $batchId]);
            $dalPct = $in > 0 ? round(((float)($outputs['dal'] ?? 0)) / $in * 100, 2) : 0;
            $expected = (float)$b['expected_dal_pct'];
            $variance = round($dalPct - $expected, 2);
            if (abs($variance) > (float)$std['dal']['tolerance_pct']) {
                DB::insert('exceptions', ['kind' => 'yield', 'detail' => ['batch_id' => $batchId, 'dal_pct' => $dalPct, 'expected' => $expected, 'variance' => $variance]]);
            }
            Audit::log('finish', 'milling_batch', $batchId, null, ['outputs' => $outputs], $via);
            return ['batch' => DB::one('SELECT * FROM milling_batches WHERE id = ?', [$batchId]), 'dal_pct' => $dalPct, 'expected' => $expected,
                    'variance' => $variance, 'hidden_kg' => round((float)($outputs['dal'] ?? 0) - $in * $expected / 100, 1), 'unaccounted_kg' => round($in - $total, 1)];
        });
    }

    /** Repacking: 100 bags 50 kg Dolphin -> 166 bags 30 kg Dolphin (+ loose remainder). */
    public static function repack(int $fromItem, float $fromBags, int $toItem, string $via = 'screen'): array
    {
        $from = DB::one('SELECT * FROM stock_items WHERE id = ?', [$fromItem]) ?? throw new HttpError('Source item not found', 404);
        $to = DB::one('SELECT * FROM stock_items WHERE id = ?', [$toItem]) ?? throw new HttpError('Target item not found', 404);
        if (!(float)$from['pack_kg'] || !(float)$to['pack_kg']) throw new HttpError('Both items need a bag size', 422);
        $kg = $fromBags * (float)$from['pack_kg'];
        $toBags = floor($kg / (float)$to['pack_kg']);
        $rest = round($kg - $toBags * (float)$to['pack_kg'], 3);
        $godown = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
        $rate = (float)DB::value("SELECT CASE WHEN SUM(kg) > 0 THEN SUM(value)/SUM(kg) ELSE 0 END FROM stock_balances WHERE item_id = ? AND state = 'finished'", [$fromItem]);
        try {
            $vid = DB::tx(fn() => Books::post(['type' => 'Stock Journal', 'date' => date('Y-m-d'), 'created_by' => Auth::id(),
                'narration' => "Repack {$fromBags} x {$from['name']} -> {$toBags} x {$to['name']}" . ($rest > 0 ? " + {$rest} kg loose" : '')], [],
                [[$fromItem, $godown, 'finished', -1, $fromBags, $kg, $rate, round($kg * $rate, 2)],
                 [$toItem, $godown, 'finished', 1, $toBags, $kg, $rate, round($kg * $rate, 2)]], $via));
        } catch (\PDOException $e) {
            throw new HttpError(DB::friendly($e) ?? 'Repacking failed', 422);
        }
        return ['voucher_id' => $vid, 'to_bags' => $toBags, 'loose_kg' => $rest];
    }
}
