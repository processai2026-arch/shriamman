<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

/** Agreed recoveries awaiting receipt or a later bill adjustment. Never creates a second book entry. */
final class SupplierDisputes
{
    private const PENDING = ['agreed_pending_receipt', 'partially_settled'];

    private static function authorize(array $user): void
    {
        if (!Auth::is('manager') || (int)($user['id'] ?? 0) !== Auth::id()) {
            throw new HttpError('Ask the owner or manager to change a supplier dispute.', 403);
        }
    }

    public static function list(?int $ledgerId = null, ?string $status = null): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Ask accounts to review supplier disputes.', 403);
        $statuses = match ($status) {
            null, 'all' => [...self::PENDING, 'settled', 'cancelled'],
            'pending' => self::PENDING,
            default => [V::oneOf(['status' => $status], 'status', [...self::PENDING, 'settled', 'cancelled'])],
        };
        return DB::all("SELECT d.*, l.name AS supplier, p.ref_no, x.vehicle_no,
                CASE WHEN d.status IN ('settled','cancelled') THEN 0 ELSE d.amount_inr - d.settled_amount_inr END AS pending_inr
            FROM supplier_disputes d JOIN ledgers l ON l.id = d.party_ledger_id
            LEFT JOIN purchase_orders p ON p.id = d.po_id LEFT JOIN loads x ON x.id = d.load_id
            WHERE (?::bigint IS NULL OR d.party_ledger_id = ?) AND d.status = ANY(?::text[])
            ORDER BY d.id DESC", [$ledgerId, $ledgerId, DB::arr($statuses)]);
    }

