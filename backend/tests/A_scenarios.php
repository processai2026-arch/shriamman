<?php
declare(strict_types=1);

use App\Ai\Documents;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Rules;
use App\Domain\Books;
use App\Domain\LoadEvidence;
use App\Domain\Loads;
use App\Domain\Purchase;

require __DIR__ . '/../src/bootstrap.php';

function verify(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function reject(callable $action, int $status, string $text): HttpError
{
    DB::exec('SAVEPOINT expected_failure');
    try {
        $action();
    } catch (HttpError $e) {
        verify($e->status === $status && str_contains($e->getMessage(), $text), "Expected $status and '$text', got {$e->status} {$e->getMessage()}");
        return $e;
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT expected_failure');
        DB::exec('RELEASE SAVEPOINT expected_failure');
    }
    throw new RuntimeException("Expected refusal with '$text'");
}

function clearRuleCache(): void
{
    // Production requests get a fresh cache. These scenarios share one PHP process.
    (new ReflectionProperty(Rules::class, 'all'))->setValue(null, null);
}

function setRule(string $key, mixed $value): void
{
    DB::exec('UPDATE rules SET value = ? WHERE key = ?', [json_encode($value), $key]);
    clearRuleCache();
}

function check(array $load, string $key, string $result): array
{
    $row = array_column($load['checks'], null, 'check_key')[$key] ?? [];
    verify(($row['result'] ?? null) === $result, "$key did not return $result");
    return $row;
}

function addDocument(string $type, array $fields, ?int $load = null, float $confidence = 0.95): int
{
    return DB::insert('documents', ['doc_type' => $type, 'fields' => $fields, 'load_id' => $load, 'confidence' => $confidence,
        'mime' => 'image/jpeg', 'file_path' => 'scenario/unused.jpg', 'original_name' => 'Invented ' . $type . '.jpg',
        'sha256' => bin2hex(random_bytes(32)), 'status' => 'read']);
}

function activeLorryPurchases(int $id): int
{
    return (int)DB::value("SELECT COUNT(*) FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
        WHERE v.load_id = ? AND v.status = 'active' AND t.name = 'GST PURCHASE'", [$id]);
}

function noMoney(array $row): void
{
    foreach ($row as $key => $value) {
        verify(!is_string($key) || !preg_match('/amount|rate|freight|value|(^|_)advance($|_)/i', $key), "Found restricted key $key");
        if (is_array($value)) noMoney($value);
    }
}

$failures = 0;
$scenario = function (string $name, callable $run) use (&$failures): void {
    DB::exec('SAVEPOINT scenario');
    try {
        $run();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL $name — {$e->getMessage()}\n";
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT scenario');
        DB::exec('RELEASE SAVEPOINT scenario');
        clearRuleCache();
        Auth::actAs('owner');
    }
};

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
try {
    $tag = bin2hex(random_bytes(5));
    $supplier = "Scenario Supplier $tag";
    $party = Books::ledgerId($supplier, 'Sundry Creditors');
    $item = DB::insert('stock_items', ['name' => "Scenario FAQ Orid $tag", 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ',
        'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
    foreach (['auto_accept_when_all_match' => false, 'proforma_kg_tolerance_kg' => 0, 'rate_tolerance_per_kg' => 0,
        'weight_shortage_tolerance_kg' => 50, 'weight_shortage_tolerance_pct' => 0.5, 'ocr_min_confidence' => 0.7,
        'gps_photo_max_minutes_after_theni' => 720, 'mill_lat' => '', 'mill_lng' => '', 'gps_max_km_from_mill' => 2,
        'tds_194q_threshold' => 5000000, 'tds_194q_rate' => 0.1] as $key => $v) setRule($key, $v);

    $deal = function (float $rate = 90, bool $confirmed = true, string $date = '2026-11-01', float $quantity = 100000) use ($party, $item): int {
        $po = Purchase::create(['party_ledger_id' => $party, 'item_id' => $item, 'qty_kg' => $quantity, 'rate_input' => $rate, 'order_date' => $date]);
        if ($confirmed) Purchase::setChecklist((int)$po['id'], null, null);
        return (int)$po['id'];
    };
    $plate = function (): string {
        do {
            $number = 'ZZ99QF' . random_int(1000, 9999);
        } while (DB::value('SELECT 1 FROM vehicles WHERE regn_no = ?', [$number])
            || DB::value('SELECT 1 FROM documents WHERE fields->>\'vehicle_no\' = ?', [$number]));
        return $number;
    };
    // H10: All new lorries created via Loads::create() enroll in full LoadEvidence tracking; bundle includes full evidence + quality_ok.
    $bundle = function (int $po, bool $gps = true, bool $freight = false, int $theni = 30050, bool $billAmount = true) use ($supplier, $plate): array {
        $v = $plate();
        $id = (int)Loads::create($po, ['vehicle_no' => $v])['id'];
        $bill = ['bill_no' => "Bill-$id", 'bill_date' => '2026-11-05', 'vehicle_no' => $v, 'seller' => $supplier,
            'item' => 'Black Gram FAQ', 'bags' => 600, 'kg' => 30050, 'rate_per_kg' => 90, 'proforma_no' => "PF-$id", 'is_original' => true];
        if ($billAmount) $bill['amount'] = 2704500;
        $docs = [
            'bill_of_supply' => $bill,
            'proforma' => ['proforma_no' => "PF-$id", 'date' => '2026-11-04', 'seller' => $supplier, 'vehicle_no' => $v,
                'item' => 'FAQ Orid', 'bags' => 600, 'qty' => 300.5, 'qty_unit' => 'qtl', 'rate' => 90, 'rate_unit' => 'kg', 'amount' => 2704500],
            'origin_weighbridge' => ['vehicle_no' => $v, 'material' => 'Urad', 'gross' => 41470, 'tare' => 11420, 'net' => 30050, 'bags' => 600, 'at' => '2026-11-05 08:00:00'],
            'theni_weighbridge' => ['vehicle_no' => $v, 'gross' => $theni + 11420, 'tare' => 11420, 'net' => $theni, 'bags' => 600, 'at' => '2026-11-05 18:00:00'],
            'lorry_receipt' => ['lr_no' => "LR-$id", 'date' => '2026-11-05', 'vehicle_no' => $v, 'transporter' => 'Scenario Transport', 'freight' => $freight ? 5000 : 0],
        ];
        if ($gps) $docs['gps_photo'] = ['plate' => $v, 'place' => 'Theni', 'at' => '2026-11-05 18:10:00', 'lat' => 10, 'lng' => 77];
        if ($freight) {
            $docs['mill_voucher'] = ['voucher_no' => "MV-$id", 'date' => '2026-11-05', 'vehicle_no' => $v, 'payee' => 'Scenario Transport',
                'purpose' => 'lorry freight', 'amount' => 5000, 'lr_no' => "LR-$id"];
            $docs['declaration_194c'] = ['declarant' => 'Scenario Transport', 'transporter' => 'Scenario Transport', 'signed_on' => '2026-04-15',
                'fy' => '2026-27', 'vehicles' => [$v]];
            $docs['rc'] = ['vehicle_no' => $v, 'owner_name' => 'Scenario Transport', 'regn_date' => '2020-01-01'];
        }
        $ids = [];
        foreach ($docs as $type => $fields) $ids[$type] = addDocument($type, $fields, $id);
        LoadEvidence::change($id, ['action' => 'quality_ok']);
        return [$id, $v, $ids];
    };

    $scenario('1. Posted and pending deal progress', function () use ($deal, $bundle) {
        $po = $deal();
        [$id] = $bundle($po, false);
        Loads::crossCheck($id);
        $c = Purchase::clearance($po);
        verify((float)$c['po']['billed_kg'] === 0.0 && (float)$c['billed'] === 0.0 && $c['loads'] === [], 'Review lorry inflated clearance');
        verify($c['pending_loads'] === 1 && $c['pending_kg'] === 30050.0 && $c['pending_amount'] === 2704500.0, 'Pending figures missing');
        $v = Loads::get($id)['vehicle_no'];
        addDocument('gps_photo', ['plate' => $v, 'place' => 'Theni', 'at' => '2026-11-05 18:10:00', 'lat' => 10, 'lng' => 77], $id);
        Loads::crossCheck($id);
        Loads::post($id);
        $p = Purchase::get($po);
        $c = Purchase::clearance($po);
        verify((int)$p['loads'] === 1 && (float)$p['received_kg'] === 30050.0, 'Posted load missing from deal progress');
        verify($c['po']['billed_kg'] === 30050.0 && $c['billed'] === 2704500.0 && count($c['loads']) === 1
            && $c['pending_loads'] === 0 && $c['pending_kg'] === 0.0 && $c['pending_amount'] === 0.0, 'Clearance did not move the load to posted');
    });

    $scenario('2. Proforma compares bags and actual kg', function () use ($deal, $bundle, $supplier) {
        [$id, $v, $docs] = $bundle($deal());
        $pf = ['proforma_no' => "PF-$id", 'date' => '2026-11-04', 'seller' => $supplier, 'vehicle_no' => $v,
            'item' => 'Urad', 'bags' => 600, 'qty' => 300.5, 'qty_unit' => 'qtl', 'handwritten_kg' => 29920,
            'rate' => 90, 'rate_unit' => 'kg', 'amount' => 2704500, 'handwritten_amount' => 29920 * 90];
        DB::update('documents', $docs['proforma'], ['fields' => $pf]);
        $mismatch = check(Loads::crossCheck($id), 'evidence_tax_invoice', 'mismatch');
        verify(str_contains($mismatch['found'], 'Invoice bags or billed weight differ from the proforma'), 'Mismatch did not flag proforma weight difference');
        $pf['handwritten_kg'] = 30050;
        $pf['handwritten_amount'] = 2704500;
        DB::update('documents', $docs['proforma'], ['fields' => $pf]);
        check(Loads::crossCheck($id), 'evidence_tax_invoice', 'match');
        unset($pf['handwritten_kg'], $pf['handwritten_amount']);
        DB::update('documents', $docs['proforma'], ['fields' => $pf]);
        check(Loads::crossCheck($id), 'evidence_tax_invoice', 'match');
    });

    $scenario('3. GPS, declaration and reading confidence affect acceptance', function () use ($deal, $bundle) {
        [$id, $v, $docs] = $bundle($deal(), false, true);
        $l = Loads::crossCheck($id);
        check($l, 'evidence_gps_photo', 'missing');
        verify($l['status'] !== 'accepted' && !$l['can_post'], 'Missing GPS photo did not block acceptance');
        addDocument('gps_photo', ['plate' => $v], $id);
        check(Loads::crossCheck($id), 'evidence_gps_photo', 'warn');
        $gps = addDocument('gps_photo', ['plate' => $v, 'place' => 'Theni', 'at' => '2026-11-05 18:10:00', 'lat' => 10, 'lng' => 77], $id);
        $decl = ['declarant' => 'Scenario Transport', 'transporter' => 'Scenario Transport', 'signed_on' => '2025-04-15', 'fy' => '2025-26', 'vehicles' => [$v]];
        DB::update('documents', $docs['declaration_194c'], ['fields' => $decl]);
        $l = Loads::crossCheck($id);
        check($l, 'evidence_gps_photo', 'match');
        $c = check($l, 'evidence_declaration_194c', 'warn');
        verify($l['status'] !== 'accepted' && !$l['can_post'] && str_contains($c['found'], 'signed declaration'), 'Declaration year did not block acceptance');
        $decl['fy'] = '2026-27';
        $decl['signed_on'] = '2026-04-15';
        DB::update('documents', $docs['declaration_194c'], ['fields' => $decl]);
        setRule('mill_lat', 10);
        setRule('mill_lng', 77);
        DB::update('documents', $gps, ['fields' => ['plate' => $v, 'place' => 'Theni', 'at' => '2026-11-05 18:10:00']]);
        check(Loads::crossCheck($id), 'evidence_gps_photo', 'warn');
        DB::update('documents', $gps, ['fields' => ['plate' => $v, 'at' => '2026-11-05 18:10:00', 'lat' => 11, 'lng' => 77]]);
        check(Loads::crossCheck($id), 'evidence_gps_photo', 'mismatch');
        DB::update('documents', $gps, ['fields' => ['plate' => $v, 'at' => '2026-11-05 18:10:00', 'lat' => 10, 'lng' => 77]]);
        DB::update('documents', $docs['theni_weighbridge'], ['confidence' => 0.5]);
        $l = Loads::crossCheck($id);
        verify($l['status'] !== 'accepted' && !$l['can_post'] && str_contains(check($l, 'evidence_theni_weighbridge', 'warn')['found'], 'confidence'), 'Low OCR confidence did not block acceptance');
    });

    $scenario('4. Auto mode posts, manual mode waits, failed auto-post goes to review', function () use ($deal, $bundle) {
        $po = $deal();
        [$manual] = $bundle($po);
        verify(Loads::crossCheck($manual)['status'] === 'accepted' && activeLorryPurchases($manual) === 0, 'Manual mode posted or did not accept');
        setRule('auto_accept_when_all_match', true);
        [$auto, $v] = $bundle($po);
        $posted = Loads::crossCheck($auto);
        verify($posted['status'] === 'posted' && activeLorryPurchases($auto) === 1 && (int)$posted['purchase_voucher_id'] > 0, 'Auto mode did not post a GST PURCHASE');
        verify((bool)DB::value('SELECT 1 FROM notifications WHERE title = ? AND severity = ?', ["Lorry $v posted automatically", 'info']), 'Auto-post notification missing');
        [$bad, $bv] = $bundle($po, true, true);
        $freightLedger = Books::ledgerId('Lorry Freight Inward', 'Direct Expenses');
        $payable = Books::ledgerId('Lorry Freight Payable', 'Current Liabilities');
        Books::postManual(['type' => 'Journal', 'date' => '2026-11-05'], [[$freightLedger, 5000], [$payable, -5000]],
            ['vehicle_no' => $bv, 'lr_no' => "LR-$bad"]);
        $failed = Loads::crossCheck($bad);
        verify($failed['status'] === 'needs_you' && str_contains((string)$failed['posting_error'], 'already booked') && activeLorryPurchases($bad) === 0,
            'Duplicate freight error did not send the failed auto-post to review');
    });

    $scenario('5. Owner approval needs a reason and all decisions', function () use ($deal, $bundle) {
        [$id, $v] = $bundle($deal(), false);
        // Mismatched location raises a reviewable gps_missing exception while leaving all document types uploaded.
        addDocument('gps_photo', ['plate' => $v, 'place' => 'Chennai', 'at' => '2026-11-05 18:10:00', 'lat' => 13.08, 'lng' => 80.27], $id);
        Loads::crossCheck($id);
        reject(fn() => Loads::post($id), 409, 'owner must approve');
        reject(fn() => Loads::approve($id, ' '), 422, 'reason is required');
        reject(fn() => Loads::approve($id, 'Photo reviewed at the mill'), 409, 'Decide these exceptions');
        Auth::actAs('accountant');
        reject(fn() => Loads::approve($id, 'Photo reviewed at the mill'), 403, 'Only the owner');
        Auth::actAs('owner');
        $e = (int)DB::value("SELECT id FROM exceptions WHERE load_id = ? AND kind = 'gps_missing'", [$id]);
        Loads::decide($e, 'no', null, 'Reviewed the delivery');
        $reason = 'Photo was unavailable and the delivery was checked';
        $l = Loads::approve($id, $reason);
        verify($l['status'] === 'posted' && $l['approval_note'] === $reason && (int)$l['approved_by'] === Auth::id() && $l['approved_at'], 'Owner approval was not posted and saved');
        verify((bool)DB::value("SELECT 1 FROM audit_log WHERE entity = 'load' AND entity_id = ? AND action = 'approve' AND note = ?", [$id, $reason]), 'Approval audit missing');
    });

    $scenario('6. Repeat posting and whole-lorry cancellation', function () use ($deal, $bundle, $item) {
        setRule('tds_194q_threshold', 0);
        $po = $deal();
        [$id] = $bundle($po, true, true, 30020);
        $stock = fn() => (float)DB::value("SELECT COALESCE(SUM(kg),0) FROM stock_balances WHERE item_id = ? AND state = 'raw'", [$item]);
        $before = $stock();
        $checked = Loads::crossCheck($id);
        check($checked, 'evidence_theni_weighbridge', 'match');
        $e = (int)DB::value("SELECT id FROM exceptions WHERE load_id = ? AND kind = 'weight_shortage'", [$id]);
        Loads::decide($e, 'yes', null, 'Recover the shortage');
        Loads::crossCheck($id);
        $purchase = (int)Loads::post($id)['purchase_voucher_id'];
        $tds = (int)DB::value('SELECT voucher_id FROM tds_entries WHERE source_voucher_id = ?', [$purchase]);
        $freight = DB::one('SELECT id, voucher_id FROM freight_bookings WHERE load_id = ?', [$id]);
        $debit = (int)DB::value('SELECT voucher_id FROM exceptions WHERE id = ?', [$e]);
        verify($tds > 0 && $freight && $debit > 0 && $stock() === $before + 30020, 'TDS, freight, Debit Note or stock missing after posting');
        foreach ([$tds, $freight['voucher_id']] as $voucher) {
            verify((int)DB::value('SELECT load_id FROM vouchers WHERE id = ?', [$voucher]) === $id, 'Journal missing its lorry link');
        }
        reject(fn() => Loads::post($id), 409, 'already posted');
        verify(activeLorryPurchases($id) === 1, 'Repeat call wrote another purchase voucher');
        foreach ([$purchase, $tds, (int)$freight['voucher_id']] as $voucher) {
            $error = reject(fn() => Books::cancelStandalone($voucher, 'Scenario direct cancel'), 409, 'cancel the lorry posting instead');
            verify(($error->extra['extra']['link'] ?? null) === "/purchase/lorries/$id", 'Direct cancellation did not link to the lorry');
        }
        setRule('auto_accept_when_all_match', true);
        $l = Loads::cancelPosting($id, 'Scenario reversal');
        verify($l['status'] === 'needs_you' && $l['purchase_voucher_id'] === null && activeLorryPurchases($id) === 0, 'Lorry did not return to Needs you');
        foreach ([$purchase, $tds, $freight['voucher_id'], $debit] as $voucher) {
            verify(DB::value('SELECT status FROM vouchers WHERE id = ?', [$voucher]) === 'cancelled', 'A related voucher was left active');
        }
        verify($stock() === $before && DB::value('SELECT status FROM freight_bookings WHERE id = ?', [$freight['id']]) === 'cancelled', 'Stock or freight booking was not reversed');
        $decision = DB::one('SELECT status, voucher_id, decision_note FROM exceptions WHERE id = ?', [$e]);
        verify($decision['status'] === 'yes' && $decision['voucher_id'] === null && $decision['decision_note'] === 'Recover the shortage', 'Debit Note link or decision was not handled correctly');
    });

    $scenario('7. Pending and issue checklist lines block posting', function () use ($deal, $bundle) {
        $po = $deal(90, false);
        [$id] = $bundle($po);
        Loads::crossCheck($id);
        reject(fn() => Loads::post($id), 409, 'Delivery place');
        Purchase::setChecklist($po, 'delivery_place', 'issue');
        Purchase::setChecklist($po, null, null);
        reject(fn() => Loads::post($id), 409, 'Delivery place');
        Purchase::setChecklist($po, 'delivery_place', 'na');
        verify(Loads::post($id)['status'] === 'posted', 'Resolved checklist still blocked posting');
    });

    $scenario('8. OCR deal matching uses rate, available kg and rejects ambiguity', function () use ($deal, $plate, $supplier) {
        $first = $deal(85, true, '2026-11-01');
        $second = $deal(90, true, '2026-11-02', 30050);
        $bill = fn(string $v, float $rate) => ['vehicle_no' => $v, 'seller' => $supplier, 'item' => 'Urad FAQ', 'kg' => 30050, 'rate_per_kg' => $rate];
        $doc = addDocument('bill_of_supply', $bill($plate(), 90));
        $load = Documents::matchRead($doc);
        verify($load && (int)Documents::get($doc)['po_id'] === $second, 'Bill matched the wrong deal');
        $before = (int)DB::value('SELECT COUNT(*) FROM loads WHERE po_id IN (?, ?)', [$first, $second]);
        $bad = addDocument('bill_of_supply', $bill($plate(), 110));
        verify(Documents::matchRead($bad) === null && Documents::get($bad)['match_status'] === 'unmatched'
            && (int)DB::value('SELECT COUNT(*) FROM loads WHERE po_id IN (?, ?)', [$first, $second]) === $before, 'Nonmatching bill created a lorry');
        $filled = addDocument('bill_of_supply', $bill($plate(), 90));
        verify(Documents::matchRead($filled) === null, 'Matching ignored the kg already pending');
        $v = $plate();
        Loads::create($first, ['vehicle_no' => $v]);
        $existing = (int)Loads::create($second, ['vehicle_no' => $v])['id'];
        $gps = addDocument('gps_photo', ['plate' => $v, 'place' => 'Theni', 'at' => '2026-11-05 18:10:00', 'lat' => 10, 'lng' => 77]);
        verify(Documents::matchRead($gps) === null && Documents::get($gps)['match_status'] === 'unmatched', 'Ambiguous plate was attached');
        $d = Documents::assign($gps, $second, $existing);
        verify((int)$d['load_id'] === $existing && $d['match_status'] === 'matched', 'Manual assignment did not link to the chosen lorry');
        check(Loads::get($existing), 'evidence_gps_photo', 'match');
    });

    $scenario('9. Voucher Entry cannot book duplicate freight', function () use ($deal, $bundle) {
        [$id, $v] = $bundle($deal(), true, true);
        Loads::crossCheck($id);
        Loads::post($id);
        $freight = Books::ledgerId('Lorry Freight Inward', 'Direct Expenses');
        $payable = Books::ledgerId('Lorry Freight Payable', 'Current Liabilities');
        $journal = ['type' => 'Journal', 'date' => '2026-11-05'];
        reject(fn() => Books::postManual($journal, [[$freight, 5000], [$payable, -5000]], []), 422, 'lorry number and LR number');
        reject(fn() => Books::postManual($journal, [[$freight, 5000], [$payable, -5000]], ['vehicle_no' => $v, 'lr_no' => "LR-$id"]),
            409, "Freight for $v LR LR-$id is already booked in Journal");
        verify((int)DB::value("SELECT COUNT(*) FROM freight_bookings WHERE vehicle_no = ? AND status = 'active'", [$v]) === 1, 'Duplicate freight booking remained');
        [$otherId, $otherVehicle] = $bundle($deal(), true, true);
        $manualId = Books::postManual($journal, [[$freight, 5000], [$payable, -5000]], ['vehicle_no' => $otherVehicle, 'lr_no' => "LR-$otherId"]);
        setRule('auto_accept_when_all_match', true);
        $failed = Loads::crossCheck($otherId);
        verify($failed['status'] === 'needs_you' && str_contains($failed['posting_error'], 'already booked')
            && activeLorryPurchases($otherId) === 0 && !DB::value('SELECT 1 FROM vouchers WHERE load_id = ?', [$otherId]),
            'Failed auto-post left a purchase voucher, a stock receipt or a journal');
        Books::cancelStandalone($manualId, 'Replace manual freight booking with the lorry posting');
        verify(Loads::crossCheck($otherId)['status'] === 'posted', 'Cancelling the manual voucher did not free the freight booking');
    });

    $scenario('10. Re-check keeps, clears and preserves exception records', function () use ($deal, $bundle) {
        [$id, $v] = $bundle($deal(), false, false, 29900);
        Loads::crossCheck($id);
        $gps = (int)DB::value("SELECT id FROM exceptions WHERE load_id = ? AND kind = 'gps_missing'", [$id]);
        $short = (int)DB::value("SELECT id FROM exceptions WHERE load_id = ? AND kind = 'weight_shortage'", [$id]);
        // Mismatched GPS photo creates gps_missing exception; then corrected photo resolves it while persistent shortage stays decided.
        addDocument('gps_photo', ['plate' => $v, 'place' => 'Chennai', 'at' => '2026-11-05 18:10:00', 'lat' => 13.08, 'lng' => 80.27], $id);
        Loads::crossCheck($id);
        $gps = (int)DB::value("SELECT id FROM exceptions WHERE load_id = ? AND kind = 'gps_missing'", [$id]);
        Loads::decide($short, 'no', null, 'Let it go');
        $decided = DB::one('SELECT * FROM exceptions WHERE id = ?', [$short]);
        Loads::crossCheck($id);
        verify((int)DB::value("SELECT id FROM exceptions WHERE load_id = ? AND kind = 'gps_missing' AND status = 'open'", [$id]) === $gps, 'Re-check replaced the exception ID');
        addDocument('gps_photo', ['plate' => $v, 'place' => 'Theni', 'at' => '2026-11-05 18:10:00', 'lat' => 10, 'lng' => 77], $id);
        Loads::crossCheck($id);
        $g = DB::one('SELECT status, decided_at, decision_note FROM exceptions WHERE id = ?', [$gps]);
        verify($g['status'] === 'cleared' && $g['decided_at'] && $g['decision_note'] === 'GPS evidence resolved', 'Resolved exception was not cleared');
        verify(DB::one('SELECT * FROM exceptions WHERE id = ?', [$short]) === $decided, 'Re-check changed a decided exception');
    });

    $scenario('11. Mill responses omit prices and mill cannot change amounts', function () use ($deal, $bundle) {
        $po = $deal();
        [$id, $v, $docs] = $bundle($po, true, true);
        Purchase::update($po, ['rate_input' => 89], 'Scenario rate revision');
        Loads::crossCheck($id);
        addDocument('other', ['vehicle_no' => $v, 'advance' => 10, 'invoice' => ['handwritten_amount' => 20, 'estimated_rate' => 5]], $id);
        Auth::actAs('mill');
        $p = Purchase::get($po);
        $l = Loads::get($id);
        noMoney($p);
        noMoney($l);
        noMoney(Documents::get($docs['bill_of_supply']));
        verify(!in_array('rate_input', array_column($p['revisions'], 'field'), true), 'Rate revision leaked');
        verify(!in_array('rate', array_column($l['checks'], 'check_key'), true), 'Rate check leaked');
        reject(fn() => Loads::update($id, ['bill_amount' => 1]), 403, 'Only the owner, manager or accountant can change amounts');
        verify(Loads::update($id, ['bags' => 599])['bags'] == 599, 'Mill could not update bags');
    });
} catch (Throwable $e) {
    $failures++;
    echo "FAIL scenario setup — {$e->getMessage()}\n";
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
exit($failures ? 1 : 0);
