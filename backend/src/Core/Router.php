<?php
declare(strict_types=1);

namespace App\Core;

final class Router
{
    /** @var array<int, array{0:string,1:string,2:callable,3:?array}> */
    private array $routes = [];

    /** $roles: null = regular signed-in staff (sales requires explicit access), [] = public */
    public function add(string $method, string $path, callable $handler, ?array $roles = null): void
    {
        $pattern = '#^' . preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', $path) . '$#';
        $this->routes[] = [$method, $pattern, $handler, $roles];
    }

    public function get(string $p, callable $h, ?array $r = null): void { $this->add('GET', $p, $h, $r); }
    public function post(string $p, callable $h, ?array $r = null): void { $this->add('POST', $p, $h, $r); }
    public function put(string $p, callable $h, ?array $r = null): void { $this->add('PUT', $p, $h, $r); }
    public function delete(string $p, callable $h, ?array $r = null): void { $this->add('DELETE', $p, $h, $r); }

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
                // Sales staff use the field sales routes and explicitly shared account routes.
                $denied = $roles === null ? $user['role'] === 'sales' : !in_array($user['role'], [...$roles, 'owner', 'super_admin'], true);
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
