<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Minimal SMTP sender (no library): SSL on 465, STARTTLS on 587, plain for a local test server.
 * The account is set by the owner on Settings → Email (email_settings; password encrypted). SMTP_* environment values
 * are only a fallback for a server set up before that screen existed. Mail is queued in email_outbox first.
 */
final class Mailer
{
    private static ?array $cfg = null;
    /** @var int[] outbox ids queued inside an active DB transaction to deliver only after commit */
    private static array $deferred = [];

    /** The sending account: the settings screen wins, the environment fills any gap. */
    public static function cfg(bool $fresh = false): array
    {
        if (self::$cfg !== null && !$fresh) return self::$cfg;
        $row = DB::one('SELECT * FROM email_settings WHERE id = 1') ?? [];
        $fromDb = ($row['smtp_host'] ?? '') !== '' && $row['smtp_host'] !== null;
        $port = (int)($fromDb ? $row['smtp_port'] : env('SMTP_PORT', '587'));
        return self::$cfg = [
            'host' => (string)(($row['smtp_host'] ?? '') ?: env('SMTP_HOST', '')),
            'port' => $port,
            'secure' => (string)($fromDb ? $row['smtp_secure'] : env('SMTP_SECURE', $port === 465 ? 'ssl' : 'tls')),
            'user' => (string)(($row['smtp_user'] ?? '') ?: env('SMTP_USER', '')),
            'pass' => (string)(Fmt::decrypt($row['smtp_pass_enc'] ?? null) ?? env('SMTP_PASS', '')),
            'from' => (string)(($row['from_addr'] ?? '') ?: env('SMTP_FROM', '')),
            'from_name' => (string)(($row['from_name'] ?? '') ?: env('SMTP_FROM_NAME', 'Shri Amman Dhall Mill')),
            'reply_to' => (string)($row['reply_to'] ?? ''),
            'alert_emails' => DB::arrOut($row['alert_emails'] ?? '{}'),
            'alert_kinds' => DB::arrOut($row['alert_kinds'] ?? '{}'),
        ];
    }

    public static function configured(): bool
    {
        $c = self::cfg();
        return $c['host'] !== '' && $c['from'] !== '';
    }

