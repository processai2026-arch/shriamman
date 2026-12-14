<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\DB;
use App\Core\HttpError;
use App\Core\Audit;
use App\Core\V;

/** Posting into the books: vouchers with balanced entries and stock moves. Callers wrap in DB::tx(). */
final class Books
{
    public static function voucherTypeId(string $name): int
    {
        $id = DB::value('SELECT id FROM voucher_types WHERE name = ?', [$name]);
        if (!$id) throw new HttpError("Voucher type $name is missing", 500);
        return (int)$id;
    }

    public static function ledgerId(string $name, string $group): int
    {
        $id = DB::value('SELECT id FROM ledgers WHERE name = ?', [$name]);
        if ($id) return (int)$id;
        $gid = DB::value('SELECT id FROM ledger_groups WHERE name = ?', [$group]);
        if (!$gid) throw new HttpError("Ledger group $group is missing", 500);
        return DB::insert('ledgers', ['name' => $name, 'group_id' => $gid]);
    }

    public static function nextNo(int $typeId): string
    {
        $row = DB::one('UPDATE voucher_types SET next_no = next_no + 1 WHERE id = ? RETURNING next_no - 1 AS no, prefix', [$typeId]);
        return ($row['prefix'] ?? '') . $row['no'];
    }

    /**
     * @param array $v  voucher fields (type name in 'type')
     * @param array $entries  [ledger_id, amount(+Dr/-Cr), bill_ref_kind?, bill_ref_no?]
     * @param array $moves  [item_id, godown_id, state, direction, bags, kg, rate_per_kg, value, load_id?]
     */
    public static function post(array $v, array $entries, array $moves = [], string $via = 'screen'): int
    {
        if ($via === 'screen' && isset($v['via']) && in_array($v['via'], ['screen', 'agent', 'voice', 'auto', 'import'], true)) {
            $via = (string)$v['via'];
        }
        $total = round(array_sum(array_map(fn($e) => (float)$e[1], $entries)), 2);
        if (abs($total) > 0.004) throw new HttpError('Voucher debit and credit do not match (off by ' . $total . ')', 422);
        $typeId = self::voucherTypeId($v['type']);
        $id = DB::insert('vouchers', [
            'voucher_type_id' => $typeId,
            'voucher_no' => $v['voucher_no'] ?? self::nextNo($typeId),
            'voucher_date' => $v['date'],
            'party_ledger_id' => $v['party_ledger_id'] ?? null,
            'po_id' => $v['po_id'] ?? null,
            'payment_kind' => $v['payment_kind'] ?? null,
            'tranche_kg' => $v['tranche_kg'] ?? null,
            'load_id' => $v['load_id'] ?? null,
            'supplier_inv_no' => $v['supplier_inv_no'] ?? null,
            'supplier_inv_date' => $v['supplier_inv_date'] ?? null,
            'narration' => $v['narration'] ?? null,
            'via' => $via,
            'created_by' => $v['created_by'] ?? null,
        ]);
        foreach (array_values($entries) as $i => $e) {
            if (round((float)$e[1], 2) == 0.0) continue;
            DB::insert('voucher_entries', ['voucher_id' => $id, 'ledger_id' => $e[0], 'amount' => round((float)$e[1], 2),
                'bill_ref_kind' => $e[2] ?? null, 'bill_ref_no' => $e[3] ?? null, 'sort' => $i]);
        }
        foreach ($moves as $m) {
            DB::insert('stock_moves', ['voucher_id' => $id, 'item_id' => $m[0], 'godown_id' => $m[1], 'state' => $m[2],
                'direction' => $m[3], 'bags' => $m[4], 'kg' => $m[5], 'rate_per_kg' => $m[6] ?? null,
                'value' => round((float)($m[7] ?? 0), 2), 'load_id' => $m[8] ?? ($m[2] === 'raw' ? ($v['load_id'] ?? null) : null)]);
        }
        Audit::log('post', 'voucher', $id, null, ['type' => $v['type'], 'entries' => $entries, 'moves' => $moves,
            'po_id' => $v['po_id'] ?? null, 'payment_kind' => $v['payment_kind'] ?? null], $via);
        return $id;
    }

