<?php
declare(strict_types=1);

namespace App\Core;

use App\Ai\Providers\Http;

final class WhatsApp
{
    private const MAX_ATTEMPTS = 5;
    private static ?\Closure $transport = null;

    /** The transport takes a URL, JSON payload, headers and timeout, and returns the decoded response. */
    public static function setTransport(?\Closure $transport): void
    {
        self::$transport = $transport;
    }

    private static function config(): array
    {
        return DB::one('SELECT * FROM whatsapp_settings WHERE id = 1')
            ?? throw new HttpError('WhatsApp settings are unavailable. Try again later.', 503);
    }

    private static function configured(array $config): bool
    {
        return isset($config['phone_number_id'], $config['business_account_id'], $config['access_token_enc'], $config['template_name']);
    }

    public static function settings(): array
    {
        $config = self::config();
        return [
            'enabled' => (bool)$config['enabled'],
            'phone_number_id' => $config['phone_number_id'],
            'business_account_id' => $config['business_account_id'],
            'has_token' => $config['access_token_enc'] !== null,
            'template_name' => $config['template_name'],
            'template_language' => $config['template_language'],
            'alert_recipients' => DB::arrOut($config['alert_recipients']),
            'alert_kinds' => DB::arrOut($config['alert_kinds']),
            'kinds' => Notify::KINDS,
            'configured' => self::configured($config),
        ];
    }

    public static function saveSettings(array $input): array
    {
        $fields = [
            'phone_number_id' => ['phone number ID', '/^\d{1,32}$/D'],
            'business_account_id' => ['business account ID', '/^\d{1,32}$/D'],
            'template_name' => ['template name', '/^[a-z0-9_]{1,512}$/D'],
            'template_language' => ['template language', '/^[a-z]{2,3}(?:_[A-Z]{2})?$/D'],
            'access_token' => ['access token', '/^[A-Za-z0-9._~+\/=-]{1,4096}$/D'],
        ];
        $row = [];
        foreach ($fields as $key => [$label, $pattern]) {
            $value = $input[$key] ?? '';
            if (!is_string($value)) throw new HttpError("Enter a valid $label.", 422);
            $value = trim($value);
            if ($value !== '' && !preg_match($pattern, $value)) throw new HttpError("Enter a valid $label.", 422);
            $row[$key] = $value === '' ? null : $value;
        }
        $token = $row['access_token'];
        unset($row['access_token']);
        $row['template_language'] ??= 'en';
        $row['enabled'] = $input['enabled'] ?? false;
        if (!is_bool($row['enabled'])) throw new HttpError('Choose On or Off for WhatsApp alerts.', 422);

        $recipients = $input['alert_recipients'] ?? [];
        if (!is_array($recipients)) throw new HttpError('Enter a list of WhatsApp recipient numbers.', 422);
        $recipients = array_values(array_unique(array_map(self::normalizeNumber(...), $recipients)));
        $kinds = $input['alert_kinds'] ?? [];
        if (!is_array($kinds) || array_filter($kinds, fn($kind) => !is_string($kind) || !isset(Notify::KINDS[$kind]))) {
            throw new HttpError('Choose alert types from the list.', 422);
        }
        $row['alert_recipients'] = DB::arr($recipients);
        $row['alert_kinds'] = DB::arr(array_unique($kinds));
        $row['updated_by'] = Auth::id();

        return DB::tx(function () use ($row, $token, $recipients) {
            $existing = DB::one('SELECT access_token_enc FROM whatsapp_settings WHERE id = 1 FOR UPDATE');
            if ($token !== null) $row['access_token_enc'] = Fmt::crypt($token);
            if ($row['enabled'] && !self::configured($row + ($existing ?? []))) {
                throw new HttpError('Enter the Meta account details, access token and template name before turning on alerts.', 422);
            }
            $row['updated_at'] = date('c');
            DB::update('whatsapp_settings', 1, $row);
            Audit::log('update', 'whatsapp_settings', 1, null, [
                'enabled' => $row['enabled'], 'recipient_count' => count($recipients), 'token_changed' => $token !== null,
            ]);
            return self::settings();
        });
    }

    private static function normalizeNumber(mixed $input): string
    {
        $number = is_string($input) ? preg_replace('/[\s().-]+/', '', $input) : '';
        if (preg_match('/^[1-9][0-9]{9}$/D', $number)) $number = '+91' . $number;
        if (!preg_match('/^\+[1-9][0-9]{1,14}$/D', $number)) {
            throw new HttpError('Enter a 10-digit Indian number or an international number starting with + and its country code.', 422);
        }
        return $number;
    }

