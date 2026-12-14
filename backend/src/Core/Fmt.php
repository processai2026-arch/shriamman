<?php
declare(strict_types=1);

namespace App\Core;

final class Fmt
{
    /** Keep paise in balance summaries without adding trailing zeroes to whole rupees. */
    public static function rupees(float $value): string
    {
        return self::inr($value, round($value, 2) === round($value) ? 0 : 2);
    }

    public static function inr(float $v, int $dec = 0): string
    {
        $neg = $v < 0; $v = abs($v);
        $s = number_format($v, $dec, '.', '');
        [$int, $frac] = array_pad(explode('.', $s), 2, null);
        $last3 = substr($int, -3); $rest = substr($int, 0, -3);
        if ($rest !== '' && $rest !== false) $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',';
        return ($neg ? '-' : '') . '₹' . $rest . $last3 . ($frac !== null ? ".$frac" : '');
    }

    /** ₹ per kg from a rate given per kg / quintal / ton */
    public static function ratePerKg(float $rate, string $unit): float
    {
        return match ($unit) { 'qtl' => $rate / 100, 'mt' => $rate / 1000, default => $rate };
    }

    /** AES-256-GCM: iv(12) + tag(16) + ciphertext */
    public static function crypt(string $plain): string
    {
        $key = self::key();
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(?string $blob): ?string
    {
        $blob = $blob === null ? null : base64_decode($blob, true);
        if (!$blob || strlen($blob) < 29) return null;
        $out = openssl_decrypt(substr($blob, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16));
        return $out === false ? null : $out;
    }

    private static function key(): string
    {
        $key = base64_decode(env('APP_ENC_KEY', ''), true);
        if (!$key || strlen($key) !== 32) throw new HttpError('Encryption key is not configured', 500);
        return $key;
    }
}
