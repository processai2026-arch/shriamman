<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Notify;

final class WalletTopups
{
    public function __construct(private readonly Razorpay $razorpay = new Razorpay()) {}

    public static function overview(): array
    {
        $settings = RazorpaySettings::active();
        return Wallet::state() + [
            'online_mode' => $settings['mode'] ?? null,
            'topups' => DB::all('SELECT id, method, amount_inr, status, receipt_no, rzp_order_id, rzp_payment_id,
                entered_by, created_at, paid_at, rzp_mode FROM wallet_topups ORDER BY id DESC LIMIT 20'),
        ];
    }

    public function create(mixed $amount): array
    {
        $user = Auth::user();
        if ($user['role'] !== 'owner') throw new HttpError('Ask the owner to add money online.', 403);
        $value = is_numeric($amount) ? (float)$amount : 0;
        if (!is_finite($value) || $value < 100 || $value > 50000 || round($value, 2) !== $value) {
            throw new HttpError('Enter an amount from ₹100 to ₹50,000, with up to two decimal places.', 422);
        }
        $paise = (int)round($value * 100);
        [$id, $settings] = DB::tx(function () use ($user, $value) {
            $settings = RazorpaySettings::active(lock: true);
            if (!$settings) throw new HttpError('Online top-ups are unavailable. Ask Kynetropo to add money.', 503);
            $id = DB::insert('wallet_topups', ['method' => 'razorpay', 'amount_inr' => $value,
                'rzp_settings_id' => $settings['id'], 'rzp_mode' => $settings['mode'], 'entered_by' => $user['id']]);
            Audit::log('create', 'wallet_topup', $id, null, ['status' => 'pending', 'amount_inr' => $value]);
            return [$id, $settings];
        });

        try {
            $url = rtrim((string)\env('PUBLIC_APP_URL', 'https://amman.kynetropo.com'), '/');
            $link = $this->razorpay->createLink(self::apiKeys($settings), [
                'amount' => $paise, 'currency' => 'INR', 'accept_partial' => false, 'reference_id' => (string)$id,
                'description' => 'Shri Amman Dhall Mill AI wallet top-up',
                'callback_url' => $url . '/api/wallet/return', 'callback_method' => 'get',
            ]);
            $linkId = self::identifier($link['id'] ?? null, 'plink');
            $shortUrl = $link['short_url'] ?? null;
            if ($linkId === null || !is_string($shortUrl) || !str_starts_with($shortUrl, 'https://')
                || !filter_var($shortUrl, FILTER_VALIDATE_URL)) {
                throw new HttpError('Razorpay did not send a payment link. Please try again.', 502);
            }
        } catch (HttpError $e) {
            DB::tx(function () use ($id) {
                if (DB::exec("UPDATE wallet_topups SET status = 'failed' WHERE id = ? AND rzp_link_id IS NULL AND status = 'pending'", [$id])) {
                    Audit::log('fail', 'wallet_topup', $id, ['status' => 'pending'], ['status' => 'failed'], 'system', 'Payment link could not be created.');
                }
            });
            throw $e;
        }

        DB::tx(function () use ($id, $linkId) {
            DB::update('wallet_topups', $id, ['rzp_link_id' => $linkId]);
            Audit::log('link', 'wallet_topup', $id);
        });
        return ['id' => $id, 'url' => $shortUrl];
    }

    public function callback(array $query): string
    {
        $linkId = self::identifier($query['razorpay_payment_link_id'] ?? null, 'plink');
        $reference = self::reference($query['razorpay_payment_link_reference_id'] ?? null);
        $status = $query['razorpay_payment_link_status'] ?? null;
        $paymentId = $query['razorpay_payment_id'] ?? '';
        if ($linkId === null || $reference === null || !is_string($status) || !preg_match('/^[a-z_]{1,24}$/D', $status)
            || ($paymentId !== '' && self::identifier($paymentId, 'pay') === null) || ($status === 'paid' && $paymentId === '')) {
            throw self::badSignature();
        }
        $topup = self::find($reference, $linkId);
        $settings = self::topupSettings($topup);
        if (!$settings || !self::signed("$linkId|$reference|$status|$paymentId", $query['razorpay_signature'] ?? null,
            RazorpaySettings::key($settings, 'key_secret'))) {
            throw self::badSignature();
        }
        if ($topup['status'] !== 'pending') return $topup['status'];
        $link = $this->razorpay->fetchLink(self::apiKeys($settings), $linkId);
        if (($link['id'] ?? null) !== $linkId || ($link['reference_id'] ?? null) !== $reference) {
            throw new HttpError('Razorpay could not confirm this link. Check your wallet for updates.', 502);
        }
        return self::settle($topup, $link, $status === 'paid' ? $paymentId : null);
    }

    public function webhook(string $raw, mixed $signature): void
    {
        // The body is used only to locate a credential until its raw bytes have been verified.
        $event = json_decode($raw, true);
        $link = $event['payload']['payment_link']['entity'] ?? null;
        $reference = self::reference($link['reference_id'] ?? null);
        $linkId = self::identifier($link['id'] ?? null, 'plink');
        $topup = $reference !== null && $linkId !== null ? self::find($reference, $linkId) : null;
        $original = self::topupSettings($topup);
        $active = RazorpaySettings::active();
        $verified = $original && self::signed($raw, $signature, RazorpaySettings::key($original, 'webhook_secret'));
        if (!$verified && $active && (!$original || $active['id'] !== $original['id'])
            && (!$topup || $active['mode'] === $topup['rzp_mode'])) {
            $verified = self::signed($raw, $signature, RazorpaySettings::key($active, 'webhook_secret'));
        }
        if (!$verified) throw self::badSignature();
        if (!is_array($event)) throw new HttpError('Send a valid Razorpay webhook body.', 400);
        if (!$topup || $topup['status'] !== 'pending') return;

        $status = match ($event['event'] ?? null) {
            'payment_link.paid' => 'paid',
            'payment_link.expired' => 'expired',
            'payment_link.cancelled' => 'cancelled',
            default => null,
        };
        if ($status === null || ($link['status'] ?? null) !== $status) return;
        $paymentId = self::identifier($event['payload']['payment']['entity']['id'] ?? null, 'pay');
        if ($status === 'paid' && $paymentId === null) throw new HttpError('Send the Razorpay payment ID with the paid event.', 400);
        self::settle($topup, $link, $paymentId);
    }

    private static function settle(array $topup, array $link, ?string $paymentId): string
    {
        $id = (int)$topup['id'];
        return DB::tx(function () use ($id, $link, $paymentId) {
            $locked = DB::one('SELECT status, amount_inr FROM wallet_topups WHERE id = ? FOR UPDATE', [$id]);
            if ($locked['status'] !== 'pending') return $locked['status'];
            $reason = match ($link['status'] ?? null) {
                'expired' => 'The Razorpay payment link expired.',
                'cancelled' => 'The Razorpay payment link was cancelled.',
                default => null,
            };
            if ($reason !== null) return self::fail($id, $reason);
            if (($link['status'] ?? null) !== 'paid' || $paymentId === null) return 'pending';

            $expected = (int)round((float)$locked['amount_inr'] * 100);
            if (($link['currency'] ?? null) !== 'INR' || ($link['amount'] ?? null) !== $expected
                || ($link['amount_paid'] ?? null) !== $expected) {
                return self::fail($id, 'The Razorpay payment amount or currency did not match the top-up.', notify: true);
            }
            Wallet::creditRazorpay($id, $paymentId);
            return 'paid';
        });
    }

    private static function fail(int $id, string $reason, bool $notify = false): string
    {
        DB::update('wallet_topups', $id, ['status' => 'failed']);
        Audit::log('fail', 'wallet_topup', $id, ['status' => 'pending'], ['status' => 'failed'], 'system', $reason);
        if ($notify) {
            foreach (['owner', 'super_admin'] as $role) {
                Notify::send('wallet_topup_mismatch', 'AI wallet payment could not be credited',
                    "$reason Check the top-up in the AI wallet and compare it with Razorpay.", 'alert', '/settings/wallet', $role);
            }
        }
        return 'failed';
    }

    private static function find(string $reference, string $linkId): ?array
    {
        return DB::one("SELECT id, status, rzp_settings_id, rzp_mode FROM wallet_topups
            WHERE id = ? AND method = 'razorpay' AND rzp_link_id = ?", [$reference, $linkId]);
    }

    private static function topupSettings(?array $topup): ?array
    {
        return isset($topup['rzp_settings_id']) ? DB::one('SELECT * FROM razorpay_settings WHERE id = ?', [$topup['rzp_settings_id']]) : null;
    }

    private static function apiKeys(array $settings): array
    {
        return ['key_id' => RazorpaySettings::key($settings, 'key_id'), 'key_secret' => RazorpaySettings::key($settings, 'key_secret')];
    }

    private static function identifier(mixed $id, string $prefix): ?string
    {
        return is_string($id) && preg_match('/^' . $prefix . '_[A-Za-z0-9]{1,64}$/D', $id) ? $id : null;
    }

    private static function reference(mixed $id): ?string
    {
        return is_string($id) && preg_match('/^[1-9][0-9]{0,18}$/D', $id) && (string)(int)$id === $id ? $id : null;
    }

    private static function signed(string $body, mixed $signature, string $secret): bool
    {
        return is_string($signature) && hash_equals(hash_hmac('sha256', $body, $secret), $signature);
    }

    private static function badSignature(): HttpError
    {
        return new HttpError('Razorpay could not verify this payment message. Check your AI wallet for updates.', 400);
    }
}
