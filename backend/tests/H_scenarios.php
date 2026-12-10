<?php
declare(strict_types=1);

putenv('APP_ENC_KEY=' . base64_encode(random_bytes(32)));
putenv('PUBLIC_APP_URL=https://erp.example.test');
require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Razorpay;
use App\Ai\RazorpaySettings;
use App\Ai\WalletTopups;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Router;

final class FakeRazorpay
{
    public array $keys;
    public array $links = [];
    public array $requests = [];
    public WalletTopups $wallet;

    public function __construct()
    {
        $suffix = bin2hex(random_bytes(8));
        $this->keys = [
            'mode' => 'test', 'key_id' => "rzp_test_Invented$suffix",
            'key_secret' => "invented-api-$suffix", 'webhook_secret' => "invented-webhook-$suffix",
        ];
        Auth::actAs('kynetropo');
        RazorpaySettings::save($this->keys);
        Auth::actAs('owner');
        $this->wallet = new WalletTopups(new Razorpay($this->request(...)));
    }

    public function request(string $method, string $url, string $keyId, string $keySecret, ?array $body): array
    {
        check($keyId === $this->keys['key_id'] && $keySecret === $this->keys['key_secret'], 'Wrong Basic auth credentials');
        $base = 'https://api.razorpay.com/v1/payment_links';
        $this->requests[] = [$method, $url, $body];
        if ($method === 'POST' && $url === $base) {
            $link = 'plink_' . bin2hex(random_bytes(8));
            return $this->links[$link] = [
                'id' => $link, 'reference_id' => $body['reference_id'], 'currency' => $body['currency'],
                'amount' => $body['amount'], 'amount_paid' => 0, 'status' => 'created',
                'short_url' => 'https://pay.example.test/' . $link,
            ];
        }
        check($method === 'GET' && str_starts_with($url, "$base/"), 'Unexpected Razorpay request');
        return $this->links[basename($url)];
    }

    public function paid(string $link, int $paise): string
    {
        $this->links[$link]['status'] = 'paid';
        $this->links[$link]['amount_paid'] = $paise;
        return 'pay_' . bin2hex(random_bytes(8));
    }

    public function callback(string $link, string $payment): array
    {
        $entity = $this->links[$link];
        return [
            'razorpay_payment_link_id' => $link,
            'razorpay_payment_link_reference_id' => $entity['reference_id'],
            'razorpay_payment_link_status' => $entity['status'],
            'razorpay_payment_id' => $payment,
            'razorpay_signature' => hash_hmac('sha256',
                implode('|', [$link, $entity['reference_id'], $entity['status'], $payment]), $this->keys['key_secret']),
        ];
    }

