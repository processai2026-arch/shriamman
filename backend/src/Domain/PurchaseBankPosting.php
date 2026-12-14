<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

final class PurchaseBankPosting
{
    /** Normalize the confirmed PO allocation for the same settlement controls as a manual Payment. */
    public static function allocation(array $in): array
    {
        $category = $in['category'] ?? '';
        if (!in_array($category, ['supplier_advance','supplier_final'], true)) return $in;
        $po = V::int($in, 'po_id');
        $party = DB::value('SELECT party_ledger_id FROM purchase_orders WHERE id = ?', [$po])
            ?? throw new HttpError('Choose an existing purchase order.', 422);
        $kind = $category === 'supplier_advance' ? 'advance' : 'final';
        if ((int)($in['ledger_id'] ?? $party) !== $party || ($in['payment_kind'] ?? $kind) !== $kind) {
            throw new HttpError('Check the payment type and supplier on the purchase order.', 422);
        }
        return ['ledger_id' => $party, 'payment_kind' => $kind, 'category' => $kind === 'advance' ? 'Advance' : 'Other',
            'supplier_allocation' => true] + $in;
    }

    public static function tranche(array $in, ?int $po, bool $receipt): array
    {
        $kg = V::num($in, 'tranche_kg', false, 0.001);
        $note = V::str($in, 'allocation_note', false, 500);
        if ($kg === null && !$note && empty($in['supplier_allocation'])) return [];
        if (!$po || $receipt) throw new HttpError('Choose a supplier payment and purchase order for this allocation.', 422);
        if ($kg !== null && (round($kg, 3) !== $kg || $kg > (float)DB::value('SELECT qty_kg FROM purchase_orders WHERE id = ?', [$po]))) {
            throw new HttpError('Enter a tranche within the order quantity, in kg to three decimal places.', 422);
        }
        return ['tranche_kg' => $kg, 'allocation_note' => $note];
    }

    public static function options(array $line, array $categories, array $refs): ?array
    {
        if (!Auth::is() || count($categories) !== 1) return null;
        $category = $categories[0];
        $receipt = (float)$line['credit'] > 0;
        if (in_array($category, ['TDS', 'Freight'], true) && !$receipt) {
            $available = self::liabilities($line, $category, $refs);
            return $available ? ['category' => $category, 'sources' => $available] : null;
        }
        if (($category === 'Cash discount' && $receipt) || ($category === 'Petty expense' && !$receipt)) {
            return ['category' => $category, 'sources' => []];
        }
        return null;
    }

    private static function liabilities(array $line, string $category, array $refs, array $only = []): array
    {
        $facts = $category === 'TDS'
            ? "JOIN tds_entries f ON f.voucher_id = v.id AND f.section = '194Q'
                JOIN voucher_entries e ON e.voucher_id = v.id AND e.amount < 0
                JOIN ledgers l ON l.id = e.ledger_id AND l.name = 'TDS Payable (194Q)'"
            : "JOIN freight_bookings f ON f.voucher_id = v.id AND f.status = 'active'
                JOIN voucher_entries e ON e.voucher_id = v.id AND e.amount < 0
                JOIN ledgers l ON l.id = e.ledger_id AND l.name = 'Lorry Freight Payable'";
        return DB::all("SELECT v.id, v.voucher_no, v.voucher_date, v.po_id, p.ref_no, v.load_id, l.id AS ledger_id,
                -e.amount - COALESCE(used.total, 0) AS available
            FROM vouchers v $facts JOIN purchase_orders p ON p.id = v.po_id
            LEFT JOIN LATERAL (
                SELECT sum(a.amount) AS total FROM purchase_bank_allocations a
                JOIN vouchers b ON b.id = a.voucher_id AND b.status = 'active' WHERE a.source_voucher_id = v.id
            ) used ON true
            WHERE v.status = 'active' AND v.voucher_date <= ? AND p.status <> 'cancelled'
              AND (cardinality(?::int[]) = 0 OR p.ref_no = ANY(?::int[]))
              AND (cardinality(?::bigint[]) = 0 OR v.id = ANY(?::bigint[]))
              AND -e.amount > COALESCE(used.total, 0)
            ORDER BY v.voucher_date, v.id LIMIT 100",
            [$line['line_date'], DB::arr($refs), DB::arr($refs), DB::arr($only), DB::arr($only)]);
    }

