<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\DB;
use App\Core\Fmt;
use App\Core\Rules;
use App\Core\V;

final class OwnerReports
{
    public static function ledgerCheck(string $through): array
    {
        return DB::all("WITH balances AS (
              SELECT l.id, l.name, g.name AS ledger_group, p.name AS parent_group,
                     l.opening_balance + COALESCE(SUM(e.amount) FILTER
                        (WHERE v.status = 'active' AND v.voucher_date <= ?::date), 0) AS balance
                FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id LEFT JOIN ledger_groups p ON p.id = g.parent_id
                LEFT JOIN voucher_entries e ON e.ledger_id = l.id LEFT JOIN vouchers v ON v.id = e.voucher_id
               WHERE l.is_active GROUP BY l.id, g.id, p.id
            )
            SELECT id, name, ledger_group, balance FROM balances
             WHERE CASE ledger_group
               WHEN 'Sundry Creditors' THEN balance > 0
               WHEN 'Sundry Debtors' THEN balance < 0
               ELSE balance < 0 AND (ledger_group IN ('Loans (Liability)', 'Loans & Advances (Asset)', 'Duties & Taxes')
                    OR parent_group IN ('Loans (Liability)', 'Loans & Advances (Asset)', 'Duties & Taxes')
                    OR name ~* '(^|[^[:alpha:]])(gst|cgst|sgst|igst|loan)([^[:alpha:]]|$)')
             END
             ORDER BY abs(balance) DESC, name", [$through]);
    }

    /** Unpaid customer bills, oldest due first, with one draft per ledger. */
    public static function customerFollowUps(string $day): array
    {
        $today = new \DateTimeImmutable($day);
        $defaultDays = max(0, (int)Rules::num('customer_credit_days', 30));
        $customers = [];
        foreach (Reports::billBalances('Sundry Debtors', $day) as $bill) {
            $due = Reports::billDueDate($bill, $defaultDays);
            $amount = (float)$bill['pending'];
            if ($due === null || $due >= $day || $amount <= 0) continue;
            $days = (int)(new \DateTimeImmutable($due))->diff($today)->format('%a');
            $id = (int)$bill['ledger_id'];
            $customers[$id] ??= ['ledger_id' => $id, 'party' => $bill['party'], 'amount' => 0, 'bills' => []];
            $customers[$id]['bills'][] = ['bill' => $bill['bill'], 'due_date' => $due, 'days_overdue' => $days, 'amount' => $amount];
            $customers[$id]['amount'] += $amount;
        }
        $company = (string)DB::value('SELECT name FROM company WHERE id = 1');
        foreach ($customers as &$customer) {
            usort($customer['bills'], fn($a, $b) => [$a['due_date'], $a['bill']] <=> [$b['due_date'], $b['bill']]);
            $customer['days_overdue'] = $customer['bills'][0]['days_overdue'];
            $customer['amount'] = round($customer['amount'], 2);
            $bills = array_map(fn($bill) => $bill['bill'] . ' (' . Fmt::inr($bill['amount'], 2) . ', '
                . $bill['days_overdue'] . ' days overdue)', $customer['bills']);
            $customer['message'] = "Hello {$customer['party']}, a reminder from $company. "
                . Fmt::inr($customer['amount'], 2) . ' is overdue on ' . implode(', ', $bills)
                . '. Please let us know when we can expect payment. Thank you.';
        }
        unset($customer);
        usort($customers, fn($a, $b) => $b['days_overdue'] <=> $a['days_overdue'] ?: strcmp($a['party'], $b['party']));
        return $customers;
    }

