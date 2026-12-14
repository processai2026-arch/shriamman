<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

/**
 * GST SALES invoices for dal and by-products, receipts from buyers and bill-wise dues.
 * Tax: CGST + SGST when the buyer is in Tamil Nadu (GSTIN starts with the mill's state code), IGST otherwise.
 * Loose / 50 kg bag pulses are usually 0 %; the rate comes from each stock item, so a branded small pack can carry 5 %.
 */
final class Sales
{
    public static function create(array $in, string $via = 'screen'): array
    {
        if (!array_key_exists('dispatch_id', $in)) return self::postInvoice($in, $via);
        $id = filter_var($in['dispatch_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new HttpError('Choose a dispatch to invoice.', 422);
        return SalesOrders::invoice($id, function (array $dispatch) use ($in, $via) {
            $date = V::date($in, 'date', false) ?? max(date('Y-m-d'), $dispatch['dispatch_date']);
            if ($date < $dispatch['dispatch_date']) throw new HttpError('Choose an invoice date on or after the dispatch date.', 422);
            return self::postInvoice(['date' => $date] + $dispatch + $in, $via, $dispatch['dispatch_id']);
        });
    }

    private static function postInvoice(array $in, string $via, ?int $dispatchId = null): array
    {
        $party = V::int($in, 'party_ledger_id');
        $date = V::date($in, 'date', false) ?? date('Y-m-d');
        $lines = (array)($in['lines'] ?? []);
        if (!$lines) throw new HttpError('Add at least one item', 422);
        $p = DB::one('SELECT l.*, g.name AS grp FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE l.id = ?', [$party]) ?? throw new HttpError('Party not found', 422);
        $company = DB::one('SELECT state_code, state_name FROM company WHERE id = 1');
        $intra = $p['gstin'] ? substr((string)$p['gstin'], 0, 2) === (string)$company['state_code'] : (!$p['state_name'] || $p['state_name'] === $company['state_name']);
        if (isset($in['inter_state'])) $intra = !$in['inter_state']; // place of supply chosen on the invoice
        $fg = $dispatchId === null ? (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'") : null;

        $rows = [];
        foreach (array_values($lines) as $i => $l) {
            $item = DB::one('SELECT * FROM stock_items WHERE id = ?', [V::int($l, 'item_id')]) ?? throw new HttpError('Item not found', 422);
            if (!in_array($item['kind'], ['finished', 'byproduct', 'trading'], true)) throw new HttpError("{$item['name']} is not a saleable item", 422);
            $bags = (float)(V::num($l, 'bags', false, 0) ?? 0);
            $kg = (float)(V::num($l, 'kg', false, 0) ?? 0);
            $packKg = (float)$item['pack_kg'];
            if ($bags > 0 && $kg > 0 && $packKg > 0 && abs($bags * $packKg - $kg) > 0.05) {
                throw new HttpError("Bags and kg do not match the pack size ({$packKg} kg/bag) for {$item['name']}.", 422);
            }
            if ($dispatchId === null && $packKg > 0) {
                if ($kg <= 0 && $bags > 0) $kg = $bags * $packKg;
                if ($bags <= 0 && $kg > 0) $bags = round($kg / $packKg, 3);
            }
            if ($kg <= 0) throw new HttpError("Quantity must be greater than zero for {$item['name']}.", 422);
            $rate = V::num($l, 'rate_per_kg', false, 0);
            if ($rate === null && isset($l['rate_per_bag']) && $packKg > 0) $rate = (float)$l['rate_per_bag'] / $packKg;
            if ($rate === null || $rate <= 0) throw new HttpError("Enter a rate greater than zero for {$item['name']}.", 422);
            $taxable = round($kg * $rate, 2);
            if ($taxable <= 0) throw new HttpError("Line value must be at least ₹0.01 for {$item['name']}.", 422);
            $g = (float)$item['gst_rate'];
            $tax = round($taxable * $g / 100, 2);
            $rows[] = ['item' => $item, 'bags' => $bags, 'kg' => $kg, 'rate' => $rate, 'taxable' => $taxable, 'gst' => $g,
                       'cgst' => $intra ? round($tax / 2, 2) : 0, 'sgst' => $intra ? $tax - round($tax / 2, 2) : 0, 'igst' => $intra ? 0 : $tax, 'sort' => $i];
        }

        return DB::tx(function () use ($rows, $party, $date, $in, $fg, $via, $dispatchId) {
            $moves = [];
            if ($dispatchId === null) {
                if (!$fg) throw new HttpError('Ask the owner to set up the FG store before invoicing.', 409);
                $needed = [];
                foreach ($rows as $r) {
                    $iid = (int)$r['item']['id'];
                    $needed[$iid] ??= ['name' => $r['item']['name'], 'kg' => 0.0, 'bags' => 0.0];
                    $needed[$iid]['kg'] = round($needed[$iid]['kg'] + $r['kg'], 3);
                    $needed[$iid]['bags'] = round($needed[$iid]['bags'] + $r['bags'], 3);
                }
                ksort($needed, SORT_NUMERIC);
                $balances = [];
                foreach ($needed as $iid => $req) {
                    $have = DB::one(
                        "SELECT bags, kg, value FROM stock_balances
                         WHERE item_id = ? AND godown_id = ? AND state = 'finished' FOR UPDATE",
                        [$iid, $fg]
                    );
                    $haveKg = (float)($have['kg'] ?? 0);
                    $haveBags = (float)($have['bags'] ?? 0);
                    if (!$have || $req['kg'] > $haveKg) {
                        throw new HttpError(sprintf('Only %s kg of %s in FG store', number_format($haveKg), $req['name']), 422);
                    }
                    if ($req['bags'] > $haveBags) {
                        throw new HttpError(sprintf('Only %s bags of %s in FG store', number_format($haveBags, 3), $req['name']), 422);
                    }
                    $balances[$iid] = $have;
                }
                $seenKg = [];
                $seenVal = [];
                foreach ($rows as $r) {
                    $iid = (int)$r['item']['id'];
                    $have = $balances[$iid];
                    $avgCost = (float)$have['value'] / (float)$have['kg'];
                    $seenKg[$iid] = ($seenKg[$iid] ?? 0.0) + $r['kg'];
                    $cumVal = round($avgCost * $seenKg[$iid], 2);
                    $cost = round($cumVal - ($seenVal[$iid] ?? 0.0), 2);
                    $seenVal[$iid] = $cumVal;
                    $moves[] = [$iid, $fg, 'finished', -1, $r['bags'], $r['kg'], round($avgCost, 4), $cost];
                }
            }
            $typeId = Books::voucherTypeId('GST SALES');
            $no = Books::nextNo($typeId);
            $entries = [];
            $bySales = [];
            foreach ($rows as $r) {
                $ledger = Books::ledgerId('Sales - ' . ($r['item']['kind'] === 'byproduct' ? 'by-products' : $r['item']['commodity'] . ' dal'), 'Sales Accounts');
                $bySales[$ledger] = ($bySales[$ledger] ?? 0) + $r['taxable'];
            }
            $cgst = array_sum(array_column($rows, 'cgst')); $sgst = array_sum(array_column($rows, 'sgst')); $igst = array_sum(array_column($rows, 'igst'));
            $gross = array_sum(array_column($rows, 'taxable')) + $cgst + $sgst + $igst;
            $total = round($gross);
            $round = round($total - $gross, 2);
            $entries[] = [$party, $total, 'new', $no];
            foreach ($bySales as $lid => $amt) $entries[] = [$lid, -round($amt, 2)];
            if ($cgst) $entries[] = [Books::ledgerId('Output CGST', 'Duties & Taxes'), -$cgst];
            if ($sgst) $entries[] = [Books::ledgerId('Output SGST', 'Duties & Taxes'), -$sgst];
            if ($igst) $entries[] = [Books::ledgerId('Output IGST', 'Duties & Taxes'), -$igst];
            if ($round) $entries[] = [Books::ledgerId('Round Off', 'Indirect Expenses'), -$round];
            $vid = Books::post(['type' => 'GST SALES', 'voucher_no' => $no, 'date' => $date, 'party_ledger_id' => $party, 'created_by' => Auth::id(),
                                'narration' => V::str($in, 'narration', false, 300)], $entries, $moves, $via);
            DB::exec('UPDATE vouchers SET vehicle_no = ?, due_date = ?, dispatch_id = ? WHERE id = ?', [
                ($v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['vehicle_no'] ?? '')))) !== '' ? $v : null,
                V::date($in, 'due_date', false) ?? (($d = (int)DB::value('SELECT credit_days FROM ledgers WHERE id = ?', [$party])) ? date('Y-m-d', strtotime("$date +$d days")) : null), $dispatchId, $vid]);
            foreach ($rows as $r) {
                DB::insert('sales_lines', ['voucher_id' => $vid, 'item_id' => $r['item']['id'], 'hsn' => $r['item']['hsn'], 'bags' => $r['bags'], 'kg' => $r['kg'],
                    'rate_per_kg' => $r['rate'], 'taxable' => $r['taxable'], 'gst_rate' => $r['gst'], 'cgst' => $r['cgst'], 'sgst' => $r['sgst'], 'igst' => $r['igst'], 'sort' => $r['sort']]);
            }
            return ['voucher_id' => $vid, 'invoice_no' => $no, 'total' => $total] + ($dispatchId === null ? [] : ['dispatch_id' => $dispatchId]);
        });
    }