    public static function create(array $in, array $user): array
    {
        self::authorize($user);
        return DB::tx(function () use ($in, $user) {
            $party = V::int($in, 'party_ledger_id');
            $amount = Settlement::money($in, 'amount_inr');
            if ($amount <= 0 || $amount >= 1000000000000) throw new HttpError('Enter a positive dispute amount within the limit.', 422);
            $po = V::int($in, 'po_id', false);
            $load = V::int($in, 'load_id', false);
            $claim = V::int($in, 'exception_id', false);
            if ($claim !== null) {
                $ex = DB::one('SELECT e.*, COALESCE(e.po_id, x.po_id) AS deal FROM exceptions e LEFT JOIN loads x ON x.id = e.load_id
                    WHERE e.id = ?', [$claim]);
                if (!$ex || !$ex['deal'] || ($po !== null && $po !== $ex['deal']) || ($load !== null && $load !== $ex['load_id'])) {
                    throw new HttpError('Choose a claim from the same purchase order and lorry.', 422);
                }
                $po = (int)$ex['deal'];
                $load = $ex['load_id'];
            }
            if ($load !== null) {
                $deal = DB::value("SELECT po_id FROM loads WHERE id = ? AND status <> 'rejected'", [$load]);
                if (!$deal || ($po !== null && $po !== $deal)) throw new HttpError('Choose a lorry from this purchase order.', 422);
                $po = (int)$deal;
            }
            if ($po !== null && !DB::value("SELECT id FROM purchase_orders WHERE id = ? AND party_ledger_id = ?
                    AND status NOT IN ('draft','cancelled') FOR UPDATE", [$po, $party])) {
                throw new HttpError('Choose a purchase order for this supplier.', 422);
            }
            if (!DB::value("SELECT l.id FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                    WHERE l.id = ? AND l.is_active AND g.name = 'Sundry Creditors' FOR SHARE OF l", [$party])) {
                throw new HttpError('Choose an active supplier under Sundry Creditors.', 422);
            }
            if ($claim !== null) {
                $current = DB::one('SELECT status, voucher_id FROM exceptions WHERE id = ? FOR UPDATE', [$claim]);
                if (!in_array($current['status'], ['open', 'deferred'], true) || $current['voucher_id']
                    || DB::value("SELECT 1 FROM supplier_disputes WHERE exception_id = ? AND status <> 'cancelled'", [$claim])) {
                    throw new HttpError('This claim is already decided, booked or tracked. Review the existing recovery.', 409);
                }
            }
            $row = ['party_ledger_id' => $party, 'po_id' => $po, 'load_id' => $load, 'exception_id' => $claim,
                'amount_inr' => $amount, 'reason' => V::str($in, 'reason', false, 1000) ?? 'Agreed supplier dispute', 'created_by' => $user['id']];
            $id = DB::insert('supplier_disputes', $row);
            Audit::log('create', 'supplier_dispute', $id, null, $row, ($in['via'] ?? '') === 'agent' ? 'agent' : 'screen');
            if ($po) Purchase::recomputeStatus($po, false);
            return DB::one('SELECT * FROM supplier_disputes WHERE id = ?', [$id]);
        });
    }

    private static function pending(int $id): array
    {
        DB::value('SELECT p.id FROM purchase_orders p JOIN supplier_disputes d ON d.po_id = p.id WHERE d.id = ? FOR UPDATE OF p', [$id]);
        $row = DB::one('SELECT * FROM supplier_disputes WHERE id = ? FOR UPDATE', [$id])
            ?? throw new HttpError('Supplier dispute not found.', 404);
        if (!in_array($row['status'], self::PENDING, true)) throw new HttpError('This supplier dispute is already closed.', 409);
        return $row;
    }

    public static function settle(int $id, array $in, array $user): array
    {
        self::authorize($user);
        return DB::tx(function () use ($id, $in, $user) {
            $method = V::oneOf($in, 'method', ['receipt', 'next_bill_offset'], 'receipt');
            $voucher = V::int($in, 'settlement_voucher_id', false);
            $note = V::str($in, 'settlement_note', false, 1000) ?? V::str($in, 'note', false, 1000)
                ?? ($method === 'receipt' ? 'Received from supplier' : 'Adjusted on the next bill');
            if ($voucher !== null) DB::value('SELECT id FROM vouchers WHERE id = ? FOR UPDATE', [$voucher]);
            $row = self::pending($id);
            $left = round((float)$row['amount_inr'] - (float)$row['settled_amount_inr'], 2);
            $expected = Settlement::money($in, 'expected_pending_inr', false);
            if ($expected !== null && $expected !== $left) throw new HttpError('This dispute changed. Refresh the outstanding amount.', 409);
            $amount = Settlement::money($in, 'amount_inr', false) ?? Settlement::money($in, 'settled_amount_inr', false) ?? $left;
            if ($amount <= 0 || $amount > $left) throw new HttpError('Enter a positive amount up to the balance of this dispute.', 422);
            if ($voucher !== null) self::validateVoucher($voucher, $row, $method, $amount);
            DB::insert('supplier_dispute_settlements', ['dispute_id' => $id, 'voucher_id' => $voucher,
                'amount_inr' => $amount, 'method' => $method, 'note' => $note, 'created_by' => $user['id']]);
            $closed = round($left - $amount, 2) <= 0.01;
            $change = ['settled_amount_inr' => round((float)$row['settled_amount_inr'] + $amount, 2),
                'status' => $closed ? 'settled' : 'partially_settled', 'settled_at' => $closed ? date('c') : null,
                'settlement_voucher_id' => $voucher, 'settlement_note' => $note];
            DB::update('supplier_disputes', $id, $change);
            Audit::log('settle', 'supplier_dispute', $id, $row, $change + ['method' => $method, 'received_inr' => $amount],
                ($in['via'] ?? '') === 'agent' ? 'agent' : 'screen', $note);
            if ($row['po_id']) Purchase::recomputeStatus((int)$row['po_id'], false);
            return $change + $row;
        });
    }

    private static function validateVoucher(int $voucher, array $row, string $method, float $amount): void
    {
        $proof = DB::one("SELECT t.base_type, sum(e.amount) AS amount FROM vouchers v
            JOIN voucher_types t ON t.id = v.voucher_type_id JOIN voucher_entries e ON e.voucher_id = v.id
            WHERE v.id = ? AND v.status = 'active' AND e.ledger_id = ? GROUP BY t.base_type", [$voucher, $row['party_ledger_id']]);
        $types = $method === 'receipt' ? ['Receipt'] : ['Purchase', 'Debit Note', 'Credit Note', 'Journal'];
        if (!$proof || !in_array($proof['base_type'], $types, true) || ($method === 'receipt' && $proof['amount'] >= 0)) {
            throw new HttpError('Choose a posted receipt or bill adjustment for this supplier.', 422);
        }
        $used = DB::one('SELECT COALESCE(sum(amount_inr),0) AS total, bool_or(dispute_id = ?) AS repeated
            FROM supplier_dispute_settlements WHERE voucher_id = ?', [$row['id'], $voucher]);
        if ($used['repeated'] || round((float)$used['total'] + $amount, 2) > abs((float)$proof['amount'])) {
            throw new HttpError('This voucher is already used or does not cover the settlement.', 409);
        }
    }

    public static function cancel(int $id, array $user, string $reason): array
    {
        self::authorize($user);
        $reason = V::str(['reason' => $reason], 'reason', true, 1000);
        return DB::tx(function () use ($id, $reason) {
            $row = self::pending($id);
            $change = ['status' => 'cancelled', 'settlement_note' => $reason];
            DB::update('supplier_disputes', $id, $change);
            Audit::log('cancel', 'supplier_dispute', $id, $row, $change, 'screen', $reason);
            if ($row['po_id']) Purchase::recomputeStatus((int)$row['po_id'], false);
            return $change + $row;
        });
    }

    /** Called by Books in the cancellation transaction. Keep the instalment history for audit. */
    public static function onVoucherCancelled(int $voucherId, string $reason): void
    {
        foreach (DB::all("SELECT d.*, s.amount_inr AS reversed FROM supplier_dispute_settlements s
                JOIN supplier_disputes d ON d.id = s.dispute_id WHERE s.voucher_id = ? ORDER BY d.id FOR UPDATE OF d", [$voucherId]) as $row) {
            $settled = round((float)$row['settled_amount_inr'] - (float)$row['reversed'], 2);
            $last = DB::one("SELECT s.voucher_id, s.note FROM supplier_dispute_settlements s LEFT JOIN vouchers v ON v.id = s.voucher_id
                WHERE s.dispute_id = ? AND (s.voucher_id IS NULL OR v.status = 'active') ORDER BY s.id DESC LIMIT 1", [$row['id']]);
            $change = ['settled_amount_inr' => $settled, 'settled_at' => null, 'settlement_voucher_id' => $last['voucher_id'] ?? null,
                'settlement_note' => $last['note'] ?? null, 'status' => $row['status'] === 'cancelled' ? 'cancelled'
                    : ($settled > 0 ? 'partially_settled' : 'agreed_pending_receipt')];
            DB::update('supplier_disputes', (int)$row['id'], $change);
            Audit::log('reverse settlement', 'supplier_dispute', (int)$row['id'], $row, $change, 'auto', $reason);
            if ($row['po_id']) Purchase::recomputeStatus((int)$row['po_id'], false);
        }
    }
}