    public static function monthlyReview(string $month): array
    {
        $month = V::date(['Month' => "$month-01"], 'Month');
        $thisMonth = new \DateTimeImmutable($month);
        $prior = $thisMonth->modify('-1 month');
        $yearAgo = $thisMonth->modify('-1 year');
        $ends = $thisMonth->modify('last day of this month');
        $months = ['current' => $thisMonth->format('Y-m'), 'previous' => $prior->format('Y-m'), 'last_year' => $yearAgo->format('Y-m')];
        $start = fn(\DateTimeImmutable $day) => $day->format('Y-m-d');
        $rows = DB::all("WITH posted AS (
             SELECT v.id, v.voucher_date, t.base_type, v.party_ledger_id, v.dispatch_id, ld.origin_net_kg
               FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id LEFT JOIN loads ld ON ld.id = v.load_id
              WHERE v.status = 'active' AND t.base_type IN ('Purchase', 'Sales') AND v.voucher_date BETWEEN ? AND ?
            ), bought AS (
             SELECT v.id, m.item_id, SUM(m.value) AS amount, SUM(m.kg) AS kg,
                    SUM(m.rate_per_kg * COALESCE(NULLIF(v.origin_net_kg, 0), m.kg))
                      FILTER (WHERE m.rate_per_kg > 0 AND m.kg > 0) AS rate_amount,
                    SUM(COALESCE(NULLIF(v.origin_net_kg, 0), m.kg))
                      FILTER (WHERE m.rate_per_kg > 0 AND m.kg > 0) AS rate_kg
               FROM posted v JOIN stock_moves m ON m.voucher_id = v.id
              WHERE v.base_type = 'Purchase' AND m.direction = 1 GROUP BY v.id, m.item_id
            ), sold AS (
             SELECT v.id, s.item_id, SUM(s.taxable) AS amount, SUM(s.kg) AS kg
               FROM posted v JOIN sales_lines s ON s.voucher_id = v.id
              WHERE v.base_type = 'Sales' GROUP BY v.id, s.item_id
            ), costs AS (
             SELECT v.id, m.item_id, SUM(m.kg) AS kg, SUM(m.value) AS cost
               FROM posted v
               LEFT JOIN dispatches d ON d.id = v.dispatch_id
               JOIN stock_moves m ON m.voucher_id = COALESCE(d.stock_voucher_id, v.id)
              WHERE v.base_type = 'Sales' AND m.direction = -1 GROUP BY v.id, m.item_id
            ), details AS (
             SELECT id, item_id, amount, kg, rate_amount, rate_kg, NULL::numeric AS cost FROM bought
             UNION ALL
             SELECT s.id, s.item_id, s.amount, s.kg, NULL, NULL, c.cost FROM sold s LEFT JOIN costs c USING (id, item_id)
             UNION ALL
             SELECT c.id, c.item_id, NULL, c.kg, NULL, NULL, c.cost FROM costs c
              WHERE NOT EXISTS (SELECT 1 FROM sold s WHERE s.id = c.id)
                AND (SELECT COUNT(*) FROM costs a WHERE a.id = c.id) = 1
            )
            SELECT v.voucher_date, v.base_type, COALESCE(i.name, 'No item recorded') AS item,
                   COALESCE(p.name, 'No party recorded') AS party, COALESCE(d.amount, total.amount, 0) AS amount, d.kg,
                   d.rate_amount, d.rate_kg, d.cost
              FROM posted v LEFT JOIN details d ON d.id = v.id LEFT JOIN stock_items i ON i.id = d.item_id
              LEFT JOIN ledgers p ON p.id = v.party_ledger_id
              LEFT JOIN LATERAL (
                 SELECT SUM(abs(e.amount)) AS amount FROM voucher_entries e JOIN ledgers l ON l.id = e.ledger_id
                   JOIN ledger_groups g ON g.id = l.group_id
                  WHERE e.voucher_id = v.id AND g.name = v.base_type || ' Accounts' AND d.amount IS NULL
              ) total ON true
             ORDER BY v.voucher_date, v.id, i.name", [$start($yearAgo), $start($ends)]);

        $rates = $totals = $comparisons = $soldCosts = $itemSales = [];
        $windows = [];
        foreach ([30, 60, 90] as $days) $windows[$days] = $start($ends->modify('-' . ($days - 1) . ' days'));
        $zero = ['amount' => 0, 'kg' => 0];
        foreach ($rows as $r) {
            $key = $r['base_type'] === 'Purchase' ? 'purchases' : 'sales';
            $period = array_search(substr($r['voucher_date'], 0, 7), $months, true);
            $item = $r['item'];
            if ($key === 'purchases' && $r['rate_kg'] > 0) {
                foreach ($windows as $days => $from) {
                    if ($r['voucher_date'] < $from) continue;
                    $rates[$item][$days] ??= [0, 0];
                    $rates[$item][$days][0] += (float)$r['rate_amount'];
                    $rates[$item][$days][1] += (float)$r['rate_kg'];
                }
            }
            if ($period === false) continue;
            $party = $r['party'];
            $comparisons[$key][$item][$party][$period] ??= $zero;
            $totals[$key][$period] ??= $zero;
            foreach (array_keys($zero) as $field) {
                $comparisons[$key][$item][$party][$period][$field] += (float)$r[$field];
                $totals[$key][$period][$field] += (float)$r[$field];
            }
            if ($key === 'sales' && $period === 'current' && $r['amount'] > 0) {
                $itemSales[$item] = ($itemSales[$item] ?? 0) + (float)$r['amount'];
                if ($r['cost'] !== null) {
                    $soldCosts[$item] ??= ['item' => $item, 'sales' => 0, 'cost' => 0];
                    $soldCosts[$item]['sales'] += (float)$r['amount'];
                    $soldCosts[$item]['cost'] += (float)$r['cost'];
                }
            }
        }
        $round = fn(array $x) => ['amount' => round($x['amount'], 2), 'kg' => round($x['kg'], 3)];
        $complete = fn(array $values) => array_map($round, $values + array_fill_keys(array_keys($months), $zero));
        $notes = $tables = [];
        foreach (['purchases', 'sales'] as $key) {
            $totals[$key] = $complete($totals[$key] ?? []);
            $tables[$key] = [];
            foreach ($comparisons[$key] ?? [] as $item => $parties) {
                foreach ($parties as $party => $values) $tables[$key][] = ['item' => $item, 'party' => $party] + $complete($values);
            }
            usort($tables[$key], fn($a, $b) => [$a['item'], $a['party']] <=> [$b['item'], $b['party']]);
            $notes[] = self::comparisonNote(ucfirst($key), $totals[$key], 'previous', 'the previous month');
            $notes[] = self::comparisonNote(ucfirst($key), $totals[$key], 'last_year', 'the same month last year');
        }
        $buyingRates = [];
        ksort($rates);
        foreach ($rates as $item => $amounts) {
            $buyingRates[] = ['item' => $item, 'rates' => array_map(
                fn($days) => isset($amounts[$days]) ? round($amounts[$days][0] / $amounts[$days][1], 2) : null,
                array_combine(array_keys($windows), array_keys($windows)))];
        }
        $margins = [];
        $costedTotal = 0.0;
        $salesTotal = (float)$totals['sales']['current']['amount'];
        foreach ($soldCosts as $item) {
            $margin = round($item['sales'] - $item['cost'], 2);
            $itemTotal = (float)($itemSales[$item['item']] ?? $item['sales']);
            $costedTotal += (float)$item['sales'];
            $margins[] = $item + ['margin' => $margin, 'percent' => round($margin * 100 / $item['sales'], 2),
                'total_sales' => round($itemTotal, 2), 'cost_coverage_pct' => $itemTotal > 0 ? round($item['sales'] * 100 / $itemTotal, 2) : 100.0];
        }
        $coveragePct = $salesTotal > 0 ? round($costedTotal * 100 / $salesTotal, 2) : 100.0;
        usort($margins, fn($a, $b) => $b['percent'] <=> $a['percent'] ?: strcmp($a['item'], $b['item']));
        $best = $margins[0] ?? null;
        $worst = $margins ? end($margins) : null;
        if ($best) {
            $notes[] = $best['item'] . ' had the highest recorded gross margin at ' . $best['percent'] . '%.';
            if ($worst['item'] !== $best['item']) $notes[] = $worst['item'] . ' had the lowest at ' . $worst['percent'] . '%.';
            if ($coveragePct < 100.0) {
                $notes[] = "Stock cost coverage for current month sales is {$coveragePct}%.";
            }
        } else {
            $notes[] = 'Gross margins will appear when sales have recorded stock costs.';
        }
        return ['months' => $months, 'totals' => $totals, 'buying_rates' => $buyingRates,
            'best_margin' => $best, 'worst_margin' => $worst, 'margins' => $margins,
            'cost_coverage' => ['costed_sales' => round($costedTotal, 2), 'total_sales' => round($salesTotal, 2), 'percent' => $coveragePct],
            'notes' => $notes] + $tables;
    }

    private static function comparisonNote(string $label, array $totals, string $period, string $description): string
    {
        $current = $totals['current']['amount'];
        $earlier = $totals[$period]['amount'];
        if (!$current && !$earlier) return "$label had no recorded value this month or in $description.";
        if ($current === $earlier) return "$label stayed at " . Fmt::inr($current, 2) . " compared with $description.";
        if (!$earlier) return "$label reached " . Fmt::inr($current, 2) . " after no recorded value in $description.";
        $movement = $current > $earlier ? 'rose' : 'fell';
        return "$label $movement by " . Fmt::inr(abs($current - $earlier), 2) . ' ('
            . round(abs($current - $earlier) / $earlier * 100, 1) . '%) compared with ' . $description . '.';
    }
}
