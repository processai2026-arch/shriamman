<?php
declare(strict_types=1);

// Audit Wave 2B regression suite covering H25, M8 (Claims), M9, M10, M11, L4.
// Uses synthetic data only and rolls back the outer transaction cleanly.

require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Documents;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Router;
use App\Domain\Books;
use App\Domain\Claims;
use App\Domain\LoadEvidence;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\Reports;
use App\Domain\Sales;
use App\Domain\Stock;

function assertTrue(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function assertStatus(int $expectedStatus, callable $fn, string $contains = ''): void
{
    DB::exec('SAVEPOINT w2_expected_err');
    try {
        $fn();
        DB::exec('RELEASE SAVEPOINT w2_expected_err');
    } catch (HttpError $e) {
        DB::exec('ROLLBACK TO SAVEPOINT w2_expected_err');
        DB::exec('RELEASE SAVEPOINT w2_expected_err');
        assertTrue($e->status === $expectedStatus, "Expected HTTP $expectedStatus, got {$e->status}: {$e->getMessage()}");
        if ($contains !== '') {
            assertTrue(stripos($e->getMessage(), $contains) !== false, "Expected '$contains' in '{$e->getMessage()}'");
        }
        return;
    } catch (Throwable $e) {
        DB::exec('ROLLBACK TO SAVEPOINT w2_expected_err');
        DB::exec('RELEASE SAVEPOINT w2_expected_err');
        throw $e;
    }
    throw new RuntimeException("Expected HTTP $expectedStatus" . ($contains !== '' ? " ('$contains')" : '') . ', but succeeded');
}

function removeTree(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $path = $dir . '/' . $entry;
        is_dir($path) ? removeTree($path) : @unlink($path);
    }
    @rmdir($dir);
}

$failures = 0;
function scenario(string $label, callable $run): void
{
    global $failures;
    DB::exec('SAVEPOINT w2_scenario');
    try {
        $run();
        DB::exec('SET CONSTRAINTS voucher_balanced IMMEDIATE');
        echo "PASS $label\n";
    } catch (Throwable $e) {
        ++$failures;
        echo "FAIL $label: {$e->getMessage()}\n";
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT w2_scenario');
        DB::exec('RELEASE SAVEPOINT w2_scenario');
        Auth::actAs('owner');
    }
}

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();

$storageRoot = sys_get_temp_dir() . '/amman-w2b-storage-' . bin2hex(random_bytes(6));
mkdir($storageRoot, 0750, true);
$prevStorage = getenv('STORAGE_DIR');
putenv("STORAGE_DIR=$storageRoot");