    /** Money received from a buyer, against an invoice (Agst Ref) or on account. */
    public static function receipt(array $in): array
    {
        $party = V::int($in, 'party_ledger_id'); $bank = V::int($in, 'bank_ledger_id'); $amount = (float)V::num($in, 'amount', true, 0.01);
        $ref = V::str($in, 'agst_ref', false, 40);
        $id = DB::tx(fn() => Books::post(['type' => 'Receipt', 'date' => V::date($in, 'date', false) ?? date('Y-m-d'), 'party_ledger_id' => $party,
            'narration' => V::str($in, 'narration', false, 300), 'created_by' => Auth::id()],
            [[$bank, $amount], [$party, -$amount, $ref ? 'agst' : 'on_account', $ref]]));
        return ['voucher_id' => $id];
    }

    /** Bill-wise outstanding for buyers (Sundry Debtors), oldest first, with days overdue. */
    public static function dues(): array
    {
        $rows = Reports::billBalances('Sundry Debtors');
        $defaultCredit = max(0, (int)\App\Core\Rules::num('customer_credit_days', 30));
        $today = new \DateTimeImmutable('today');
        foreach ($rows as &$r) {
            $due = Reports::billDueDate($r, $defaultCredit);
            $r['due_date'] = $due;
            $r['days_overdue'] = $due ? max(0, (int)(new \DateTimeImmutable($due))->diff($today)->format('%r%a')) : null;
            unset($r['credit_days']);
        }
        return $rows;
    }

    public static function list(string $from, string $to): array
    {
        return DB::all("SELECT v.id, v.voucher_no, v.voucher_date, v.vehicle_no, v.due_date, l.name AS party, v.status,
                               (SELECT SUM(taxable) FROM sales_lines s WHERE s.voucher_id = v.id) AS taxable,
                               (SELECT SUM(cgst + sgst + igst) FROM sales_lines s WHERE s.voucher_id = v.id) AS tax,
                               (SELECT e.amount FROM voucher_entries e WHERE e.voucher_id = v.id AND e.ledger_id = v.party_ledger_id LIMIT 1) AS total,
                               (SELECT SUM(kg) FROM sales_lines s WHERE s.voucher_id = v.id) AS kg
                          FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id LEFT JOIN ledgers l ON l.id = v.party_ledger_id
                         WHERE t.base_type = 'Sales' AND v.voucher_date BETWEEN ? AND ? ORDER BY v.voucher_date DESC, v.id DESC LIMIT 500", [$from, $to]);
    }
}
