<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

final class PurchaseDiscounts
{
    public static function preview(array $po, array $settlement, float $paid, array $in): array
    {
        $mode = $po['cash_discount_mode'];
        $decision = V::oneOf($in, 'cash_discount_decision', ['apply', 'skip', 'stop']);
        $rate = (float)$po['cd_percent'];
        if ($mode === 'off' || $rate <= 0 || $po['payment_terms'] === 'credit') {
            if ($decision === 'apply') throw new HttpError('Cash cutting requires an agreed rate and an immediate, non-credit payment.', 422);
            return ['decision' => null, 'basis' => 0.0, 'percent' => $rate, 'amount' => 0.0, 'ask' => false];
        }
        if ($mode === 'deal' && $decision !== null && DB::value("SELECT 1 FROM deduction_charts
            WHERE po_id = ? AND status = 'approved'", [$po['id']])) {
            throw new HttpError('This deal already has an approved settlement. Review the recorded cash cutting before changing the payment terms.', 409);
        }
        $billed = (float)$settlement['billed'];
        $estimated = max($billed, round((float)$po['qty_kg'] * (float)$po['rate_per_kg'], 2));
        $cap = max(0.0, round($estimated * $rate / 100 - (float)$settlement['cash_discount'], 2));
        $suggested = round($paid * 100 / (100 - $rate), 2);
        $basis = Settlement::money($in, 'cash_discount_basis', false);
        $discount = 0.0;
        if ($decision === 'apply') {
            $basis ??= $suggested;
            if ($basis === null || $basis <= 0 || $basis > $estimated) {
                throw new HttpError('Enter the agreed amount being paid immediately, before cash cutting.', 422);
            }
            $discount = round($basis * $rate / 100, 2);
            if ($discount > $cap) throw new HttpError('Cash cutting exceeds the amount still available on the purchase. Check the basis.', 422);
            if ($discount <= 0) throw new HttpError('This payment has no cash cutting to apply.', 422);
        }
        return ['decision' => $decision, 'basis' => $basis ?? $suggested, 'percent' => $rate, 'amount' => $discount,
            'available' => $cap, 'ask' => $mode === 'payment' && $decision === null && $cap > 0];
    }

    public static function record(int $payment, array $po, string $date, array $discount, ?string $bill): void
    {
        if ($discount['decision'] === null) return;
        $mode = $discount['decision'] === 'stop' ? 'off' : 'payment';
        if ($po['cash_discount_mode'] !== $mode) {
            DB::update('purchase_orders', (int)$po['id'], ['cash_discount_mode' => $mode]);
            DB::exec("UPDATE po_checklist SET status = 'ok', value = ? WHERE po_id = ? AND key = 'cash_discount'",
                [$mode === 'off' ? 'No cash cutting on this deal' : $discount['percent'] . '% on confirmed immediate payments', $po['id']]);
            Audit::log('cash cutting policy', 'purchase_order', (int)$po['id'], ['mode' => $po['cash_discount_mode']],
                ['mode' => $mode, 'payment_voucher_id' => $payment]);
        }
        if ($discount['amount'] === 0.0) return;
        $owner = Auth::id();
        $party = (int)$po['party_ledger_id'];
        $ledger = Books::ledgerId('Cash Cutting Received', 'Indirect Incomes');
        $credit = $discount['amount'];
        $journal = Books::post(['type' => 'Journal', 'date' => $date, 'created_by' => $owner,
            'party_ledger_id' => $party, 'po_id' => $po['id'], 'narration' => "Cash cutting on immediate payment $payment"],
            [[$party, $credit, $bill ? 'agst' : null, $bill], [$ledger, -$credit]], [], 'auto');
        DB::insert('purchase_payment_discounts', ['payment_voucher_id' => $payment, 'discount_voucher_id' => $journal,
            'basis_amount' => $discount['basis'], 'rate_pct' => $discount['percent'], 'amount' => $credit,
            'approved_by' => $owner], false);
    }
}
