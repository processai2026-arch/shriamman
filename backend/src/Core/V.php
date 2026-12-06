<?php
declare(strict_types=1);

namespace App\Core;

final class V
{
    public static function str(array $in, string $k, bool $required = true, int $max = 500): ?string
    {
        $v = isset($in[$k]) ? trim((string)$in[$k]) : '';
        if ($v === '') { if ($required) throw new HttpError("$k is required", 422); return null; }
        if (mb_strlen($v) > $max) throw new HttpError("$k is too long", 422);
        return $v;
    }

    public static function num(array $in, string $k, bool $required = true, ?float $min = null): ?float
    {
        if (!isset($in[$k]) || $in[$k] === '' || $in[$k] === null) { if ($required) throw new HttpError("$k is required", 422); return null; }
        if (!is_numeric($in[$k])) throw new HttpError("$k must be a number", 422);
        $v = (float)$in[$k];
        if ($min !== null && $v < $min) throw new HttpError("$k must be at least $min", 422);
        return $v;
    }

    public static function int(array $in, string $k, bool $required = true): ?int
    {
        $v = self::num($in, $k, $required);
        return $v === null ? null : (int)$v;
    }

    public static function date(array $in, string $k, bool $required = true): ?string
    {
        $v = self::str($in, $k, $required, 20);
        if ($v === null) return null;
        $d = \DateTime::createFromFormat('Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) throw new HttpError("$k must be a date (YYYY-MM-DD)", 422);
        return $v;
    }

    public static function oneOf(array $in, string $k, array $allowed, ?string $default = null): ?string
    {
        $v = $in[$k] ?? $default;
        if ($v === null) return null;
        if (!in_array($v, $allowed, true)) throw new HttpError("$k must be one of: " . implode(', ', $allowed), 422);
        return $v;
    }

    public static function vehicle(?string $v): ?string
    {
        if ($v === null || trim($v) === '') return null;
        $n = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $v));
        if (!preg_match('/^[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{1,4}$/', $n)) throw new HttpError("Lorry number $v does not look right", 422);
        return $n;
    }
}
