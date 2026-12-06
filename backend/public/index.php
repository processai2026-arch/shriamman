<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Core\DB;
use App\Core\HttpError;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;

ini_set('display_errors', '0');
set_time_limit(150); // an agent turn can call two or three models in a row
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('[fatal] ' . $e['message'] . ' @ ' . $e['file'] . ':' . $e['line']);
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
        echo json_encode(['success' => false, 'message' => str_contains($e['message'], 'Maximum execution time') ? 'That took too long. Try again.' : 'Something went wrong']);
    }
});

// CORS_ORIGIN is a comma-separated allow-list, e.g. "https://erp.example.com,https://localhost" (the Android app).
// Only an origin on the list is echoed back; anything else gets no CORS header and the browser blocks it.
$allowed = array_filter(array_map('trim', explode(',', (string)env('CORS_ORIGIN', ''))));
$reqOrigin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if ($reqOrigin !== '' && in_array($reqOrigin, $allowed, true)) { header("Access-Control-Allow-Origin: $reqOrigin"); }
header('Vary: Origin');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
if (Request::method() === 'OPTIONS') { http_response_code(204); exit; }

// php -S dev server: let it serve real files
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) return false;

$router = new Router();
require APP_ROOT . '/src/routes.php';

try {
    $router->dispatch(Request::method(), Request::path());
} catch (HttpError $e) {
    Response::error($e->getMessage(), $e->status, $e->extra);
} catch (PDOException $e) {
    $friendly = DB::friendly($e);
    error_log('[db] ' . $e->getMessage());
    Response::error($friendly ?? (env('APP_ENV') === 'dev' ? $e->getMessage() : 'Could not save. Please try again.'), $friendly ? 422 : 500);
} catch (Throwable $e) {
    error_log('[app] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    Response::error(env('APP_ENV') === 'dev' ? $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() : 'Something went wrong', 500);
}
