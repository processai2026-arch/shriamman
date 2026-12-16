<?php
declare(strict_types=1);

namespace App\Domain;

use App\Ai\PurchaseOrderResolver;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

/** Resolve and record a payment the mill has already made. */
final class PurchasePayment
{
    /** Orders a payment can be booked against, by vendor, commodity, grade or Ref, with their balance. Empty when none of these is given. */
    public static function options(array $in): array
    {
        $ref = V::int($in, 'ref_no', false);
        $amount = V::num($in, 'amount', false, 0.01);
        $named = array_filter(array_intersect_key($in, array_flip(['vendor', 'ref_no', 'commodity', 'grade'])), fn($v) => $v !== null && $v !== '');
        if (!$named) return [];
        $orders = array_column(PurchaseOrderResolver::find($named, PurchaseOrderResolver::PAYABLE, 500), null, 'id');
        $parties = array_column($orders, 'party', 'party_ledger_id');
        asort($parties);
        $matches = [];
        foreach (array_slice($parties, 0, 15, true) as $partyId => $party) {
            foreach (Settlement::openFor((int)$partyId) as $deal) {
                $order = $orders[(int)$deal['id']] ?? null;
                if ($order === null) continue;
                $matches[] = $deal + ['party_ledger_id' => (int)$partyId, 'party' => $party, 'label' => $order['label'], 'fuzzy' => $order['fuzzy'],
                    'balance_matches' => $amount !== null && abs($amount - (float)$deal['balance']) < 0.005];
            }
        }
        if ($ref === null && count($matches) > 1) {
            $equal = array_values(array_filter($matches, fn($deal) => $deal['balance_matches']));
            if ($equal) return array_slice($equal, 0, 15);
        }
        return array_slice($matches, 0, 15);
    }

    public static function account(int $id): array
    {
        return DB::one("SELECT l.id, l.name FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
            WHERE l.id = ? AND l.is_active AND g.name IN ('Bank Accounts','Bank OD A/c','Cash-in-Hand')", [$id])
            ?? throw new HttpError('Choose the bank or cash ledger used for this payment.', 422);
    }

    public static function accounts(): array
    {
        return DB::all("SELECT l.id, l.name FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
            WHERE l.is_active AND g.name IN ('Bank Accounts','Bank OD A/c','Cash-in-Hand') ORDER BY l.name");
    }

    public static function post(array $in): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Ask the owner or accounts staff to record the payment.', 403);
        $deal = V::int($in, 'po_id');
        $party = V::int($in, 'party_ledger_id');
        $account = self::account(V::int($in, 'bank_ledger_id'));
        $amount = Settlement::money($in, 'amount');
        $date = V::date($in, 'voucher_date');
        $reference = V::str($in, 'payment_reference', true, 100);
        $document = V::int($in, 'document_id', false);
        $kind = V::oneOf($in, 'payment_kind', ['advance', 'final']);
        if ($amount <= 0 || $kind === null) throw new HttpError('Give the payment amount and whether it was an advance or final payment.', 422);
        return DB::tx(function () use ($in, $deal, $party, $account, $amount, $date, $reference, $kind, $document) {
            if ($document !== null) {
                if (!DB::value("SELECT id FROM documents WHERE id = ? AND uploaded_by = ? AND status = 'read'
                    AND doc_type = 'supplier_payment_voucher' AND evidence_superseded_at IS NULL FOR UPDATE", [$document, Auth::id()])) {
                    throw new HttpError('The payment evidence is no longer available. Review the current voucher.', 409);
                }
                if (DB::value('SELECT 1 FROM purchase_payment_evidence WHERE document_id = ? AND active', [$document])) {
                    throw new HttpError('This document is already linked to a payment voucher.', 409);
                }
            }
            DB::value("SELECT pg_advisory_xact_lock(hashtext('purchase_payment_reference'), hashtext(?))", [$account['id'] . '|' . mb_strtolower($reference)]);
            $existing = DB::one("SELECT v.id FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = ?
                WHERE v.status = 'active' AND t.base_type = 'Payment' AND (lower(v.narration) = lower(?)
                    OR (v.voucher_date = ? AND e.amount = ? AND v.party_ledger_id = ? AND strpos(lower(v.narration), lower(?)) > 0))
                LIMIT 1", [$account['id'], "Payment reference $reference", $date, -$amount, $party, $reference]);
            if ($existing) throw new HttpError('A payment with this reference is already recorded. Review the existing voucher.', 409);
            $id = Settlement::postTransfer(['type' => 'Payment', 'date' => $date,
                'narration' => "Payment reference $reference", 'created_by' => Auth::id(), 'via' => 'agent'],
                [[$party, $amount, $kind === 'advance' ? 'advance' : 'on_account'], [(int)$account['id'], -$amount]],
                ['po_id' => $deal, 'payment_kind' => $kind, 'override_reason' => $in['override_reason'] ?? null]
                + array_intersect_key($in, array_flip(['cash_discount_decision','cash_discount_basis','expected_cash_cutting'])));
            if ($document !== null) DB::insert('purchase_payment_evidence', ['document_id' => $document, 'voucher_id' => $id], false);
            return ['id' => $id, 'voucher_no' => DB::value('SELECT voucher_no FROM vouchers WHERE id = ?', [$id])];
        });
    }
}