    /** Post a voucher from Voucher Entry, distinguishing freight obligation bookings from paying existing Freight Payable. */
    public static function postManual(array $v, array $entries, array $freight, string $via = 'screen'): int
    {
        if ($via === 'screen' && isset($v['via']) && in_array($v['via'], ['screen', 'agent', 'voice', 'auto', 'import'], true)) {
            $via = (string)$v['via'];
        }
        $ids = DB::arr(array_map(fn($e) => (int)$e[0], $entries));
        $freightRows = DB::all("SELECT l.id, l.name, g.nature, g.name AS group_name
            FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
            WHERE l.id = ANY(?::bigint[]) AND l.name ILIKE '%freight%'", [$ids]);
        if (!$freightRows) return DB::tx(fn() => self::post($v, $entries, [], $via));
        $byLedger = array_column($freightRows, null, 'id');

        // Booking a freight obligation debits a freight expense OR credits a freight payable liability.
        // Paying an already-booked liability only debits Lorry Freight Payable (Current Liabilities) against Bank/Cash.
        $booking = false;
        $dr = $cr = 0;
        foreach ($entries as [$ledger, $amount]) {
            $meta = $byLedger[(int)$ledger] ?? null;
            if (!$meta) continue;
            if ($amount > 0) $dr += $amount;
            else $cr -= $amount;
            if (($meta['nature'] === 'expenses' && $amount > 0) || ($meta['nature'] === 'liabilities' && $amount < 0)) {
                $booking = true;
            }
        }
        if (!$booking) {
            return DB::tx(function () use ($v, $entries, $dr, $via) {
                $id = self::post($v, $entries, [], $via);
                if (!empty($v['po_id']) && !empty($v['source_voucher_id'])) {
                    DB::insert('purchase_bank_allocations', ['voucher_id' => $id, 'source_voucher_id' => (int)$v['source_voucher_id'],
                        'po_id' => (int)$v['po_id'], 'amount' => round($dr, 2)], false);
                }
                return $id;
            });
        }
        $vehicle = V::vehicle(V::str($freight, 'vehicle_no', false, 20));
        $lr = V::str($freight, 'lr_no', false, 60);
        if ($vehicle === null || $lr === null) throw new HttpError('Enter the lorry number and LR number for this freight Voucher', 422);

        return DB::tx(function () use ($v, $entries, $vehicle, $lr, $dr, $cr, $via) {
            $loads = DB::all("SELECT id, po_id, lr_no FROM loads WHERE vehicle_no = ? AND status <> 'rejected' ORDER BY id DESC", [$vehicle]);
            $exact = array_values(array_filter($loads, fn($l) => strcasecmp(trim($l['lr_no'] ?? ''), $lr) === 0));
            $candidates = $exact ?: $loads;
            $poIds = array_unique(array_column($candidates, 'po_id'));
            $poId = count($poIds) === 1 ? (int)reset($poIds) : null;
            $loadId = count($candidates) === 1 ? (int)$candidates[0]['id'] : null;
            $id = self::post($v, $entries, [], $via);
            self::bookFreight($id, $vehicle, $lr, max($dr, $cr), 'mill_cost', $poId, $loadId);
            return $id;
        });
    }

    /** Shared by lorry posting and Voucher Entry. Keyed by load_id and normalized (vehicle_no, lr_no). */
    public static function bookFreight(int $voucherId, string $vehicle, ?string $lr, float $amount, string $paidBy, ?int $poId, ?int $loadId): void
    {
        $vehicle = strtoupper(trim($vehicle));
        $lr = $lr === null ? null : strtoupper(trim($lr));
        if ($lr === '') $lr = null;
        $findExisting = fn() => DB::one("SELECT t.name, v.voucher_no FROM freight_bookings f
            LEFT JOIN vouchers v ON v.id = f.voucher_id LEFT JOIN voucher_types t ON t.id = v.voucher_type_id
            WHERE f.status = 'active' AND (
                (?::bigint IS NOT NULL AND f.load_id = ?)
                OR (?::text IS NOT NULL AND upper(trim(f.vehicle_no)) = ? AND upper(trim(f.lr_no)) = ?)
            )
            ORDER BY f.id LIMIT 1", [$loadId, $loadId, $lr, $vehicle, $lr]);
        $existing = $findExisting();
        if (!$existing) {
            if ($poId !== null && DB::value("SELECT 1 FROM freight_bookings WHERE status = 'active' AND upper(trim(vehicle_no)) = ? AND po_id = ? LIMIT 1", [$vehicle, $poId])) {
                Audit::log('repeat_lorry_trip', 'purchase_order', $poId, null, ['vehicle_no' => $vehicle, 'lr_no' => $lr, 'load_id' => $loadId], 'auto');
            }
            if (DB::one("INSERT INTO freight_bookings (voucher_id, vehicle_no, lr_no, amount, paid_by, po_id, load_id)
                VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING RETURNING id", [$voucherId, $vehicle, $lr, $amount, $paidBy, $poId, $loadId])) return;
        }
        $existing ??= $findExisting();
        $receipt = $lr ? " LR $lr" : '';
        $where = isset($existing['voucher_no']) ? " in {$existing['name']} {$existing['voucher_no']}" : '';
        throw new HttpError("Freight for $vehicle$receipt is already booked$where", 409);
    }

    public static function cancelStandalone(int $voucherId, string $reason): void
    {
        DB::tx(function () use ($voucherId, $reason) {
            if (DB::value('SELECT 1 FROM purchase_payment_discounts WHERE discount_voucher_id = ?', [$voucherId])) {
                throw new HttpError('Cancel the original supplier payment to reverse its cash cutting.', 409);
            }
            $purchase = DB::value('SELECT po_id FROM vouchers WHERE id = ?', [$voucherId]);
            if ($purchase) DB::value('SELECT id FROM purchase_orders WHERE id = ? FOR UPDATE', [$purchase]);
            $invoiceDispatch = DB::value('SELECT dispatch_id FROM vouchers WHERE id = ?', [$voucherId]);
            if ($invoiceDispatch !== null) {
                SalesOrders::cancelInvoice((int)$invoiceDispatch, $voucherId, $reason);
                return;
            }
            $dispatch = DB::one("SELECT order_id FROM dispatches WHERE stock_voucher_id = ? AND status <> 'cancelled'", [$voucherId]);
            if ($dispatch) {
                throw new HttpError('Open the order and cancel the dispatch to return its stock.', 409,
                    ['extra' => ['link' => "/sales/orders/{$dispatch['order_id']}?tab=dispatches"]]);
            }
            $l = DB::one("SELECT l.id, l.vehicle_no, l.status FROM loads l
                JOIN vouchers v ON v.id = ? AND (v.load_id = l.id OR v.id = l.purchase_voucher_id)
                JOIN voucher_types t ON t.id = v.voucher_type_id
                WHERE v.status = 'active' AND (t.base_type = 'Purchase' OR EXISTS (
                    SELECT 1 FROM tds_entries e WHERE e.voucher_id = v.id
                ) OR EXISTS (SELECT 1 FROM freight_bookings f WHERE f.voucher_id = v.id))
                FOR UPDATE OF l", [$voucherId]);
            if (($l['status'] ?? null) === 'posted') {
                throw new HttpError("This voucher belongs to lorry {$l['vehicle_no']}: cancel the lorry posting instead", 409,
                    ['extra' => ['link' => "/purchase/lorries/{$l['id']}"]]);
            }
            $paymentCut = DB::value("SELECT d.discount_voucher_id FROM purchase_payment_discounts d
                JOIN vouchers j ON j.id = d.discount_voucher_id AND j.status = 'active' WHERE d.payment_voucher_id = ?", [$voucherId]);
            if ($paymentCut) self::reverse((int)$paymentCut, $reason);
            self::cancel($voucherId, $reason);
        });
    }

    /** Cancel: stock comes back exactly (moves deleted → balances reversed by trigger), entries kept for history. */
    public static function cancel(int $voucherId, string $reason, bool $allowMilling = false): void
    {
        if (!$allowMilling) {
            $batch = DB::one(
                "SELECT id, batch_no FROM milling_batches
                 WHERE (issue_voucher_id = ? OR output_voucher_id = ?) AND status <> 'cancelled'
                 ORDER BY id LIMIT 1",
                [$voucherId, $voucherId]
            );
            if ($batch) {
                throw new HttpError(
                    "This voucher belongs to milling batch {$batch['batch_no']}: cancel the milling batch instead.",
                    409,
                    ['extra' => ['link' => "/milling/{$batch['id']}"]]
                );
            }
        }
        $count = DB::one("SELECT * FROM stock_counts WHERE status = 'approved' AND (stock_voucher_id = ? OR journal_voucher_id = ?) FOR UPDATE",
            [$voucherId, $voucherId]);
        if ($count) {
            self::reverse((int)$count['stock_voucher_id'], $reason);
            if ($count['journal_voucher_id']) self::reverse((int)$count['journal_voucher_id'], $reason);
            DB::update('stock_counts', (int)$count['id'], ['status' => 'cancelled']);
            Audit::log('cancel', 'stock_count', (int)$count['id'], $count, ['status' => 'cancelled'], 'screen', $reason);
            return;
        }
        self::reverse($voucherId, $reason);
    }

    private static function reverse(int $voucherId, string $reason): void
    {
        $v = DB::one('SELECT * FROM vouchers WHERE id = ? FOR UPDATE', [$voucherId]);
        if (!$v || $v['status'] !== 'active') throw new HttpError('Voucher not found or already cancelled', 404);
        if (DB::value("SELECT 1 FROM purchase_bank_allocations a JOIN vouchers v ON v.id = a.voucher_id
            WHERE a.source_voucher_id = ? AND v.status = 'active' LIMIT 1", [$voucherId])) {
            throw new HttpError('This liability is linked to a posted bank payment. Review that payment before cancelling the liability.', 409);
        }
        $moves = DB::all('SELECT * FROM stock_moves WHERE voucher_id = ?', [$voucherId]);
        DB::exec('DELETE FROM stock_moves WHERE voucher_id = ?', [$voucherId]);
        DB::exec("UPDATE vouchers SET status = 'cancelled' WHERE id = ?", [$voucherId]);
        SupplierDisputes::onVoucherCancelled($voucherId, $reason);
        DB::exec("UPDATE freight_bookings SET status = 'cancelled' WHERE voucher_id = ?", [$voucherId]);
        // H22: Atomically unwind matched bank lines and active payment evidence links while keeping audit history.
        foreach (DB::all('SELECT id, status, suggestion FROM bank_lines WHERE voucher_id = ? FOR UPDATE', [$voucherId]) as $bl) {
            $nextStatus = $bl['suggestion'] ? 'suggested' : 'unmatched';
            $unwindNote = "Voucher {$v['voucher_no']} cancelled: $reason";
            DB::exec("UPDATE bank_lines SET status = ?, voucher_id = NULL, category = NULL,
                review_ledger_id = NULL, review_po_id = NULL, tranche_kg = NULL, allocation_note = NULL,
                last_voucher_id = ?, unwind_note = ?,
                review_record = jsonb_set(COALESCE(review_record, '{}'::jsonb), '{unwound}', ?::jsonb, true)
                WHERE id = ?",
                [$nextStatus, $voucherId, $unwindNote,
                 json_encode(['voucher_id' => $voucherId, 'at' => date(DATE_ATOM), 'reason' => $reason], JSON_THROW_ON_ERROR),
                 $bl['id']]);
            Audit::log('unwind_match', 'bank_line', (int)$bl['id'], ['status' => $bl['status'], 'voucher_id' => $voucherId],
                ['status' => $nextStatus, 'voucher_id' => null], 'screen', $reason);
        }
        $evidence = DB::all('SELECT id, document_id FROM purchase_payment_evidence WHERE voucher_id = ? AND active FOR UPDATE', [$voucherId]);
        if ($evidence) {
            DB::exec('UPDATE purchase_payment_evidence SET active = false, unlinked_at = now(), unlinked_reason = ? WHERE voucher_id = ? AND active',
                [$reason, $voucherId]);
            foreach ($evidence as $ev) {
                Audit::log('unlink_payment_evidence', 'document', (int)$ev['document_id'],
                    ['voucher_id' => $voucherId, 'active' => true], ['voucher_id' => $voucherId, 'active' => false], 'screen', $reason);
            }
        }
        $baseType = DB::value('SELECT base_type FROM voucher_types WHERE id = ?', [$v['voucher_type_id']]);
        if ($baseType === 'Purchase') PurchaseTax::onCancelPurchase($voucherId, $reason);
        if (!empty($v['po_id']) && DB::value('SELECT status FROM purchase_orders WHERE id = ?', [$v['po_id']]) === 'settled') {
            Purchase::recomputeStatus((int)$v['po_id'], false);
        }
        Audit::log('cancel', 'voucher', $voucherId, ['voucher' => $v, 'moves' => $moves], null, 'screen', $reason);
    }

    public static function fy(string $date): string
    {
        $t = strtotime($date);
        $y = (int)date('Y', $t);
        $start = (int)date('n', $t) >= 4 ? $y : $y - 1;
        return sprintf('%d-%02d', $start, ($start + 1) % 100);
    }
}