    public function webhook(string $event, string $link, ?string $payment = null): array
    {
        $payload = ['payment_link' => ['entity' => $this->links[$link]]];
        if ($payment !== null) $payload['payment'] = ['entity' => ['id' => $payment]];
        $raw = json_encode(['event' => $event, 'payload' => $payload], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        return [$raw, hash_hmac('sha256', $raw, $this->keys['webhook_secret'])];
    }
}

function check(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function expectStatus(int $status, callable $operation): void
{
    try {
        $operation();
    } catch (HttpError $e) {
        check($e->status === $status, "Expected HTTP $status, got {$e->status}");
        return;
    }
    throw new RuntimeException("Expected HTTP $status, but the operation succeeded");
}

function balance(): float
{
    return (float)DB::value('SELECT balance_inr FROM wallet WHERE id = 1');
}

function topup(int $id): array
{
    return DB::one('SELECT * FROM wallet_topups WHERE id = ?', [$id]) ?? throw new RuntimeException('Missing top-up');
}

function credits(int $id): int
{
    return (int)DB::value("SELECT count(*) FROM wallet_ledger WHERE kind = 'topup' AND topup_id = ?", [$id]);
}

function scenario(string $name, callable $run): bool
{
    DB::exec('SAVEPOINT h_scenario');
    try {
        $run(new FakeRazorpay());
        echo "PASS $name\n";
        return true;
    } catch (Throwable $e) {
        echo "FAIL $name: {$e->getMessage()}\n";
        return false;
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT h_scenario');
        DB::exec('RELEASE SAVEPOINT h_scenario');
    }
}

$router = new Router();
require __DIR__ . '/../src/routes.php';

$pdo = DB::pdo();
$pdo->beginTransaction();
try {
    Auth::actAs('owner');
    $results = [];
    $results[] = scenario('1. Owner creates a ₹1,000 link and other roles are refused', function (FakeRazorpay $fake) use ($router) {
        $result = $fake->wallet->create(1000);
        $row = topup($result['id']);
        $link = $fake->links[$row['rzp_link_id']];
        $sent = $fake->requests[0][2];
        check($row['method'] === 'razorpay' && $row['status'] === 'pending' && (float)$row['amount_inr'] === 1000.0, 'Expected a pending ₹1,000 Razorpay top-up');
        check($result['url'] === $link['short_url'], 'Short URL was not returned');
        check($sent['amount'] === 100000 && $sent['currency'] === 'INR' && $sent['reference_id'] === (string)$row['id']
            && $sent['callback_url'] === 'https://erp.example.test/api/wallet/return' && $sent['callback_method'] === 'get'
            && $sent['accept_partial'] === false, 'Incorrect payment link request');
        foreach (['accountant', 'mill', 'kynetropo'] as $login) {
            Auth::actAs($login);
            expectStatus(403, fn() => $router->dispatch('POST', '/wallet/payment-link'));
            expectStatus(403, fn() => $fake->wallet->create(1000));
        }
        Auth::actAs('owner');
        foreach ([99, 50001, 100.001] as $badAmount) expectStatus(422, fn() => $fake->wallet->create($badAmount));
        check(count($fake->requests) === 1, 'A refused request reached Razorpay');
    });

    $results[] = scenario('2. A valid callback and webhook credit each top-up once', function (FakeRazorpay $fake) {
        $before = balance();
        $id = $fake->wallet->create(1000)['id'];
        $link = topup($id)['rzp_link_id'];
        $payment = $fake->paid($link, 100000);
        $callback = $fake->callback($link, $payment);
        check($fake->wallet->callback($callback) === 'paid', 'The callback did not report payment');
        check($fake->requests[1][0] === 'GET', 'The callback did not fetch the linked payment');
        check($fake->wallet->callback($callback) === 'paid', 'A repeated callback did not report the existing result');
        $fake->wallet->webhook(...$fake->webhook('payment_link.paid', $link, $payment));
        check(balance() === round($before + 1000, 4) && credits($id) === 1, 'The balance or ledger was credited more or less than once');
        $row = topup($id);
        check($row['status'] === 'paid' && $row['rzp_payment_id'] === $payment && $row['receipt_no'] === $payment && $row['paid_at'],
            'The top-up is missing its paid status or receipt');

        $second = $fake->wallet->create('100.25')['id'];
        $secondLink = topup($second)['rzp_link_id'];
        $secondPayment = $fake->paid($secondLink, 10025);
        $event = $fake->webhook('payment_link.paid', $secondLink, $secondPayment);
        $fake->wallet->webhook(...$event);
        $fake->wallet->webhook(...$event);
        check($fake->wallet->callback($fake->callback($secondLink, $secondPayment)) === 'paid', 'Webhook-first payment was not confirmed');
        check(balance() === round($before + 1100.25, 4) && credits($second) === 1, 'Webhook-first payment did not credit exactly once');
    });

    $results[] = scenario('3. Invalid signatures are refused without credit', function (FakeRazorpay $fake) {
        $before = balance();
        $id = $fake->wallet->create(1000)['id'];
        $link = topup($id)['rzp_link_id'];
        $payment = $fake->paid($link, 100000);
        $callback = $fake->callback($link, $payment);
        $callback['razorpay_signature'] = str_repeat('0', 64);
        expectStatus(400, fn() => $fake->wallet->callback($callback));
        [$body, $signature] = $fake->webhook('payment_link.paid', $link, $payment);
        expectStatus(400, fn() => $fake->wallet->webhook("$body\n", $signature));
        $fake->wallet->webhook(...$fake->webhook('payment_link.unknown', $link, $payment));
        check(count($fake->requests) === 1 && balance() === $before && credits($id) === 0 && topup($id)['status'] === 'pending',
            'An invalid or unknown request caused a fetch or changed the wallet');
    });

    $results[] = scenario('4. Mismatched payment fails without credit and alerts both roles', function (FakeRazorpay $fake) {
        $before = balance();
        $last = (int)DB::value('SELECT coalesce(max(id), 0) FROM notifications');
        $id = $fake->wallet->create(1000)['id'];
        $link = topup($id)['rzp_link_id'];
        $payment = $fake->paid($link, 99999);
        check($fake->wallet->callback($fake->callback($link, $payment)) === 'failed', 'Amount mismatch did not fail the callback');
        $fake->wallet->webhook(...$fake->webhook('payment_link.paid', $link, $payment));
        check(topup($id)['status'] === 'failed' && credits($id) === 0 && balance() === $before, 'A mismatched payment changed the wallet');
        $alerts = DB::all("SELECT role FROM notifications WHERE id > ? AND kind = 'wallet_topup_mismatch' ORDER BY role", [$last]);
        check(array_column($alerts, 'role') === ['owner', 'super_admin'], 'The owner and Kynetropo should each get one alert');
    });

    $results[] = scenario('5. Settings, wallet data and audit expose no credentials', function (FakeRazorpay $fake) use ($router) {
        foreach (['GET', 'PUT', 'DELETE'] as $method) expectStatus(403, fn() => $router->dispatch($method, '/wallet/razorpay-settings'));
        $linkResponse = $fake->wallet->create(1000);
        Auth::actAs('kynetropo');
        $saved = RazorpaySettings::save(['mode' => 'test']);
        $read = RazorpaySettings::get();
        check($saved === $read && $read === [
            'mode' => 'test', 'key_id_saved' => true, 'key_id_last4' => substr($fake->keys['key_id'], -4),
            'key_secret_saved' => true, 'webhook_secret_saved' => true,
        ], 'Settings did not return only the mode and masked credential metadata');
        $row = DB::one('SELECT * FROM razorpay_settings WHERE active');
        foreach (['key_id', 'key_secret', 'webhook_secret'] as $field) {
            check($row[$field . '_enc'] !== $fake->keys[$field] && Fmt::decrypt($row[$field . '_enc']) === $fake->keys[$field],
                "The $field was not encrypted");
        }
        $removed = RazorpaySettings::remove();
        check(!$removed['key_id_saved'] && !$removed['key_secret_saved'] && !$removed['webhook_secret_saved']
            && $removed['key_id_last4'] === null, 'Removed credentials still appear in settings');
        $audit = DB::all("SELECT action, before, after, note FROM audit_log WHERE entity = 'razorpay_settings' AND entity_id = ? ORDER BY id", [$row['id']]);
        check(array_column($audit, 'action') === ['save', 'remove'], 'Save and remove were not both audited');
        $exposed = json_encode([$linkResponse, $saved, $read, $removed, WalletTopups::overview(), $audit], JSON_THROW_ON_ERROR);
        foreach (['key_id', 'key_secret', 'webhook_secret'] as $field) {
            check(!str_contains($exposed, $fake->keys[$field]) && !str_contains($exposed, $row[$field . '_enc']), "Leaked $field");
        }
        Auth::actAs('owner');
        expectStatus(503, fn() => $fake->wallet->create(1000));
        $link = topup($linkResponse['id'])['rzp_link_id'];
        $payment = $fake->paid($link, 100000);
        $fake->wallet->webhook(...$fake->webhook('payment_link.paid', $link, $payment));
        check(topup($linkResponse['id'])['status'] === 'paid', 'An existing link could not settle after settings removal');
    });

    $results[] = scenario('Expired callback and cancelled webhook fail without credit', function (FakeRazorpay $fake) {
        $before = balance();
        $expired = $fake->wallet->create(500)['id'];
        $link = topup($expired)['rzp_link_id'];
        $fake->links[$link]['status'] = 'expired';
        check($fake->wallet->callback($fake->callback($link, '')) === 'failed', 'Expired link did not fail');
        $cancelled = $fake->wallet->create(500)['id'];
        $link = topup($cancelled)['rzp_link_id'];
        $fake->links[$link]['status'] = 'cancelled';
        $fake->wallet->webhook(...$fake->webhook('payment_link.cancelled', $link));
        check(topup($expired)['status'] === 'failed' && topup($cancelled)['status'] === 'failed'
            && credits($expired) === 0 && credits($cancelled) === 0 && balance() === $before, 'Closed links changed the wallet');
    });
} finally {
    $pdo->rollBack();
}
exit(in_array(false, $results, true) ? 1 : 0);
