<?php
declare(strict_types=1);

namespace App\Core;

final class Request
{
    private static ?array $body = null;

    public static function body(): array
    {
        if (self::$body !== null) return self::$body;
        $ct = $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_starts_with($ct, 'multipart/form-data')) return self::$body = $_POST;
        $raw = self::raw() ?: '';
        $data = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($data)) throw new HttpError('Invalid JSON body', 400);
        return self::$body = $data;
    }

    /** Gives a route handler this body and query string for an internal ERP call, then restores the request. */
    public static function with(array $body, array $query, callable $handler): mixed
    {
        [$body, self::$body] = [self::$body, $body];
        [$query, $_GET] = [$_GET, array_map('strval', $query)];
        try {
            return $handler();
        } finally {
            self::$body = $body;
            $_GET = $query;
        }
    }

    public static function raw(): string
    {
        return (string)file_get_contents('php://input');
    }

    public static function query(string $key, ?string $default = null): ?string
    {
        $v = $_GET[$key] ?? null;
        return is_string($v) && $v !== '' ? $v : $default;
    }

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function path(): string
    {
        $p = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $p = preg_replace('#^/api#', '', $p);
        return rtrim($p, '/') ?: '/';
    }
}
