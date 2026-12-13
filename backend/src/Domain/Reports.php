<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\DB;
use App\Core\Rules;

/** Read-only reports in Tally's shape: Trial Balance, Purchase / Sales Registers, TDS 194Q, Stock movement. */
final class Reports
{
    public static function dailyProfit(string $from, string $to): array
    {
        $scopeNote = 'Operating margin = sales_revenue - cogs - direct_freight - indirect_expenses + cash_discount_income + claim_recoveries. '
            . 'Milling direct expenses (power, labour, oil) are allocated into finished stock COGS; '
            . 'unbilled raw stock movements, GST taxes, and supplier/customer settlements without P&L impact are excluded.';
        return DB::all("WITH activity AS (
                  SELECT v.id, v.voucher_date, t.base_type, v.dispatch_id
                    FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                   WHERE v.status = 'active' AND v.voucher_date BETWEEN ?::date AND ?::date
              ), posted AS (
                  SELECT v.voucher_date,
                         COALESCE(-SUM(e.amount) FILTER (WHERE g.name = 'Sales Accounts' AND v.base_type = 'Sales'), 0) AS sales,
                         COALESCE(SUM(e.amount) FILTER (WHERE g.name = 'Direct Expenses' AND (
                             EXISTS (SELECT 1 FROM freight_bookings f WHERE f.voucher_id = v.id AND f.status = 'active' AND f.paid_by = 'mill_cost')
                             OR l.name = 'Lorry Freight Inward'
                         )), 0) AS direct_freight,
                         COALESCE(SUM(e.amount) FILTER (WHERE g.name = 'Indirect Expenses'), 0) AS indirect_expenses,
                         COALESCE(-SUM(e.amount) FILTER (WHERE g.name = 'Indirect Incomes' AND l.name IN ('Cash Cutting Received', 'Cash Discount Received')), 0) AS cash_discount_income,
                         COALESCE(-SUM(e.amount) FILTER (WHERE g.name = 'Purchase Accounts' AND v.base_type IN ('Debit Note', 'Credit Note')), 0) AS claim_recoveries
                    FROM activity v JOIN voucher_entries e ON e.voucher_id = v.id
                    JOIN ledgers l ON l.id = e.ledger_id JOIN ledger_groups g ON g.id = l.group_id
                   WHERE g.name = 'Indirect Expenses'
                      OR (g.name = 'Sales Accounts' AND v.base_type = 'Sales')
                      OR (g.name = 'Direct Expenses' AND (
                          EXISTS (SELECT 1 FROM freight_bookings f WHERE f.voucher_id = v.id AND f.status = 'active' AND f.paid_by = 'mill_cost')
                          OR l.name = 'Lorry Freight Inward'
                      ))
                      OR (g.name = 'Indirect Incomes' AND l.name IN ('Cash Cutting Received', 'Cash Discount Received'))
                      OR (g.name = 'Purchase Accounts' AND v.base_type IN ('Debit Note', 'Credit Note'))
                   GROUP BY v.voucher_date
              ), costs AS (
                  SELECT v.voucher_date, SUM(m.value) AS cogs FROM activity v
                    LEFT JOIN dispatches d ON d.id = v.dispatch_id
                    JOIN stock_moves m ON m.voucher_id = COALESCE(d.stock_voucher_id, v.id)
                   WHERE v.base_type = 'Sales' AND m.direction = -1 GROUP BY v.voucher_date
              ), daily AS (
                  SELECT voucher_date,
                         COALESCE(p.sales, 0) AS sales,
                         COALESCE(c.cogs, 0) AS cogs,
                         COALESCE(p.direct_freight, 0) AS direct_freight,
                         COALESCE(p.indirect_expenses, 0) AS indirect_expenses,
                         COALESCE(p.cash_discount_income, 0) AS cash_discount_income,
                         COALESCE(p.claim_recoveries, 0) AS claim_recoveries
                    FROM posted p FULL JOIN costs c USING (voucher_date)
              )
              SELECT voucher_date AS day,
                     sales,
                     sales AS sales_revenue,
                     cogs,
                     sales - cogs AS gross_margin,
                     direct_freight,
                     indirect_expenses,
                     cash_discount_income,
                     claim_recoveries,
                     sales - cogs - direct_freight - indirect_expenses + cash_discount_income + claim_recoveries AS operating_margin,
                     sales - cogs - direct_freight - indirect_expenses + cash_discount_income + claim_recoveries AS net,
                     ?::text AS scope_note
                FROM daily ORDER BY voucher_date", [$from, $to, $scopeNote]);
    }