    public static function queueAlert(string $kind, string $title, string $body): void
    {
        DB::exec('INSERT INTO whatsapp_outbox (recipient, kind, title, body)
                  SELECT unnest(alert_recipients), ?, ?, ? FROM whatsapp_settings
                  WHERE id = 1 AND enabled AND ? = ANY(alert_kinds)', [$kind, $title, $body, $kind]);
    }

    public static function recent(): array
    {
        return DB::all('SELECT id, recipient, title, status, attempts, last_error, created_at, sent_at
                        FROM whatsapp_outbox ORDER BY id DESC LIMIT 20');
    }

    public static function sendTest(array $input): array
    {
        $number = self::normalizeNumber($input['to'] ?? null);
        if (!self::configured(self::config())) throw new HttpError('Save the Meta account details and template before sending a test.', 422);
        $id = DB::tx(function () use ($number) {
            $id = DB::insert('whatsapp_outbox', [
                'recipient' => $number, 'kind' => 'test', 'title' => 'Test alert from Shri Amman Dhall Mill ERP',
                'body' => 'This is a test of WhatsApp alerts.',
            ]);
            Audit::log('send_test', 'whatsapp_message', $id);
            return $id;
        });
        return ['id' => $id, 'sent' => !DB::pdo()->inTransaction() && self::deliver($id)];
    }

    public static function flush(int $max = 20): int
    {
        $config = self::config();
        if (!self::configured($config)) return 0;
        $rows = DB::all("SELECT id FROM whatsapp_outbox
                         WHERE status = 'queued' AND next_attempt_at <= now() AND (? OR kind = 'test')
                         ORDER BY next_attempt_at, id LIMIT ?", [$config['enabled'] ? 't' : 'f', $max]);
        $sent = 0;
        foreach ($rows as $row) {
            if (self::deliver((int)$row['id'])) $sent++;
        }
        return $sent;
    }

    private static function deliver(int $id): bool
    {
        return DB::tx(function () use ($id) {
            $message = DB::one("SELECT * FROM whatsapp_outbox WHERE id = ? AND status = 'queued'
                                AND next_attempt_at <= now() FOR UPDATE SKIP LOCKED", [$id]);
            if (!$message) return false;
            $config = self::config();
            if (!self::configured($config) || (!$config['enabled'] && $message['kind'] !== 'test')) return false;

            $token = null;
            try {
                $token = Fmt::decrypt($config['access_token_enc']);
                if ($token === null || $token === '') throw new \RuntimeException('Save the WhatsApp access token again.');
                $parameter = fn(string $text) => ['type' => 'text', 'text' => mb_substr(preg_replace('/\R/u', ' · ', $text), 0, 1000)];
                $response = (self::$transport ?? Http::postJson(...))(
                    'https://graph.facebook.com/v21.0/' . $config['phone_number_id'] . '/messages',
                    [
                        'messaging_product' => 'whatsapp',
                        'to' => substr($message['recipient'], 1),
                        'type' => 'template',
                        'template' => [
                            'name' => $config['template_name'],
                            'language' => ['code' => $config['template_language']],
                            'components' => [['type' => 'body', 'parameters' => [$parameter($message['title']), $parameter($message['body'])]]],
                        ],
                    ],
                    ['Authorization: Bearer ' . $token],
                    15,
                );
                $providerId = $response['messages'][0]['id'] ?? null;
                if (!is_string($providerId) || $providerId === '') {
                    throw new \RuntimeException('Meta did not return a message ID. Check the WhatsApp account and template.');
                }
            } catch (\Throwable $e) {
                $error = mb_scrub(str_replace("\0", '', $e->getMessage()), 'UTF-8');
                if ($token !== null && $token !== '') {
                    $error = str_replace([$token, rawurlencode($token), str_replace('/', '\\/', $token)], '[hidden]', $error);
                }
                $attempts = (int)$message['attempts'] + 1;
                // Email retries on each five-minute worker run. Keep the same minimum gap and limit.
                DB::exec("UPDATE whatsapp_outbox SET attempts = ?, last_error = ?, status = ?,
                          next_attempt_at = now() + interval '5 minutes' WHERE id = ?",
                    [$attempts, mb_substr($error, 0, 500), $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'queued', $id]);
                return false;
            }
            DB::exec("UPDATE whatsapp_outbox SET status = 'sent', attempts = attempts + 1, last_error = NULL,
                      provider_message_id = ?, sent_at = now() WHERE id = ?", [$providerId, $id]);
            return true;
        });
    }
}