    /** Queue an email and try to deliver it now. Never sends external SMTP inside an uncommitted DB transaction. */
    public static function queue(string $to, string $subject, string $html, string $kind, ?int $voucherId = null, bool $sendNow = true, ?string $deliveryKey = null): array
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new HttpError('That email address does not look right', 422);
        $subject = mb_substr($subject, 0, 200);
        if ($deliveryKey !== null) {
            $existing = DB::one('SELECT id, status FROM email_outbox WHERE delivery_key = ?', [$deliveryKey]);
            if ($existing) {
                $id = (int)$existing['id'];
                if ($existing['status'] === 'queued' && $sendNow && self::configured()) {
                    if (DB::pdo()->inTransaction()) {
                        self::$deferred[] = $id;
                        return ['id' => $id, 'sent' => false, 'deferred' => true, 'configured' => true];
                    }
                    return ['id' => $id, 'sent' => self::deliver($id), 'configured' => true];
                }
                return ['id' => $id, 'sent' => $existing['status'] === 'sent', 'configured' => self::configured()];
            }
        }
        $row = DB::one('INSERT INTO email_outbox (to_addr, subject, html, kind, voucher_id, created_by, delivery_key)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (delivery_key) WHERE delivery_key IS NOT NULL DO NOTHING
            RETURNING id',
            [$to, $subject, $html, $kind, $voucherId, Auth::id(), $deliveryKey]);
        $id = $row ? (int)$row['id'] : (int)DB::value('SELECT id FROM email_outbox WHERE delivery_key = ?', [$deliveryKey]);
        if ($sendNow && self::configured()) {
            if (DB::pdo()->inTransaction()) {
                self::$deferred[] = $id;
                return ['id' => $id, 'sent' => false, 'deferred' => true, 'configured' => true];
            }
            $sent = self::deliver($id);
            return ['id' => $id, 'sent' => $sent, 'configured' => true];
        }
        return ['id' => $id, 'sent' => false, 'configured' => self::configured()];
    }

    /** Deliver outbox rows deferred during an active transaction, after the transaction commits cleanly. */
    public static function flushDeferred(): int
    {
        if (!self::$deferred || DB::pdo()->inTransaction()) return 0;
        $ids = array_values(array_unique(self::$deferred));
        self::$deferred = [];
        if (!$ids || !self::configured()) return 0;
        $sent = 0;
        foreach ($ids as $id) {
            if (self::deliver((int)$id)) $sent++;
        }
        return $sent;
    }

    /** Drop deferred outbox ids when the enclosing transaction rolled back. */
    public static function clearDeferred(): void
    {
        self::$deferred = [];
    }

    /** Send every queued email (worker) using SKIP LOCKED atomic claims and stale-'sending' recovery. */
    public static function flush(int $max = 20): int
    {
        if (!self::configured() || DB::pdo()->inTransaction()) return 0;
        DB::exec("UPDATE email_outbox SET status = 'queued', claimed_at = NULL
            WHERE status = 'sending' AND claimed_at < clock_timestamp() - interval '15 minutes'");
        $claimed = DB::all("WITH pick AS (
                SELECT id FROM email_outbox WHERE status = 'queued' AND attempts < 5 ORDER BY created_at LIMIT ? FOR UPDATE SKIP LOCKED
            )
            UPDATE email_outbox o SET status = 'sending', claimed_at = clock_timestamp()
              FROM pick WHERE o.id = pick.id RETURNING o.*", [$max]);
        $n = 0;
        foreach ($claimed as $m) {
            if (self::deliverClaimed($m)) $n++;
        }
        return $n;
    }

    public static function deliver(int $id): bool
    {
        if (DB::pdo()->inTransaction()) {
            self::$deferred[] = $id;
            return false;
        }
        $m = DB::one("UPDATE email_outbox SET status = 'sending', claimed_at = clock_timestamp()
            WHERE id = ? AND status = 'queued' AND attempts < 5 RETURNING *", [$id]);
        if (!$m) return false;
        return self::deliverClaimed($m);
    }

    private static function deliverClaimed(array $m): bool
    {
        $id = (int)$m['id'];
        try {
            self::smtp($m['to_addr'], $m['subject'], $m['html']);
            DB::exec("UPDATE email_outbox SET status = 'sent', sent_at = clock_timestamp(), claimed_at = NULL, attempts = attempts + 1, last_error = NULL WHERE id = ? AND status = 'sending'", [$id]);
            return true;
        } catch (\Throwable $e) {
            DB::exec("UPDATE email_outbox SET attempts = attempts + 1, claimed_at = NULL, last_error = ?, status = CASE WHEN attempts + 1 >= 5 THEN 'failed' ELSE 'queued' END WHERE id = ? AND status = 'sending'",
                [mb_substr($e->getMessage(), 0, 500), $id]);
            return false;
        }
    }

    private static function smtp(string $to, string $subject, string $html): void
    {
        $c = self::cfg();
        $host = $c['host']; $port = $c['port']; $secure = strtolower($c['secure']);
        $from = $c['from']; $fromName = $c['from_name'];
        $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $err, 15);
        if (!$fp) throw new \RuntimeException("Cannot reach the mail server ($err)");
        stream_set_timeout($fp, 20);
        $read = function () use ($fp): string {
            $out = '';
            while (($line = fgets($fp, 1024)) !== false) { $out .= $line; if (strlen($line) < 4 || $line[3] === ' ') break; }
            return $out;
        };
        $cmd = function (string $c, array $ok) use ($fp, $read): string {
            if ($c !== '') fwrite($fp, $c . "\r\n");
            $r = $read();
            if (!in_array((int)substr($r, 0, 3), $ok, true)) throw new \RuntimeException('Mail server said: ' . trim(preg_replace('/\s+/', ' ', $r)));
            return $r;
        };
        try {
            $cmd('', [220]);
            $ehlo = $cmd('EHLO amman-erp', [250]);
            if ($secure === 'tls') {
                $cmd('STARTTLS', [220]);
                if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new \RuntimeException('Could not start TLS with the mail server');
                $ehlo = $cmd('EHLO amman-erp', [250]);
            }
            $user = $c['user'];
            if ($user !== '') {
                $cmd('AUTH LOGIN', [334]);
                $cmd(base64_encode($user), [334]);
                $cmd(base64_encode($c['pass']), [235]);
            }
            $cmd("MAIL FROM:<$from>", [250]);
            $cmd("RCPT TO:<$to>", [250, 251]);
            $cmd('DATA', [354]);
            $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
            $headers = ['Date: ' . date('r'), 'From: ' . $enc($fromName) . " <$from>", "To: <$to>", 'Subject: ' . $enc($subject),
                ...($c['reply_to'] !== '' && filter_var($c['reply_to'], FILTER_VALIDATE_EMAIL) ? ['Reply-To: <' . $c['reply_to'] . '>'] : []),
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (explode('@', $from)[1] ?? 'localhost') . '>',
                'MIME-Version: 1.0', 'Content-Type: text/html; charset=UTF-8', 'Content-Transfer-Encoding: base64'];
            $body = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($html), 76, "\r\n");
            $cmd($body . "\r\n.", [250]);
            $cmd('QUIT', [221, 250]);
        } finally {
            fclose($fp);
        }
    }
}
