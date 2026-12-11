<?php
declare(strict_types=1);

// Run only on a disposable database with the application migrations applied.
require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Documents;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Books;
use App\Domain\Claims;
use App\Domain\LoadEvidence;
use App\Domain\Loads;
use App\Domain\Purchase;

function verify(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function refuses(callable $run, int $status, string $text): void
{
    try {
        $run();
    } catch (HttpError $e) {
        verify($e->status === $status && stripos($e->getMessage(), $text) !== false, $e->getMessage());
        return;
    }
    throw new RuntimeException("Expected refusal mentioning $text");
}

function document(int $load, string $type, array $fields, ?float $confidence = 0.97, string $status = 'read'): int
{
    return DB::insert('documents', ['load_id' => $load, 'doc_type' => $type, 'fields' => $fields, 'confidence' => $confidence,
        'status' => $status, 'mime' => 'application/pdf', 'file_path' => 'test/evidence.pdf', 'sha256' => bin2hex(random_bytes(32)),
        'uploaded_by' => Auth::id()]);
}

function itemStatus(array $load, string $kind): string
{
    return array_column($load['evidence']['items'], 'status', 'kind')[$kind] ?? '';
}

function noPosting(int $id): void
{
    verify(!DB::value('SELECT 1 FROM vouchers WHERE load_id = ?', [$id]), 'A voucher was booked before verification.');
    verify(!DB::value('SELECT 1 FROM stock_moves WHERE load_id = ?', [$id]), 'Stock was booked before verification.');
}

$failures = 0;
function scenario(string $name, callable $run): void
{
    global $failures;
    DB::exec('SAVEPOINT purchase_evidence_case');
    try {
        $run();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        ++$failures;
        echo "FAIL $name — {$e->getMessage()}\n";
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT purchase_evidence_case');
        DB::exec('RELEASE SAVEPOINT purchase_evidence_case');
        Auth::actAs('owner');
    }
}

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
try {
    foreach (['auto_accept_when_all_match' => true, 'proforma_kg_tolerance_kg' => 2, 'rate_tolerance_per_kg' => 0,
        'weight_shortage_tolerance_kg' => 50, 'weight_shortage_tolerance_pct' => 0.5, 'ocr_min_confidence' => 0.7,
        'mill_lat' => 10, 'mill_lng' => 77, 'gps_max_km_from_mill' => 2] as $key => $value) {
        DB::exec('UPDATE rules SET value = ?::jsonb WHERE key = ?', [json_encode($value, JSON_THROW_ON_ERROR), $key]);
    }
    $token = bin2hex(random_bytes(5));
    $seller = "Synthetic Supplier $token";
    $party = Books::ledgerId($seller, 'Sundry Creditors');
    $item = DB::insert('stock_items', ['name' => "Synthetic FAQ Urad $token", 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ',
        'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
    $make = function (bool $freight = false, bool $tracked = true) use ($seller, $party, $item): array {
        $po = (int)Purchase::create(['party_ledger_id' => $party, 'item_id' => $item, 'qty_kg' => 100000,
            'rate_input' => 90, 'order_date' => '2026-11-01', 'delivery_place' => $freight ? 'spot' : 'theni'])['id'];
        Purchase::setChecklist($po, null, null);
        do { $plate = 'ZZ99QE' . random_int(1000, 9999); } while (DB::value('SELECT 1 FROM vehicles WHERE regn_no = ?', [$plate]));
        $load = Loads::create($po, ['vehicle_no' => $plate]);
        $id = (int)$load['id'];
        if ($tracked) LoadEvidence::change($id, ['action' => 'start']);
        $truck = ['vehicle_no' => $plate];
        $docs = [
            'proforma' => $truck + ['proforma_no' => "PF-$id", 'date' => '2026-11-04', 'seller' => $seller, 'item' => 'FAQ Orid',
                'bags' => 400, 'qty' => 200, 'qty_unit' => 'qtl', 'rate' => 9000, 'rate_unit' => 'qtl', 'amount' => 1800000],
            'lorry_receipt' => $truck + ['lr_no' => "LR-$id", 'date' => '2026-11-05', 'transporter' => 'Synthetic Transport',
                'from' => 'Chennai', 'to' => 'Theni', 'weight_ton' => 20, 'freight' => $freight ? 5000 : 0],
            'origin_weighbridge' => $truck + ['material' => 'Black Gram', 'net' => 20000, 'gross' => 30000, 'tare' => 10000, 'at' => '2026-11-05 08:00'],
            'theni_weighbridge' => $truck + ['net' => 20000, 'at' => '2026-11-05 18:00'],
            'gps_photo' => ['plate' => $plate, 'at' => '2026-11-05 18:30', 'lat' => 10, 'lng' => 77, 'place' => 'Theni'],
            'tax_invoice' => $truck + ['bill_no' => "INV-$id", 'bill_date' => '2026-11-06', 'seller' => $seller, 'item' => 'Black Matpe FAQ',
                'bags' => 400, 'kg' => 20000, 'rate_per_kg' => 90, 'amount' => 1800000, 'is_original' => true, 'proforma_no' => "PF-$id"],
        ];
        if ($freight) {
            $docs['mill_voucher'] = $truck + ['date' => '2026-11-05', 'payee' => 'Synthetic Transport', 'purpose' => 'Lorry freight',
                'amount' => 5000, 'lr_no' => "LR-$id"];
            $docs['declaration_194c'] = ['declarant' => 'Synthetic Owner', 'transporter' => 'Synthetic Transport', 'signed_on' => '2026-04-01',
                'fy' => '2026-27', 'vehicles' => [$plate]];
            $docs['rc'] = $truck + ['owner_name' => 'Synthetic Owner', 'regn_date' => '2024-01-01'];
        }
        return [$id, $docs, $po];
    };
    $add = static function (int $id, array $docs): void {
        foreach ($docs as $type => $fields) document($id, $type, $fields);
    };
    $quality = static fn(int $id) => LoadEvidence::change($id, ['action' => 'quality_ok']);

    scenario('Batched evidence stays draft until the original invoice and quality are recorded', function () use ($make, $add, $quality) {
        [$id, $docs] = $make(true);
        $add($id, array_intersect_key($docs, array_flip(['proforma', 'lorry_receipt', 'origin_weighbridge'])));
        $first = Loads::crossCheck($id);
        verify($first['evidence']['stage'] === 'draft' && $first['evidence']['counts']['received'] === 3, 'First batch was not persisted.');
        verify(itemStatus(Loads::get($id), 'tax_invoice') === 'missing', 'Missing final invoice vanished on reload.');
        refuses(fn() => Loads::post($id), 409, 'Original final tax invoice');
        refuses(fn() => Loads::approve($id, 'Early approval'), 409, 'waiting for review');
        $add($id, array_diff_key($docs, array_flip(['proforma','lorry_receipt','origin_weighbridge','tax_invoice'])));
        document($id, 'bill_of_supply', $docs['tax_invoice']);
        document($id, 'tax_invoice', array_replace($docs['tax_invoice'], ['is_original' => false]));
        $read = Loads::crossCheck($id);
        verify(itemStatus($read, 'tax_invoice') === 'review' && $read['bill_no'] === null, 'A copy or Bill of Supply was used as the final tax invoice.');
        noPosting($id);
        document($id, 'tax_invoice', $docs['tax_invoice']);
        verify(Loads::crossCheck($id)['evidence']['stage'] === 'draft', 'Quality was assumed from documents alone.');
        verify($quality($id)['evidence']['stage'] === 'verified', 'Complete evidence did not verify.');
        noPosting($id);
        $posted = Loads::crossCheck($id);
        verify($posted['evidence']['stage'] === 'posted' && (bool)$posted['purchase_voucher_id'], 'Complete evidence did not auto-post.');
        verify((int)DB::value("SELECT count(*) FROM freight_bookings WHERE load_id = ? AND status = 'active'", [$id]) === 1, 'Freight was not booked once.');
        refuses(fn() => Loads::post($id), 409, 'already posted');
    });

    scenario('Proforma assignment enrolls an active arrival and keeps an older posted lorry intact', function () use ($make, $add) {
        [$id, $docs, $po] = $make(false, false);
        $doc = document($id, 'proforma', $docs['proforma']);
        DB::update('documents', $doc, ['load_id' => null, 'match_status' => 'unmatched']);
        Documents::assign($doc, $po, $id);
        verify(Loads::get($id)['evidence']['counts']['received'] === 1, 'Proforma did not start the checklist.');
        [$legacy, $legacyDocs] = $make(false, false);
        $legacyDocs['bill_of_supply'] = $legacyDocs['tax_invoice'];
        unset($legacyDocs['tax_invoice']);
        $add($legacy, $legacyDocs);
        verify(Loads::crossCheck($legacy)['status'] === 'posted', 'The Bill of Supply workflow regressed.');
        verify(Loads::get($legacy)['evidence'] === null, 'The legacy posting was enrolled after the fact.');
        refuses(fn() => LoadEvidence::change($legacy, ['action' => 'start']), 409, 'closed');
    });

    scenario('Repeated voice confirmation resumes the same draft', function () use ($make) {
        [$id, $docs, $po] = $make(false, false);
        $input = ['po_id' => $po, 'vehicle_no' => $docs['proforma']['vehicle_no'], 'proforma_no' => $docs['proforma']['proforma_no'],
            'theni_net_kg' => 20000.0];
        $arrival = Loads::recordArrival($input);
        verify((int)$arrival['id'] === $id && $arrival['evidence']['stage'] === 'draft', 'Voice confirmation did not resume the arrival.');
        $repeat = Loads::recordArrival($input);
        verify((int)$repeat['id'] === $id && (int)DB::value('SELECT count(*) FROM loads WHERE po_id = ?', [$po]) === 1, 'Voice retry created a second lorry.');
        noPosting($id);
    });

    scenario('Unreadable or unscored evidence needs review even with hand-entered lorry totals', function () use ($make, $add, $quality) {
        [$id, $docs] = $make();
        $add($id, array_diff_key($docs, ['tax_invoice' => true, 'gps_photo' => true]));
        $invoice = document($id, 'tax_invoice', $docs['tax_invoice'], null);
        document($id, 'gps_photo', ['plate' => $docs['gps_photo']['plate'], 'at' => 'blurred'], 0.35);
        $quality($id);
        $load = Loads::update($id, ['bill_no' => $docs['tax_invoice']['bill_no'], 'bill_amount' => 1800000, 'bill_rate_per_kg' => 90]);
        verify(itemStatus($load, 'tax_invoice') === 'review' && itemStatus($load, 'gps_photo') === 'review', 'Unscored or partial OCR passed.');
        refuses(fn() => Loads::post($id), 409, 'Original final tax invoice');
        refuses(fn() => LoadEvidence::change($id, ['action' => 'review', 'kind' => 'tax_invoice', 'document_id' => $invoice,
            'fields' => array_replace($docs['tax_invoice'], ['is_original' => false])]), 422, 'original invoice');
        $reviewed = LoadEvidence::change($id, ['action' => 'review', 'kind' => 'tax_invoice', 'document_id' => $invoice, 'fields' => $docs['tax_invoice']]);
        verify(itemStatus($reviewed, 'tax_invoice') === 'verified', 'Recorded human verification did not resolve the OCR issue.');
        verify((int)DB::value("SELECT reviewed_by FROM load_evidence WHERE load_id = ? AND kind = 'tax_invoice'", [$id]) === Auth::id(), 'Reviewer was not persisted.');
        refuses(fn() => LoadEvidence::change($id, ['action' => 'waive', 'kind' => 'gps_photo', 'reason' => 'Blurred']), 409, 'missing');
        noPosting($id);
    });

    scenario('Only the owner can waive missing non-statutory evidence and reminders stop', function () use ($make, $add, $quality) {
        [$id, $docs] = $make();
        $add($id, array_diff_key($docs, ['gps_photo' => true, 'tax_invoice' => true]));
        Loads::crossCheck($id);
        $waiver = ['action' => 'waive', 'kind' => 'gps_photo', 'reason' => 'Unloading camera unavailable'];
        Auth::actAs('mill');
        refuses(fn() => LoadEvidence::change($id, $waiver), 403, 'owner');
        Auth::actAs('owner');
        refuses(fn() => LoadEvidence::change($id, array_replace($waiver, ['kind' => 'tax_invoice'])), 409, 'waivable');
        $load = LoadEvidence::change($id, $waiver);
        verify(itemStatus($load, 'gps_photo') === 'waived' && $load['evidence']['counts']['waived'] === 1, 'The waiver was not recorded.');
        verify(!str_contains(implode(' ', $load['posting_blocks']), 'GPS'), 'A waived item still blocks posting.');
        verify(DB::value("SELECT waiver_reason FROM load_evidence WHERE load_id = ? AND kind = 'gps_photo'", [$id]) === $waiver['reason'], 'Waiver reason missing.');
        document($id, 'tax_invoice', $docs['tax_invoice']);
        verify($quality($id)['can_post'], 'A waiver unexpectedly prevented acceptance.');
        document($id, 'gps_photo', array_replace($docs['gps_photo'], ['lat' => 12]));
        $recheck = Loads::crossCheck($id);
        verify(itemStatus($recheck, 'gps_photo') === 'mismatch' && $recheck['evidence']['counts']['waived'] === 0, 'The waiver concealed contrary evidence.');
        noPosting($id);
    });

    scenario('Rate, freight, declaration and weight differences preserve supplier-negotiation claims', function () use ($make, $add, $quality) {
        [$id, $docs] = $make(true);
        $wrong = $docs;
        $wrong['tax_invoice'] = array_replace($docs['tax_invoice'], ['rate_per_kg' => 91, 'amount' => 1820000]);
        $wrong['theni_weighbridge']['net'] = 19750;
        $wrong['mill_voucher']['amount'] = 5400;
        $wrong['declaration_194c']['signed_on'] = '2025-05-01';
        $add($id, $wrong);
        $load = $quality($id);
        verify(itemStatus($load, 'tax_invoice') === 'mismatch' && itemStatus($load, 'mill_voucher') === 'mismatch', 'Financial differences were missed.');
        verify(itemStatus($load, 'declaration_194c') === 'review', 'A wrongly dated declaration qualified.');
        $claims = array_column($load['exceptions'], null, 'kind');
        verify(isset($claims['rate_difference'], $claims['weight_shortage'], $claims['other']), 'Expected financial claims were not raised.');
        Claims::defer((int)$claims['weight_shortage']['id'], '2026-11-20', 'Waiting for supplier response');
        foreach (['tax_invoice','theni_weighbridge','mill_voucher','declaration_194c'] as $kind) document($id, $kind, $docs[$kind]);
        $rechecked = Loads::crossCheck($id);
        $claims = array_column($rechecked['exceptions'], null, 'kind');
        verify($claims['weight_shortage']['status'] === 'deferred' && $claims['rate_difference']['status'] === 'open', 'Financial claims cleared without a decision.');
        refuses(fn() => Loads::approve($id, 'Supplier review ongoing'), 409, 'decide these exceptions');
        verify((float)$rechecked['bill_rate_per_kg'] === 90.0 && (float)$rechecked['bill_amount'] === 1800000.0, 'Replacement invoice did not update derived figures.');
        noPosting($id);
    });

    scenario('Document mismatch still requires owner approval and quality disputes stay open', function () use ($make, $add) {
        [$id, $docs] = $make();
        $docs['proforma']['item'] = 'Moong';
        $docs['origin_weighbridge']['vehicle_no'] = 'ZZ99XD1234';
        $add($id, $docs);
        $claim = Claims::raiseQuality($id, ['reason' => 'damaged', 'basis' => 'amount', 'amount' => 300, 'note' => 'Synthetic damaged bags']);
        $result = Loads::crossCheck($id);
        verify(itemStatus($result, 'proforma') === 'mismatch' && itemStatus($result, 'origin_weighbridge') === 'mismatch', 'Commodity or plate difference missed.');
        verify(!$result['can_approve'], 'Owner approval hid an unresolved quality claim.');
        refuses(fn() => Loads::approve($id, 'Review'), 409, 'Quality');
        Loads::decide((int)$claim['id'], 'no', null, 'Supplier discussion completed');
        refuses(fn() => Loads::post($id), 409, 'owner');
        Auth::actAs('mill');
        refuses(fn() => Loads::approve($id, 'Review'), 403, 'owner');
        Auth::actAs('owner');
        verify(Loads::approve($id, 'Confirmed corrections with the supplier')['status'] === 'posted', 'Owner approval did not pass after the decision.');
    });

    scenario('Posting rechecks evidence after an accepted arrival changes', function () use ($make, $add, $quality) {
        [$id, $docs] = $make();
        $add($id, $docs);
        verify($quality($id)['can_post'], 'Complete evidence was not accepted.');
        document($id, 'tax_invoice', $docs['tax_invoice'] + ['_field_confidence' => ['rate_per_kg' => 0.2]]);
        refuses(fn() => Loads::post($id), 409, 'Original final tax invoice');
        noPosting($id);
    });
} finally {
    $pdo->rollBack();
}
exit($failures > 0 ? 1 : 0);
