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

    /** Queue an email and try to deliver it now. Returns the outbox row id and whether it went out. */
    public static function queue(string $to, string $subject, string $html, string $kind, ?int $voucherId = null, bool $sendNow = true): array
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new HttpError('That email address does not look right', 422);
        $id = DB::insert('email_outbox', ['to_addr' => $to, 'subject' => mb_substr($subject, 0, 200), 'html' => $html, 'kind' => $kind,
            'voucher_id' => $voucherId, 'created_by' => Auth::id()]);
        $sent = $sendNow && self::configured() ? self::deliver($id) : false;
        return ['id' => $id, 'sent' => $sent, 'configured' => self::configured()];
    }

    /** Send every queued email (worker). */
    public static function flush(int $max = 20): int
    {
        if (!self::configured()) return 0;
        $n = 0;
        foreach (DB::all("SELECT id FROM email_outbox WHERE status = 'queued' AND attempts < 5 ORDER BY created_at LIMIT $max") as $r) {
            if (self::deliver((int)$r['id'])) $n++;
        }
        return $n;
    }

    public static function deliver(int $id): bool
    {
        $m = DB::one('SELECT * FROM email_outbox WHERE id = ?', [$id]);
        if (!$m || $m['status'] === 'sent') return false;
        try {
            self::smtp($m['to_addr'], $m['subject'], $m['html']);
            DB::exec("UPDATE email_outbox SET status = 'sent', sent_at = now(), attempts = attempts + 1, last_error = NULL WHERE id = ?", [$id]);
            return true;
        } catch (\Throwable $e) {
            DB::exec("UPDATE email_outbox SET attempts = attempts + 1, last_error = ?, status = CASE WHEN attempts + 1 >= 5 THEN 'failed' ELSE 'queued' END WHERE id = ?",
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
