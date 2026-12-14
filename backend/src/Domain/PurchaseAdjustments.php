<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\V;

/** An approved reduction on a later invoice. The reduced invoice itself books the credit. */
final class PurchaseAdjustments
{
    private const KINDS = ['resale_profit_credit', 'rate_credit', 'quality_offset', 'other'];

    private static function authorize(?array $user = null): void
    {
        if (!Auth::is('manager') || ($user !== null && (int)($user['id'] ?? 0) !== Auth::id())) {
            throw new HttpError('Ask the owner or manager to review purchase credits.', 403);
        }
    }

    public static function listForPo(int $poId): array
    {
        self::authorize();
        return DB::all('SELECT * FROM po_rate_adjustments WHERE po_id = ? ORDER BY id DESC', [$poId]);
    }

    public static function listForSupplier(int $ledgerId): array
    {
        self::authorize();
        return DB::all('SELECT a.*, p.ref_no FROM po_rate_adjustments a JOIN purchase_orders p ON p.id = a.po_id
            WHERE a.party_ledger_id = ? ORDER BY a.id DESC', [$ledgerId]);
    }

    /** Shared calculation for the confirmation card and the locked save. */
    public static function terms(array $in, array $po): array
    {
        $rate = (float)$po['rate_per_kg'];
        $kind = V::oneOf($in, 'kind', self::KINDS, 'resale_profit_credit');
        $resold = V::num($in, 'resold_kg', false, 0.001);
        $resaleRate = V::num($in, 'resale_rate', false, 0.0001);
        $target = V::num($in, 'target_kg', false, 0.001);
        $adjusted = V::num($in, 'adjusted_rate_per_kg', false, 0.0001);
        $credit = Settlement::money($in, 'profit_credit_inr', false);
        if (($resold === null) !== ($resaleRate === null)) {
            throw new HttpError('Enter both the resale quantity and resale rate, or just the agreed credit.', 422);
        }
        foreach ([$resold, $target] as $kg) {
            if ($kg !== null && ($kg > (float)$po['qty_kg'] || round($kg, 3) !== $kg)) {
                throw new HttpError('Enter a quantity within the purchase order, in kg to three decimal places.', 422);
            }
        }
        if ($resold !== null) {
            if ($resaleRate >= 100000000 || round($resaleRate, 4) !== $resaleRate) {
                throw new HttpError('Check the resale rate per kg. Enter up to four decimal places.', 422);
            }
            $profit = round($resold * round($resaleRate - $rate, 4), 2);
            if ($credit !== null && $credit !== $profit) {
                throw new HttpError('The credit differs from the resale profit. Check the quantity and rates.', 422);
            }
            $credit = $profit;
        }
        if (!$credit || $credit <= 0 || $credit >= 1000000000000) {
            throw new HttpError('Enter a positive supplier credit or a resale above the agreed rate.', 422);
        }
        if ($target !== null) {
            $computed = round($rate - $credit / $target, 4);
            if ($adjusted !== null && round(abs($computed - $adjusted), 4) > 0.05) {
                throw new HttpError('The adjusted rate does not agree with the credit and target quantity.', 422);
            }
            $adjusted ??= $computed;
        }
        if ($adjusted !== null && ($adjusted <= 0 || $adjusted >= $rate || round($adjusted, 4) !== $adjusted)) {
            throw new HttpError('Enter an adjusted rate above zero and below the agreed rate, to four decimal places.', 422);
        }
        return ['kind' => $kind, 'resold_kg' => $resold, 'resale_rate' => $resaleRate, 'profit_credit_inr' => $credit,
            'target_kg' => $target, 'adjusted_rate_per_kg' => $adjusted, 'remaining_credit_inr' => $credit,
            'reason' => V::str($in, 'reason', true, 1000)];
    }

    public static function create(array $in, array $user): array
    {
        self::authorize($user);
        return DB::tx(function () use ($in, $user) {
            $poId = V::int($in, 'po_id');
            $po = DB::one('SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE', [$poId])
                ?? throw new HttpError('Purchase order not found.', 404);
            if (!in_array($po['status'], ['open', 'complete'], true)) {
                throw new HttpError('Choose an open purchase order or one awaiting settlement.', 409);
            }
            if (isset($in['party_ledger_id']) && (int)$in['party_ledger_id'] !== (int)$po['party_ledger_id']) {
                throw new HttpError('Check the supplier on the purchase order.', 422);
            }
            $row = self::terms($in, $po) + ['po_id' => $poId, 'party_ledger_id' => $po['party_ledger_id'],
                'created_by' => $user['id'], 'approved_by' => $user['id'], 'approved_at' => date('c')];
            $id = DB::insert('po_rate_adjustments', $row);
            Audit::log('create', 'po_rate_adjustment', $id, null, $row, ($in['via'] ?? '') === 'agent' ? 'agent' : 'screen');
            self::refreshChecks($poId);
            return DB::one('SELECT * FROM po_rate_adjustments WHERE id = ?', [$id]);
        });
    }

    public static function cancel(int $id, array $user, string $reason): array
    {
        self::authorize($user);
        $reason = V::str(['reason' => $reason], 'reason', true, 1000);
        return DB::tx(function () use ($id, $reason) {
            $row = self::locked($id);
            if (!in_array($row['status'], ['active', 'partially_applied'], true)) {
                throw new HttpError('Only unused credit can be cancelled.', 409);
            }
            DB::update('po_rate_adjustments', $id, ['status' => 'cancelled']);
            Audit::log('cancel', 'po_rate_adjustment', $id, $row, ['status' => 'cancelled'], 'screen', $reason);
            self::refreshChecks((int)$row['po_id']);
            return ['status' => 'cancelled'] + $row;
        });
    }

    /** Refresh existing discrepancies without posting any waiting lorry from an adjustment screen. */
    private static function refreshChecks(int $poId): void
    {
        DB::exec('UPDATE purchase_orders SET last_activity_at = now() WHERE id = ?', [$poId]);
        foreach (DB::all("SELECT l.id FROM loads l WHERE l.po_id = ? AND l.status = ANY(?::text[])
                AND (l.bill_rate_per_kg IS NOT NULL OR EXISTS (SELECT 1 FROM load_evidence e
                    WHERE e.load_id = l.id AND e.kind = 'proforma' AND e.document_id IS NOT NULL))
                ORDER BY l.id", [$poId, DB::arr(Loads::CHECKABLE)]) as $load) {
            Loads::crossCheck((int)$load['id'], false);
        }
    }

    public static function matchingAdjustment(int $poId, float $billedRate, float $qtyKg, ?int $loadId = null): ?array
    {
        if ($billedRate <= 0 || $qtyKg <= 0) return null;
        $rows = DB::all("SELECT a.*, p.rate_per_kg, u.credit_used_inr AS used_here
            FROM po_rate_adjustments a JOIN purchase_orders p ON p.id = a.po_id AND p.party_ledger_id = a.party_ledger_id
            LEFT JOIN po_rate_adjustment_applications u ON u.adjustment_id = a.id AND u.load_id = ?
            WHERE a.po_id = ? AND p.rate_per_kg > ?
                AND (u.load_id IS NOT NULL OR (a.status IN ('active','partially_applied') AND a.remaining_credit_inr > 0))
            ORDER BY u.load_id NULLS LAST, a.id", [$loadId, $poId, $billedRate]);
        $best = null;
        $priority = 0;
        foreach ($rows as $row) {
            $credit = round(round((float)$row['rate_per_kg'] - $billedRate, 4) * $qtyKg, 2);
            $left = (float)($row['used_here'] ?? $row['remaining_credit_inr']);
            $sameRate = $row['adjusted_rate_per_kg'] !== null
                && round(abs((float)$row['adjusted_rate_per_kg'] - $billedRate), 4) <= 0.05;
            // A rate tolerance cannot authorize a second full tranche against a partly spent credit.
            $tolerance = $sameRate ? max(100, round(0.05 * $qtyKg, 2)) : 100;
            if ($credit <= 0 || $credit > $left + $tolerance) continue;
            $rank = $row['used_here'] !== null ? 4 : ($sameRate ? 3 : (abs($credit - $left) <= 100 ? 2 : 1));
            if ($rank <= $priority) continue;
            $priority = $rank;
            $best = $row + ['credit_used_inr' => min($left, $credit),
                'note' => 'Rate ' . Fmt::inr($billedRate, 2) . '/kg matches approved credit adjustment #' . $row['id']
                    . ' (' . Fmt::inr((float)$row['profit_credit_inr'], 2) . ').'];
        }
        return $best;
    }

    private static function locked(int $id): array
    {
        DB::value('SELECT p.id FROM purchase_orders p JOIN po_rate_adjustments a ON a.po_id = p.id WHERE a.id = ? FOR UPDATE OF p', [$id]);
        return DB::one('SELECT * FROM po_rate_adjustments WHERE id = ? FOR UPDATE', [$id])
            ?? throw new HttpError('Purchase credit not found.', 404);
    }

    public static function markApplied(int $adjustmentId, int $loadId, float $creditUsedInr): void
    {
        if (!Auth::seesMoney()) throw new HttpError('Only accounts staff can apply a purchase credit.', 403);
        DB::tx(function () use ($adjustmentId, $loadId, $creditUsedInr) {
            $row = self::locked($adjustmentId);
            $load = DB::one('SELECT po_id, status FROM loads WHERE id = ? FOR UPDATE', [$loadId]);
            if (!$load || $load['po_id'] !== $row['po_id'] || $load['status'] !== 'posted') {
                throw new HttpError('Apply the credit to a posted lorry on the same purchase order.', 409);
            }
            $used = round($creditUsedInr, 2);
            $prior = DB::one('SELECT * FROM po_rate_adjustment_applications WHERE load_id = ?', [$loadId]);
            if ($prior && (int)$prior['adjustment_id'] === $adjustmentId && (float)$prior['credit_used_inr'] === $used) return;
            $left = round((float)$row['remaining_credit_inr'] - $used, 2);
            if ($prior || $used <= 0 || $left < 0 || !in_array($row['status'], ['active', 'partially_applied'], true)) {
                throw new HttpError('The available supplier credit changed. Check the lorry again.', 409);
            }
            DB::insert('po_rate_adjustment_applications', ['adjustment_id' => $adjustmentId, 'load_id' => $loadId, 'credit_used_inr' => $used], false);
            $change = ['remaining_credit_inr' => $left, 'applied_load_id' => $loadId, 'status' => $left <= 0.01 ? 'applied' : 'partially_applied'];
            DB::update('po_rate_adjustments', $adjustmentId, $change);
            Audit::log('apply', 'po_rate_adjustment', $adjustmentId, $row, $change + ['credit_used_inr' => $used], 'auto');
        });
    }

    /** Called inside the owner’s lorry cancellation transaction, before checking the reopened bill. */
    public static function restoreForLoad(int $loadId, string $reason): void
    {
        $part = DB::one('SELECT * FROM po_rate_adjustment_applications WHERE load_id = ?', [$loadId]);
        if (!$part) return;
        $id = (int)$part['adjustment_id'];
        $row = self::locked($id);
        DB::exec('DELETE FROM po_rate_adjustment_applications WHERE load_id = ?', [$loadId]);
        $last = DB::value('SELECT load_id FROM po_rate_adjustment_applications WHERE adjustment_id = ? ORDER BY applied_at DESC, load_id DESC LIMIT 1', [$id]);
        $change = ['remaining_credit_inr' => round((float)$row['remaining_credit_inr'] + (float)$part['credit_used_inr'], 2),
            'applied_load_id' => $last, 'status' => $row['status'] === 'cancelled' ? 'cancelled' : ($last ? 'partially_applied' : 'active')];
        DB::update('po_rate_adjustments', $id, $change);
        Audit::log('restore', 'po_rate_adjustment', $id, $row, $change + ['reversed_load_id' => $loadId], 'screen', $reason);
    }
}
