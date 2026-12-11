<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\DB;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\HttpError;
use App\Core\V;

final class PurchaseInsights
{
    public static function season(string $month): array
    {
        $month = V::date(['month' => $month . '-01'], 'month');
        return DB::all("WITH target AS (SELECT ?::date AS on_day),
            samples AS (
                SELECT s.item_id, date_trunc('month', v.voucher_date)::date AS period, SUM(s.kg) AS kg
                FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id JOIN sales_lines s ON s.voucher_id = v.id
                CROSS JOIN target x
                WHERE v.status = 'active' AND t.base_type = 'Sales' AND s.kg > 0
                  AND v.voucher_date >= x.on_day - interval '3 years' AND v.voucher_date < x.on_day
                  AND EXTRACT(month FROM v.voucher_date) = EXTRACT(month FROM x.on_day)
                GROUP BY 1, 2
            ), estimates AS (
                SELECT item_id, COUNT(*) AS years, ROUND(AVG(kg), 3) AS demand_kg,
                    jsonb_agg(jsonb_build_object('month', to_char(period, 'YYYY-MM'), 'kg', kg) ORDER BY period) AS samples
                FROM samples GROUP BY item_id
            )
            SELECT i.name AS item, i.id AS item_id, e.years, e.samples, e.demand_kg, COALESCE(b.kg, 0) AS finished_kg,
                CASE WHEN e.years >= 2 THEN GREATEST(e.demand_kg - COALESCE(b.kg, 0), 0) END AS finished_gap_kg,
                CASE WHEN e.years >= 2 AND y.pct > 0 THEN
                    GREATEST(ROUND(GREATEST(e.demand_kg - COALESCE(b.kg, 0), 0) * 100 / y.pct - COALESCE(r.kg, 0), 3), 0)
                    END AS raw_purchase_kg, y.pct AS dal_yield_pct, CASE WHEN y.pct > 0 THEN COALESCE(r.kg, 0) END AS raw_kg
            FROM estimates e JOIN stock_items i ON i.id = e.item_id
            LEFT JOIN LATERAL (
                SELECT SUM(kg) AS kg FROM stock_balances WHERE item_id = i.id AND state = 'finished'
            ) b ON true
            LEFT JOIN yield_standards y ON i.id = y.item_id AND y.output_kind = 'dal'
            LEFT JOIN LATERAL (SELECT SUM(kg) AS kg FROM stock_balances WHERE state = 'raw' AND y.pct > 0) r ON true
            ORDER BY e.demand_kg DESC, i.id", [$month]);
    }

    /** Find historical crossings even when the stock balance today has recovered. */
    public static function negativeStock(string $from, string $to): array
    {
        return DB::all("WITH deltas AS (
                SELECT v.id, v.voucher_no, v.voucher_date, t.base_type, m.item_id, m.godown_id, m.state,
                    SUM(m.direction * m.kg) AS delta_kg, SUM(m.direction * m.bags) AS delta_bags
                FROM stock_moves m JOIN vouchers v ON v.id = m.voucher_id
                JOIN voucher_types t ON t.id = v.voucher_type_id
                WHERE v.status = 'active' AND v.voucher_date <= ?
                GROUP BY v.id, t.base_type, m.item_id, m.godown_id, m.state
            ), trail AS (
                SELECT *, SUM(delta_kg) OVER q AS book_kg, SUM(delta_bags) OVER q AS book_bags
                FROM deltas WINDOW q AS (PARTITION BY item_id, godown_id, state ORDER BY voucher_date, id)
            )
            SELECT t.id AS voucher_id, t.voucher_no, t.voucher_date, t.base_type, t.item_id, t.godown_id,
                i.name AS item, g.name AS godown, t.state, t.book_kg, t.book_bags,
                CASE WHEN correction.status = 'active' THEN correction.id END AS resolved_by_voucher
            FROM trail t JOIN stock_items i ON i.id = t.item_id JOIN godowns g ON g.id = t.godown_id
            LEFT JOIN purchase_stock_resolutions resolved ON resolved.source_voucher_id = t.id AND resolved.item_id = t.item_id
                AND resolved.godown_id = t.godown_id AND resolved.state = t.state
            LEFT JOIN vouchers correction ON correction.id = resolved.correction_voucher_id
            WHERE t.voucher_date >= ? AND ((t.book_kg < 0 AND t.delta_kg < 0) OR (t.book_bags < 0 AND t.delta_bags < 0))
            ORDER BY t.voucher_date DESC, t.id DESC, t.item_id LIMIT 50", [$to, $from]);
    }

    public static function stockTrail(int $voucher, array $in): array
    {
        $item = V::int($in, 'item_id');
        $godown = V::int($in, 'godown_id');
        $state = V::oneOf($in, 'state', ['raw','wip','finished']);
        $source = DB::one("SELECT v.voucher_date, v.status, i.name AS item, g.name AS godown
            FROM vouchers v JOIN stock_moves m ON m.voucher_id = v.id JOIN stock_items i ON i.id = m.item_id
            JOIN godowns g ON g.id = m.godown_id
            WHERE v.id = ? AND m.item_id = ? AND m.godown_id = ? AND m.state = ? AND m.direction = -1 LIMIT 1",
            [$voucher, $item, $godown, $state]) ?? throw new HttpError('Stock movement unavailable. Refresh the report.', 404);
        $trail = DB::all("WITH movements AS (
            SELECT v.id, v.voucher_no, v.voucher_date, t.name AS voucher_type, SUM(m.direction * m.kg) AS change_kg,
                SUM(m.direction * m.bags) AS change_bags
            FROM stock_moves m JOIN vouchers v ON v.id = m.voucher_id AND v.status = 'active'
            JOIN voucher_types t ON t.id = v.voucher_type_id
            WHERE m.item_id = ? AND m.godown_id = ? AND m.state = ? GROUP BY v.id, t.name
        ), numbers AS (
            SELECT *, SUM(change_kg) OVER w AS balance_kg, SUM(change_bags) OVER w AS balance_bags,
                   row_number() OVER w AS line FROM movements WINDOW w AS (ORDER BY voucher_date, id)
        ) SELECT * FROM numbers WHERE line BETWEEN
            (SELECT line - 8 FROM numbers WHERE id = ?) AND (SELECT line + 8 FROM numbers WHERE id = ?) ORDER BY line",
            [$item, $godown, $state, $voucher, $voucher]);
        $count = DB::one("SELECT c.id, c.count_date FROM stock_counts c JOIN stock_count_lines l ON l.count_id = c.id
            WHERE c.godown_id = ? AND l.item_id = ? AND c.status IN ('draft','approved') ORDER BY c.count_date DESC, c.id DESC LIMIT 1",
            [$godown, $item]);
        $resolution = DB::one("SELECT r.correction_voucher_id AS voucher_id, v.voucher_no, v.status, r.resolution_note
            FROM purchase_stock_resolutions r JOIN vouchers v ON v.id = r.correction_voucher_id
            WHERE r.source_voucher_id = ? AND r.item_id = ? AND r.godown_id = ? AND r.state = ?", [$voucher, $item, $godown, $state]);
        $recovery = null;
        foreach ($trail as $line) {
            if ([$line['voucher_date'], (int)$line['id']] <= [$source['voucher_date'], $voucher]) continue;
            if (((float)$line['change_kg'] > 0 || (float)$line['change_bags'] > 0)
                && (float)$line['balance_kg'] >= 0 && (float)$line['balance_bags'] >= 0) {
                $recovery = $line;
                break;
            }
        }
        return $source + ['trail' => $trail, 'count' => $count, 'resolution' => $resolution, 'possible_recovery' => $recovery];
    }

    public static function resolveStock(int $voucher, array $in): array
    {
        if (!Auth::is('owner')) throw new HttpError('Ask the owner to confirm the stock discrepancy resolution.', 403);
        $item = V::int($in, 'item_id');
        $godown = V::int($in, 'godown_id');
        $state = V::oneOf($in, 'state', ['raw','wip','finished']);
        $correction = V::int($in, 'correction_voucher_id');
        $note = V::str($in, 'resolution_note', true, 700);
        if ($correction === $voucher) throw new HttpError('Choose the voucher that corrected the discrepancy.', 422);
        return DB::tx(function () use ($voucher, $in, $item, $godown, $state, $correction, $note) {
            $case = self::stockTrail($voucher, $in);
            if (!array_filter($case['trail'], fn($row) => (int)$row['id'] === $voucher && ((float)$row['balance_kg'] < 0 || (float)$row['balance_bags'] < 0))) {
                throw new HttpError('The historical balance no longer shows a deficit at this voucher.', 409);
            }
            if (!DB::value("SELECT v.id FROM vouchers v
                WHERE v.id = ? AND v.status = 'active' AND v.voucher_date >= ? AND EXISTS (SELECT 1 FROM stock_moves m
                    WHERE m.voucher_id = v.id AND m.item_id = ? AND m.godown_id = ? AND m.state = ? AND m.direction = 1)
                FOR SHARE OF v", [$correction, $case['voucher_date'], $item, $godown, $state])) {
                throw new HttpError('Choose an active inbound voucher for this item, godown and stock state.', 422);
            }
            DB::exec('INSERT INTO purchase_stock_resolutions (source_voucher_id,item_id,godown_id,state,
                correction_voucher_id,resolution_note,reviewed_by) VALUES (?,?,?,?,?,?,?)
                ON CONFLICT (source_voucher_id,item_id,godown_id,state) DO UPDATE SET
                correction_voucher_id = EXCLUDED.correction_voucher_id, resolution_note = EXCLUDED.resolution_note,
                reviewed_by = EXCLUDED.reviewed_by, reviewed_at = now()',
                [$voucher, $item, $godown, $state, $correction, $note, Auth::id()]);
            $next = self::stockTrail($voucher, $in);
            Audit::log('resolve stock discrepancy', 'voucher', $voucher, $case['resolution'], $next['resolution'], 'screen', $note);
            return $next;
        });
    }

    public static function overpayments(string $through): array
    {
        return DB::all("SELECT p.id AS deal_id, p.ref_no, l.name AS supplier, sum(e.amount) AS overpaid
            FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id
            JOIN vouchers v ON v.po_id = p.id AND v.status = 'active' AND v.voucher_date <= ?
            JOIN voucher_types t ON t.id = v.voucher_type_id
            JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = p.party_ledger_id
            WHERE p.status <> 'cancelled'
            GROUP BY p.id, l.name
            HAVING sum(e.amount) > 0 AND bool_or(t.base_type = 'Purchase') AND bool_or(t.base_type = 'Payment')
            ORDER BY sum(e.amount) DESC, p.ref_no", [$through]);
    }

    public static function summary(string $month): array
    {
        $target = new \DateTimeImmutable(V::date(['month' => $month . '-01'], 'month'));
        $from = $target->modify('-1 month')->format('Y-m-01');
        $to = $target->modify('-1 day')->format('Y-m-d');
        $season = self::season($target->format('Y-m'));
        foreach ($season as &$row) $row['samples'] = json_decode((string)$row['samples'], true, flags: JSON_THROW_ON_ERROR);
        unset($row);
        return ['month' => $target->format('Y-m'), 'season' => $season, 'negative_stock' => self::negativeStock($from, $to),
            'overpayments_through' => $to, 'overpayments' => self::overpayments($to)];
    }
}
