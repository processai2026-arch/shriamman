<?php
declare(strict_types=1);

// Comprehensive negative + positive regression tests for all 20 Wave 1B audit findings:
// C4, C5, C6, C7, C8, H10, H11, H12, H14, H15, H16, H17, H18, H19, H20, H21, H22, H23, H24, H31.

require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Documents;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Rules;
use App\Domain\Bank;
use App\Domain\Books;
use App\Domain\Claims;
use App\Domain\Gst;
use App\Domain\LoadEvidence;
use App\Domain\Loads;
use App\Domain\OwnerReports;
use App\Domain\Purchase;
use App\Domain\PurchasePayment;
use App\Domain\PurchaseTax;
use App\Domain\Reports;
use App\Domain\Sales;
use App\Domain\SalesOrders;
use App\Domain\Settlement;
use App\Domain\Stock;
use App\Domain\StockCounts;

function assertTrue(bool $ok, string $msg): void
{
    if (!$ok) throw new RuntimeException($msg);
}

function assertStatus(int $expectedStatus, callable $fn, string $contains = ''): HttpError
{
    DB::exec('SAVEPOINT audit_expect_err');
    try {
        $fn();
    } catch (HttpError $e) {
        DB::exec('ROLLBACK TO SAVEPOINT audit_expect_err');
        DB::exec('RELEASE SAVEPOINT audit_expect_err');
        if ($e->status !== $expectedStatus) {
            throw new RuntimeException("Expected HTTP {$expectedStatus}, got {$e->status}: {$e->getMessage()}");
        }
        if ($contains !== '' && stripos($e->getMessage(), $contains) === false) {
            throw new RuntimeException("Expected message containing '{$contains}', got: {$e->getMessage()}");
        }
        return $e;
    }
    DB::exec('RELEASE SAVEPOINT audit_expect_err');
    throw new RuntimeException("Expected HTTP {$expectedStatus} error" . ($contains ? " containing '{$contains}'" : ''));
}

function setRule(string $key, mixed $value): void
{
    DB::exec('UPDATE rules SET value = ?::jsonb WHERE key = ?', [json_encode($value, JSON_THROW_ON_ERROR), $key]);
    (new ReflectionProperty(Rules::class, 'all'))->setValue(null, null);
}

function addDoc(int $loadId, string $type, array $fields, ?float $confidence = 0.98, string $status = 'read'): int
{
    return DB::insert('documents', [
        'load_id' => $loadId, 'doc_type' => $type, 'fields' => $fields, 'confidence' => $confidence,
        'status' => $status, 'mime' => 'application/pdf', 'file_path' => 'audit/test.pdf',
        'original_name' => "$type.pdf", 'sha256' => bin2hex(random_bytes(32)), 'uploaded_by' => Auth::id(),
    ]);
}

function fullDocs(int $loadId, string $plate, string $seller, float $rate = 90.0, float $kg = 1000.0, float $theniKg = 1000.0, float $taxAmount = 0.0, string $docBillType = 'tax_invoice'): array
{
    $taxable = round($kg * $rate, 2);
    $amount = round($taxable + $taxAmount, 2);
    $bags = (int)round($kg / 50);
    $bill = [
        'bill_no' => "INV-$loadId", 'bill_date' => '2026-11-05', 'vehicle_no' => $plate, 'seller' => $seller,
        'item' => 'Black Gram FAQ', 'bags' => $bags, 'kg' => $kg, 'rate_per_kg' => $rate,
        'taxable_amount' => $taxable, 'tax_amount' => $taxAmount, 'amount' => $amount,
        'proforma_no' => "PF-$loadId", 'is_original' => true,
    ];
    return [
        $docBillType => $bill,
        'proforma' => ['proforma_no' => "PF-$loadId", 'date' => '2026-11-04', 'seller' => $seller, 'vehicle_no' => $plate,
            'item' => 'Black Gram FAQ', 'bags' => $bags, 'qty' => $kg, 'qty_unit' => 'kg', 'rate' => $rate, 'rate_unit' => 'kg', 'amount' => $taxable],
        'origin_weighbridge' => ['vehicle_no' => $plate, 'material' => 'Urad', 'gross' => $kg + 10000, 'tare' => 10000, 'net' => $kg, 'bags' => $bags, 'at' => '2026-11-05 08:00:00'],
        'theni_weighbridge' => ['vehicle_no' => $plate, 'gross' => $theniKg + 10000, 'tare' => 10000, 'net' => $theniKg, 'bags' => $bags, 'at' => '2026-11-05 18:00:00'],
        'lorry_receipt' => ['lr_no' => "LR-$loadId", 'date' => '2026-11-05', 'vehicle_no' => $plate, 'transporter' => 'Audit Transport', 'freight' => 0],
        'gps_photo' => ['plate' => $plate, 'place' => 'Theni', 'at' => '2026-11-05 18:10:00', 'lat' => 10.0, 'lng' => 77.0],
    ];
}

function nextPlate(): string
{
    do {
        $p = 'ZZ99AU' . random_int(1000, 9999);
    } while (DB::value('SELECT 1 FROM vehicles WHERE regn_no = ?', [$p]));
    return $p;
}

