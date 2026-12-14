<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;
use App\Core\Audit;
use App\Core\DB;
use App\Core\HttpError;

/** Prepaid AI wallet. Append-only ledger; every paid model call is charged at cost × (1 + margin). */
final class Wallet
{
    public static function state(): array
    {
        $w = DB::one('SELECT * FROM wallet WHERE id = 1');
        $w['available_inr'] = round((float)$w['balance_inr'] - (float)$w['reserved_inr'], 2);
        $w['low'] = $w['available_inr'] <= (float)$w['low_alert_inr'];
        return $w;
    }

    public static function canSpend(): bool
    {
        return self::state()['available_inr'] > 0;
    }

    /** Atomically reserve budget before an outbound paid model call so concurrent calls cannot overspend the wallet. */
    public static function reserve(float $estimateInr): float
    {
        $want = round(max(0.01, $estimateInr), 4);
        return DB::tx(function () use ($want) {
            $w = DB::one('SELECT balance_inr, reserved_inr FROM wallet WHERE id = 1 FOR UPDATE');
            if (!$w) return 0.0;
            $avail = round((float)$w['balance_inr'] - (float)$w['reserved_inr'], 4);
            if ($avail <= 0.0) return 0.0;
            $hold = min($want, $avail);
            DB::exec('UPDATE wallet SET reserved_inr = reserved_inr + ? WHERE id = 1', [$hold]);
            return $hold;
        });
    }

    /** Release a previously reserved wallet hold after the paid model call completes or fails. */
    public static function release(float $reservedInr): void
    {
        if ($reservedInr <= 0.0) return;
        DB::tx(function () use ($reservedInr) {
            DB::exec('UPDATE wallet SET reserved_inr = GREATEST(0, reserved_inr - ?) WHERE id = 1', [round($reservedInr, 4)]);
        });
    }

    /** Cost of one call in USD from the model's price card (per 1M tokens). */
    public static function costUsd(array $model, array $usage): float
    {
        $audioIn = (int)($usage['audio_in'] ?? 0);
        $audioOut = (int)($usage['audio_out'] ?? 0);
        return (((int)$usage['in'] - $audioIn) * (float)$model['in_usd'] + ((int)$usage['out'] - $audioOut) * (float)$model['out_usd']
              + $audioIn * (float)($model['audio_in_usd'] ?? 0) + $audioOut * (float)($model['audio_out_usd'] ?? 0)
              + (int)$usage['cache_read'] * (float)$model['cache_read_usd'] + (int)$usage['cache_write'] * (float)$model['cache_write_usd']) / 1_000_000;
    }

    public static function charge(int $callId, float $costUsd, string $note): float
    {
        if ($costUsd <= 0) return 0.0;
        return DB::tx(function () use ($callId, $costUsd, $note) {
            $w = DB::one('SELECT * FROM wallet WHERE id = 1 FOR UPDATE');
            $inr = round($costUsd * (float)$w['usd_to_inr'] * (1 + (float)$w['margin_pct'] / 100), 4);
            $bal = round((float)$w['balance_inr'] - $inr, 4);
            DB::exec('UPDATE wallet SET balance_inr = ? WHERE id = 1', [$bal]);
            DB::insert('wallet_ledger', ['kind' => 'ai_charge', 'amount_inr' => -$inr, 'balance_after' => $bal, 'call_id' => $callId, 'note' => $note]);
            DB::exec('UPDATE ai_model_calls SET charge_inr = ? WHERE id = ?', [$inr, $callId]);
            if ($bal <= (float)$w['low_alert_inr'] && $bal + $inr > (float)$w['low_alert_inr']) {
                \App\Core\Notify::send('wallet_low', 'AI wallet is low', 'Balance ₹' . number_format($bal, 2) . '. Top up to keep the AI agent running.', 'warn', '/settings/wallet');
            }
            return $inr;
        });
    }

    /** Manual top-up by Kynetropo (receipt / UTR) or a verified Razorpay payment. */
    public static function credit(float $amount, string $method, ?string $receipt, ?string $rzpOrder = null, ?string $rzpPayment = null): array
    {
        if ($amount <= 0) throw new HttpError('Amount must be more than zero', 422);
        return DB::tx(function () use ($amount, $method, $receipt, $rzpOrder, $rzpPayment) {
            $uid = null; try { $uid = Auth::id(); } catch (\Throwable) {}
            $tid = DB::insert('wallet_topups', ['method' => $method, 'amount_inr' => $amount, 'status' => 'paid', 'receipt_no' => $receipt,
                'rzp_order_id' => $rzpOrder, 'rzp_payment_id' => $rzpPayment, 'entered_by' => $uid, 'paid_at' => date('c')]);
            self::appendTopup($tid, (string)$amount, $method, $receipt, $uid);
            return self::state();
        });
    }

    public static function creditRazorpay(int $id, string $paymentId): void
    {
        DB::tx(function () use ($id, $paymentId) {
            $paid = DB::one("UPDATE wallet_topups SET status = 'paid', rzp_payment_id = ?, receipt_no = ?, paid_at = now()
                WHERE id = ? AND method = 'razorpay' AND status = 'pending' RETURNING amount_inr",
                [$paymentId, $paymentId, $id]);
            if (!$paid) return;
            self::appendTopup($id, (string)$paid['amount_inr'], 'razorpay', $paymentId, null);
            Audit::log('pay', 'wallet_topup', $id, ['status' => 'pending'], ['status' => 'paid'], 'system');
        });
    }

    private static function appendTopup(int $id, string $amount, string $method, ?string $receipt, ?int $userId): void
    {
        $balance = DB::value('UPDATE wallet SET balance_inr = balance_inr + ? WHERE id = 1 RETURNING balance_inr', [$amount]);
        DB::insert('wallet_ledger', ['kind' => 'topup', 'amount_inr' => $amount, 'balance_after' => $balance,
            'topup_id' => $id, 'note' => ucfirst($method) . ($receipt ? " - $receipt" : ''), 'by_user' => $userId]);
    }

    public static function usage(int $days = 30): array
    {
        return [
            'by_day' => DB::all("SELECT date(at) AS day, SUM(charge_inr) AS inr, COUNT(*) AS calls FROM ai_model_calls WHERE at > now() - (? || ' days')::interval GROUP BY 1 ORDER BY 1", [$days]),
            'by_task' => DB::all("SELECT task, SUM(charge_inr) AS inr, COUNT(*) AS calls, SUM(input_tokens) AS input, SUM(output_tokens) AS output, SUM(cache_read_tokens) AS cached FROM ai_model_calls WHERE at > now() - (? || ' days')::interval GROUP BY 1 ORDER BY 2 DESC", [$days]),
            'by_model' => DB::all("SELECT m.label, SUM(c.charge_inr) AS inr, COUNT(*) AS calls, SUM(CASE WHEN c.ok THEN 0 ELSE 1 END) AS failed FROM ai_model_calls c LEFT JOIN ai_models m ON m.id = c.model_id WHERE c.at > now() - (? || ' days')::interval GROUP BY 1 ORDER BY 2 DESC", [$days]),
            'cache_saved_tokens' => (int)DB::value("SELECT COALESCE(SUM(cache_read_tokens),0) FROM ai_model_calls WHERE at > now() - (? || ' days')::interval", [$days]),
            'ledger' => DB::all('SELECT at, kind, amount_inr, balance_after, note FROM wallet_ledger ORDER BY id DESC LIMIT 50'),
        ];
    }
}