    public static function unitCosts(?string $from = null, ?string $to = null, ?int $limit = null): array
    {
        return DB::all("SELECT b.id, b.batch_no, b.ended_at, b.input_kg, b.expected_dal_pct, b.expected_basis,
                          COALESCE(lots.vehicles, 'Opening stock') AS lots, COALESCE(raw.value, 0) AS raw_cost,
                          COALESCE(b.expense_value, 0) AS expense_value, COALESCE(dal.kg, 0) AS dal_kg,
                          ROUND(COALESCE(dal.kg, 0) * 100 / b.input_kg, 2) AS yield_pct,
                          CASE WHEN b.expense_value IS NULL THEN ROUND(fg.value / NULLIF(saleable.kg, 0), 4)
                               ELSE b.cost_per_kg_dal END AS cost_per_kg_dal
                     FROM milling_batches b
                     JOIN vouchers issue ON issue.id = b.issue_voucher_id AND issue.status = 'active'
                     JOIN vouchers output ON output.id = b.output_voucher_id AND output.status = 'active'
                     LEFT JOIN milling_outputs dal ON dal.batch_id = b.id AND dal.output_kind = 'dal'
                     LEFT JOIN LATERAL (SELECT SUM(value) AS value FROM stock_moves
                                         WHERE voucher_id = issue.id AND state = 'wip' AND direction = 1) raw ON true
                     LEFT JOIN LATERAL (SELECT SUM(value) AS value FROM stock_moves
                                         WHERE voucher_id = output.id AND state = 'finished' AND direction = 1 AND b.expense_value IS NULL) fg ON true
                     LEFT JOIN LATERAL (SELECT SUM(kg) AS kg FROM milling_outputs
                                         WHERE batch_id = b.id AND output_kind <> 'loss' AND item_id IS NOT NULL AND b.expense_value IS NULL) saleable ON true
                     LEFT JOIN LATERAL (
                          SELECT string_agg(CASE WHEN bl.kg IS NULL THEN ld.vehicle_no
                                              ELSE ld.vehicle_no || ' (' || trim_scale(bl.kg)::text || ' kg)' END, ', ' ORDER BY ld.id) AS vehicles
                            FROM loads ld LEFT JOIN milling_batch_lots bl ON bl.batch_id = b.id AND bl.load_id = ld.id
                           WHERE ld.id = ANY(b.load_ids)
                     ) lots ON true
                    WHERE b.status = 'done' AND (?::date IS NULL OR b.ended_at::date >= ?::date)
                      AND (?::date IS NULL OR b.ended_at::date <= ?::date)
                    ORDER BY b.ended_at DESC, b.id DESC LIMIT ?::int", [$from, $from, $to, $to, $limit]);
    }

    /** Closing balance of every ledger as on a date, grouped under Tally's primary groups. + = Dr, - = Cr. */
    public static function trialBalance(string $to): array
    {
        $rows = DB::all("SELECT l.id, l.name, g.name AS grp, COALESCE(p.name, g.name) AS primary_group, COALESCE(p.nature, g.nature) AS nature,
                                l.opening_balance + COALESCE(SUM(e.amount) FILTER (WHERE v.status = 'active' AND v.voucher_date <= ?::date), 0) AS balance
                           FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id LEFT JOIN ledger_groups p ON p.id = g.parent_id
                           LEFT JOIN voucher_entries e ON e.ledger_id = l.id LEFT JOIN vouchers v ON v.id = e.voucher_id
                          GROUP BY l.id, g.name, p.name, g.nature, p.nature
                         HAVING l.opening_balance + COALESCE(SUM(e.amount) FILTER (WHERE v.status = 'active' AND v.voucher_date <= ?::date), 0) <> 0
                          ORDER BY CASE COALESCE(p.nature, g.nature) WHEN 'liabilities' THEN 1 WHEN 'assets' THEN 2 WHEN 'income' THEN 3 ELSE 4 END,
                                   COALESCE(p.name, g.name), g.name, l.name", [$to, $to]);
        $groups = [];
        $dr = 0.0; $cr = 0.0;
        foreach ($rows as $r) {
            $b = (float)$r['balance'];
            $k = $r['primary_group'];
            $groups[$k] ??= ['group' => $k, 'nature' => $r['nature'], 'dr' => 0.0, 'cr' => 0.0, 'ledgers' => []];
            $groups[$k]['ledgers'][] = ['id' => (int)$r['id'], 'name' => $r['name'], 'sub_group' => $r['grp'] !== $k ? $r['grp'] : null, 'dr' => $b > 0 ? $b : 0, 'cr' => $b < 0 ? -$b : 0];
            if ($b > 0) { $groups[$k]['dr'] += $b; $dr += $b; } else { $groups[$k]['cr'] -= $b; $cr -= $b; }
        }
        $income = 0.0; $expense = 0.0;
        foreach ($groups as $g) {
            if ($g['nature'] === 'income') $income += $g['cr'] - $g['dr'];
            if ($g['nature'] === 'expenses') $expense += $g['dr'] - $g['cr'];
        }
        // Closing stock is not a ledger (as in Tally): it is valued from stock and added to arrive at the result.
        $stock = (float)DB::value("SELECT COALESCE(SUM(m.direction * m.value), 0) FROM stock_moves m JOIN vouchers v ON v.id = m.voucher_id AND v.status = 'active' WHERE v.voucher_date <= ?::date", [$to]);
        return ['as_on' => $to, 'groups' => array_values($groups), 'total_dr' => round($dr, 2), 'total_cr' => round($cr, 2),
                'difference' => round($dr - $cr, 2), 'closing_stock' => round($stock, 2), 'result' => round($income - $expense + $stock, 2)];
    }

    /** Purchase or Sales Register: one row per voucher with taxable value, GST and bill total. */
    public static function register(string $base, string $from, string $to): array
    {
        $acct = $base === 'Sales' ? 'Sales Accounts' : 'Purchase Accounts';
        return DB::all("SELECT v.id, v.voucher_date, v.voucher_no, t.name AS voucher_type, pl.name AS party, pl.gstin, v.supplier_inv_no, v.vehicle_no,
                               COALESCE((SELECT SUM(abs(e.amount)) FROM voucher_entries e JOIN ledgers l ON l.id = e.ledger_id JOIN ledger_groups g ON g.id = l.group_id
                                          WHERE e.voucher_id = v.id AND g.name = ?), 0) AS taxable,
                               COALESCE((SELECT SUM(abs(e.amount)) FROM voucher_entries e JOIN ledgers l ON l.id = e.ledger_id JOIN ledger_groups g ON g.id = l.group_id
                                          WHERE e.voucher_id = v.id AND g.name = 'Duties & Taxes' AND l.name NOT ILIKE 'TDS%'), 0) AS gst,
                               COALESCE((SELECT SUM(abs(e.amount)) FROM voucher_entries e WHERE e.voucher_id = v.id AND e.ledger_id = v.party_ledger_id), 0) AS total,
                               COALESCE((SELECT SUM(m.kg) FROM stock_moves m WHERE m.voucher_id = COALESCE(d.stock_voucher_id, v.id)), 0) AS kg
                          FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id LEFT JOIN ledgers pl ON pl.id = v.party_ledger_id
                          LEFT JOIN dispatches d ON d.id = v.dispatch_id
                         WHERE t.base_type = ? AND v.status = 'active' AND v.voucher_date BETWEEN ?::date AND ?::date
                         ORDER BY v.voucher_date, v.id", [$acct, $base, $from, $to]);
    }

    /** TDS 194Q for a financial year ("2026-27"): purchases per PAN, the part above the threshold, TDS due vs deducted. */
    public static function tds194q(string $fy): array
    {
        $start = substr($fy, 0, 4) . '-04-01';
        $end = ((int)substr($fy, 0, 4) + 1) . '-03-31';
        $threshold = Rules::num('tds_194q_threshold', 5000000);
        $rate = Rules::num('tds_194q_rate', 0.1);
        $rows = DB::all("WITH purchases AS (
            SELECT COALESCE(NULLIF(upper(trim(pl.pan)), ''), 'NO-PAN:' || pl.id) AS pan_key,
                pl.id AS party_id, SUM(-e.amount) AS basis
            FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
            JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = v.party_ledger_id
            JOIN ledgers pl ON pl.id = v.party_ledger_id
            WHERE t.base_type = 'Purchase' AND v.status = 'active' AND v.voucher_date BETWEEN ?::date AND ?::date
              AND NOT EXISTS (SELECT 1 FROM purchase_tds_events x WHERE x.source_voucher_id = v.id)
            GROUP BY pl.id
            UNION ALL
            SELECT x.supplier_key, v.party_ledger_id, x.purchase_basis FROM purchase_tds_events x
            JOIN vouchers v ON v.id = x.source_voucher_id AND v.status = 'active'
            WHERE x.fiscal_year = ?
            UNION ALL
            SELECT supplier_key, party_ledger_id, purchase_basis FROM purchase_tds_openings WHERE fiscal_year = ?
        )
        SELECT p.pan_key, CASE WHEN p.pan_key NOT LIKE 'NO-PAN:%' THEN p.pan_key END AS pan,
            string_agg(DISTINCT l.name, ', ' ORDER BY l.name) AS parties, SUM(p.basis) AS purchases
        FROM purchases p JOIN ledgers l ON l.id = p.party_id GROUP BY p.pan_key ORDER BY purchases DESC", [$start, $end, $fy, $fy]);
        $out = [];
        foreach ($rows as $r) {
            $p = (float)$r['purchases'];
            $deducted = (float)DB::value("SELECT COALESCE(SUM(t.tds_amount), 0) FROM tds_entries t JOIN ledgers l ON l.id = t.party_ledger_id
                JOIN vouchers v ON v.id = t.voucher_id AND v.status = 'active'
                WHERE t.section = '194Q' AND t.fy = ? AND COALESCE(NULLIF(upper(trim(t.pan)), ''),
                    NULLIF(upper(trim(l.pan)), ''), 'NO-PAN:' || l.id) = ?", [$fy, $r['pan_key']]);
            $deducted += (float)DB::value('SELECT deducted FROM purchase_tds_openings WHERE fiscal_year = ? AND supplier_key = ?', [$fy, $r['pan_key']]);
            $above = max(0, $p - $threshold);
            $due = Rules::get('purchase_tds_applicable', true) === true ? round($above * $rate / 100, 0) : 0;
            $out[] = ['pan' => $r['pan'], 'parties' => $r['parties'], 'purchases' => round($p, 2), 'above_threshold' => round($above, 2),
                      'tds_due' => $due, 'tds_deducted' => $deducted, 'short' => round($due - $deducted, 2)];
        }
        return ['fy' => $fy, 'threshold' => $threshold, 'rate_pct' => $rate, 'rows' => $out];
    }

    /** Opening, inward, outward and closing per stock item for a period (kg and value). */
    public static function stockMovement(string $from, string $to): array
    {
        return DB::all("SELECT i.id, i.name, i.kind,
                               COALESCE(SUM(m.direction * m.kg) FILTER (WHERE v.voucher_date < ?::date), 0) AS opening_kg,
                               COALESCE(SUM(m.direction * m.value) FILTER (WHERE v.voucher_date < ?::date), 0) AS opening_value,
                               COALESCE(SUM(m.kg) FILTER (WHERE m.direction = 1 AND v.voucher_date BETWEEN ?::date AND ?::date), 0) AS in_kg,
                               COALESCE(SUM(m.value) FILTER (WHERE m.direction = 1 AND v.voucher_date BETWEEN ?::date AND ?::date), 0) AS in_value,
                               COALESCE(SUM(m.kg) FILTER (WHERE m.direction = -1 AND v.voucher_date BETWEEN ?::date AND ?::date), 0) AS out_kg,
                               COALESCE(SUM(m.value) FILTER (WHERE m.direction = -1 AND v.voucher_date BETWEEN ?::date AND ?::date), 0) AS out_value,
                               COALESCE(SUM(m.direction * m.kg) FILTER (WHERE v.voucher_date <= ?::date), 0) AS closing_kg,
                               COALESCE(SUM(m.direction * m.value) FILTER (WHERE v.voucher_date <= ?::date), 0) AS closing_value
                          FROM stock_items i JOIN stock_moves m ON m.item_id = i.id JOIN vouchers v ON v.id = m.voucher_id AND v.status = 'active'
                         GROUP BY i.id ORDER BY i.kind, i.name",
            [$from, $from, $from, $to, $from, $to, $from, $to, $from, $to, $to, $to]);
    }

    /** Tally's Outstandings: bill-wise pending per party with age, plus what sits On Account. */
    public static function billBalances(string $group, ?string $asOf = null): array
    {
        return DB::all("SELECT l.id AS ledger_id, l.name AS party, a.bill, SUM(a.amount) AS pending,
                        MIN(a.bill_date) AS bill_date, MIN(a.due_date) AS due_date, l.credit_days
              FROM bill_allocations a JOIN ledgers l ON l.id = a.ledger_id JOIN ledger_groups g ON g.id = l.group_id
             WHERE g.name = ? AND (?::date IS NULL OR a.effective_date <= ?::date)
             GROUP BY l.id, a.bill HAVING SUM(a.amount) <> 0
             ORDER BY MIN(a.bill_date) NULLS LAST, l.name, a.bill", [$group, $asOf, $asOf]);
    }

    public static function outstandings(string $kind): array
    {
        $group = $kind === 'payables' ? 'Sundry Creditors' : 'Sundry Debtors';
        $sign = $kind === 'payables' ? -1 : 1; // show both as positive amounts owed
        $bills = self::billBalances($group);
        $parties = DB::all("SELECT l.id AS ledger_id, l.name AS party, l.phone, COALESCE(b.balance, 0) AS balance
                              FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id LEFT JOIN ledger_balances b ON b.ledger_id = l.id
                             WHERE g.name = ? AND l.is_active ORDER BY l.name", [$group]);
        $today = new \DateTimeImmutable('today');
        $days = fn(?string $d) => $d ? (int)(new \DateTimeImmutable($d))->diff($today)->format('%r%a') : null;
        $buckets = ['0-30' => 0.0, '31-60' => 0.0, '61-90' => 0.0, '90+' => 0.0, 'advances' => 0.0, 'on_account' => 0.0];
        $byParty = [];
        $defaultCredit = $group === 'Sundry Debtors' ? max(0, (int)Rules::num('customer_credit_days', 30)) : 0;
        foreach ($bills as $b) {
            $amt = round($sign * (float)$b['pending'], 2);
            $due = self::billDueDate($b, $defaultCredit);
            $age = $days($b['bill_date']);
            $byParty[(int)$b['ledger_id']][] = ['bill' => $b['bill'], 'bill_date' => $b['bill_date'], 'due_date' => $due, 'pending' => $amt,
                                                'age_days' => $age, 'overdue_days' => $due ? max(0, (int)$days($due)) : null];
            // Advances (paid or received before a bill) are not ageing bills: they sit in their own bucket.
            $k = $amt < 0 || $age === null ? 'advances' : ($age <= 30 ? '0-30' : ($age <= 60 ? '31-60' : ($age <= 90 ? '61-90' : '90+')));
            $buckets[$k] += $amt;
        }
        $out = [];
        foreach ($parties as $p) {
            $bal = round($sign * (float)$p['balance'], 2);
            $list = $byParty[(int)$p['ledger_id']] ?? [];
            $onAcc = round($bal - array_sum(array_column($list, 'pending')), 2);
            if ($bal == 0 && !$list) continue;
            $buckets['on_account'] += $onAcc;
            $out[] = ['ledger_id' => (int)$p['ledger_id'], 'party' => $p['party'], 'phone' => $p['phone'], 'balance' => $bal, 'on_account' => $onAcc,
                      'overdue' => round(max(0, min($bal, array_sum(array_map(fn($b) => $b['overdue_days'] ? $b['pending'] : 0, $list)))), 2), 'bills' => $list];
        }
        usort($out, fn($a, $b) => $b['balance'] <=> $a['balance']);
        return ['kind' => $kind, 'total' => round(array_sum(array_column($out, 'balance')), 2), 'buckets' => array_map(fn($v) => round($v, 2), $buckets), 'parties' => $out];
    }

    public static function billDueDate(array $bill, int $defaultCredit): ?string
    {
        if ($bill['due_date']) return $bill['due_date'];
        if (!$bill['bill_date']) return null;
        $days = max(0, (int)($bill['credit_days'] ?? $defaultCredit));
        return (new \DateTimeImmutable($bill['bill_date']))->modify("+$days days")->format('Y-m-d');
    }
}
