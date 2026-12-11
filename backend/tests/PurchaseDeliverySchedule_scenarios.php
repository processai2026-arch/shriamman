<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Purchase;
use App\Domain\PurchaseDeliverySchedule as Schedule;

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function mustRefuse(callable $fn, int $status): void
{
    try { $fn(); }
    catch (HttpError $error) { verify($error->status === $status, $error->getMessage()); return; }
    throw new RuntimeException("Expected HTTP $status.");
}

function mustRejectSql(callable $fn, string $code): void
{
    DB::pdo()->exec('SAVEPOINT delivery_guard');
    try { $fn(); }
    catch (PDOException $error) { verify($error->getCode() === $code, $error->getMessage()); return; }
    finally {
        DB::pdo()->exec('ROLLBACK TO SAVEPOINT delivery_guard');
        DB::pdo()->exec('RELEASE SAVEPOINT delivery_guard');
    }
    throw new RuntimeException("Expected SQLSTATE $code.");
}

DB::pdo()->beginTransaction();
try {
    $suffix = bin2hex(random_bytes(4));
    $logins = [];
    foreach (['owner', 'manager', 'accountant', 'mill', 'sales'] as $role) {
        $logins[$role] = "delivery-fixture-$role-$suffix";
        DB::insert('users', ['name' => "Fixture $role", 'login' => $logins[$role], 'role' => $role, 'password_hash' => 'unused-fixture']);
    }
    Auth::actAs($logins['owner']);
    $owner = Auth::id();
    $supplier = DB::insert('ledgers', ['name' => "Delivery fixture supplier $suffix",
        'group_id' => DB::value("SELECT id FROM ledger_groups WHERE name = 'Sundry Creditors'")]);
    $item = DB::insert('stock_items', ['name' => "Delivery fixture stock $suffix", 'kind' => 'raw', 'commodity' => 'Fixture pulse',
        'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'kgs'")]);
    $deal = fn() => (int)Purchase::create(['party_ledger_id' => $supplier, 'item_id' => $item,
        'qty_kg' => 60000, 'rate_input' => 50, 'order_date' => '2030-01-01', 'delivery_from' => '2031-05-01'])['id'];
    $po = $deal();
    $other = $deal();
    $actual = fn(int $id, int $number, string $status, float $kg) => DB::insert('loads', [
        'po_id' => $id, 'load_no' => $number, 'vehicle_no' => 'TN00ZZ900' . $number, 'status' => $status,
        'origin_net_kg' => $kg, 'theni_net_kg' => $kg - 100,
    ]);
    $received = $actual($po, 1, 'posted', 20500);
    $available = $actual($po, 2, 'arriving', 5500);
    $rejected = $actual($po, 3, 'rejected', 5000);
    $foreign = $actual($other, 1, 'arriving', 1000);
    $loadsBefore = DB::all('SELECT * FROM loads WHERE po_id = ? ORDER BY id', [$po]);
    $progressBefore = DB::one('SELECT * FROM po_progress WHERE po_id = ?', [$po]);
    $tasks = fn(string $day) => array_values(array_filter(Schedule::dueTasks($day), fn($row) => $row['deal_id'] === $po));
    $linkInput = fn(int $loadId) => ['actual_load_id' => $loadId, 'confirmed' => true];
    $auditCount = fn(string $action, int $id) => (int)DB::value("SELECT COUNT(*) FROM audit_log WHERE entity = 'purchase_order'
        AND entity_id = ? AND action = ? AND (after->>'id')::bigint = ?", [$po, $action, $id]);

    verify(!Schedule::options($po)['plans'] && !$tasks('2031-05-15'), 'Legacy dates or actual lorries created a plan.');
    verify(Schedule::addPlans($po, []) === [], 'An empty schedule created records.');
    $schema = Schedule::planListSchema();
    verify($schema['type'] === 'array' && $schema['items']['type'] === 'object'
        && array_keys($schema['items']['properties']) === ['expected_from', 'expected_to', 'qty_kg'], 'Agent schema did not describe a typed list.');
    foreach ([['expected_to' => '2031-05-15'], ['expected_from' => '2031-05-15', 'expected_to' => '2031-05-14'],
        ['expected_from' => '2031-02-29'], ['expected_from' => '0000-01-01'], ['expected_from' => []],
        ['qty_kg' => 0], ['qty_kg' => -1], ['qty_kg' => 1.0001], ['qty_kg' => '1.9999'], ['qty_kg' => INF],
        ['qty_kg' => '100000000000'], ['vehicle_no' => 'TN00ZZ9000'], 'bad row'] as $invalid) {
        mustRefuse(fn() => Schedule::validatePlans([$invalid]), 422);
    }
    mustRefuse(fn() => Schedule::validatePlans(['qty_kg' => 1]), 422);
    mustRefuse(fn() => Schedule::validatePlans([['qty_kg' => 5], ['qty_kg' => 6]], 10.0), 422);
    verify(count(Schedule::validatePlans([['qty_kg' => .1], ['qty_kg' => .2]], .3)) === 2, 'Fractional kg lost precision.');
    try {
        DB::pdo()->exec('SAVEPOINT delivery_confirmation');
        $invalidDeal = $deal();
        Schedule::addPlans($invalidDeal, [[], ['qty_kg' => 60000.001]], 'agent');
        throw new RuntimeException('An invalid confirmed schedule was saved.');
    } catch (HttpError $error) {
        verify($error->status === 422, $error->getMessage());
        DB::pdo()->exec('ROLLBACK TO SAVEPOINT delivery_confirmation');
        DB::pdo()->exec('RELEASE SAVEPOINT delivery_confirmation');
        verify(!DB::value('SELECT 1 FROM purchase_orders WHERE id = ?', [$invalidDeal]), 'A failed schedule left a new deal behind.');
    }
    echo "PASS legacy orders, optional plans, typed fields and atomic confirmation\n";

    [$later, $window, $past, $unknown] = array_map(fn($p) => (int)$p['id'], Schedule::addPlans($po, [
        ['expected_from' => '2031-05-20', 'qty_kg' => 20000],
        ['expected_from' => '2031-05-15', 'expected_to' => '2031-05-17', 'qty_kg' => 16000],
        ['expected_from' => '2031-05-12', 'qty_kg' => 20000],
        [],
    ], 'agent'));
    $options = Schedule::options($po);
    verify(array_map('intval', array_column($options['plans'], 'id')) === [$past, $window, $later, $unknown], 'Plan list was not date ordered.');
    verify(array_map('intval', array_column($options['available_loads'], 'id')) === [$received, $available], 'Actual-load options included an ineligible record.');
    mustRefuse(fn() => Schedule::addPlans($po, [[], ['qty_kg' => 4000.001]]), 422);
    verify(count(Schedule::options($po)['plans']) === 4, 'Rejected batch left a partial schedule.');
    verify(array_column($tasks('2031-05-15'), 'timing') === ['missed', 'due', 'upcoming'], 'Tasks did not distinguish missed, in-window and upcoming dates.');
    verify(array_column($tasks('2031-05-15'), 'due') === [true, true, false], 'Morning summary would use the wrong due tasks.');
    verify(array_column($tasks('2031-05-17'), 'timing') === ['missed', 'due', 'upcoming'], 'The window end should be inclusive.');
    verify(array_column($tasks('2031-05-18'), 'timing') === ['missed', 'missed', 'upcoming'], 'A missed window should keep reminding on later days.');
    verify(array_column($tasks('2031-05-12'), 'timing') === ['due', 'upcoming', 'upcoming'], 'A single date should be due on that date.');
    $change = ['expected_from' => '2031-05-21', 'expected_to' => '2031-05-21', 'qty_kg' => '20000.000'];
    Schedule::edit($po, $later, $change);
    Schedule::edit($po, $later, $change);
    verify($auditCount('edit delivery plan', $later) === 1 && $tasks('2031-05-21')[2]['timing'] === 'due', 'Reschedule or safe edit retry failed.');
    mustRefuse(fn() => Schedule::edit($po, $later, array_replace($change, ['qty_kg' => 24000.001])), 422);
    mustRefuse(fn() => Schedule::edit($other, $later, $change), 404);
    echo "PASS date order, inclusive windows, daily reminders and audited rescheduling\n";

    Auth::actAs($logins['mill']);
    mustRefuse(fn() => Schedule::options($po), 403);
    mustRefuse(fn() => Schedule::addPlans($po, [[]]), 403);
    mustRefuse(fn() => Schedule::link($po, $past, $linkInput($received)), 403);
    Auth::actAs($logins['sales']);
    mustRefuse(fn() => Schedule::edit($po, $past, []), 403);
    Auth::actAs($logins['manager']);
    verify(Schedule::options($po)['can_edit'] && !Schedule::options($po)['can_dismiss'], 'Manager rights were incorrect.');
    mustRefuse(fn() => Schedule::dismiss($po, $past, ['status' => 'waived', 'reason' => 'Fixture']), 403);
    mustRefuse(fn() => Schedule::link($po, $past, ['actual_load_id' => $received, 'confirmed' => 'true']), 422);
    mustRefuse(fn() => Schedule::link($po, $past, $linkInput($foreign)), 422);
    mustRefuse(fn() => Schedule::link($po, $past, $linkInput($rejected)), 422);
    $linked = Schedule::link($po, $past, $linkInput($received));
    verify($linked['status'] === 'linked' && (int)$linked['actual_load_id'] === $received && (int)$linked['updated_by'] === Auth::id(), 'Confirmed arrival link was not saved.');
    verify(Schedule::link($po, $past, $linkInput($received)) === $linked && $auditCount('link planned delivery', $past) === 1, 'Retry duplicated a link or its audit entry.');
    mustRefuse(fn() => Schedule::link($po, $window, $linkInput($received)), 409);
    mustRefuse(fn() => Schedule::link($po, $past, $linkInput($available)), 409);
    mustRefuse(fn() => Schedule::edit($po, $past, []), 409);
    mustRejectSql(fn() => DB::update('purchase_delivery_schedule', $past, ['actual_load_id' => $available]), '23514');
    mustRejectSql(fn() => DB::update('purchase_delivery_schedule', $window, ['status' => 'linked', 'actual_load_id' => $foreign]), '23503');
    mustRejectSql(fn() => DB::update('purchase_delivery_schedule', $window, ['status' => 'linked', 'actual_load_id' => $received]), '23505');
    verify(array_column($tasks('2031-05-18'), 'plan_id') === [$window, $later], 'Linking one load stopped other reminders or left its own reminder open.');
    verify(array_map('intval', array_column(Schedule::options($po)['available_loads'], 'id')) === [$available], 'Linked arrival was still offered.');
    mustRefuse(fn() => Schedule::addPlans($po, [['qty_kg' => 3500.001]]), 422);
    $extra = (int)Schedule::addPlans($po, [['qty_kg' => 3500, 'expected_from' => '2031-05-23']])[0]['id'];
    verify(DB::all('SELECT * FROM loads WHERE po_id = ? ORDER BY id', [$po]) === $loadsBefore
        && DB::one('SELECT * FROM po_progress WHERE po_id = ?', [$po]) === $progressBefore, 'Plans changed actual lorries or purchase progress.');
    echo "PASS authorized explicit links, database constraints, retry and actual weight counted once\n";

    Auth::actAs($logins['owner']);
    mustRefuse(fn() => Schedule::dismiss($po, $window, ['status' => 'waived', 'reason' => '  ']), 422);
    mustRefuse(fn() => Schedule::dismiss($po, $extra, ['status' => 'cancelled']), 422);
    mustRefuse(fn() => Schedule::dismiss($po, $past, ['status' => 'cancelled', 'reason' => 'Fixture']), 409);
    $waiver = ['status' => 'waived', 'reason' => '  Supplier no longer expects this lorry.  '];
    $waived = Schedule::dismiss($po, $window, $waiver);
    verify($waived['reason'] === trim($waiver['reason']) && (int)$waived['updated_by'] === $owner
        && Schedule::dismiss($po, $window, $waiver) === $waived, 'Waiver reason, actor or repeat was incorrect.');
    verify($auditCount('waive planned delivery', $window) === 1, 'Waiver audit missing or repeated.');
    $cancel = Schedule::dismiss($po, $extra, ['status' => 'cancelled', 'reason' => 'Supplier cancelled the trip.']);
    verify($cancel['status'] === 'cancelled' && $auditCount('cancel planned delivery', $extra) === 1, 'Cancellation was not audited.');
    mustRejectSql(fn() => DB::exec('DELETE FROM purchase_delivery_schedule WHERE id = ?', [$extra]), '23514');
    verify(array_column($tasks('2031-05-23'), 'plan_id') === [$later], 'Closed or unknown plans still reminded.');
    Schedule::edit($po, $later, array_replace($change, ['qty_kg' => 39500]));
    echo "PASS reasoned owner waiver and cancellation stop only their reminders and release the estimate\n";

    Auth::actAs($logins['accountant']);
    DB::update('purchase_orders', $po, ['status' => 'complete']);
    verify($tasks('2031-05-23')[0]['plan_id'] === $later, 'Completing the deal silently closed an unmatched plan.');
    DB::update('purchase_orders', $po, ['status' => 'draft']);
    verify(!$tasks('2031-05-23'), 'An unapproved draft sent delivery reminders.');
    DB::update('purchase_orders', $po, ['status' => 'settled']);
    verify(!$tasks('2031-05-23') && !Schedule::options($po)['can_edit'], 'Settled deal still had active scheduling.');
    mustRefuse(fn() => Schedule::addPlans($po, [[]]), 409);
    mustRefuse(fn() => Schedule::edit($po, $later, $change), 409);
    mustRefuse(fn() => Schedule::link($po, $later, $linkInput($available)), 409);
    verify(Schedule::link($po, $past, $linkInput($received)) === $linked, 'A confirmed link retry failed after settlement.');
    Auth::actAs($logins['owner']);
    DB::update('purchase_orders', $po, ['status' => 'cancelled']);
    mustRefuse(fn() => Schedule::dismiss($po, $unknown, ['status' => 'waived', 'reason' => 'Fixture']), 409);
    verify(count(Schedule::options($po)['plans']) === 5 && !$tasks('2031-05-23'), 'Closed deal lost plan history or still sent reminders.');
    echo "PASS draft and closed deal behavior preserves delivery history\n";
} finally {
    DB::pdo()->rollBack();
}
