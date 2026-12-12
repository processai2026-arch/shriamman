<?php
declare(strict_types=1);

namespace App\Core;

final class Rules
{
    private static ?array $all = null;

    public static function get(string $key, mixed $default = null): mixed
    {
        self::$all ??= array_column(array_map(fn($r) => ['k' => $r['key'], 'v' => json_decode($r['value'], true)], DB::all('SELECT key, value FROM rules')), 'v', 'k');
        return self::$all[$key] ?? $default;
    }

    public static function num(string $key, float $default = 0): float { return (float)self::get($key, $default); }

    /** Reads the rules again on the next get, after a change in this request. */
    public static function forget(): void { self::$all = null; }
}
