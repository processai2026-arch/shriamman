<?php
declare(strict_types=1);

namespace App\Core;

final class Router
{
    /** @var array<int, array{0:string,1:string,2:callable,3:?array}> */
    private array $routes = [];
    private static ?Router $app = null;

    public function __construct()
    {
        self::$app = $this;
    }

    /** The application's routes. Scripts and tests load them on first use. */
    public static function app(): self
    {
        if (self::$app === null) {
            $router = new self();
            require APP_ROOT . '/src/routes.php';
        }
        return self::$app;
    }

    /** Calls a route as the signed-in user, with the screen's role checks, and returns its JSON reply. */
    public static function call(string $method, string $path, array $query = [], array $body = []): array
    {
        $router = self::app();
        return Request::with($body, $query, fn() => Response::capture(fn() => $router->dispatch($method, $path)));
    }

    /** $roles: null = regular signed-in staff (sales and qc require explicit access), [] = public */
    public function add(string $method, string $path, callable $handler, ?array $roles = null): void
    {
        $pattern = '#^' . preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', $path) . '$#';
        $this->routes[] = [$method, $pattern, $handler, $roles];
    }

    public function get(string $p, callable $h, ?array $r = null): void { $this->add('GET', $p, $h, $r); }
    public function post(string $p, callable $h, ?array $r = null): void { $this->add('POST', $p, $h, $r); }
    public function put(string $p, callable $h, ?array $r = null): void { $this->add('PUT', $p, $h, $r); }
    public function delete(string $p, callable $h, ?array $r = null): void { $this->add('DELETE', $p, $h, $r); }

    /** Roles a route allows besides owner and super_admin: null for any staff except sales/qc, [] for public, false when no route. */
    public function roles(string $method, string $path): array|null|false
    {
        foreach ($this->routes as [$m, $pattern, , $roles]) if ($m === $method && preg_match($pattern, $path)) return $roles;
        return false;
    }

    /** Whether a route answers this method and path. */
    public function has(string $method, string $path): bool
    {
        foreach ($this->routes as [$m, $pattern]) if ($m === $method && preg_match($pattern, $path)) return true;
        return false;
    }

    public function dispatch(string $method, string $path): void
    {
        $allowed = false;
        foreach ($this->routes as [$m, $pattern, $handler, $roles]) {
            if (!preg_match($pattern, $path, $match)) continue;
            $allowed = true;
            if ($m !== $method) continue;
            $params = array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY);
            if ($roles !== []) {
                $user = Auth::user();
                // Sales and QC staff only access their explicit routes and shared account endpoints.
                $denied = $roles === null ? in_array($user['role'], ['sales', 'qc'], true) : !in_array($user['role'], [...$roles, 'owner', 'super_admin'], true);
                if ($denied) {
                    throw new HttpError('You do not have access to this', 403);
                }
            }
            $handler($params);
            return;
        }
        throw new HttpError($allowed ? 'Method not allowed' : 'Not found', $allowed ? 405 : 404);
    }
}
