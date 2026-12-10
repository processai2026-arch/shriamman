<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Ai\DataSets;
use App\Ai\Documents;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Books;
use App\Domain\Reports;
use App\Domain\Sales;
use App\Domain\Stock;
use App\Domain\StockCounts;

function check(bool $condition, string $reason): void
{
    if (!$condition) throw new RuntimeException($reason);
}

function equalAmount(float $expected, mixed $actual, string $label): void
{
    check(is_numeric($actual) && abs($expected - (float)$actual) < 0.00005, "{$label}: expected {$expected}, got " . var_export($actual, true));
}

function expectStatus(int $status, callable $call, string $label): void
{
    try {
        $call();
    } catch (HttpError $e) {
        check($e->status === $status, "{$label}: expected {$status}, got {$e->status} ({$e->getMessage()})");
        return;
    }
    throw new RuntimeException("{$label}: request succeeded with an invalid input or role");
}

function item(string $name, string $kind, ?float $pack, string $commodity): int
{
    $kgUnit = (int)DB::value("SELECT id FROM units WHERE symbol = 'kgs'");
    return DB::insert('stock_items', [
        'name' => $name, 'kind' => $kind, 'commodity' => $commodity, 'pack_kg' => $pack, 'hsn' => '07133110', 'gst_rate' => 0,
        'unit_id' => $pack ? (int)DB::value("SELECT id FROM units WHERE symbol = 'Bag'") : $kgUnit, 'alt_unit_id' => $pack ? $kgUnit : null,
    ]);
}

function load(int $item, int $godown, string $label, int $number, float $rate): array
{
    $supplier = Books::ledgerId($label, 'Sundry Creditors');
    $po = DB::insert('purchase_orders', ['party_ledger_id' => $supplier, 'item_id' => $item, 'qty_kg' => 1500, 'rate_per_kg' => $rate]);
    $bill = "{$label}-1";
    $id = DB::insert('loads', [
        'po_id' => $po, 'load_no' => 1, 'vehicle_no' => "ZZ00ZZ{$number}", 'bill_no' => $bill, 'bill_date' => date('Y-m-d'),
        'godown_id' => $godown, 'bags' => 30, 'origin_net_kg' => 1500, 'theni_net_kg' => 1500,
        'bill_rate_per_kg' => $rate, 'bill_amount' => 1500 * $rate, 'status' => 'posted',
    ]);
    $purchase = Books::ledgerId("{$label} purchase", 'Purchase Accounts');
    $voucher = Books::post(['type' => 'Purchase', 'date' => date('Y-m-d'), 'po_id' => $po, 'load_id' => $id,
        'party_ledger_id' => $supplier, 'supplier_inv_no' => $bill, 'created_by' => Auth::id()],
        [[$purchase, 1500 * $rate], [$supplier, -1500 * $rate]], [[$item, $godown, 'raw', 1, 30, 1500, $rate, 1500 * $rate]]);
    return ['id' => $id, 'party' => $supplier, 'po' => $po, 'voucher' => $voucher];
}

function materialReport(int $load, float $min, float $max): int
{
    $doc = DB::insert('documents', ['load_id' => $load, 'doc_type' => 'material_report', 'file_path' => 'invented-material-report.pdf',
        'mime' => 'application/pdf', 'sha256' => hash('sha256', "brief-c-invented-{$load}"), 'status' => 'read']);
    // Exercise the same persistence path as OCR without loading a file or calling a provider.
    (new ReflectionMethod(Documents::class, 'saveQuality'))->invoke(null, [
        'date' => date('Y-m-d'), 'outturn_min' => $min, 'outturn_max' => $max,
        'mesh_size_alt' => 5, 'mesh4_g' => 72, 'mesh6_g' => 38,
    ], $load, $doc);
    return $doc;
}

function receive(int $item, int $godown, string $state, float $bags, float $kg, float $value, ?string $date = null): int
{
    return Books::post(['type' => 'Receipt Note', 'date' => $date ?? date('Y-m-d'), 'created_by' => Auth::id()],
        [], [[$item, $godown, $state, 1, $bags, $kg, $value / $kg, $value]]);
}

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
$prefix = 'Brief C invented ' . bin2hex(random_bytes(5));
$failed = 0;