try {
    Router::app();
    $tag = bin2hex(random_bytes(4));

    $rawItem = DB::insert('stock_items', [
        'name' => "W2B Raw Urad $tag", 'kind' => 'raw', 'commodity' => "urad$tag",
        'grade' => 'FAQ', 'pack_kg' => 50, 'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"),
    ]);
    $dalItem = DB::insert('stock_items', [
        'name' => "50 kg W2B Dal $tag", 'kind' => 'finished', 'commodity' => "urad$tag",
        'grade' => 'FAQ', 'pack_kg' => 50, 'gst_rate' => 0, 'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"),
    ]);
    $splitItem = DB::insert('stock_items', [
        'name' => "50 kg W2B Split $tag", 'kind' => 'byproduct', 'commodity' => "urad$tag",
        'grade' => 'FAQ', 'pack_kg' => 50, 'gst_rate' => 0, 'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"),
    ]);
    $supplier = DB::insert('ledgers', [
        'name' => "Theni - W2B Supplier $tag", 'place' => 'Theni', 'party_name' => "W2B Supplier $tag",
        'group_id' => DB::value("SELECT id FROM ledger_groups WHERE name = 'Sundry Creditors'"),
        'gstin' => '33AAAAA1111A1Z5', 'pan' => 'AAAAA1111A', 'phone' => '9876543210',
        'email' => "supplier-$tag@example.invalid", 'address' => '12 Mill Road, Theni',
        'opening_balance' => -15000, 'is_broker' => false,
    ]);
    $customer = Books::ledgerId("W2B Customer $tag", 'Sundry Debtors');
    $storeLogin = "w2b-store-$tag";
    $salesLogin = "w2b-sales-$tag";
    DB::insert('users', [
        'name' => "W2B Store $tag", 'login' => $storeLogin, 'role' => 'store',
        'password_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);
    DB::insert('users', [
        'name' => "W2B Sales $tag", 'login' => $salesLogin, 'role' => 'sales',
        'password_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
    ]);

    $writeStorageFile = static function (string $rel, string $bytes): string {
        $abs = storage_path($rel);
        $dir = dirname($abs);
        if (!is_dir($dir)) mkdir($dir, 0750, true);
        file_put_contents($abs, $bytes);
        return $abs;
    };

    $plateCounter = 200;
    $nextPlate = static function () use (&$plateCounter): string {
        $plateCounter++;
        return sprintf('ZZ98WB%04d', $plateCounter);
    };

    scenario('H25: Commercial originals, shared multipage PDFs, and ledger projections isolate mill/store from money data', function () use ($tag, $supplier, $rawItem, $writeStorageFile, $nextPlate, $storeLogin, $salesLogin) {
        $po = (int)Purchase::create([
            'party_ledger_id' => $supplier, 'item_id' => $rawItem, 'qty_kg' => 20000,
            'rate_input' => 92, 'order_date' => '2026-11-10', 'delivery_place' => 'theni',
            'payment_terms' => 'credit', 'cd_percent' => 0,
        ])['id'];
        $plate = $nextPlate();
        $loadId = (int)Loads::create($po, ['vehicle_no' => $plate])['id'];

        $insertDoc = static function (string $docType, array $extra = []) use ($po, $loadId, $writeStorageFile, $tag): int {
            $sha = $extra['sha256'] ?? bin2hex(random_bytes(32));
            $rel = $extra['file_path'] ?? "docs/2026/11/$sha.pdf";
            if (!is_file(storage_path($rel))) {
                $writeStorageFile($rel, "%PDF-1.4\n% $docType $tag\n%%EOF\n");
            }
            return DB::insert('documents', [
                'po_id' => $po,
                'load_id' => array_key_exists('load_id', $extra) ? $extra['load_id'] : $loadId,
                'doc_type' => $docType,
                'file_path' => $rel,
                'original_name' => $extra['original_name'] ?? "$docType-$tag.pdf",
                'mime' => $extra['mime'] ?? 'application/pdf',
                'sha256' => $sha,
                'status' => $extra['status'] ?? 'read',
                'fields' => $extra['fields'] ?? ['vehicle_no' => 'ZZ98WB0201', 'rate_per_kg' => 92, 'amount' => 184000],
                'parent_id' => $extra['parent_id'] ?? null,
                'page_no' => $extra['page_no'] ?? null,
                'upload_category' => $extra['upload_category'] ?? null,
                'uploaded_by' => Auth::id(),
            ]);
        };

        $commercialTypes = [
            'tax_invoice', 'bill_of_supply', 'proforma', 'lorry_receipt',
            'supplier_payment_voucher', 'bank_page', 'bank_statement',
            'purchase_register', 'settlement_sheet',
        ];
        $commercialIds = [];
        foreach ($commercialTypes as $ct) {
            $commercialIds[$ct] = $insertDoc($ct, ['load_id' => in_array($ct, ['bank_statement', 'purchase_register'], true) ? null : $loadId]);
        }

        // Shared multipage parent PDF containing page 1 = tax_invoice and page 2 = theni_weighbridge
        $sharedSha = bin2hex(random_bytes(32));
        $sharedRel = "docs/2026/11/shared-$sharedSha.pdf";
        $sharedParent = $insertDoc('other', ['sha256' => $sharedSha, 'file_path' => $sharedRel, 'fields' => null, 'load_id' => null]);
        $sharedCommercialChild = $insertDoc('tax_invoice', [
            'sha256' => $sharedSha, 'file_path' => $sharedRel, 'parent_id' => $sharedParent, 'page_no' => 1,
        ]);
        $sharedOperationalChild = $insertDoc('theni_weighbridge', [
            'sha256' => $sharedSha, 'file_path' => $sharedRel, 'parent_id' => $sharedParent, 'page_no' => 2,
            'fields' => ['vehicle_no' => $plate, 'net' => 10000],
        ]);

        // Operational-only documents and operational-only multipage PDF
        $operationalTypes = [
            'theni_weighbridge', 'origin_weighbridge', 'gps_photo',
            'rc', 'declaration_194c', 'mill_voucher', 'material_report',
        ];
        $operationalIds = [];
        foreach ($operationalTypes as $ot) {
            $operationalIds[$ot] = $insertDoc($ot, ['fields' => ['vehicle_no' => $plate, 'net' => 10000]]);
        }
        $opSha = bin2hex(random_bytes(32));
        $opRel = "docs/2026/11/op-$opSha.pdf";
        $opParent = $insertDoc('other', ['sha256' => $opSha, 'file_path' => $opRel, 'fields' => null, 'load_id' => null]);
        $insertDoc('origin_weighbridge', [
            'sha256' => $opSha, 'file_path' => $opRel, 'parent_id' => $opParent, 'page_no' => 1, 'fields' => ['vehicle_no' => $plate, 'net' => 10000],
        ]);

        foreach (['mill' => 'mill', 'store' => $storeLogin] as $role => $login) {
            Auth::actAs($login);
            foreach ($commercialIds as $ct => $docId) {
                assertStatus(403, fn() => Documents::path($docId), 'accounts');
                assertStatus(403, fn() => Router::call('GET', "/documents/$docId/file"), 'accounts');
                assertStatus(403, fn() => Router::call('GET', "/documents/$docId"), 'accounts');
            }
            // Shared multipage parent PDF + sibling operational child sharing the commercial PDF must both return 403!
            assertStatus(403, fn() => Router::call('GET', "/documents/$sharedParent/file"), 'accounts');
            assertStatus(403, fn() => Router::call('GET', "/documents/$sharedParent"), 'accounts');
            assertStatus(403, fn() => Router::call('GET', "/documents/$sharedCommercialChild/file"), 'accounts');
            assertStatus(403, fn() => Router::call('GET', "/documents/$sharedOperationalChild/file"), 'accounts');

            // Document listing hides all commercial originals and shared commercial parent, and rejects purchase_register kind
            assertStatus(403, fn() => Router::call('GET', '/documents', ['kind' => 'purchase_register']), 'accounts');
            $listedIds = array_map('intval', array_column(Router::call('GET', '/documents')['data'], 'id'));
            foreach ($commercialIds as $ct => $docId) {
                assertTrue(!in_array($docId, $listedIds, true), "$role saw commercial $ct in GET /documents");
            }
            assertTrue(!in_array($sharedParent, $listedIds, true), "$role saw shared commercial multipage parent in GET /documents");
            assertTrue(in_array($opParent, $listedIds, true), "$role did not see operational-only multipage parent in GET /documents");

            // Non-commercial operational originals remain accessible
            foreach ($operationalIds as $ot => $docId) {
                [$abs] = Documents::path($docId);
                assertTrue(is_file($abs), "$role could not resolve operational $ot file");
                $meta = Router::call('GET', "/documents/$docId")['data'];
                assertTrue((int)$meta['id'] === $docId, "$role could not open operational $ot metadata");
            }
            [$opAbs] = Documents::path($opParent);
            assertTrue(is_file($opAbs) && (int)Router::call('GET', "/documents/$opParent")['data']['id'] === $opParent,
                "$role could not open operational-only multipage bundle");

            // Master ledger projection omits supplier private/commercial fields at SQL level
            $ledgers = Router::call('GET', '/masters/ledgers', ['group' => 'Sundry Creditors'])['data'];
            $supRow = array_column($ledgers, null, 'id')[$supplier] ?? null;
            assertTrue($supRow !== null && $supRow['name'] === "Theni - W2B Supplier $tag", "Supplier missing in $role ledger projection");
            foreach (['gstin', 'pan', 'phone', 'email', 'address', 'balance', 'opening_balance', 'credit_days'] as $restricted) {
                assertTrue(!array_key_exists($restricted, $supRow), "$role ledger projection leaked '$restricted'");
            }
        }

        // Sales still refused on /masters/ledgers; accountant sees full ledger projection & commercial docs
        Auth::actAs($salesLogin);
        assertStatus(403, fn() => Router::call('GET', '/masters/ledgers'));

        Auth::actAs('accountant');
        $accLedgers = array_column(Router::call('GET', '/masters/ledgers', ['group' => 'Sundry Creditors'])['data'], null, 'id');
        assertTrue($accLedgers[$supplier]['gstin'] === '33AAAAA1111A1Z5' && (float)$accLedgers[$supplier]['balance'] === -15000.0,
            'Accountant lost ledger commercial fields');
        [$invPath] = Documents::path($commercialIds['tax_invoice']);
        assertTrue(is_file($invPath) && (int)Router::call('GET', "/documents/$sharedParent")['data']['id'] === $sharedParent,
            'Accountant could not open commercial original or multipage parent');
    });

    scenario('M8 (Claims.php): Quality disputes default to draft/download and require explicit owner send + recipient check', function () use ($supplier, $rawItem, $nextPlate) {
        $po = (int)Purchase::create([
            'party_ledger_id' => $supplier, 'item_id' => $rawItem, 'qty_kg' => 10000,
            'rate_input' => 90, 'order_date' => '2026-11-10', 'delivery_place' => 'theni',
        ])['id'];
        $loadId = (int)Loads::create($po, ['vehicle_no' => $nextPlate()])['id'];
        $outboxBefore = (int)DB::value('SELECT count(*) FROM email_outbox');

        // Default creation -> draft/download only (no outbox row!)
        $review = Claims::reviewArrival($loadId, [
            'outcome' => 'claim', 'reason' => 'moisture', 'note' => 'Moisture high in bag check', 'amount' => 1500,
        ]);
        assertTrue($review['claim_id'] > 0 && $review['draft_id'] > 0 && $review['outbox_id'] === null && $review['delivery_mode'] === 'draft',
            'Claim review did not default to draft mode');
        assertTrue((int)DB::value('SELECT count(*) FROM email_outbox') === $outboxBefore, 'Implicit supplier email was queued without explicit request');

        // Even if email_report = download_only is sent alongside send_supplier_email, never queue mail
        $loadId2 = (int)Loads::create($po, ['vehicle_no' => $nextPlate()])['id'];
        $reviewDownload = Claims::reviewArrival($loadId2, [
            'outcome' => 'claim', 'reason' => 'damaged', 'note' => 'Torn bags', 'amount' => 800,
            'email_report' => 'download_only', 'send_supplier_email' => true,
        ]);
        assertTrue($reviewDownload['outbox_id'] === null && $reviewDownload['delivery_mode'] === 'draft',
            'download_only flag did not override send_supplier_email');
        assertTrue((int)DB::value('SELECT count(*) FROM email_outbox') === $outboxBefore, 'download_only queued email');

        // Non-owner cannot send supplier email
        Auth::actAs('accountant');
        assertStatus(403, fn() => Claims::sendLetter((int)$review['claim_id'], (int)$review['draft_id']));
        Auth::actAs('owner');

        // Recipient mismatch fails with 409; matching recipient queues cleanly with status='queued' inside tx
        $claimId = (int)$review['claim_id'];
        $draftId = (int)$review['draft_id'];
        assertStatus(409, fn() => Claims::sendLetter($claimId, $draftId, 'other@example.invalid'), 'email changed');
        $supEmail = (string)DB::value('SELECT email FROM ledgers WHERE id = ?', [$supplier]);
        $queued = Router::call('POST', "/exceptions/$claimId/letter/send", [], [
            'draft_id' => $draftId, 'expected_supplier_email' => $supEmail,
        ])['data'];
        assertTrue((int)$queued['id'] > 0 && DB::value('SELECT status FROM email_outbox WHERE id = ?', [$queued['id']]) === 'queued',
            'Explicit owner send did not queue outbox record cleanly');
        assertStatus(409, fn() => Claims::sendLetter($claimId, $draftId, $supEmail), 'already in the email outbox');
    });

    scenario('M9: Direct sales invoice locks stock in ascending item_id order and aggregates duplicate item lines', function () use ($dalItem, $splitItem, $customer) {
        $fg = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
        Books::post(['type' => 'Stock Journal', 'date' => '2096-02-01'], [], [
            [$dalItem, $fg, 'finished', 1, 2, 100, 100, 10000],   // 100 kg @ ₹100
            [$splitItem, $fg, 'finished', 1, 1, 50, 60, 3000],     // 50 kg @ ₹60
        ]);

        // Duplicate item_id lines whose sum exceeds stock (60 + 60 = 120 > 100) MUST fail 422 cleanly without touching balances
        assertStatus(422, fn() => Sales::create([
            'party_ledger_id' => $customer,
            'date' => '2096-02-02',
            'lines' => [
                ['item_id' => $dalItem, 'kg' => 60, 'rate_per_kg' => 130],
                ['item_id' => $dalItem, 'kg' => 60, 'rate_per_kg' => 135],
            ],
        ]), 'Only 100 kg');
        assertTrue((float)Stock::available($dalItem, $fg)['kg'] === 100.0, 'Rejected duplicate-line invoice modified stock');

        // Valid invoice with duplicate item lines + another item in reverse ID order (splitItem > dalItem)
        $inv = Sales::create([
            'party_ledger_id' => $customer,
            'date' => '2096-02-02',
            'lines' => [
                ['item_id' => $splitItem, 'kg' => 25, 'rate_per_kg' => 80],
                ['item_id' => $dalItem, 'kg' => 40, 'rate_per_kg' => 130],
                ['item_id' => $dalItem, 'kg' => 30, 'rate_per_kg' => 132],
            ],
        ]);
        assertTrue((int)$inv['voucher_id'] > 0 && (float)Stock::available($dalItem, $fg)['kg'] === 30.0
            && (float)Stock::available($splitItem, $fg)['kg'] === 25.0, 'Aggregated multi-line direct invoice stock mismatch');
        $cogs = (float)DB::value('SELECT SUM(value) FROM stock_moves WHERE voucher_id = ? AND direction = -1', [$inv['voucher_id']]);
        // 25 * 60 + (40 + 30) * 100 = 1500 + 7000 = 8500
        assertTrue(abs($cogs - 8500.0) < 0.01, "Expected COGS 8500.00, got $cogs");
    });

    scenario('M10: Milling vouchers reject generic cancel and atomic cancelMillingBatch reverses stock, expenses, lots, and yield exceptions', function () use ($tag, $supplier, $customer) {
        $rawG = (int)DB::value("SELECT id FROM godowns WHERE name = 'Raw store'");
        $fg = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
        $mRaw = DB::insert('stock_items', [
            'name' => "M10 Raw $tag", 'kind' => 'raw', 'commodity' => "m10$tag", 'pack_kg' => 50,
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"),
        ]);
        $mDal = DB::insert('stock_items', [
            'name' => "M10 Dal $tag", 'kind' => 'finished', 'commodity' => "m10$tag", 'pack_kg' => 50,
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"),
        ]);
        $mSplit = DB::insert('stock_items', [
            'name' => "M10 Split $tag", 'kind' => 'byproduct', 'commodity' => "m10$tag", 'pack_kg' => 50,
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"),
        ]);
        DB::exec("UPDATE yield_standards SET item_id = ? WHERE output_kind = 'dal'", [$mDal]);
        DB::exec("UPDATE yield_standards SET item_id = ? WHERE output_kind = 'split'", [$mSplit]);

        $po = (int)Purchase::create([
            'party_ledger_id' => $supplier, 'item_id' => $mRaw, 'qty_kg' => 1000, 'rate_input' => 90,
            'order_date' => '2096-03-01', 'delivery_place' => 'theni',
        ])['id'];
        $loadId = (int)Loads::create($po, ['vehicle_no' => 'ZZ98MM0001', 'theni_net_kg' => 100, 'bags' => 2])['id'];
        $purLedger = Books::ledgerId("Purchase - m10$tag", 'Purchase Accounts');
        Books::post(
            ['type' => 'GST PURCHASE', 'date' => '2096-03-01', 'party_ledger_id' => $supplier, 'po_id' => $po, 'load_id' => $loadId],
            [[$purLedger, 9000], [$supplier, -9000, 'new', "M10-$tag"]],
            [[$mRaw, $rawG, 'raw', 1, 2, 100, 90, 9000, $loadId]]
        );

        $batch = Stock::startMilling(['lots' => [['load_id' => $loadId, 'kg' => 100]]]);
        $batchId = (int)$batch['id'];
        $issueVid = (int)$batch['issue_voucher_id'];

        // Generic cancel blocked on running issue voucher
        assertStatus(409, fn() => Books::cancel($issueVid, 'Direct cancel'), 'cancel the milling batch instead');
        assertStatus(409, fn() => Books::cancelStandalone($issueVid, 'Direct cancel'), 'cancel the milling batch instead');

        $direct = Books::ledgerId("M10 Power $tag", 'Direct Expenses');
        $cash = Books::ledgerId("M10 Cash $tag", 'Cash-in-Hand');
        Books::post(['type' => 'Payment', 'date' => date('Y-m-d')], [[$direct, 400], [$cash, -400]]);

        // Low dal yield (40% vs ~73% standard) triggers a yield exception
        $finished = Stock::finishMilling($batchId, ['dal' => 40, 'split' => 50, 'loss' => 10]);
        $outputVid = (int)$finished['batch']['output_voucher_id'];
        $yieldExId = (int)DB::value("SELECT id FROM exceptions WHERE kind = 'yield' AND detail->>'batch_id' = ?", [(string)$batchId]);
        assertTrue($yieldExId > 0, 'Expected yield exception for low outturn batch');
        assertTrue((int)DB::value('SELECT count(*) FROM milling_expense_allocations WHERE batch_id = ?', [$batchId]) > 0, 'Expected expense allocation');
        assertTrue((int)DB::value('SELECT count(*) FROM milling_batch_lots WHERE batch_id = ?', [$batchId]) === 1, 'Expected lot allocation');

        // Generic cancel blocked on output voucher too
        assertStatus(409, fn() => Books::cancel($outputVid, 'Direct cancel'), 'cancel the milling batch instead');
        assertStatus(409, fn() => Books::cancelStandalone($outputVid, 'Direct cancel'), 'cancel the milling batch instead');

        // Mill role blocked from cancelling batch via route
        Auth::actAs('mill');
        assertStatus(403, fn() => Router::call('POST', "/stock/milling/$batchId/cancel", [], ['reason' => 'No permission']));
        Auth::actAs('owner');

        // If output dal is sold, cancelling batch refuses 409 cleanly
        $sale = Sales::create(['party_ledger_id' => $customer, 'date' => date('Y-m-d'), 'lines' => [['item_id' => $mDal, 'kg' => 20, 'rate_per_kg' => 150]]]);
        assertStatus(409, fn() => Stock::cancelMillingBatch($batchId, 'Should block while output sold'), 'sold, dispatched, or moved');
        Books::cancelStandalone((int)$sale['voucher_id'], 'Undo sale before batch cancel');

        // Atomic batch cancellation via route reverses everything together
        $cancelled = Router::call('POST', "/stock/milling/$batchId/cancel", [], ['reason' => 'Wrong batch weight'])['data'];
        assertTrue($cancelled['status'] === 'cancelled', 'Batch status did not become cancelled');
        assertTrue(DB::value('SELECT status FROM vouchers WHERE id = ?', [$issueVid]) === 'cancelled', 'Issue voucher remained active');
        assertTrue(DB::value('SELECT status FROM vouchers WHERE id = ?', [$outputVid]) === 'cancelled', 'Output voucher remained active');
        assertTrue((int)DB::value('SELECT count(*) FROM milling_expense_allocations WHERE batch_id = ?', [$batchId]) === 0, 'Expense allocations remained');
        assertTrue((int)DB::value('SELECT count(*) FROM milling_batch_lots WHERE batch_id = ?', [$batchId]) === 0, 'Lot allocations remained');
        assertTrue((int)DB::value('SELECT count(*) FROM milling_outputs WHERE batch_id = ?', [$batchId]) === 0, 'Milling outputs remained');
        assertTrue(DB::value('SELECT status FROM exceptions WHERE id = ?', [$yieldExId]) === 'cleared', 'Yield exception was not cleared');
        assertTrue(abs((float)DB::value('SELECT kg_left FROM raw_lots WHERE load_id = ?', [$loadId]) - 100.0) < 0.001, 'Raw lot balance not restored');
        assertTrue(abs((float)Stock::available($mRaw, $rawG, 'raw')['kg'] - 100.0) < 0.001, 'Raw godown balance not restored');
        assertTrue((float)Stock::available($mDal, $fg, 'finished')['kg'] === 0.0, 'Finished dal stock remained after cancel');
        assertStatus(409, fn() => Stock::cancelMillingBatch($batchId, 'Double cancel'), 'already cancelled');

        // Also test cancelling a running batch
        $b2 = Stock::startMilling(['lots' => [['load_id' => $loadId, 'kg' => 60]]]);
        $c2 = Stock::cancelMillingBatch((int)$b2['id'], 'Cancel running batch');
        assertTrue($c2['status'] === 'cancelled' && abs((float)DB::value('SELECT kg_left FROM raw_lots WHERE load_id = ?', [$loadId]) - 100.0) < 0.001,
            'Running batch cancellation did not restore raw lot');
    });

    scenario('M11: Daily profit includes direct spot freight, cash discount income, claim recoveries, and scope_note', function () use ($tag, $dalItem, $supplier, $customer) {
        $day = '2096-05-10';
        $fg = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
        Books::post(['type' => 'Stock Journal', 'date' => '2096-05-01'], [], [
            [$dalItem, $fg, 'finished', 1, 2, 100, 60, 6000],
        ]);
        // 1. Sale: 100 kg @ 100 = 10,000 revenue, 6,000 COGS -> 4,000 gross margin
        Sales::create(['party_ledger_id' => $customer, 'date' => $day, 'lines' => [['item_id' => $dalItem, 'kg' => 100, 'rate_per_kg' => 100]]]);

        // 2. Spot inbound freight (Direct Expenses + active freight_bookings paid_by=mill_cost): 500
        $freightLedger = Books::ledgerId('Lorry Freight Inward', 'Direct Expenses');
        $freightPayable = Books::ledgerId('Lorry Freight Payable', 'Current Liabilities');
        $po = (int)Purchase::create([
            'party_ledger_id' => $supplier, 'item_id' => DB::value("SELECT id FROM stock_items WHERE kind = 'raw' LIMIT 1"),
            'qty_kg' => 1000, 'rate_input' => 80, 'order_date' => '2096-05-01', 'delivery_place' => 'spot',
        ])['id'];
        $fVid = Books::post(['type' => 'Journal', 'date' => $day, 'po_id' => $po], [[$freightLedger, 500], [$freightPayable, -500]]);
        Books::bookFreight($fVid, 'ZZ98FR1111', 'LR-M11-1', 500, 'mill_cost', $po, null);

        // 3. Indirect expense: 300
        $indirect = Books::ledgerId("M11 Office Expense $tag", 'Indirect Expenses');
        $cash = Books::ledgerId("M11 Cash $tag", 'Cash-in-Hand');
        Books::post(['type' => 'Payment', 'date' => $day], [[$indirect, 300], [$cash, -300]]);

        // 4. Cash cutting income: 200
        $cdLedger = Books::ledgerId('Cash Cutting Received', 'Indirect Incomes');
        Books::post(['type' => 'Journal', 'date' => $day, 'party_ledger_id' => $supplier], [[$supplier, 200], [$cdLedger, -200]]);

        // 5. Claim recovery Debit Note: 400
        $purLedger = Books::ledgerId("Purchase - urad$tag", 'Purchase Accounts');
        Books::post(['type' => 'Debit Note', 'date' => $day, 'party_ledger_id' => $supplier], [[$supplier, 400], [$purLedger, -400]]);

        $rows = Router::call('GET', '/reports/daily-profit', ['from' => $day, 'to' => $day])['data'];
        assertTrue(count($rows) === 1, 'Expected one daily profit row');
        $r = $rows[0];
        assertTrue((float)$r['sales'] === 10000.0 && (float)$r['sales_revenue'] === 10000.0, 'Sales revenue mismatch');
        assertTrue((float)$r['cogs'] === 6000.0 && (float)$r['gross_margin'] === 4000.0, 'COGS or gross margin mismatch');
        assertTrue((float)$r['direct_freight'] === 500.0, 'Direct spot freight omitted');
        assertTrue((float)$r['indirect_expenses'] === 300.0, 'Indirect expenses mismatch');
        assertTrue((float)$r['cash_discount_income'] === 200.0, 'Cash discount income omitted');
        assertTrue((float)$r['claim_recoveries'] === 400.0, 'Claim recoveries omitted');
        // 10000 - 6000 - 500 - 300 + 200 + 400 = 3800
        assertTrue((float)$r['operating_margin'] === 3800.0 && (float)$r['net'] === 3800.0, 'Operating margin reconciliation mismatch: ' . json_encode($r));
        assertTrue(is_string($r['scope_note']) && str_contains($r['scope_note'], 'direct_freight') && str_contains($r['scope_note'], 'cash_discount_income'),
            'scope_note missing disclosure');
    });

    scenario('L4: Tamil claim descriptions are preserved in generated PDFs (Chromium and pure-PHP TTF Type0)', function () use ($supplier, $rawItem, $nextPlate, $storageRoot) {
        $tamilDesc = 'ஈரப்பதம் அதிகம் மற்றும் பூச்சி பாதிப்பு';
        $po = (int)Purchase::create([
            'party_ledger_id' => $supplier, 'item_id' => $rawItem, 'qty_kg' => 5000,
            'rate_input' => 90, 'order_date' => '2026-11-10', 'delivery_place' => 'theni',
        ])['id'];
        $loadId = (int)Loads::create($po, ['vehicle_no' => $nextPlate()])['id'];
        $claim = Claims::raiseQuality($loadId, [
            'reason' => 'moisture', 'note' => $tamilDesc, 'basis' => 'amount', 'amount' => 1500,
        ]);
        $claimId = (int)$claim['id'];
        $draft = Claims::draftLetter($claimId);
        assertTrue(str_contains($draft['text'], $tamilDesc), 'Draft letter dropped Tamil text');

        // 1. Claim letter PDF via primary renderer
        $letterPdf = Claims::letterPdf($claimId);
        assertTrue(str_starts_with($letterPdf, '%PDF-'), 'Claim letter output is not a PDF');
        $pdfPath1 = $storageRoot . '/tamil-claim.pdf';
        file_put_contents($pdfPath1, $letterPdf);
        $extracted1 = shell_exec('pdftotext ' . escapeshellarg($pdfPath1) . ' -');
        assertTrue(is_string($extracted1) && str_contains($extracted1, $tamilDesc),
            'Extracted claim PDF text lost Tamil characters: ' . var_export($extracted1, true));

        // 2. Debit Note PDF with Tamil claim description & Tamil narration
        $purLedger = Books::ledgerId('Purchase - Tamil Test', 'Purchase Accounts');
        $vid = Books::post([
            'type' => 'Debit Note', 'date' => '2026-11-11', 'party_ledger_id' => $supplier,
            'po_id' => $po, 'load_id' => $loadId, 'supplier_inv_no' => 'INV-TA-1',
            'narration' => "Quality claim - $tamilDesc",
        ], [[$supplier, 1500], [$purLedger, -1500]]);
        DB::update('exceptions', $claimId, ['voucher_id' => $vid]);
        $token = bin2hex(random_bytes(32));
        Claims::event($claimId, 'letter_sent', null, null, [
            'draft_id' => (int)$draft['id'], 'voucher_id' => $vid, 'pdf_hash' => hash('sha256', $token),
        ]);
        $dnPdf = Claims::debitNotePdf($vid, $token);
        assertTrue(str_starts_with($dnPdf, '%PDF-'), 'Debit Note output is not a PDF');
        $pdfPath2 = $storageRoot . '/tamil-dn.pdf';
        file_put_contents($pdfPath2, $dnPdf);
        $extracted2 = shell_exec('pdftotext ' . escapeshellarg($pdfPath2) . ' -');
        assertTrue(is_string($extracted2) && str_contains($extracted2, $tamilDesc),
            'Extracted Debit Note PDF text lost Tamil characters: ' . var_export($extracted2, true));

        // 3. Direct verification of pure-PHP TrueType Unicode Type0/CIDFont fallback builder
        $pureMethod = new ReflectionMethod(Claims::class, 'trueTypeUnicodePdf');
        $purePdf = $pureMethod->invoke(null, ['Claim Description', $tamilDesc, 'Amount: ₹1,500']);
        assertTrue(str_starts_with($purePdf, '%PDF-'), 'Pure-PHP TTF Unicode PDF did not start with %PDF-');
        $pdfPath3 = $storageRoot . '/tamil-pure.pdf';
        file_put_contents($pdfPath3, $purePdf);
        $extracted3 = shell_exec('pdftotext ' . escapeshellarg($pdfPath3) . ' -');
        assertTrue(is_string($extracted3) && str_contains($extracted3, $tamilDesc) && str_contains($extracted3, '₹1,500'),
            'Pure-PHP TTF Unicode fallback lost Tamil/INR characters: ' . var_export($extracted3, true));
    });
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    putenv($prevStorage === false ? 'STORAGE_DIR' : "STORAGE_DIR=$prevStorage");
    removeTree($storageRoot);
}

exit($failures ? 1 : 0);