    /** Return the real bank voucher and its review links. The caller locks the bank line. */
    public static function post(array $line, array $state, array $in, string $reference): array
    {
        $guide = $state['purchase_posting'];
        if (!Auth::is() || !$guide || ($in['category'] ?? null) !== $guide['category']
            || ($in['confirm_purchase_post'] ?? false) !== true) {
            throw new HttpError('Ask the owner to confirm the supported purchase posting from this review.', 422);
        }
        $category = $guide['category'];
        $note = V::str($in, 'note', true, 500);
        $amount = abs((float)BankPurchaseReview::amount($line));
        $bank = (int)$line['bank_ledger_id'];
        $receipt = (float)$line['credit'] > 0;
        $voucher = ['type' => $receipt ? 'Receipt' : 'Payment', 'date' => $line['line_date'], 'created_by' => Auth::id(),
            'narration' => mb_substr(($reference ? "Payment reference $reference · " : '') . $category . ' · ' . $note, 0, 300)];
        if ($guide['sources']) {
            $ids = $in['source_voucher_ids'] ?? [];
            if (!is_array($ids) || !array_is_list($ids) || !$ids || count($ids) > 100
                || array_filter($ids, fn($id) => !is_int($id) || $id < 1)
                || count($ids) !== count(array_unique($ids))) {
                throw new HttpError('Choose the posted purchase liabilities paid by this transfer.', 422);
            }
            $selected = array_filter($guide['sources'], fn($source) => in_array((int)$source['id'], $ids, true));
            $deals = DB::arr(array_unique(array_column($selected, 'po_id')));
            DB::all('SELECT id FROM purchase_orders WHERE id = ANY(?::bigint[]) ORDER BY id FOR UPDATE', [$deals]);
            DB::all('SELECT id FROM vouchers WHERE id = ANY(?::bigint[]) ORDER BY id FOR UPDATE', [DB::arr($ids)]);
            $sources = self::liabilities($line, $category, $state['deal_refs'], $ids);
            if (count($sources) !== count($ids)) throw new HttpError('A liability changed after review. Refresh the bank line.', 409);
            $allocation = [];
            $left = $amount;
            foreach ($sources as $source) {
                $applied = min($left, (float)$source['available']);
                if ($applied <= 0) throw new HttpError('Select only liabilities this bank payment actually covers.', 422);
                $allocation[] = $source + ['applied' => $applied];
                $left = round($left - $applied, 2);
            }
            if ($left > 0) throw new HttpError('The verified liabilities do not cover the bank payment.', 422);
            $singleDeal = array_unique(array_column($allocation, 'po_id'));
            $po = count($singleDeal) === 1 ? (int)$singleDeal[0] : null;
            $ledger = (int)$allocation[0]['ledger_id'];
            DB::value('SELECT id FROM ledgers WHERE id = ? FOR UPDATE', [$ledger]);
            $outstanding = DB::value("SELECT -l.opening_balance - COALESCE(SUM(e.amount)
                FILTER (WHERE v.status = 'active'), 0) FROM ledgers l
                LEFT JOIN voucher_entries e ON e.ledger_id = l.id LEFT JOIN vouchers v ON v.id = e.voucher_id
                WHERE l.id = ? GROUP BY l.id", [$ledger]);
            if ((float)$outstanding < $amount) throw new HttpError('The payable ledger has insufficient outstanding liability.', 409);
            $id = Books::post($voucher + ['po_id' => $po], [[$ledger, $amount], [$bank, -$amount]]);
            foreach ($allocation as $part) {
                DB::insert('purchase_bank_allocations', ['voucher_id' => $id, 'source_voucher_id' => $part['id'],
                    'po_id' => $part['po_id'], 'amount' => $part['applied']], false);
            }
        } else {
            $po = V::int($in, 'po_id');
            $deal = DB::one("SELECT * FROM purchase_orders WHERE id = ? AND status <> 'cancelled' FOR UPDATE", [$po])
                ?? throw new HttpError('Choose a current purchase order.', 422);
            if ($state['deal_refs'] && $state['deal_refs'] !== [(int)$deal['ref_no']]) {
                throw new HttpError('Choose the purchase referenced by this bank line.', 422);
            }
            if ($receipt) {
                // H21: A newly earned cash discount received in bank must not reopen a ₹0 supplier balance.
                // Apply to party only up to any existing negative payable (already-booked discount / overpayment);
                // post any remaining discount receipt directly to Cash Discount Received (Indirect Incomes).
                $party = (int)$deal['party_ledger_id'];
                $values = Settlement::bookValues($deal);
                $overpaid = max(0.0, round(-(float)$values['balance_payable'], 2));
                $toParty = min($amount, $overpaid);
                $earnedDiscount = round($amount - $toParty, 2);
                $cdLedger = Books::ledgerId('Cash Discount Received', 'Indirect Incomes');
                if ($toParty > 0 && $earnedDiscount <= 0.0) {
                    $ledger = $party;
                    $id = Settlement::postTransfer($voucher + ['party_ledger_id' => $ledger], [[$bank, $amount], [$ledger, -$amount]],
                        ['po_id' => $po, 'payment_kind' => 'advance']);
                } else {
                    $entries = [[$bank, $amount]];
                    if ($toParty > 0) $entries[] = [$party, -$toParty];
                    $entries[] = [$cdLedger, -$earnedDiscount];
                    $ledger = $toParty > 0 ? $party : $cdLedger;
                    $id = Books::post($voucher + ['po_id' => $po, 'party_ledger_id' => $toParty > 0 ? $party : null], $entries);
                    DB::exec('UPDATE purchase_orders SET last_activity_at = now() WHERE id = ?', [$po]);
                }
                Purchase::recomputeStatus($po, false);
            } else {
                $ledger = V::int($in, 'ledger_id');
                $valid = DB::value("SELECT l.id FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                    WHERE l.id = ? AND l.is_active AND g.name IN ('Direct Expenses','Indirect Expenses') FOR SHARE OF l", [$ledger]);
                if (!$valid) throw new HttpError('Choose an active expense ledger for this purchase cost.', 422);
                $id = Books::post($voucher + ['po_id' => $po], [[$ledger, $amount], [$bank, -$amount]]);
            }
        }
        Audit::log('approved purchase bank posting', 'voucher', $id, null, ['bank_line_id' => $line['id'], 'category' => $category], 'screen', $note);
        return ['voucher_id' => $id, 'review_ledger_id' => $ledger, 'review_po_id' => $po, 'category' => $category];
    }

    public static function pettyExpenses(int $po): array
    {
        return DB::all("SELECT v.id, v.voucher_no, v.voucher_date, l.name AS ledger, e.amount
            FROM bank_lines b JOIN bank_statements s ON s.id = b.statement_id
            JOIN vouchers v ON v.id = b.voucher_id AND v.status = 'active'
            JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id <> s.bank_ledger_id AND e.amount > 0
            JOIN ledgers l ON l.id = e.ledger_id JOIN ledger_groups g ON g.id = l.group_id
            WHERE b.review_po_id = ? AND b.status = 'matched' AND b.category = 'Petty expense'
              AND g.name IN ('Direct Expenses','Indirect Expenses') ORDER BY v.voucher_date, v.id", [$po]);
    }
}