$failures = 0;
function scenario(string $name, callable $run): void
{
    global $failures;
    DB::exec('SAVEPOINT audit_case');
    try {
        $run();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL $name — {$e->getMessage()}\n";
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT audit_case');
        DB::exec('RELEASE SAVEPOINT audit_case');
        (new ReflectionProperty(Rules::class, 'all'))->setValue(null, null);
        Auth::actAs('owner');
    }
}

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
try {
    foreach (['auto_accept_when_all_match' => false, 'proforma_kg_tolerance_kg' => 0, 'rate_tolerance_per_kg' => 0,
        'weight_shortage_tolerance_kg' => 50, 'weight_shortage_tolerance_pct' => 0.5, 'ocr_min_confidence' => 0.7,
        'mill_lat' => '', 'mill_lng' => '', 'gps_max_km_from_mill' => 2,
        'tds_194q_threshold' => 5000000, 'tds_194q_rate' => 0.1] as $k => $v) {
        setRule($k, $v);
    }

    $tag = bin2hex(random_bytes(4));
    $seller = "Audit Supplier $tag";
    $party = Books::ledgerId($seller, 'Sundry Creditors');
    DB::update('ledgers', $party, ['gstin' => '33AAAAA1111A1Z5', 'state_name' => 'Tamil Nadu', 'bill_wise' => true]);
    $rawItem = DB::insert('stock_items', ['name' => "50kgs Audit Raw Urad $tag", 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ',
        'pack_kg' => 50, 'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
    $finishedDal = DB::insert('stock_items', ['name' => "50kgs Audit Dal $tag", 'kind' => 'finished', 'commodity' => 'Urad',
        'pack_kg' => 50, 'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
    $splitItem = DB::insert('stock_items', ['name' => "50kgs Audit Split $tag", 'kind' => 'byproduct', 'commodity' => 'Urad',
        'pack_kg' => 50, 'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
    $moongDal = DB::insert('stock_items', ['name' => "30kgs Audit Moong $tag", 'kind' => 'finished', 'commodity' => 'Moong',
        'pack_kg' => 30, 'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
    $smallDal = DB::insert('stock_items', ['name' => "30kgs Audit Dal $tag", 'kind' => 'finished', 'commodity' => 'Urad',
        'pack_kg' => 30, 'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
    $bank = Books::ledgerId("Audit Bank $tag", 'Bank Accounts');
    $customer = Books::ledgerId("Audit Buyer $tag", 'Sundry Debtors');

    $newDeal = function (float $rate = 90.0, float $qty = 10000.0, string $terms = 'credit') use ($party, $rawItem): int {
        $po = Purchase::create(['party_ledger_id' => $party, 'item_id' => $rawItem, 'qty_kg' => $qty, 'rate_input' => $rate,
            'delivery_place' => 'theni', 'payment_terms' => $terms, 'cd_percent' => $terms === 'credit' ? 0 : 2, 'order_date' => '2026-11-01']);
        Purchase::setChecklist((int)$po['id'], null, null);
        return (int)$po['id'];
    };

    scenario('C4: Corrected shortage supersedes earlier approval and books zero debit note', function () use ($newDeal, $seller) {
        $po = $newDeal(90, 1000);
        $plate = nextPlate();
        $lid = (int)Loads::create($po, ['vehicle_no' => $plate])['id'];
        $docs = fullDocs($lid, $plate, $seller, 90, 1000, 800); // 200 kg shortage
        foreach ($docs as $t => $f) addDoc($lid, $t, $f);
        LoadEvidence::change($lid, ['action' => 'quality_ok']);
        $shortEx = DB::one("SELECT id, amount FROM exceptions WHERE load_id = ? AND kind = 'weight_shortage'", [$lid]);
        assertTrue($shortEx && (float)$shortEx['amount'] === 18000.0, 'Expected ₹18,000 shortage claim.');
        Loads::decide((int)$shortEx['id'], 'yes', null, 'Agree to recover shortage');

        // Staff corrects Theni weighbridge to full 1000 kg -> shortage disappears.
        addDoc($lid, 'theni_weighbridge', array_replace($docs['theni_weighbridge'], ['net' => 1000.0, 'gross' => 11000.0]));
        $rechecked = Loads::crossCheck($lid);
        assertTrue($rechecked['status'] === 'accepted', 'Corrected shortage should allow load acceptance.');
        $after = DB::one('SELECT status, decision_note FROM exceptions WHERE id = ?', [$shortEx['id']]);
        assertTrue($after['status'] === 'cleared' && str_contains((string)$after['decision_note'], 'Superseded'), 'Approved shortage was not superseded.');
        assertTrue((bool)DB::value("SELECT 1 FROM exception_events WHERE exception_id = ? AND action = 'supersede'", [$shortEx['id']]), 'Missing audit history supersede event.');
        assertTrue(Loads::bookRecovery((int)$shortEx['id']) === null, 'Direct recovery booking should refuse cleared shortage.');
        $posted = Loads::post($lid);
        assertTrue(!DB::value("SELECT 1 FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id WHERE v.load_id = ? AND t.base_type = 'Debit Note' AND v.status = 'active'", [$lid]),
            'Posting still produced a Debit Note after shortage disappeared.');
        assertTrue($posted['status'] === 'posted', 'Post did not complete.');

        // Positive control: genuine shortage still books Debit Note on post.
        $po2 = $newDeal(90, 1000);
        $p2 = nextPlate();
        $l2 = (int)Loads::create($po2, ['vehicle_no' => $p2])['id'];
        foreach (fullDocs($l2, $p2, $seller, 90, 1000, 800) as $t => $f) addDoc($l2, $t, $f);
        LoadEvidence::change($l2, ['action' => 'quality_ok']);
        $s2 = (int)DB::value("SELECT id FROM exceptions WHERE load_id = ? AND kind = 'weight_shortage'", [$l2]);
        Loads::decide($s2, 'yes', null, 'Recover real shortage');
        Loads::approve($l2, 'Genuine shortage approved');
        assertTrue((bool)DB::value('SELECT voucher_id FROM exceptions WHERE id = ?', [$s2]), 'Genuine shortage failed to book Debit Note.');
    });

    scenario('C5: Shortage and rate difference avoid double-counting and enforce identity', function () use ($newDeal, $seller, $party) {
        $po = $newDeal(90, 1000);
        $plate = nextPlate();
        $lid = (int)Loads::create($po, ['vehicle_no' => $plate])['id'];
        // 1,000 kg billed at ₹100 (₹1,00,000) vs agreed ₹90, received 900 kg (100 kg short).
        foreach (fullDocs($lid, $plate, $seller, 100, 1000, 900) as $t => $f) addDoc($lid, $t, $f);
        LoadEvidence::change($lid, ['action' => 'quality_ok']);
        $exs = array_column(DB::all("SELECT id, kind, amount FROM exceptions WHERE load_id = ?", [$lid]), null, 'kind');
        assertTrue((float)$exs['rate_difference']['amount'] === 10000.0, 'Rate diff should be 1000 * (100 - 90) = 10,000.');
        assertTrue((float)$exs['weight_shortage']['amount'] === 9000.0, 'Shortage should be 100 * agreed 90 = 9,000 (not 10,000).');
        Loads::decide((int)$exs['rate_difference']['id'], 'yes', null, 'Recover rate diff');
        Loads::decide((int)$exs['weight_shortage']['id'], 'yes', null, 'Recover shortage');
        if (isset($exs['other'])) Loads::decide((int)$exs['other']['id'], 'no', null, 'Ignore proforma commercial note');
        $posted = Loads::approve($lid, 'Both discrepancies recovered fairly');
        $netPayable = Settlement::bookValues(Purchase::get($po))['balance_payable'];
        assertTrue(abs($netPayable - 81000.0) < 0.01, "Expected exact ₹81,000 payable (900kg * ₹90), got ₹$netPayable.");

        // Negative control: artificially inflating shortage back to double-counted ₹10,000 must fail reconciliation check on booking.
        $po2 = $newDeal(90, 1000);
        $p2 = nextPlate();
        $l2 = (int)Loads::create($po2, ['vehicle_no' => $p2])['id'];
        foreach (fullDocs($l2, $p2, $seller, 100, 1000, 900) as $t => $f) addDoc($l2, $t, $f);
        LoadEvidence::change($l2, ['action' => 'quality_ok']);
        $ex2 = array_column(DB::all("SELECT id, kind FROM exceptions WHERE load_id = ?", [$l2]), null, 'kind');
        Loads::decide((int)$ex2['rate_difference']['id'], 'yes', null, 'Rate diff');
        Loads::decide((int)$ex2['weight_shortage']['id'], 'yes', null, 'Shortage');
        if (isset($ex2['other'])) Loads::decide((int)$ex2['other']['id'], 'no', null, 'Ignore proforma note');
        DB::update('exceptions', (int)$ex2['weight_shortage']['id'], ['amount' => 10000.00]); // corrupt to double-count ₹1,000
        assertStatus(409, fn() => Loads::approve($l2, 'Should fail double-count guard'), 'reconciled');
    });

    scenario('C6: Completed and partially delivered deals cap advances cleanly at net exposure', function () use ($newDeal, $seller, $party, $bank) {
        $po = $newDeal(100, 1000);
        $p1 = nextPlate();
        $l1 = (int)Loads::create($po, ['vehicle_no' => $p1, 'arrival_delivery_place' => 'theni'])['id'];
        $docs = fullDocs($l1, $p1, $seller, 100, 1000, 980); // 20kg shortage = ₹2,000
        $docs['lorry_receipt']['freight'] = 5000;
        $docs['mill_voucher'] = ['voucher_no' => "MV-$l1", 'date' => '2026-11-05', 'vehicle_no' => $p1, 'payee' => 'Audit Transport',
            'purpose' => 'lorry freight', 'amount' => 5000, 'lr_no' => "LR-$l1"];
        $docs['declaration_194c'] = ['declarant' => 'Audit Transport', 'transporter' => 'Audit Transport', 'signed_on' => '2026-04-15',
            'fy' => '2026-27', 'vehicles' => [$p1]];
        $docs['rc'] = ['vehicle_no' => $p1, 'owner_name' => 'Audit Transport', 'regn_date' => '2020-01-01'];
        foreach ($docs as $t => $f) addDoc($l1, $t, $f);
        LoadEvidence::change($l1, ['action' => 'quality_ok']);
        $shortId = (int)DB::value("SELECT id FROM exceptions WHERE load_id = ? AND kind = 'weight_shortage'", [$l1]);
        Loads::decide($shortId, 'yes', null, 'Recover ₹2,000');
        Loads::approve($l1, 'Delivered full deal with freight & shortage');
        assertTrue(Purchase::get($po)['status'] === 'complete', 'Full delivery should complete deal.');
        // Net payable = 1,00,000 - 5,000 freight - 2,000 shortage = 93,000
        assertTrue(Settlement::bookValues(Purchase::get($po))['balance_payable'] === 93000.0, 'Expected ₹93,000 net payable.');

        // Negative: Paying ₹1,00,000 via 'advance' on completed deal must be blocked.
        Auth::actAs('accountant');
        assertStatus(422, fn() => Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-06', 'party_ledger_id' => $party],
            [[$party, 100000], [$bank, -100000]], ['po_id' => $po, 'payment_kind' => 'advance']), 'completed deal');
        assertStatus(422, fn() => Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-06', 'party_ledger_id' => $party],
            [[$party, 95000], [$bank, -95000]], ['po_id' => $po, 'payment_kind' => 'advance', 'override_reason' => 'Staff cannot override']), 'owner');
        Auth::actAs('owner');
        // Positive: ₹93,000 net payment allowed (and settles deal).
        Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-06', 'party_ledger_id' => $party],
            [[$party, 93000], [$bank, -93000]], ['po_id' => $po, 'payment_kind' => 'advance']);
        assertTrue(Settlement::bookValues(Purchase::get($po))['balance_payable'] === 0.0, 'Expected zero balance after ₹93k payment.');

        // Partial delivery exposure check: 1,000 kg @ ₹100, 500 kg delivered with ₹5k freight + ₹2k shortage -> max advance = ₹43k + ₹50k = ₹93k
        $po2 = $newDeal(100, 1000);
        $p2 = nextPlate();
        $l2 = (int)Loads::create($po2, ['vehicle_no' => $p2, 'arrival_delivery_place' => 'theni'])['id'];
        $d2 = fullDocs($l2, $p2, $seller, 100, 500, 480); // 20kg short = ₹2k
        $d2['lorry_receipt']['freight'] = 5000;
        $d2['mill_voucher'] = ['voucher_no' => "MV-$l2", 'date' => '2026-11-05', 'vehicle_no' => $p2, 'payee' => 'Audit Transport',
            'purpose' => 'lorry freight', 'amount' => 5000, 'lr_no' => "LR-$l2"];
        $d2['declaration_194c'] = ['declarant' => 'Audit Transport', 'transporter' => 'Audit Transport', 'signed_on' => '2026-04-15',
            'fy' => '2026-27', 'vehicles' => [$p2]];
        $d2['rc'] = ['vehicle_no' => $p2, 'owner_name' => 'Audit Transport', 'regn_date' => '2020-01-01'];
        foreach ($d2 as $t => $f) addDoc($l2, $t, $f);
        LoadEvidence::change($l2, ['action' => 'quality_ok']);
        Loads::decide((int)DB::value("SELECT id FROM exceptions WHERE load_id = ? AND kind = 'weight_shortage'", [$l2]), 'yes', null, 'Short');
        Loads::approve($l2, 'Partial arrival');
        assertTrue((float)Settlement::paymentReview($po2, ['amount' => 93000, 'payment_kind' => 'advance'])['available'] === 93000.0, 'Partial exposure wrong.');
        assertStatus(422, fn() => Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-06', 'party_ledger_id' => $party],
            [[$party, 94000], [$bank, -94000]], ['po_id' => $po2, 'payment_kind' => 'advance']), 'net prepayment exposure');
        Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-06', 'party_ledger_id' => $party],
            [[$party, 93000], [$bank, -93000]], ['po_id' => $po2, 'payment_kind' => 'advance']);
    });

    scenario('C7: Milling blocks empty/unreconciled/zero-saleable batches and supports owner total-loss approval', function () use ($rawItem, $finishedDal, $splitItem, $tag) {
        $g = DB::insert('godowns', ['name' => "Audit Milling Godown $tag"]);
        DB::exec("UPDATE yield_standards SET item_id = ? WHERE output_kind = 'dal'", [$finishedDal]);
        DB::exec("UPDATE yield_standards SET item_id = ? WHERE output_kind = 'split'", [$splitItem]);
        Books::post(['type' => 'Stock Journal', 'date' => '2026-11-01'], [], [[$rawItem, $g, 'raw', 1, 4, 200, 90, 18000]]);
        $b1 = (int)Stock::startMilling(['input_item_id' => $rawItem, 'input_kg' => 100, 'godown_id' => $g])['id'];

        assertStatus(422, fn() => Stock::finishMilling($b1, []), 'outputs');
        assertStatus(422, fn() => Stock::finishMilling($b1, ['dal' => 70, 'split' => 20]), 'loss');
        assertStatus(422, fn() => Stock::finishMilling($b1, ['dal' => 0, 'loss' => 100]), 'saleable output');
        assertStatus(422, fn() => Stock::finishMilling($b1, ['dal' => 50, 'loss' => 10]), 'unaccounted');
        Auth::actAs('mill');
        assertStatus(403, fn() => Stock::finishMilling($b1, ['dal' => 0, 'loss' => 100], 'screen', ['total_loss_approved' => true, 'loss_reason' => 'Spoiled']), 'owner');
        Auth::actAs('owner');

        // Positive 1: Valid balanced weights close cleanly.
        $res = Stock::finishMilling($b1, ['dal' => 75, 'split' => 15, 'loss' => 10]);
        assertTrue($res['batch']['status'] === 'done' && (float)$res['batch']['cost_per_kg_dal'] > 0, 'Valid batch failed.');

        // Positive 2: Owner explicit total-loss exception closes with audit/reason.
        $b2 = (int)Stock::startMilling(['input_item_id' => $rawItem, 'input_kg' => 100, 'godown_id' => $g])['id'];
        $tl = Stock::finishMilling($b2, ['dal' => 0, 'loss' => 100], 'screen', ['total_loss_approved' => true, 'loss_reason' => 'Water damage spoiled entire batch']);
        assertTrue($tl['batch']['status'] === 'done' && (bool)$tl['batch']['total_loss_approved'] === true && $tl['batch']['loss_reason'] === 'Water damage spoiled entire batch',
            'Owner total loss batch failed.');
    });

    scenario('C8: Sales rejects zero/blank rate and bag/pack mismatch across every line', function () use ($finishedDal, $splitItem, $customer, $tag) {
        $fg = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
        Books::post(['type' => 'Stock Journal', 'date' => '2026-11-01'], [], [
            [$finishedDal, $fg, 'finished', 1, 5, 250, 110, 27500],
            [$splitItem, $fg, 'finished', 1, 2, 100, 60, 6000],
        ]);
        // Negative cases
        assertStatus(422, fn() => Sales::create(['party_ledger_id' => $customer, 'date' => '2026-11-05',
            'lines' => [['item_id' => $finishedDal, 'bags' => 1, 'kg' => 50, 'rate_per_kg' => 0]]]), 'rate greater than zero');
        assertStatus(422, fn() => Sales::create(['party_ledger_id' => $customer, 'date' => '2026-11-05',
            'lines' => [
                ['item_id' => $finishedDal, 'bags' => 1, 'kg' => 50, 'rate_per_kg' => 120],
                ['item_id' => $splitItem, 'bags' => 1, 'kg' => 50, 'rate_per_kg' => 0],
            ]]), 'rate greater than zero');
        assertStatus(422, fn() => Sales::create(['party_ledger_id' => $customer, 'date' => '2026-11-05',
            'lines' => [['item_id' => $finishedDal, 'bags' => 2, 'kg' => 50, 'rate_per_kg' => 120]]]), 'pack size');
        assertTrue((float)Stock::available($finishedDal, $fg)['kg'] === 250.0, 'Failed invoice deducted stock!');

        // Positive case
        $inv = Sales::create(['party_ledger_id' => $customer, 'date' => '2026-11-05',
            'lines' => [['item_id' => $finishedDal, 'bags' => 1, 'kg' => 50, 'rate_per_kg' => 120]]]);
        assertTrue((int)$inv['total'] === 6000 && (float)Stock::available($finishedDal, $fg)['kg'] === 200.0, 'Valid sale failed.');
    });

    scenario('H10: Every new lorry tracks full evidence regardless of channel or Bill of Supply upload order', function () use ($newDeal, $seller) {
        $po = $newDeal(90, 2000);
        // Screen channel immediately initializes evidence tracking
        $lScreen = Loads::create($po, ['vehicle_no' => nextPlate()], 'screen');
        assertTrue($lScreen['evidence'] !== null && !empty($lScreen['evidence_started_at']), 'Manual screen lorry skipped evidence tracking.');

        // Unstarted historical arrival where bill_of_supply is assigned BEFORE proforma still starts evidence tracking
        $poHist = $newDeal(90, 2000);
        $pHist = nextPlate();
        $lHist = (int)Loads::create($poHist, ['vehicle_no' => $pHist], 'import')['id'];
        assertTrue(Loads::get($lHist)['evidence'] === null, 'Import baseline unexpectedly started.');
        $bos = addDoc($lHist, 'bill_of_supply', ['bill_no' => 'BOS-1', 'bill_date' => '2026-11-05', 'seller' => $seller,
            'vehicle_no' => $pHist, 'item' => 'Black Gram FAQ', 'bags' => 20, 'kg' => 1000, 'rate_per_kg' => 90, 'amount' => 90000]);
        DB::update('documents', $bos, ['load_id' => null, 'match_status' => 'unmatched']);
        Documents::assign($bos, $poHist, $lHist);
        $after = Loads::get($lHist);
        assertTrue($after['evidence'] !== null, 'Bill of Supply uploaded before proforma bypassed LoadEvidence tracking.');
        assertStatus(409, fn() => Loads::post($lHist), 'original invoice');
    });

    scenario('H11: Manual approval mode persists on load and blocks auto-posting across quality_ok and crossCheck', function () use ($newDeal, $seller) {
        setRule('auto_accept_when_all_match', true);
        $po = $newDeal(90, 1000);
        $plate = nextPlate();
        $lid = (int)Loads::create($po, ['vehicle_no' => $plate], 'screen')['id'];
        $cid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Manual chat', 'approval_mode' => 'manual']);
        $docs = fullDocs($lid, $plate, $seller, 90, 1000, 1000);
        foreach ($docs as $t => $f) {
            $docId = addDoc($lid, $t, $f);
            if ($t === 'tax_invoice') {
                DB::update('documents', $docId, ['load_id' => null, 'match_status' => 'unmatched', 'live_conversation_id' => $cid]);
                Documents::assign($docId, $po, $lid);
            }
        }
        Auth::actAs('mill');
        $afterQ = LoadEvidence::change($lid, ['action' => 'quality_ok']);
        assertTrue($afterQ['status'] === 'accepted' && !empty($afterQ['require_manual_post']) && $afterQ['purchase_voucher_id'] === null,
            'Manual mode or quality_ok auto-posted prematurely.');
        $rechecked = Loads::crossCheck($lid);
        assertTrue($rechecked['status'] === 'accepted' && $rechecked['purchase_voucher_id'] === null,
            'Background crossCheck(allowAuto=true) bypassed manual_post requirement.');
        Auth::actAs('owner');
        $posted = Loads::post($lid);
        assertTrue($posted['status'] === 'posted', 'Explicit owner post should succeed.');
    });

    scenario('H12: Multi-slip photos create distinct children and re-reading unassigned parent checks posted children', function () use ($newDeal, $seller) {
        $po = $newDeal(90, 2000);
        $plate = nextPlate();
        $lid = (int)Loads::create($po, ['vehicle_no' => $plate])['id'];
        $parent = DB::insert('documents', [
            'doc_type' => 'other', 'status' => 'queued', 'mime' => 'image/jpeg', 'file_path' => 'audit/bundle.jpg',
            'original_name' => 'bundle.jpg', 'sha256' => bin2hex(random_bytes(32)), 'uploaded_by' => Auth::id(),
        ]);
        $saveRead = new ReflectionMethod(Documents::class, 'saveRead');
        $parentRow = DB::one('SELECT * FROM documents WHERE id = ?', [$parent]);
        $multiDocs = [
            ['page' => 1, 'doc_type' => 'lorry_receipt', 'confidence' => 0.96, 'fields' => ['lr_no' => 'LR-M1', 'date' => '2026-11-05', 'vehicle_no' => $plate, 'transporter' => 'Audit Transport', 'freight' => 0]],
            ['page' => 1, 'doc_type' => 'origin_weighbridge', 'confidence' => 0.96, 'fields' => ['vehicle_no' => $plate, 'material' => 'Urad', 'gross' => 11000, 'tare' => 10000, 'net' => 1000, 'bags' => 20, 'at' => '2026-11-05 08:00:00']],
        ];
        $saved = DB::tx(fn() => $saveRead->invoke(null, $parentRow, $multiDocs, 'test-ocr'));
        assertTrue(count($saved['children']) === 2 && (int)$saved['children'][0]['item_no'] === 1 && (int)$saved['children'][1]['item_no'] === 2,
            'Two slips on page 1 overwrote each other instead of creating item_no 1 and 2.');

        // Assign one child to lorry A, post lorry A, then verify parent PDF re-read/failRead is blocked.
        $lrChildId = (int)$saved['children'][0]['id'];
        if (!$saved['children'][0]['load_id']) Documents::assign($lrChildId, $po, $lid);
        $docs = fullDocs($lid, $plate, $seller, 90, 1000, 1000);
        unset($docs['lorry_receipt']);
        foreach ($docs as $t => $f) addDoc($lid, $t, $f);
        LoadEvidence::change($lid, ['action' => 'quality_ok']);
        Loads::crossCheck($lid);
        Loads::post($lid);

        $failRead = new ReflectionMethod(Documents::class, 'failRead');
        assertStatus(409, fn() => $failRead->invoke(null, DB::one('SELECT * FROM documents WHERE id = ?', [$parent]), 'Reread blocked test'),
            'Cancel the posting');
        assertStatus(409, fn() => DB::tx(fn() => $saveRead->invoke(null, DB::one('SELECT * FROM documents WHERE id = ?', [$parent]), $multiDocs, 'test-ocr')),
            'Cancel the posting');
    });

    scenario('H14 & H15: No 98% premature close, qty raise reopens, owner short-close, settled transition, and post-posting supplier/item freeze', function () use ($newDeal, $seller, $party, $rawItem, $bank, $tag) {
        $po = $newDeal(100, 5000);
        $p1 = nextPlate();
        $l1 = (int)Loads::create($po, ['vehicle_no' => $p1])['id'];
        foreach (fullDocs($l1, $p1, $seller, 100, 4900, 4900) as $t => $f) addDoc($l1, $t, $f); // 4900 / 5000 = 98%
        LoadEvidence::change($l1, ['action' => 'quality_ok']);
        Loads::crossCheck($l1);
        Loads::post($l1);
        assertTrue(Purchase::get($po)['status'] === 'open', '98% delivery must NOT auto-close deal prematurely.');

        // H15: Supplier and item cannot change once active voucher/stock posted on PO.
        $otherParty = Books::ledgerId("Other Sup $tag", 'Sundry Creditors');
        $otherItem = DB::insert('stock_items', ['name' => "Other Item $tag", 'kind' => 'raw', 'commodity' => 'Toor', 'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
        assertStatus(409, fn() => Purchase::update($po, ['party_ledger_id' => $otherParty], 'Bad change'), 'Cannot change');
        assertStatus(409, fn() => Purchase::update($po, ['item_id' => $otherItem], 'Bad change'), 'Cannot change');

        // Remaining 100 kg completes the 5,000 kg deal
        $p2 = nextPlate();
        $l2 = (int)Loads::create($po, ['vehicle_no' => $p2])['id'];
        foreach (fullDocs($l2, $p2, $seller, 100, 100, 100) as $t => $f) addDoc($l2, $t, $f);
        LoadEvidence::change($l2, ['action' => 'quality_ok']);
        Loads::crossCheck($l2);
        Loads::post($l2);
        assertTrue(Purchase::get($po)['status'] === 'complete', '100% delivery did not complete deal.');

        // Raising qty_kg reopens deal from complete -> open
        Purchase::update($po, ['qty_kg' => 5500], 'Added 500kg');
        assertTrue(Purchase::get($po)['status'] === 'open', 'Increasing qty_kg did not reopen completed deal.');

        // Non-owner cannot short-close; owner short-close with reason marks complete
        Auth::actAs('accountant');
        assertStatus(403, fn() => Purchase::shortClose($po, 'No more stock'), 'owner');
        Auth::actAs('owner');
        Purchase::shortClose($po, 'Supplier short-supplied last 500kg');
        assertTrue(Purchase::get($po)['status'] === 'complete' && !empty(Purchase::get($po)['short_closed_at']), 'Short close did not complete deal.');

        // Full payment transitions complete -> settled; cancelling payment reverts settled -> complete
        $vid = Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-06', 'party_ledger_id' => $party],
            [[$party, 500000], [$bank, -500000]], ['po_id' => $po, 'payment_kind' => 'advance']);
        assertTrue(Purchase::get($po)['status'] === 'settled', 'Full clearance did not transition deal to settled.');
        Books::cancelStandalone($vid, 'Reverse payment');
        assertTrue(Purchase::get($po)['status'] === 'complete', 'Cancelling payment did not reopen settled deal back to complete.');
    });

    scenario('H16 & H17: Unpriced claim cannot recover with yes, and later disputes invalidate settlement / require override', function () use ($newDeal, $seller, $party, $bank) {
        $po = $newDeal(100, 1000);
        $plate = nextPlate();
        $lid = (int)Loads::create($po, ['vehicle_no' => $plate])['id'];
        foreach (fullDocs($lid, $plate, $seller, 100, 1000, 1000) as $t => $f) addDoc($lid, $t, $f);
        $review = Claims::reviewArrival($lid, ['outcome' => 'claim', 'reason' => 'damaged', 'note' => 'Mold spots']);
        $claimId = (int)$review['claim_id'];
        assertStatus(422, fn() => Loads::decide($claimId, 'yes', null, 'Recover'), 'agreed positive recovery amount');
        assertStatus(422, fn() => Loads::decide($claimId, 'alter', ['amount' => 0], 'Zero'), 'greater than zero');
        $altered = Loads::decide($claimId, 'alter', ['amount' => 2000], 'Agreed ₹2,000 deduction');
        assertTrue((float)$altered['amount'] === 2000.0 && $altered['status'] === 'alter', 'Alter with positive amount failed.');
        Loads::crossCheck($lid);
        Loads::post($lid);

        // H17: Approve settlement, then raise later milling quality dispute -> settlement becomes stale and blocks final payment
        Settlement::build($po);
        Settlement::approve($po);
        assertTrue(!Settlement::get($po)['stale'], 'Clean settlement should be current.');
        $lateClaim = Claims::raiseQuality($lid, ['reason' => 'damaged', 'note' => 'Found damage during milling', 'basis' => 'amount', 'amount' => 1500]);
        assertTrue(Settlement::get($po)['stale'] === true, 'Late dispute did not invalidate settlement approval.');
        assertStatus(409, fn() => Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-07', 'party_ledger_id' => $party],
            [[$party, 98000], [$bank, -98000]], ['po_id' => $po, 'payment_kind' => 'final']), 'disputes changed');

        // Even after refreshing/approving settlement with an open dispute inside it, releasing final payment requires owner override
        Settlement::cancel($po, 'Refresh after late claim');
        Settlement::build($po);
        Settlement::approve($po);
        assertStatus(409, fn() => Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-07', 'party_ledger_id' => $party],
            [[$party, 98000], [$bank, -98000]], ['po_id' => $po, 'payment_kind' => 'final']), 'Unresolved disputes');
        Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-07', 'party_ledger_id' => $party],
            [[$party, 98000], [$bank, -98000]], ['po_id' => $po, 'payment_kind' => 'final', 'override_reason' => 'Owner approves releasing balance during lab check']);
        assertTrue((bool)$lateClaim['id'], 'Confirmed override check.');
    });

    scenario('H18: Cancelling lorry posting atomically reverses linked settlement adjustment Credit Note', function () use ($newDeal, $seller) {
        $po = $newDeal(100, 1000);
        $plate = nextPlate();
        $lid = (int)Loads::create($po, ['vehicle_no' => $plate])['id'];
        foreach (fullDocs($lid, $plate, $seller, 100, 1000, 950) as $t => $f) addDoc($lid, $t, $f); // ₹5,000 shortage (50 * 100)
        LoadEvidence::change($lid, ['action' => 'quality_ok']);
        $shortId = (int)DB::value("SELECT id FROM exceptions WHERE load_id = ? AND kind = 'weight_shortage'", [$lid]);
        Loads::decide($shortId, 'yes', null, 'Book shortage');
        Loads::crossCheck($lid);
        Loads::post($lid);
        $dnVoucher = (int)DB::value('SELECT voucher_id FROM exceptions WHERE id = ?', [$shortId]);
        assertTrue($dnVoucher > 0, 'Debit Note missing.');

        $draft = Settlement::build($po);
        $shortLine = array_values(array_filter($draft['lines'], fn($l) => $l['kind'] === 'weight_shortage'))[0];
        Settlement::editLine($po, (int)$shortLine['id'], ['decision' => 'waive', 'note' => 'Waive in settlement']);
        $approved = Settlement::approve($po);
        $cnLine = array_values(array_filter($approved['lines'], fn($l) => $l['kind'] === 'weight_shortage'))[0];
        $cnVoucher = (int)$cnLine['approval_voucher_id'];
        assertTrue($cnVoucher > 0 && DB::value('SELECT status FROM vouchers WHERE id = ?', [$cnVoucher]) === 'active', 'Settlement Credit Note missing.');

        Loads::cancelPosting($lid, 'Mistaken lorry entry');
        assertTrue(DB::value('SELECT status FROM vouchers WHERE id = ?', [$dnVoucher]) === 'cancelled', 'Debit Note survived cancel.');
        assertTrue(DB::value('SELECT status FROM vouchers WHERE id = ?', [$cnVoucher]) === 'cancelled', 'Settlement Credit Note survived cancel (H18 leak!).');
        assertTrue(DB::value('SELECT status FROM deduction_charts WHERE id = ?', [$approved['id']]) === 'cancelled', 'Settlement chart stayed approved.');
    });

    scenario('H19: Replaced invoice clears stale reviewed_fields and earlier purchase cancel records 194Q adjustment notice', function () use ($newDeal, $seller, $party) {
        setRule('tds_194q_threshold', 5000000);
        // Opening ₹49,00,000 -> Bill A ₹2,00,000 (TDS ₹100) -> Bill B ₹50,000 (TDS ₹50) -> Cancel Bill A
        $supKey = 'NO-PAN:' . $party;
        PurchaseTax::saveOpening(['party_ledger_id' => $party, 'fiscal_year' => '2026-27',
            'purchase_basis' => 4900000, 'deducted' => 0, 'note' => 'Prior turnover']);

        $poA = $newDeal(100, 2000);
        $pA = nextPlate();
        $lA = (int)Loads::create($poA, ['vehicle_no' => $pA])['id'];
        $docsA = fullDocs($lA, $pA, $seller, 100, 2000, 2000, 5000); // v1 has 5000 tax_amount
        $inv1 = null;
        foreach ($docsA as $t => $f) {
            $id = addDoc($lA, $t, $f);
            if ($t === 'tax_invoice') $inv1 = $id;
        }
        LoadEvidence::change($lA, ['action' => 'quality_ok']);
        Loads::crossCheck($lA);
        // Review v1 (stores reviewed_fields with tax_amount 5000)
        LoadEvidence::change($lA, ['action' => 'review', 'kind' => 'tax_invoice', 'document_id' => $inv1, 'fields' => $docsA['tax_invoice']]);
        // Upload v2 without tax_amount (tax_amount = 0, taxable = 200000) -> verify stale reviewed_fields from v1 cleared!
        $docsA2 = fullDocs($lA, $pA, $seller, 100, 2000, 2000, 0);
        addDoc($lA, 'tax_invoice', $docsA2['tax_invoice']);
        Loads::crossCheck($lA);
        $leRow = DB::one("SELECT document_id, reviewed_document_id, reviewed_fields FROM load_evidence WHERE load_id = ? AND kind = 'tax_invoice'", [$lA]);
        assertTrue($leRow['reviewed_document_id'] === null && $leRow['reviewed_fields'] === null, 'Stale reviewed_fields persisted after invoice replacement.');
        assertTrue((float)(LoadEvidence::verifiedBillFields($lA)['tax_amount'] ?? 0) === 0.0, 'verifiedBillFields returned stale tax_amount.');

        $resA = Loads::post($lA);
        $vA = (int)$resA['purchase_voucher_id'];
        assertTrue(($resA['tds']['tds'] ?? 0) === 100.0, 'Expected ₹100 TDS on Purchase A.');

        $poB = $newDeal(100, 500);
        $pB = nextPlate();
        $lB = (int)Loads::create($poB, ['vehicle_no' => $pB])['id'];
        foreach (fullDocs($lB, $pB, $seller, 100, 500, 500) as $t => $f) addDoc($lB, $t, $f);
        LoadEvidence::change($lB, ['action' => 'quality_ok']);
        Loads::crossCheck($lB);
        $resB = Loads::post($lB);
        $vB = (int)$resB['purchase_voucher_id'];
        assertTrue(($resB['tds']['tds'] ?? 0) === 50.0, 'Expected ₹50 TDS on Purchase B.');

        Loads::cancelPosting($lA, 'Supplier issued credit note for entire bill A');
        $pos = PurchaseTax::position($party, '2026-11-05');
        assertTrue(count($pos['open_adjustments']) === 1, 'Expected open 194Q adjustment notice after cancelling earlier bill.');
        $adj = $pos['open_adjustments'][0];
        assertTrue((int)$adj['affected_source_voucher_id'] === $vB && (float)$adj['excess_tds'] === 50.0 && (float)$adj['recalculated_tax_due'] === 0.0,
            'Adjustment notice did not capture ₹50 excess TDS on surviving Purchase B.');
    });

    scenario('H20: Same lorry allows second trip with different LR and manual freight payment is not blocked as booking', function () use ($newDeal, $seller, $bank) {
        $po = $newDeal(90, 5000);
        $plate = nextPlate();
        // Trip 1 with LR-TRIP-1
        $l1 = (int)Loads::create($po, ['vehicle_no' => $plate, 'arrival_delivery_place' => 'spot'])['id'];
        $d1 = fullDocs($l1, $plate, $seller, 90, 1000, 1000);
        $d1['lorry_receipt']['lr_no'] = 'LR-TRIP-1';
        $d1['lorry_receipt']['freight'] = 4000;
        $d1['mill_voucher'] = ['voucher_no' => 'MV1', 'date' => '2026-11-05', 'vehicle_no' => $plate, 'payee' => 'Audit Transport',
            'purpose' => 'lorry freight', 'amount' => 4000, 'lr_no' => 'LR-TRIP-1'];
        $d1['declaration_194c'] = ['declarant' => 'Audit Transport', 'transporter' => 'Audit Transport', 'signed_on' => '2026-04-15', 'fy' => '2026-27', 'vehicles' => [$plate]];
        $d1['rc'] = ['vehicle_no' => $plate, 'owner_name' => 'Audit Transport', 'regn_date' => '2020-01-01'];
        foreach ($d1 as $t => $f) addDoc($l1, $t, $f);
        LoadEvidence::change($l1, ['action' => 'quality_ok']);
        Loads::crossCheck($l1);
        Loads::post($l1);

        // Trip 2 by SAME vehicle on SAME PO with LR-TRIP-2 must succeed!
        $l2 = (int)Loads::create($po, ['vehicle_no' => $plate, 'arrival_delivery_place' => 'spot'])['id'];
        $d2 = fullDocs($l2, $plate, $seller, 90, 1000, 1000);
        $d2['lorry_receipt']['lr_no'] = 'LR-TRIP-2';
        $d2['lorry_receipt']['freight'] = 4200;
        $d2['mill_voucher'] = ['voucher_no' => 'MV2', 'date' => '2026-11-06', 'vehicle_no' => $plate, 'payee' => 'Audit Transport',
            'purpose' => 'lorry freight', 'amount' => 4200, 'lr_no' => 'LR-TRIP-2'];
        $d2['declaration_194c'] = $d1['declaration_194c'];
        $d2['rc'] = $d1['rc'];
        foreach ($d2 as $t => $f) addDoc($l2, $t, $f);
        LoadEvidence::change($l2, ['action' => 'quality_ok']);
        Loads::crossCheck($l2);
        Loads::post($l2);
        assertTrue((int)DB::value("SELECT count(*) FROM freight_bookings WHERE po_id = ? AND vehicle_no = ? AND status = 'active'", [$po, $plate]) === 2,
            'Second trip by same vehicle with different LR was blocked.');

        // Duplicate LR (even with different case/spacing) still blocked
        $l3 = (int)Loads::create($po, ['vehicle_no' => $plate, 'arrival_delivery_place' => 'spot'])['id'];
        $d3 = fullDocs($l3, $plate, $seller, 90, 1000, 1000);
        $d3['lorry_receipt']['lr_no'] = ' lr-trip-1 ';
        $d3['lorry_receipt']['freight'] = 4000;
        $d3['mill_voucher'] = array_replace($d1['mill_voucher'], ['lr_no' => ' lr-trip-1 ']);
        $d3['declaration_194c'] = $d1['declaration_194c'];
        $d3['rc'] = $d1['rc'];
        foreach ($d3 as $t => $f) addDoc($l3, $t, $f);
        LoadEvidence::change($l3, ['action' => 'quality_ok']);
        Loads::crossCheck($l3);
        assertStatus(409, fn() => Loads::post($l3), 'already booked');

        // Paying Lorry Freight Payable in manual postManual must NOT fail or add duplicate freight_bookings
        $payable = Books::ledgerId('Lorry Freight Payable', 'Current Liabilities');
        $payId = Books::postManual(['type' => 'Payment', 'date' => '2026-11-06', 'narration' => 'Pay freight'], [[$payable, 4000], [$bank, -4000]], []);
        assertTrue($payId > 0 && (int)DB::value("SELECT count(*) FROM freight_bookings WHERE voucher_id = ?", [$payId]) === 0,
            'Paying Lorry Freight Payable wrongly created a freight booking.');
    });

    scenario('H21: Cash-discount bank receipt does not reopen a fully paid supplier balance', function () use ($newDeal, $seller, $party, $bank) {
        $po = $newDeal(100, 100);
        $plate = nextPlate();
        $lid = (int)Loads::create($po, ['vehicle_no' => $plate])['id'];
        foreach (fullDocs($lid, $plate, $seller, 100, 100, 100) as $t => $f) addDoc($lid, $t, $f);
        LoadEvidence::change($lid, ['action' => 'quality_ok']);
        Loads::crossCheck($lid);
        Loads::post($lid);
        Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-06', 'party_ledger_id' => $party],
            [[$party, 10000], [$bank, -10000]], ['po_id' => $po, 'payment_kind' => 'advance']);
        assertTrue(Settlement::bookValues(Purchase::get($po))['balance_payable'] === 0.0, 'Balance should be zero.');

        $stmt = DB::insert('bank_statements', ['bank_ledger_id' => $bank, 'review_required' => true]);
        $ref = (int)Purchase::get($po)['ref_no'];
        $lineId = DB::insert('bank_lines', ['statement_id' => $stmt, 'line_date' => '2026-11-07',
            'description' => "Cash cutting refund Ref $ref", 'credit' => 500]);
        $rev = Bank::review($lineId);
        $res = Bank::post($lineId, ['review_token' => $rev['review_token'], 'confirm_purchase_post' => true,
            'po_id' => $po, 'category' => 'Cash discount', 'note' => 'Supplier sent earned cash discount'], true);
        assertTrue(Settlement::bookValues(Purchase::get($po))['balance_payable'] === 0.0, 'Cash-discount receipt reopened ₹0 supplier balance!');
        $cdLedger = Books::ledgerId('Cash Discount Received', 'Indirect Incomes');
        assertTrue((float)DB::value('SELECT amount FROM voucher_entries WHERE voucher_id = ? AND ledger_id = ?', [$res['voucher_id'], $cdLedger]) === -500.0,
            'Expected credit to Cash Discount Received.');
    });

    scenario('H22: Cancelling payment voucher unwinds bank match and allows reusing payment evidence', function () use ($newDeal, $party, $bank, $seller) {
        $po = $newDeal(100, 500);
        $ref = (int)Purchase::get($po)['ref_no'];
        $docId = DB::insert('documents', ['doc_type' => 'supplier_payment_voucher', 'status' => 'read', 'confidence' => 0.96,
            'mime' => 'application/pdf', 'file_path' => 'audit/pay.pdf', 'original_name' => 'pay.pdf', 'sha256' => bin2hex(random_bytes(32)),
            'uploaded_by' => Auth::id(), 'fields' => ['vendor' => $seller, 'amount' => 15000, 'paid_on' => '2026-11-06', 'reference' => 'UTR-H22']]);
        $pay = PurchasePayment::post(['po_id' => $po, 'party_ledger_id' => $party, 'bank_ledger_id' => $bank,
            'amount' => 15000, 'voucher_date' => '2026-11-06', 'payment_reference' => 'UTR-H22', 'payment_kind' => 'advance', 'document_id' => $docId]);
        $vid1 = (int)$pay['id'];

        $stmt = DB::insert('bank_statements', ['bank_ledger_id' => $bank, 'review_required' => true]);
        $lineId = DB::insert('bank_lines', ['statement_id' => $stmt, 'line_date' => '2026-11-06',
            'description' => "RTGS $seller Ref $ref UTR-H22", 'debit' => 15000]);
        $rev = Bank::review($lineId);
        Bank::resolveReview($lineId, ['action' => 'match', 'review_token' => $rev['review_token'], 'voucher_id' => $vid1,
            'po_id' => $po, 'counterparty_ledger_id' => $party, 'category' => 'Advance', 'note' => 'Matched initial voucher']);
        assertTrue((int)DB::value('SELECT voucher_id FROM bank_lines WHERE id = ?', [$lineId]) === $vid1, 'Bank line not matched.');

        Books::cancelStandalone($vid1, 'Wrong narration');
        $lineAfter = DB::one('SELECT status, voucher_id, last_voucher_id, unwind_note FROM bank_lines WHERE id = ?', [$lineId]);
        assertTrue($lineAfter['status'] === 'unmatched' && $lineAfter['voucher_id'] === null && (int)$lineAfter['last_voucher_id'] === $vid1
            && str_contains((string)$lineAfter['unwind_note'], 'cancelled'), 'Bank match was not unwound cleanly.');

        $pay2 = PurchasePayment::post(['po_id' => $po, 'party_ledger_id' => $party, 'bank_ledger_id' => $bank,
            'amount' => 15000, 'voucher_date' => '2026-11-06', 'payment_reference' => 'UTR-H22', 'payment_kind' => 'advance', 'document_id' => $docId]);
        $vid2 = (int)$pay2['id'];
        assertTrue($vid2 > $vid1 && (int)DB::value('SELECT count(*) FROM purchase_payment_evidence WHERE document_id = ?', [$docId]) === 2,
            'Reusing payment evidence after cancel did not preserve history + create active link.');
        $rev2 = Bank::review($lineId);
        Bank::resolveReview($lineId, ['action' => 'match', 'review_token' => $rev2['review_token'], 'voucher_id' => $vid2,
            'po_id' => $po, 'counterparty_ledger_id' => $party, 'category' => 'Advance', 'note' => 'Matched replacement']);
        assertTrue((int)DB::value('SELECT voucher_id FROM bank_lines WHERE id = ?', [$lineId]) === $vid2, 'Could not rematch unwound bank line.');
    });

    scenario('H23: Taxable inward purchase posts Input GST ledgers and is excluded from inward_exempt', function () use ($newDeal, $seller, $tag, $rawItem) {
        $po = $newDeal(100, 1000);
        $plate = nextPlate();
        $lid = (int)Loads::create($po, ['vehicle_no' => $plate])['id'];
        // Taxable invoice in 2092-05 so period is isolated from seed data
        $docs = fullDocs($lid, $plate, $seller, 100, 1000, 1000, 5000);
        $docs['tax_invoice']['bill_date'] = '2092-05-05';
        $docs['proforma']['date'] = '2092-05-04';
        $docs['origin_weighbridge']['at'] = '2092-05-05 08:00:00';
        $docs['theni_weighbridge']['at'] = '2092-05-05 18:00:00';
        $docs['lorry_receipt']['date'] = '2092-05-05';
        $docs['gps_photo']['at'] = '2092-05-05 18:10:00';
        foreach ($docs as $t => $f) addDoc($lid, $t, $f);
        LoadEvidence::change($lid, ['action' => 'quality_ok']);
        Loads::crossCheck($lid);
        Loads::post($lid);
        $g3b = Gst::gstr3b('2092-05-01', '2092-05-31');
        assertTrue($g3b['itc']['cgst'] === 2500.0 && $g3b['itc']['sgst'] === 2500.0, 'Input CGST/SGST ITC missing from GSTR-3B.');
        assertTrue($g3b['inward_exempt']['intra'] === 0.0 && $g3b['inward_taxable']['intra'] === 100000.0,
            'Taxable inward invoice misclassified into inward_exempt.');

        // Nil-rated inter-state bill without tax goes to inward_exempt cleanly
        $interParty = Books::ledgerId("Inter Sup $tag", 'Sundry Creditors');
        DB::update('ledgers', $interParty, ['gstin' => '29BBBBB2222B1Z5', 'state_name' => 'Karnataka']);
        $po2 = (int)Purchase::create(['party_ledger_id' => $interParty, 'item_id' => $rawItem, 'qty_kg' => 500, 'rate_input' => 100,
            'delivery_place' => 'theni', 'payment_terms' => 'credit', 'cd_percent' => 0, 'order_date' => '2092-05-01'])['id'];
        Purchase::setChecklist($po2, null, null);
        $p2 = nextPlate();
        $l2 = (int)Loads::create($po2, ['vehicle_no' => $p2])['id'];
        $d2 = fullDocs($l2, $p2, "Inter Sup $tag", 100, 500, 500, 0, 'bill_of_supply');
        $d2['bill_of_supply']['bill_date'] = '2092-05-06';
        $d2['proforma']['date'] = '2092-05-05';
        $d2['origin_weighbridge']['at'] = '2092-05-06 08:00:00';
        $d2['theni_weighbridge']['at'] = '2092-05-06 18:00:00';
        $d2['lorry_receipt']['date'] = '2092-05-06';
        $d2['gps_photo']['at'] = '2092-05-06 18:10:00';
        foreach ($d2 as $t => $f) addDoc($l2, $t, $f);
        LoadEvidence::change($l2, ['action' => 'quality_ok']);
        Loads::crossCheck($l2);
        Loads::post($l2);
        $g3b2 = Gst::gstr3b('2092-05-01', '2092-05-31');
        assertTrue($g3b2['inward_exempt']['inter'] === 50000.0 && $g3b2['inward_taxable']['intra'] === 100000.0, 'Exempt vs taxable inward split failed.');
    });

    scenario('H24: Raw stock counts reconcile raw_lots and repack rejects cross-product mismatches', function () use ($newDeal, $seller, $rawItem, $finishedDal, $moongDal, $splitItem, $smallDal) {
        // Part A: Raw count shortage allocates to lots so lot availability === stock_balances
        $po = $newDeal(90, 1000);
        $plate = nextPlate();
        $lid = (int)Loads::create($po, ['vehicle_no' => $plate])['id'];
        foreach (fullDocs($lid, $plate, $seller, 90, 1000, 1000) as $t => $f) addDoc($lid, $t, $f);
        LoadEvidence::change($lid, ['action' => 'quality_ok']);
        Loads::crossCheck($lid);
        Loads::post($lid);
        $rawStore = (int)DB::value("SELECT id FROM godowns WHERE name = 'Raw store'");
        $beforeLotKg = (float)DB::value('SELECT kg_left FROM raw_lots WHERE load_id = ?', [$lid]);
        $bookRaw = array_column(StockCounts::book($rawStore), null, 'item_id');
        $otherLines = [];
        foreach ($bookRaw as $itemId => $r) {
            if ((int)$itemId === $rawItem) {
                $newBags = max(0, (float)$r['book_bags'] - 1); // -50 kg adjustment
                $otherLines[] = ['item_id' => $itemId, 'counted_bags' => $newBags];
            } else {
                $otherLines[] = (float)$r['pack_kg'] > 0
                    ? ['item_id' => $itemId, 'counted_bags' => (float)$r['book_bags']]
                    : ['item_id' => $itemId, 'counted_kg' => (float)$r['book_kg']];
            }
        }
        $cnt = StockCounts::create(['godown_id' => $rawStore, 'lines' => $otherLines]);
        StockCounts::approve((int)$cnt['id'], ['note' => 'Counted and approved by the owner']);
        $afterLotKg = (float)DB::value('SELECT kg_left FROM raw_lots WHERE load_id = ?', [$lid]);
        assertTrue(abs(($beforeLotKg - 50.0) - $afterLotKg) < 0.001, "Raw lot kg ($afterLotKg) diverged from stock count adjustment.");
        assertTrue((float)DB::value('SELECT kg FROM stock_count_lot_allocations WHERE count_id = ? AND load_id = ?', [$cnt['id'], $lid]) === 50.0,
            'Lot allocation audit row missing.');

        // Part B: Cross-product repack rejected
        $fg = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
        Books::post(['type' => 'Stock Journal', 'date' => '2026-11-01'], [], [[$finishedDal, $fg, 'finished', 1, 4, 200, 100, 20000]]);
        assertStatus(422, fn() => Stock::repack($finishedDal, 1, $moongDal), 'same commodity');
        assertStatus(422, fn() => Stock::repack($finishedDal, 1, $splitItem), 'same commodity');
        assertStatus(422, fn() => Stock::repack($finishedDal, 1, $rawItem), 'same commodity and stock family');
        $repacked = Stock::repack($finishedDal, 1, $smallDal);
        assertTrue((int)$repacked['to_bags'] === 1 && (float)$repacked['loose_kg'] === 20.0, 'Compatible dal repack failed.');
    });

    scenario('H31: Monthly owner margins include dispatch-based sales stock costs matching dailyProfit', function () use ($finishedDal, $customer, $tag) {
        $fg = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
        Books::post(['type' => 'Stock Journal', 'date' => '2093-06-01'], [], [[$finishedDal, $fg, 'finished', 1, 10, 500, 50, 25000]]);
        $order = SalesOrders::save(null, ['customer_ledger_id' => $customer, 'order_date' => '2093-06-02', 'delivery_place' => 'Theni',
            'lines' => [['item_id' => $finishedDal, 'bags' => 2, 'rate_per_kg' => 80]]]);
        SalesOrders::confirm((int)$order['id']);
        $lineId = (int)SalesOrders::detail((int)$order['id'])['lines'][0]['id'];
        $disp = SalesOrders::load((int)$order['id'], ['dispatch_date' => '2093-06-03', 'vehicle_no' => 'ZZ99SP1234', 'bag_count_source' => 'manual',
            'lines' => [['order_line_id' => $lineId, 'bags' => 2]]]);
        $inv = Sales::create(['dispatch_id' => (int)$disp['id'], 'date' => '2093-06-04']);
        assertTrue((float)$inv['total'] === 8000.0, 'Dispatch invoice total mismatch.');

        $daily = Reports::dailyProfit('2093-06-04', '2093-06-04');
        assertTrue((float)$daily[0]['cogs'] === 5000.0, 'Daily profit missing dispatch COGS.');

        $review = OwnerReports::monthlyReview('2093-06');
        $itemName = DB::value('SELECT name FROM stock_items WHERE id = ?', [$finishedDal]);
        $margins = array_column($review['margins'], null, 'item');
        assertTrue(isset($margins[$itemName]) && (float)$margins[$itemName]['cost'] === 5000.0
            && (float)$margins[$itemName]['margin'] === 3000.0 && (float)$margins[$itemName]['percent'] === 37.5,
            'OwnerReports::monthlyReview omitted dispatch-based sales stock costs!');
        assertTrue((float)$review['cost_coverage']['percent'] === 100.0, 'Expected 100% margin cost coverage.');
    });

    scenario('Verifier regressions: C7 variance trail, C8 order zero-rate, H14 short-close checklist & late claim reopen, H17 advance dispute block, H19 resolveAdjustment, H22 Bank::post after cancel, H24 graded/ungraded repack', function () use ($newDeal, $seller, $party, $bank, $customer, $rawItem, $finishedDal, $smallDal, $tag) {
        // C8: SalesOrders rejects zero rate and Sales rejects sub-paisa ₹0 taxable
        assertStatus(422, fn() => SalesOrders::save(null, ['customer_ledger_id' => $customer, 'order_date' => '2093-07-01', 'delivery_place' => 'Theni',
            'lines' => [['item_id' => $finishedDal, 'bags' => 1, 'rate_per_kg' => 0]]]), 'rate per kg');
        assertStatus(422, fn() => Sales::create(['party_ledger_id' => $customer, 'date' => '2093-07-01',
            'lines' => [['item_id' => $finishedDal, 'bags' => 1, 'kg' => 50, 'rate_per_kg' => 0.00001]]]), '0.01');

        // C7: Partial-output variance override persists loss_reason & loss_approved_by
        $rm = (int)DB::value("SELECT id FROM godowns WHERE name = 'Raw store'");
        Books::post(['type' => 'Stock Journal', 'date' => '2093-07-01'], [], [[$rawItem, $rm, 'raw', 1, 20, 1000, 80, 80000]]);
        $batch = Stock::startMilling(['input_item_id' => $rawItem, 'godown_id' => $rm, 'input_kg' => 500]);
        $fin = Stock::finishMilling((int)$batch['id'], ['dal' => 300, 'loss' => 50], 'screen', [
            'total_loss_approved' => true, 'loss_reason' => 'Hopper spill approved by owner',
        ]);
        assertTrue($fin['batch']['loss_reason'] === 'Hopper spill approved by owner' && (int)$fin['batch']['loss_approved_by'] === Auth::id(),
            'Partial-output variance override dropped loss_reason/loss_approved_by');

        // H14: Short-closed deal shows verified in PurchaseChecklist without bogus arrival task
        $poSC = $newDeal(100, 1000);
        $pSC = nextPlate();
        $lSC = (int)Loads::create($poSC, ['vehicle_no' => $pSC])['id'];
        foreach (fullDocs($lSC, $pSC, $seller, 100, 500, 500) as $t => $f) addDoc($lSC, $t, $f);
        LoadEvidence::change($lSC, ['action' => 'quality_ok']);
        Loads::crossCheck($lSC);
        Loads::post($lSC);
        Purchase::shortClose($poSC, 'Remaining cancelled');
        Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-08', 'party_ledger_id' => $party],
            [[$party, 50000], [$bank, -50000]], ['po_id' => $poSC, 'payment_kind' => 'advance']);
        assertTrue(Purchase::get($poSC)['status'] === 'settled', 'Short-closed paid deal should settle');
        $chk = App\Domain\PurchaseChecklist::read(date('Y-m-d'), $poSC);
        $refSC = (int)Purchase::get($poSC)['ref_no'];
        assertTrue(!array_filter($chk['tasks'], fn($t) => $t['ref_no'] === $refSC && $t['kind'] === 'arrival'),
            'Short-closed deal emitted impossible arrival task');
        // Late quality claim on settled deal must reopen it to complete
        Claims::raiseQuality($lSC, ['reason' => 'damaged', 'note' => 'Late spoilage found', 'basis' => 'amount', 'amount' => 1000]);
        assertTrue(Purchase::get($poSC)['status'] === 'complete', 'Late quality claim did not reopen settled deal');

        // H17: On a completed deal with open dispute, payment_kind=advance cannot bypass dispute holdback
        $po17 = $newDeal(100, 1000);
        $p17 = nextPlate();
        $l17 = (int)Loads::create($po17, ['vehicle_no' => $p17])['id'];
        foreach (fullDocs($l17, $p17, $seller, 100, 1000, 1000) as $t => $f) addDoc($l17, $t, $f);
        LoadEvidence::change($l17, ['action' => 'quality_ok']);
        Loads::crossCheck($l17);
        Loads::post($l17);
        Claims::raiseQuality($l17, ['reason' => 'damaged', 'note' => 'Open dispute', 'basis' => 'amount', 'amount' => 10000]);
        Auth::actAs('accountant');
        assertStatus(409, fn() => Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-11-08', 'party_ledger_id' => $party],
            [[$party, 100000], [$bank, -100000]], ['po_id' => $po17, 'payment_kind' => 'advance']), 'Unresolved disputes');
        Auth::actAs('owner');

        // H22: After cancelling a matched payment voucher, Bank::review()['can_post'] is true so direct re-posting works
        $po22 = $newDeal(100, 500);
        $ref22 = (int)Purchase::get($po22)['ref_no'];
        $pay22 = PurchasePayment::post(['po_id' => $po22, 'party_ledger_id' => $party, 'bank_ledger_id' => $bank,
            'amount' => 12000, 'voucher_date' => '2026-11-09', 'payment_reference' => 'UTR-H22-REPOST', 'payment_kind' => 'advance']);
        $stmt22 = DB::insert('bank_statements', ['bank_ledger_id' => $bank, 'review_required' => true]);
        $bl22 = DB::insert('bank_lines', ['statement_id' => $stmt22, 'line_date' => '2026-11-09',
            'description' => "RTGS $seller Ref $ref22 UTR-H22-REPOST", 'debit' => 12000]);
        $rev22a = Bank::review($bl22);
        Bank::resolveReview($bl22, ['action' => 'match', 'review_token' => $rev22a['review_token'], 'voucher_id' => (int)$pay22['id'],
            'po_id' => $po22, 'counterparty_ledger_id' => $party, 'category' => 'Advance', 'note' => 'Match before cancel']);
        Books::cancelStandalone((int)$pay22['id'], 'Wrong amount');
        $rev22b = Bank::review($bl22);
        assertTrue($rev22b['can_post'] === true, 'Cancelled voucher still blocked Bank::review can_post');

        // H24: Graded vs ungraded item repack rejected
        $gradedDal = DB::insert('stock_items', ['name' => "Graded SQ Urad Dal $tag", 'kind' => 'finished', 'commodity' => 'urad',
            'grade' => 'SQ', 'pack_kg' => 50, 'unit_id' => (int)DB::value("SELECT id FROM units WHERE symbol = 'Bag'"), 'hsn' => '0713', 'gst_rate' => 0]);
        $ungradedDal = DB::insert('stock_items', ['name' => "Ungraded Urad Dal $tag", 'kind' => 'finished', 'commodity' => 'urad',
            'grade' => null, 'pack_kg' => 25, 'unit_id' => (int)DB::value("SELECT id FROM units WHERE symbol = 'Bag'"), 'hsn' => '0713', 'gst_rate' => 0]);
        assertStatus(422, fn() => Stock::repack($gradedDal, 1, $ungradedDal), 'same grade');
    });
} catch (Throwable $e) {
    $failures++;
    echo "FAIL setup — {$e->getMessage()}\n";
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
exit($failures ? 1 : 0);
