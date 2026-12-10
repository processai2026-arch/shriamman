<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Notify;
use App\Core\Router;
use App\Core\WhatsApp;

function check(bool $condition, string $reason): void
{
    if (!$condition) throw new RuntimeException($reason);
}

function expectStatus(int $status, callable $action): void
{
    try {
        $action();
    } catch (HttpError $e) {
        check($e->status === $status, "Expected HTTP $status, got {$e->status}");
        return;
    }
    throw new RuntimeException("Expected HTTP $status");
}

function scenario(string $name, callable $run): int
{
    DB::exec('SAVEPOINT whatsapp_scenario');
    try {
        $run();
        echo "PASS $name\n";
        return 0;
    } catch (Throwable $e) {
        echo "FAIL $name: {$e->getMessage()}\n";
        return 1;
    } finally {
        WhatsApp::setTransport(null);
        DB::exec('ROLLBACK TO SAVEPOINT whatsapp_scenario');
        DB::exec('RELEASE SAVEPOINT whatsapp_scenario');
        Auth::actAs('owner');
    }
}

function outbox(int $id): array
{
    return DB::one('SELECT * FROM whatsapp_outbox WHERE id = ?', [$id]) ?? throw new RuntimeException('Outbox row missing');
}

function makeDue(int $id): void
{
    DB::exec("UPDATE whatsapp_outbox SET next_attempt_at = now() - interval '1 minute' WHERE id = ?", [$id]);
}

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
$failed = 0;
try {
    $router = new Router();
    require __DIR__ . '/../src/routes.php';
    putenv('APP_ENC_KEY=' . base64_encode(random_bytes(32)));
    $token = 'invented_whatsapp_token_' . bin2hex(random_bytes(12));
    $fixture = [
        'enabled' => true,
        'phone_number_id' => '100000000000001',
        'business_account_id' => '100000000000002',
        'access_token' => $token,
        'template_name' => 'invented_mill_alert',
        'alert_recipients' => ['+91 90000 00001', '+91 90000 00002'],
        'alert_kinds' => ['needs_you'],
    ];
    $label = 'Invented alert ' . bin2hex(random_bytes(6));

    // Isolate the fixture from existing queues and any configured SMTP recipients for the duration of this run.
    DB::exec("UPDATE whatsapp_outbox SET next_attempt_at = now() + interval '1 day' WHERE status = 'queued'");
    DB::exec("UPDATE email_settings SET alert_kinds = '{}' WHERE id = 1");

    $failed += scenario('1. Only selected alerts queue one message per recipient while enabled', function () use ($fixture, $label) {
        WhatsApp::saveSettings($fixture);
        $calls = 0;
        WhatsApp::setTransport(function () use (&$calls) { $calls++; throw new RuntimeException('Unexpected send inside alert'); });
        Notify::send('needs_you', $label, 'Invented details');
        Notify::send('po_watch', "$label unselected", 'Invented details');
        WhatsApp::saveSettings(array_replace($fixture, ['enabled' => false, 'access_token' => '']));
        Notify::send('needs_you', "$label disabled", 'Invented details');
        $rows = DB::all('SELECT recipient, kind, title, body, status, attempts FROM whatsapp_outbox WHERE title LIKE ? ORDER BY recipient', [$label . '%']);
        check(array_column($rows, 'recipient') === ['+919000000001', '+919000000002'], 'Incorrect recipients or unexpected outbox rows');
        foreach ($rows as $row) {
            check($row['kind'] === 'needs_you' && $row['title'] === $label && $row['body'] === 'Invented details'
                && $row['status'] === 'queued' && (int)$row['attempts'] === 0, 'Incorrect alert payload or queue state');
        }
        check((int)DB::value('SELECT count(*) FROM notifications WHERE title LIKE ?', [$label . '%']) === 3, 'An alert did not reach the bell');
        check($calls === 0, 'Alert attempted to send WhatsApp in a transaction');

        WhatsApp::saveSettings(array_replace($fixture, ['access_token' => '']));
        DB::exec("ALTER TABLE whatsapp_outbox ADD CONSTRAINT scenario_reject_whatsapp CHECK (body <> 'Invented rejected body') NOT VALID");
        Notify::send('needs_you', "$label outbox failure", 'Invented rejected body');
        check((int)DB::value('SELECT count(*) FROM notifications WHERE title = ?', ["$label outbox failure"]) === 1, 'Outbox failure broke the bell alert or outer transaction');
    });

    $failed += scenario('2. Worker sends a Meta template and stores the provider ID', function () use ($fixture, $label, $token) {
        WhatsApp::saveSettings(array_replace($fixture, ['alert_recipients' => ['9000000001']]));
        $title = "$label\r\nLine two";
        $body = "Greeting\n" . str_repeat('₹', 1050);
        Notify::send('needs_you', $title, $body);
        $id = (int)DB::value('SELECT id FROM whatsapp_outbox WHERE title = ?', [$title]);
        $request = null;
        WhatsApp::setTransport(function (string $url, array $payload, array $headers) use (&$request) {
            $request = [$url, $payload, $headers];
            return ['messages' => [['id' => 'wamid.invented_test_001']]];
        });
        check(WhatsApp::flush(1) === 1 && $request !== null, 'Worker did not send the message');
        [$url, $payload, $headers] = $request;
        check($url === 'https://graph.facebook.com/v21.0/100000000000001/messages', 'Wrong Meta endpoint');
        check($headers === ['Authorization: Bearer ' . $token], 'Wrong authorization header');
        check($payload === [
            'messaging_product' => 'whatsapp', 'to' => '919000000001', 'type' => 'template',
            'template' => [
                'name' => 'invented_mill_alert', 'language' => ['code' => 'en'],
                'components' => [['type' => 'body', 'parameters' => [
                    ['type' => 'text', 'text' => "$label · Line two"],
                    ['type' => 'text', 'text' => 'Greeting · ' . str_repeat('₹', 989)],
                ]]],
            ],
        ], 'Wrong template payload or parameter formatting');
        $row = outbox($id);
        check($row['status'] === 'sent' && $row['provider_message_id'] === 'wamid.invented_test_001'
            && $row['sent_at'] !== null && (int)$row['attempts'] === 1 && $row['last_error'] === null, 'Send result not recorded');
        check(WhatsApp::flush(1) === 0, 'Sent row was picked up again');
    });

    $failed += scenario('3. Worker waits between retries and stops after five attempts', function () use ($fixture, $label) {
        WhatsApp::saveSettings(array_replace($fixture, ['alert_recipients' => ['9000000001']]));
        Notify::send('needs_you', $label, 'Invented details');
        $id = (int)DB::value('SELECT id FROM whatsapp_outbox WHERE title = ?', [$label]);
        $calls = 0;
        WhatsApp::setTransport(function () use (&$calls) {
            $calls++;
            throw new RuntimeException('Meta test failure');
        });
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            makeDue($id);
            check(WhatsApp::flush(1) === 0 && $calls === $attempt, 'Expected one failed attempt');
            $row = outbox($id);
            check((int)$row['attempts'] === $attempt && $row['last_error'] === 'Meta test failure', 'Attempt count or last error is wrong');
            check($row['status'] === ($attempt === 5 ? 'failed' : 'queued'), 'Wrong status after attempt');
            check($row['sent_at'] === null && $row['provider_message_id'] === null, 'Failure was recorded as a send');
            check(WhatsApp::flush(1) === 0 && $calls === $attempt, 'Worker retried before the backoff elapsed');
        }
        makeDue($id);
        check(WhatsApp::flush(1) === 0 && $calls === 5, 'Worker retried a terminal failure');
    });

    $failed += scenario('4. Response data keeps the token private and staff cannot access the routes', function () use ($fixture, $token, $router) {
        $saved = WhatsApp::saveSettings(array_replace($fixture, ['enabled' => false]));
        $stored = DB::value('SELECT access_token_enc FROM whatsapp_settings WHERE id = 1');
        check(is_string($stored) && $stored !== $token && Fmt::decrypt($stored) === $token, 'Token was not stored with app encryption');
        WhatsApp::saveSettings(array_replace($fixture, ['enabled' => false, 'access_token' => '']));
        check(DB::value('SELECT access_token_enc FROM whatsapp_settings WHERE id = 1') === $stored, 'Blank token replaced the saved token');

        $test = WhatsApp::sendTest(['to' => '9000000001']);
        check($test['sent'] === false && outbox($test['id'])['kind'] === 'test', 'Test request did not queue a test message');
        WhatsApp::setTransport(function () use ($token) { throw new RuntimeException("Meta said $token is invalid"); });
        WhatsApp::flush(1);
        $recent = WhatsApp::recent();
        check(outbox($test['id'])['last_error'] === 'Meta said [hidden] is invalid', 'Provider error was not redacted or test did not run with alerts off');
        check($saved['has_token'] && WhatsApp::settings()['has_token'], 'Settings did not indicate that a token is stored');
        // These are the data arrays passed directly to Response::json by the four routes.
        $responses = json_encode([$saved, WhatsApp::settings(), $test, ['recent' => $recent]], JSON_THROW_ON_ERROR);
        check(!str_contains($responses, $token) && !str_contains($responses, $stored)
            && !str_contains($responses, 'access_token'), 'A WhatsApp response exposed token data');
        $audit = DB::value("SELECT after::text FROM audit_log WHERE entity = 'whatsapp_settings' ORDER BY id DESC LIMIT 1");
        check(is_string($audit) && !str_contains($audit, $token) && !str_contains($audit, $stored), 'Audit exposed token data');

        foreach (['accountant', 'mill'] as $login) {
            Auth::actAs($login);
            expectStatus(403, fn() => $router->dispatch('GET', '/settings/whatsapp'));
            expectStatus(403, fn() => $router->dispatch('PUT', '/settings/whatsapp'));
            expectStatus(403, fn() => $router->dispatch('GET', '/whatsapp/status'));
            expectStatus(403, fn() => $router->dispatch('POST', '/whatsapp/test'));
        }
    });

    $failed += scenario('5. Local numbers gain +91 and malformed numbers are refused', function () use ($fixture) {
        $saved = WhatsApp::saveSettings(array_replace($fixture, [
            'alert_recipients' => ['90000 00001', '+91 90000 00001', '+1 202 555 0101'],
        ]));
        check($saved['alert_recipients'] === ['+919000000001', '+12025550101'], 'Local normalization, E.164 parsing or deduplication failed');
        foreach (['0091 90000 00001', '1234', '+01234', '+1234567890123456', '+91 90000 0000X'] as $invalid) {
            expectStatus(422, fn() => WhatsApp::saveSettings(array_replace($fixture, ['alert_recipients' => [$invalid]])));
            expectStatus(422, fn() => WhatsApp::sendTest(['to' => $invalid]));
        }
        check(WhatsApp::settings()['alert_recipients'] === $saved['alert_recipients'], 'Invalid input changed saved recipients');
        $test = WhatsApp::sendTest(['to' => '90000 00002']);
        check(outbox($test['id'])['recipient'] === '+919000000002', 'Test number was not normalized');
    });
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
exit($failed === 0 ? 0 : 1);
