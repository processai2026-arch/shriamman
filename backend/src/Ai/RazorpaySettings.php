<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;

final class RazorpaySettings
{
    public static function get(): array
    {
        self::requireAdmin();
        return self::summary(self::active());
    }

    public static function save(array $input): array
    {
        self::requireAdmin();
        $mode = $input['mode'] ?? null;
        if (!in_array($mode, ['test', 'live'], true)) throw new HttpError('Choose Test or Live mode.', 422);
        $fields = ['key_id' => 'Key ID', 'key_secret' => 'Key secret', 'webhook_secret' => 'Webhook secret'];
        $values = [];
        foreach ($fields as $field => $label) {
            $value = $input[$field] ?? '';
            if (!is_string($value) || strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f]/', trim($value))) {
                throw new HttpError("Enter a valid Razorpay $label.", 422);
            }
            if (trim($value) !== '') $values[$field] = trim($value);
        }

        return DB::tx(function () use ($mode, $values, $fields) {
            DB::exec('LOCK TABLE razorpay_settings IN SHARE ROW EXCLUSIVE MODE');
            $old = self::active();
            $row = ['mode' => $mode];
            foreach ($fields as $field => $label) {
                $encrypted = $field . '_enc';
                if (isset($values[$field])) {
                    $row[$encrypted] = Fmt::crypt($values[$field]);
                } elseif ($old && $old['mode'] === $mode) {
                    $row[$encrypted] = $old[$encrypted];
                } else {
                    throw new HttpError("Enter the Razorpay $label for this mode.", 422);
                }
            }
            $keyId = $values['key_id'] ?? null;
            if ($keyId !== null && !preg_match('/^rzp_' . $mode . '_[A-Za-z0-9]{4,}$/D', $keyId)) {
                throw new HttpError('Use a Razorpay Key ID that matches the selected mode.', 422);
            }
            $row['key_id_last4'] = $keyId === null ? $old['key_id_last4'] : substr($keyId, -4);
            if ($old) DB::update('razorpay_settings', (int)$old['id'], ['active' => false]);
            $id = DB::insert('razorpay_settings', $row);
            self::prune();
            $after = self::summary($row);
            Audit::log('save', 'razorpay_settings', $id, self::summary($old), $after);
            return $after;
        });
    }

    public static function remove(): array
    {
        self::requireAdmin();
        return DB::tx(function () {
            DB::exec('LOCK TABLE razorpay_settings IN SHARE ROW EXCLUSIVE MODE');
            $old = self::active();
            if ($old) {
                DB::update('razorpay_settings', (int)$old['id'], ['active' => false]);
                self::prune();
                Audit::log('remove', 'razorpay_settings', (int)$old['id'], self::summary($old), self::summary(null));
            }
            return self::summary(null);
        });
    }

    public static function active(bool $lock = false): ?array
    {
        return DB::one('SELECT * FROM razorpay_settings WHERE active' . ($lock ? ' FOR SHARE' : ''));
    }

    public static function key(array $row, string $field): string
    {
        return Fmt::decrypt($row[$field . '_enc'] ?? null)
            ?? throw new HttpError('Razorpay credentials are unavailable. Ask Kynetropo to check the settings.', 503);
    }

    private static function prune(): void
    {
        DB::exec("DELETE FROM razorpay_settings s WHERE NOT active AND NOT EXISTS (
            SELECT 1 FROM wallet_topups t WHERE t.rzp_settings_id = s.id AND t.status = 'pending')");
    }

    private static function summary(?array $row): array
    {
        return [
            'mode' => $row['mode'] ?? 'test',
            'key_id_saved' => isset($row['key_id_enc']),
            'key_id_last4' => $row['key_id_last4'] ?? null,
            'key_secret_saved' => isset($row['key_secret_enc']),
            'webhook_secret_saved' => isset($row['webhook_secret_enc']),
        ];
    }

    private static function requireAdmin(): void
    {
        if (Auth::user()['role'] !== 'super_admin') {
            throw new HttpError('Ask Kynetropo to manage Razorpay settings.', 403);
        }
    }
}
