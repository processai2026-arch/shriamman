<?php
declare(strict_types=1);

namespace App\Core;

/** HS256 access (8 h) and refresh (30 d) tokens. token_version lets a password change sign everyone out. */
final class Auth
{
    public const ACCESS_TTL = 8 * 3600;
    public const REFRESH_TTL = 30 * 86400;
    private static ?array $current = null;

    private static function b64(string $v): string { return rtrim(strtr(base64_encode($v), '+/', '-_'), '='); }
    private static function unb64(string $v): string { return (string)base64_decode(strtr($v, '-_', '+/'), true); }

    private static function secret(): string
    {
        $s = env('JWT_SECRET', '');
        if (strlen($s) < 32) throw new HttpError('Server authentication is not configured', 500);
        return $s;
    }

    public static function issue(array $user, string $type = 'access'): string
    {
        $now = time();
        $payload = ['uid' => (int)$user['id'], 'role' => $user['role'], 'tv' => (int)$user['token_version'], 'type' => $type,
                    'iat' => $now, 'exp' => $now + ($type === 'refresh' ? self::REFRESH_TTL : self::ACCESS_TTL)];
        $h = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $b = self::b64(json_encode($payload));
        return "$h.$b." . self::b64(hash_hmac('sha256', "$h.$b", self::secret(), true));
    }

    public static function verify(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) return null;
        [$h, $b, $sig] = $parts;
        if (!hash_equals(self::b64(hash_hmac('sha256', "$h.$b", self::secret(), true)), $sig)) return null;
        $head = json_decode(self::unb64($h), true);
        $p = json_decode(self::unb64($b), true);
        if (($head['alg'] ?? '') !== 'HS256' || !is_array($p) || (int)($p['exp'] ?? 0) <= time()) return null;
        return $p;
    }

    /** The signed-in user for this request (checked against the database every time). */
    public static function user(): array
    {
        if (self::$current) return self::$current;
        $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        // A token in the URL is accepted only for opening an uploaded document (<img>/<a> cannot send headers),
        // and only the document-only "file" token: a leaked link cannot be used for anything else.
        $want = 'access';
        if (!$hdr && isset($_GET['access_token'])) {
            $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !preg_match('#/documents/\d+/file$#', $path)) throw new HttpError('Please sign in', 401);
            $hdr = 'Bearer ' . $_GET['access_token'];
            $want = 'file';
        }
        if (!preg_match('/^Bearer\s+(\S+)$/i', $hdr, $m)) throw new HttpError('Please sign in', 401);
        $p = self::verify($m[1]);
        if (!$p || ($p['type'] ?? '') !== $want) throw new HttpError('Session expired', 401);
        $u = DB::one('SELECT id, name, login, role, is_active, token_version FROM users WHERE id = ?', [(int)$p['uid']]);
        if (!$u || !$u['is_active'] || (int)$u['token_version'] !== (int)$p['tv'] || $u['role'] !== $p['role']) {
            throw new HttpError('Session expired', 401);
        }
        return self::$current = $u;
    }

    public static function id(): int { return (int)self::user()['id']; }

    /** Scripts and the jobs worker act as a named user (never reachable from HTTP). */
    public static function actAs(string $login): void
    {
        if (PHP_SAPI !== 'cli') throw new HttpError('Not allowed', 403);
        self::$current = DB::one('SELECT id, name, login, role, is_active, token_version FROM users WHERE login = ?', [$login])
            ?? throw new HttpError("No user $login", 500);
    }

    public static function is(string ...$roles): bool
    {
        return in_array(self::user()['role'], [...$roles, 'owner', 'super_admin'], true);
    }

    /** Owner, manager and accountant see full commercial details; others only their own work. */
    public static function seesMoney(): bool { return self::is('manager', 'accountant'); }
}
