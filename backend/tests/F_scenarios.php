<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Router;
use App\Domain\Books;
use App\Domain\Reports;
use App\Domain\Sales;
use App\Domain\SalesOrders;

function check(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function expectStatus(int $status, callable $run): void
{
    try {
        $run();
    } catch (HttpError $e) {
        check($e->status === $status, "Expected $status, got {$e->status}: {$e->getMessage()}");
        return;
    }
    throw new RuntimeException("Expected $status, but the operation succeeded");
}

function fixture(): array
{
    Auth::actAs('owner');
    $suffix = bin2hex(random_bytes(5));
    $label = "Task F invented $suffix";
    $logins = [];
    foreach (['sales', 'other' => 'sales', 'store', 'accountant'] as $key => $role) {
        $key = is_int($key) ? $role : $key;
        $login = "f-$key-$suffix";
        DB::insert('users', ['name' => "$label $key", 'login' => $login, 'role' => $role,
            'password_hash' => password_hash(bin2hex(random_bytes(20)), PASSWORD_DEFAULT)]);
        $logins[$key] = $login;
    }
    $customer = DB::insert('ledgers', ['name' => "$label customer", 'place' => 'Example town',
        'group_id' => DB::value("SELECT id FROM ledger_groups WHERE name = 'Sundry Debtors'"), 'credit_days' => 5]);
    $item = DB::insert('stock_items', ['name' => "$label 25 kg pack", 'kind' => 'finished', 'commodity' => "$label dal",
        'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"), 'pack_kg' => 25, 'gst_rate' => 5]);
    $godown = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
    Books::post(['type' => 'Receipt Note', 'date' => date('Y-m-d'), 'created_by' => Auth::id()], [],
        [[$item, $godown, 'finished', 1, 6, 150, 20, 3000]]);
    return $logins + ['customer' => $customer, 'item' => $item, 'godown' => $godown, 'date' => date('Y-m-d'), 'label' => $label];
}

function orderInput(array $f): array
{
    return ['customer_ledger_id' => $f['customer'], 'order_date' => $f['date'], 'delivery_place' => 'Example town',
        'lines' => [['item_id' => $f['item'], 'bags' => 8, 'rate_per_kg' => 32]]];
}

function makeOrder(array $f, bool $confirm): int
{
    Auth::actAs($f['sales']);
    $id = SalesOrders::save(null, orderInput($f))['id'];
    if ($confirm) {
        Auth::actAs('owner');
        SalesOrders::confirm($id);
    }
    return $id;
}

function dispatchInput(array $f, int $lineId, int $bags): array
{
    return ['dispatch_date' => $f['date'], 'vehicle_no' => 'ZZ01ZZ9999', 'bag_count_source' => 'manual',
        'lines' => [['order_line_id' => $lineId, 'bags' => $bags]]];
}

function scenario(string $label, callable $run): bool
{
    DB::exec('SAVEPOINT f_scenario');
    try {
        $run(fixture());
        DB::exec('SET CONSTRAINTS voucher_balanced IMMEDIATE');
        echo "PASS $label\n";
        return true;
    } catch (Throwable $e) {
        fwrite(STDOUT, "FAIL $label: {$e->getMessage()}\n");
        return false;
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT f_scenario');
        DB::exec('RELEASE SAVEPOINT f_scenario');
    }
}

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
$router = new Router();
try {
    require __DIR__ . '/../src/routes.php';

    $one = scenario('1. Sales creates its own drafts and gets only customer credit flags', function (array $f) use ($router) {
        SalesOrders::setCreditTerms($f['customer'], ['credit_limit' => 100]);
        $sales = Books::ledgerId($f['label'] . ' sales', 'Sales Accounts');
        $type = 'GST SALES';
        $bill = Books::nextNo(Books::voucherTypeId($type));
        Books::post(['type' => $type, 'voucher_no' => $bill, 'date' => date('Y-m-d', strtotime('-10 days')), 'party_ledger_id' => $f['customer']],
            [[$f['customer'], 250, 'new', $bill], [$sales, -250]]);

        $id = makeOrder($f, false);
        $order = SalesOrders::detail($id);
        check($order['status'] === 'draft' && (int)$order['taken_by'] === Auth::id(), 'Draft or salesperson was not saved');
        check($order['financial_year'] === Books::fy($f['date']) && (int)$order['order_no'] > 0, 'Financial-year order number missing');
        SalesOrders::save($id, orderInput($f) + ['note' => 'Invented edit']);
        check(SalesOrders::detail($id)['note'] === 'Invented edit', 'Own draft could not be edited');
        expectStatus(403, fn() => $router->dispatch('GET', '/vouchers'));
        expectStatus(403, fn() => $router->dispatch('GET', '/purchase/deals'));
        expectStatus(403, fn() => $router->dispatch('GET', '/masters/ledgers'));
        expectStatus(403, fn() => $router->dispatch('POST', "/sales/orders/$id/confirm"));
        $customer = array_column(SalesOrders::customers(), null, 'id')[$f['customer']] ?? [];
        check($customer && !array_key_exists('balance', $customer) && !array_key_exists('credit_limit', $customer), 'Customer ledger amounts leaked or customer was missing');
        check($customer['over_credit_limit'] && $customer['overdue'], 'Customer credit flags were not calculated');
        $stock = array_column(SalesOrders::stock(), null, 'id')[$f['item']] ?? [];
        check((float)($stock['bags'] ?? -1) === 6.0 && !array_key_exists('value', $stock), 'Bag availability missing or stock value leaked');
        SalesOrders::recordVisit(['customer_ledger_id' => $f['customer'], 'visit_date' => $f['date'],
            'note' => 'Invented visit', 'latitude' => 1.25, 'longitude' => 2.5]);
        check(count(SalesOrders::visits()) === 1 && (float)SalesOrders::visits()[0]['latitude'] === 1.25, 'Visit and optional GPS were not saved');
        Auth::actAs($f['other']);
        expectStatus(404, fn() => SalesOrders::detail($id));
        expectStatus(403, fn() => SalesOrders::save($id, orderInput($f)));
        check(!SalesOrders::visits(), 'Sales user could see another user’s visits');
    });

    $two = scenario('2. Owner confirms, store loads part, Accounts invoices the dispatch once', function (array $f) {
        $id = makeOrder($f, true);
        $before = Reports::dailyProfit($f['date'], $f['date']);
        Auth::actAs($f['store']);
        check(in_array($id, array_map('intval', array_column(SalesOrders::list(), 'id')), true), 'Confirmed order is missing from the store list');
        $line = SalesOrders::detail($id)['lines'][0];
        check(!array_key_exists('rate_per_kg', $line), 'Store received a selling rate');
        $dispatch = SalesOrders::load($id, dispatchInput($f, (int)$line['id'], 2));
        check($dispatch['order_status'] === 'part_dispatched', 'Partial loading gave the wrong order status');
        $stockBags = fn() => (float)DB::value("SELECT bags FROM stock_balances WHERE item_id = ? AND godown_id = ? AND state = 'finished'", [$f['item'], $f['godown']]);
        check($stockBags() === 4.0, 'Delivery Note did not remove the loaded bags');
        $dispatchId = $dispatch['id'];
        Auth::actAs($f['accountant']);
        $draft = SalesOrders::invoiceDraft($dispatchId);
        check((float)$draft['lines'][0]['kg'] === 50.0 && (float)$draft['lines'][0]['rate_per_kg'] === 32.0, 'Prefill did not use loaded weight and the order rate');
        $invoice = Sales::create(['dispatch_id' => $dispatchId, 'date' => $f['date'], 'lines' => []]);
        check((int)DB::value('SELECT dispatch_id FROM vouchers WHERE id = ?', [$invoice['voucher_id']]) === $dispatchId, 'GST voucher is missing the dispatch link');
        check((float)$invoice['total'] === 1680.0, 'GST invoice total differs from the loaded quantity and order rate');
        check(DB::value('SELECT status FROM dispatches WHERE id = ?', [$dispatchId]) === 'invoiced', 'Dispatch was not marked invoiced');
        check(SalesOrders::detail($id)['status'] === 'part_dispatched' && $stockBags() === 4.0, 'Invoice changed the order status or deducted stock twice');
        expectStatus(409, fn() => Sales::create(['dispatch_id' => $dispatchId]));
        $after = Reports::dailyProfit($f['date'], $f['date']);
        check((float)$after[0]['cogs'] - (float)($before[0]['cogs'] ?? 0) === 1000.0, 'Daily profit omitted the dispatch stock cost');

        Auth::actAs('owner');
        Books::cancelStandalone($invoice['voucher_id'], 'Invented cancellation');
        check(DB::value('SELECT status FROM dispatches WHERE id = ?', [$dispatchId]) === 'loaded' && $stockBags() === 4.0,
            'Invoice reversal should leave the dispatch loaded');
        $replacement = Sales::create(['dispatch_id' => $dispatchId, 'date' => $f['date']]);
        check($replacement['voucher_id'] !== $invoice['voucher_id'], 'Replacement did not get a new voucher');
        Books::cancelStandalone($replacement['voucher_id'], 'Invented cancellation');
        Auth::actAs($f['store']);
        SalesOrders::cancelDispatch($dispatchId);
        check($stockBags() === 6.0 && SalesOrders::detail($id)['status'] === 'confirmed', 'Dispatch reversal did not restore stock and the load queue');
    });

    $three = scenario('3. Store cannot dispatch more bags than stock', function (array $f) {
        $id = makeOrder($f, true);
        Auth::actAs($f['store']);
        $lineId = (int)SalesOrders::detail($id)['lines'][0]['id'];
        expectStatus(422, fn() => SalesOrders::load($id, dispatchInput($f, $lineId, 7)));
        $order = SalesOrders::detail($id);
        check($order['status'] === 'confirmed' && !$order['dispatches'], 'A rejected load left an order or dispatch change');
        $stock = array_column(SalesOrders::stock(), null, 'id');
        check((float)$stock[$f['item']]['bags'] === 6.0, 'A rejected load changed stock');
    });
} finally {
    $pdo->rollBack();
}
exit($one && $two && $three ? 0 : 1);