function scenario(string $label, callable $run): void
{
    global $failed;
    DB::exec('SAVEPOINT brief_c_scenario');
    try {
        $run();
        DB::exec('SET CONSTRAINTS voucher_balanced IMMEDIATE');
        echo "PASS {$label}\n";
    } catch (Throwable $e) {
        ++$failed;
        echo "FAIL {$label}: {$e->getMessage()}\n";
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT brief_c_scenario');
        DB::exec('RELEASE SAVEPOINT brief_c_scenario');
        Auth::actAs('owner');
    }
}

try {
    $fg = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
    check($fg > 0, 'The base FG store is missing');

    scenario('1. Lots keep their own purchase cost and weighted promise', function () use ($prefix) {
        $godown = DB::insert('godowns', ['name' => "{$prefix} raw lots"]);
        $raw = item("50 kg {$prefix} Raw 1", 'raw', 50, $prefix);
        $a = load($raw, $godown, "{$prefix} Supplier A", 1001, 40);
        $b = load($raw, $godown, "{$prefix} Supplier B", 1002, 60);
        materialReport($a['id'], 70, 72);
        materialReport($b['id'], 75, 77);

        $batch = Stock::startMilling(['lots' => [['load_id' => $a['id'], 'kg' => 1000], ['load_id' => $b['id'], 'kg' => 1000]]]);
        equalAmount(2000, $batch['input_kg'], 'Input kg');
        equalAmount(73.5, $batch['expected_dal_pct'], 'Weighted dal yield');
        check(str_contains($batch['expected_basis'], 'ZZ00ZZ1001') && str_contains($batch['expected_basis'], 'ZZ00ZZ1002'), 'Expected basis omits a lorry');
        $moves = array_column(DB::all("SELECT load_id, value FROM stock_moves WHERE voucher_id = ? AND direction = -1 AND state = 'raw'", [$batch['issue_voucher_id']]), 'value', 'load_id');
        equalAmount(40000, $moves[$a['id']] ?? null, 'First lot issue value');
        equalAmount(60000, $moves[$b['id']] ?? null, 'Second lot issue value');
        $lot = DB::one('SELECT * FROM raw_lots WHERE load_id = ?', [$a['id']]);
        equalAmount(1500, $lot['kg_in'], 'First lot receipt');
        equalAmount(1000, $lot['kg_issued'], 'First lot kg milled');
        equalAmount(500, $lot['kg_left'], 'First lot remaining');
        equalAmount(40, $lot['cost_per_kg'], 'First lot cost/kg');
        equalAmount(100000, DB::value("SELECT SUM(value) FROM stock_moves WHERE voucher_id = ? AND state = 'wip'", [$batch['issue_voucher_id']]), 'Batch raw value');
        expectStatus(422, fn() => Stock::startMilling(['lots' => [['load_id' => $a['id'], 'kg' => 501]]]), 'Lot over-issue');
        expectStatus(422, fn() => Stock::startMilling(['input_item_id' => $raw, 'godown_id' => $godown, 'input_kg' => 1]), 'Opening-stock path on lot-only stock');
    });

    scenario('2. Material Report stores the mesh and supplier', function () use ($prefix) {
        $godown = DB::insert('godowns', ['name' => "{$prefix} quality"]);
        $raw = item("50 kg {$prefix} Raw 2", 'raw', 50, $prefix);
        $load = load($raw, $godown, "{$prefix} Quality Supplier", 1003, 40);
        $doc = materialReport($load['id'], 70, 72);
        $quality = DB::one('SELECT * FROM quality_checks WHERE document_id = ?', [$doc]);
        check((int)$quality['party_ledger_id'] === $load['party'], 'Supplier ledger was not linked');
        equalAmount(5, $quality['mesh_size_alt'], 'Changed mesh size');
        equalAmount(72, $quality['mesh4_g'], 'Changed row sample grams');
        equalAmount(38, $quality['mesh6_g'], '6-mesh sample grams');
    });

    scenario('3. One 50 kg bag becomes 30 kg packed and 20 kg loose', function () use ($prefix, $fg) {
        $from = item("50 kg {$prefix} Dal", 'finished', 50, $prefix);
        $to = item("30 kg {$prefix} Dal", 'finished', 30, $prefix);
        receive($from, $fg, 'finished', 1, 50, 500);
        $r = Stock::repack($from, 1, $to);
        equalAmount(1, $r['to_bags'], 'Bags packed');
        equalAmount(30, $r['packed_kg'], 'Packed kg');
        equalAmount(20, $r['loose_kg'], 'Loose kg');
        check($r['loose_item'] === "Loose {$prefix} Dal", 'Wrong loose item name');
        $moves = array_column(DB::all('SELECT item_id, kg, bags, value FROM stock_moves WHERE voucher_id = ?', [$r['voucher_id']]), null, 'item_id');
        $loose = $moves[$r['loose_item_id']];
        equalAmount(1, $moves[$to]['bags'], 'Packed stock bags');
        equalAmount(30, $moves[$to]['kg'], 'Packed stock kg');
        equalAmount(0, $loose['bags'], 'Loose stock bags');
        equalAmount(20, $loose['kg'], 'Loose stock kg');
        equalAmount(300, $moves[$to]['value'], 'Packed value');
        equalAmount(200, $loose['value'], 'Loose value');
        equalAmount((float)$moves[$from]['value'], (float)$moves[$to]['value'] + (float)$loose['value'], 'Value carried over');
        receive($from, $fg, 'finished', 1, 50, 500);
        check(Stock::repack($from, 1, $to)['loose_item_id'] === $r['loose_item_id'], 'Existing loose item was not reused');
    });

    scenario('4. Ledger orders voucher history and ends at the book balance', function () use ($prefix) {
        $godown = DB::insert('godowns', ['name' => "{$prefix} ledger"]);
        $item = item("25 kg {$prefix} Ledger Item", 'finished', 25, $prefix);
        $receipt = receive($item, $godown, 'finished', 4, 100, 1000, '2001-01-03');
        $issue = Books::post(['type' => 'Stock Journal', 'date' => '2001-01-02'], [],
            [[$item, $godown, 'finished', -1, 1, 25, 10, 250]], 'import');
        $row = Stock::itemLedger($item, $godown)['moves'];
        check(count($row) === 2 && (int)$row[0]['voucher_id'] === $issue && (int)$row[1]['voucher_id'] === $receipt, 'Movements are not in date order');
        check($row[0]['negative_day'] === true && $row[1]['negative_day'] === false, 'Backdated negative movement was not highlighted');
        check($row[1]['voucher_link'] === "/vouchers/{$receipt}", 'Voucher link is missing');
        $book = Stock::available($item, $godown);
        equalAmount((float)$book['kg'], $row[1]['running_kg'], 'Closing kg');
        equalAmount((float)$book['bags'], $row[1]['running_bags'], 'Closing bags');
        $filtered = Stock::itemLedger($item, $godown, '2001-01-03', '2001-01-03');
        equalAmount(-25, $filtered['opening'][0]['running_kg'], 'Opening kg at range start');
        check(count($filtered['moves']) === 1, 'Date filter returned a move outside the range');
    });

    scenario('5. Owner approves a staff count and confirms their own count', function () use ($prefix) {
        $godown = DB::insert('godowns', ['name' => "{$prefix} count"]);
        $item = item("50 kg {$prefix} Count Item", 'finished', 50, $prefix);
        receive($item, $godown, 'finished', 5, 250, 2500);
        Auth::actAs('accountant');
        $c = StockCounts::create(['godown_id' => $godown, 'lines' => [['item_id' => $item, 'counted_bags' => 3]]]);
        equalAmount(-2, $c['lines'][0]['diff_bags'], 'Draft bag variance');
        equalAmount(-100, $c['lines'][0]['diff_kg'], 'Draft weight variance');
        expectStatus(403, fn() => StockCounts::approve((int)$c['id']), 'Non-owner approval');
        Auth::actAs('owner');
        $owner = Auth::id();
        $approved = StockCounts::approve((int)$c['id']);
        check($approved['status'] === 'approved' && (int)$approved['approved_by'] === $owner, 'Staff count was not approved by the owner');
        check($approved['approval_note'] === null, 'Staff count has a self-approval note');
        $type = DB::value('SELECT t.name FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id WHERE v.id = ?', [$approved['stock_voucher_id']]);
        check($type === 'Physical Stock', 'Physical Stock voucher is missing');
        $book = Stock::available($item, $godown);
        equalAmount(3, $book['bags'], 'Counted bags in book stock');
        equalAmount(150, $book['kg'], 'Counted kg in book stock');
        equalAmount(1000, DB::value("SELECT SUM(e.amount) FROM voucher_entries e JOIN ledgers l ON l.id = e.ledger_id
            JOIN ledger_groups g ON g.id = l.group_id AND g.name = 'Indirect Expenses'
            WHERE e.voucher_id = ? AND l.name = 'Stock Shortage / Excess'", [$approved['journal_voucher_id']]), 'Shortage debit');
        expectStatus(409, fn() => StockCounts::approve((int)$c['id']), 'Repeated approval');

        $countNote = 'Counted after the last dispatch';
        $own = StockCounts::create(['godown_id' => $godown, 'note' => $countNote,
            'lines' => [['item_id' => $item, 'counted_bags' => 2]]]);
        $ownId = (int)$own['id'];
        expectStatus(422, fn() => StockCounts::approve($ownId), 'Owner approval without the required note');
        $draft = StockCounts::detail($ownId);
        check($draft['status'] === 'draft' && $draft['stock_voucher_id'] === null && $draft['journal_voucher_id'] === null,
            'Approval without the note changed the draft or posted a voucher');
        equalAmount(3, Stock::available($item, $godown)['bags'], 'Book bags after refused approval');

        $approvalNote = 'Counted and approved by the owner';
        $approved = StockCounts::approve($ownId, ['note' => $approvalNote]);
        check($approved['status'] === 'approved' && (int)$approved['approved_by'] === $owner, 'Owner count was not approved by the owner');
        check($approved['approval_note'] === $approvalNote && $approved['note'] === $countNote, 'Stored count notes are incorrect');
        $audit = DB::one("SELECT user_id, note FROM audit_log WHERE entity = 'stock_count' AND entity_id = ? AND action = 'approve'", [$ownId]);
        check($audit && (int)$audit['user_id'] === $owner && $audit['note'] === $approvalNote, 'Approval note is missing from the owner’s audit entry');
        $book = Stock::available($item, $godown);
        equalAmount(2, $book['bags'], 'Owner-counted bags in book stock');
        equalAmount(100, $book['kg'], 'Owner-counted kg in book stock');
    });

    scenario('6. Batch expenses carry into outputs and daily profit uses posted sales costs', function () use ($prefix, $fg) {
        $godown = DB::insert('godowns', ['name' => "{$prefix} costing"]);
        $raw = item("50 kg {$prefix} Cost Raw", 'raw', 50, $prefix);
        $dal = item("50 kg {$prefix} Cost Dal", 'finished', 50, $prefix);
        $split = item("50 kg {$prefix} Cost Split", 'byproduct', 50, $prefix);
        DB::exec("UPDATE yield_standards SET item_id = ? WHERE output_kind = 'dal'", [$dal]);
        DB::exec("UPDATE yield_standards SET item_id = ? WHERE output_kind = 'split'", [$split]);
        receive($raw, $godown, 'raw', 8, 400, 4000);
        $a = Stock::startMilling(['input_item_id' => $raw, 'input_kg' => 100, 'godown_id' => $godown]);
        $b = Stock::startMilling(['input_item_id' => $raw, 'input_kg' => 300, 'godown_id' => $godown]);

        $direct = Books::ledgerId("{$prefix} Mill Power", 'Direct Expenses');
        $cash = Books::ledgerId("{$prefix} Test Cash", 'Cash-in-Hand');
        $today = date('Y-m-d');
        $expense = Books::post(['type' => 'Payment', 'date' => $today], [[$direct, 400], [$cash, -400]]);
        $eligibleKg = (float)DB::value("SELECT SUM(b.input_kg) FROM milling_batches b JOIN vouchers v ON v.id = b.issue_voucher_id
              WHERE b.status = 'running' AND v.status = 'active' AND b.started_at::date <= ?::date", [$today]);

        $endA = Stock::finishMilling((int)$a['id'], ['dal' => 70, 'split' => 20, 'loss' => 10])['batch'];
        $shareA = (float)DB::value('SELECT a.amount FROM milling_expense_allocations a JOIN voucher_entries e ON e.id = a.voucher_entry_id
            WHERE a.batch_id = ? AND e.voucher_id = ? AND e.ledger_id = ?', [$a['id'], $expense, $direct]);
        equalAmount(round(400 * 100 / $eligibleKg, 2), $shareA, 'A share of mill power');

        $later = Books::post(['type' => 'Payment', 'date' => $today], [[$direct, 240], [$cash, -240]]);
        $endB = Stock::finishMilling((int)$b['id'], ['dal' => 210, 'split' => 60, 'loss' => 30])['batch'];
        equalAmount(round((400 - $shareA) * 300 / ($eligibleKg - 100), 2), DB::value('SELECT a.amount FROM milling_expense_allocations a
            JOIN voucher_entries e ON e.id = a.voucher_entry_id WHERE a.batch_id = ? AND e.voucher_id = ? AND e.ledger_id = ?',
            [$b['id'], $expense, $direct]), 'B share of mill power');
        equalAmount(round(240 * 300 / ($eligibleKg - 100), 2), DB::value('SELECT a.amount FROM milling_expense_allocations a
            JOIN voucher_entries e ON e.id = a.voucher_entry_id WHERE a.batch_id = ? AND e.voucher_id = ? AND e.ledger_id = ?',
            [$b['id'], $later, $direct]), 'Late expense goes to next batch');
        equalAmount((float)$endA['expense_value'], DB::value('SELECT expense_value FROM milling_batches WHERE id = ?', [$a['id']]), 'A expense remains frozen');

        foreach ([[$endA, 1000, 70], [$endB, 3000, 210]] as [$batch, $rawCost, $dalKg]) {
            $moves = array_column(DB::all("SELECT item_id, value FROM stock_moves WHERE voucher_id = ? AND state = 'finished' AND direction = 1",
                [$batch['output_voucher_id']]), 'value', 'item_id');
            equalAmount($rawCost + (float)$batch['expense_value'], (float)$moves[$dal] + (float)$moves[$split], 'Output value includes expenses');
            equalAmount(round((float)$moves[$dal] / $dalKg, 4), $batch['cost_per_kg_dal'], 'Stored dal cost');
        }
        $unit = array_column(Reports::unitCosts($today, $today), null, 'id')[$b['id']];
        equalAmount(3000, $unit['raw_cost'], 'Raw cost report');
        equalAmount((float)$endB['cost_per_kg_dal'], $unit['cost_per_kg_dal'], 'Unit cost report');
        equalAmount((float)$endB['cost_per_kg_dal'], DataSets::read('unit_cost', [])['result']['cost_per_kg'], 'Agent unit cost');

        $date = '2097-08-13';
        while (DB::value('SELECT id FROM vouchers WHERE voucher_date = ? LIMIT 1', [$date])) {
            $date = date('Y-m-d', strtotime("{$date} +1 day"));
        }
        $buyer = Books::ledgerId("{$prefix} Test Buyer", 'Sundry Debtors');
        $fgBook = DB::one("SELECT kg, value FROM stock_balances WHERE item_id = ? AND godown_id = ? AND state = 'finished'", [$dal, $fg]);
        $invoice = Sales::create(['date' => $date, 'party_ledger_id' => $buyer,
            'lines' => [['item_id' => $dal, 'bags' => 1, 'rate_per_kg' => 18]]]);
        $sales = (float)DB::value('SELECT SUM(taxable) FROM sales_lines WHERE voucher_id = ?', [$invoice['voucher_id']]);
        $cogs = (float)DB::value('SELECT SUM(value) FROM stock_moves WHERE voucher_id = ? AND direction = -1', [$invoice['voucher_id']]);
        equalAmount(round((float)$fgBook['value'] / (float)$fgBook['kg'] * 50, 2), $cogs, 'Sales stock-out uses average cost');
        $indirect = Books::ledgerId("{$prefix} Indirect Cost", 'Indirect Expenses');
        Books::post(['type' => 'Payment', 'date' => $date], [[$indirect, 25], [$cash, -25]]);
        $row = Reports::dailyProfit($date, $date)[0] ?? [];
        equalAmount($sales, $row['sales'] ?? null, 'Daily taxable sales');
        equalAmount($cogs, $row['cogs'] ?? null, 'Daily cost of goods sold');
        equalAmount($sales - $cogs, $row['gross_margin'] ?? null, 'Daily gross margin');
        equalAmount(25, $row['indirect_expenses'] ?? null, 'Daily indirect expense');
        equalAmount($sales - $cogs - 25, $row['net'] ?? null, 'Daily net profit');
    });
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}

exit($failed ? 1 : 0);
