<?php
declare(strict_types=1);

// Loads .env (process env wins) and the autoloader. Used by the API, the worker and scripts.
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/vendor/autoload.php';

$envFile = APP_ROOT . '/.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim(preg_replace('/\s+#.*$/', '', $v));
        if (getenv($k) === false) putenv("$k=$v");
    }
}

date_default_timezone_set('Asia/Kolkata');

function env(string $key, ?string $default = null): ?string {
    $v = getenv($key);
    return $v === false || $v === '' ? $default : $v;
}

function storage_path(string $rel = ''): string {
    $base = env('STORAGE_DIR', 'storage');
    $base = preg_match('#^([A-Za-z]:)?[/\\\\]#', $base) ? $base : APP_ROOT . '/' . $base;
    return rtrim($base, '/\\') . ($rel !== '' ? '/' . ltrim($rel, '/') : '');
}
