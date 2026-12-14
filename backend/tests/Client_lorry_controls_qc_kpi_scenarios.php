<?php
declare(strict_types=1);

// End-to-end scenarios for Track C client requirements (#9, #11, #12, #13, #14, #15):
// QC role zero-price isolation & QC reports, Problem Creating Box & Watchlist,
// Lorry Ultra Scanner, Tare/Gross +-50 kg variance & explanation, 4 GPS photos/video controls,
// persistent reminders, Rs 200 batta cuts & Staff KPI leaderboard, and Agent tools/datasets.
// Runs in a transaction that rolls back cleanly at exit.

require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Agent;
use App\Ai\Briefing;
use App\Ai\DataSets;
use App\Ai\Documents;
use App\Ai\Meta;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Router;
use App\Core\Rules;
use App\Domain\Books;
use App\Domain\LoadEvidence;
use App\Domain\Loads;
use App\Domain\LorryControls;
use App\Domain\Purchase;
use App\Domain\QualityControl;
use App\Domain\StaffKpi;
use App\Jobs\Automations;

function verify(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function itemStatus(array $load, string $kind): string
{
    return array_column($load['evidence']['items'] ?? [], 'status', 'kind')[$kind] ?? '';
}

function refuses(callable $run, int $expectedStatus, string $contains = ''): void
{
    DB::exec('SAVEPOINT track_c_refusal');
    try {
        $run();
        DB::exec('RELEASE SAVEPOINT track_c_refusal');
    } catch (HttpError $e) {
        DB::exec('ROLLBACK TO SAVEPOINT track_c_refusal');
        DB::exec('RELEASE SAVEPOINT track_c_refusal');
        verify($e->status === $expectedStatus, "Expected HTTP $expectedStatus, got {$e->status}: {$e->getMessage()}");
        if ($contains !== '') {
            verify(stripos($e->getMessage(), $contains) !== false, "Expected '$contains' in '{$e->getMessage()}'");
        }
        return;
    } catch (Throwable $e) {
        DB::exec('ROLLBACK TO SAVEPOINT track_c_refusal');
        DB::exec('RELEASE SAVEPOINT track_c_refusal');
        throw $e;
    }
    throw new RuntimeException("Expected HTTP $expectedStatus error" . ($contains ? " containing '$contains'" : ''));
}

function assertNoPriceKeys(mixed $data, string $path = 'root'): void
{
    if (!is_array($data)) return;
    $forbidden = [
        'rate', 'rate_per_kg', 'rate_input', 'po_rate', 'bill_rate_per_kg',
        'bill_amount', 'freight', 'freight_amount', 'advance', 'cd_percent',
        'taxable_amount', 'tax_amount', 'suggested_deduction_per_kg',
        'deduction_per_kg', 'recommended_amount', 'approved_batta_cuts_inr',
    ];
    foreach ($data as $k => $v) {
        $key = (string)$k;
        verify(!in_array($key, $forbidden, true), "Leaked commercial/money key '$key' at $path");
        assertNoPriceKeys($v, "$path.$key");
    }
}

function makeTempUpload(string $bytes, string $name, string $mime): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'amman_tc_');
    file_put_contents($tmp, $bytes);
    return [
        'name' => $name,
        'type' => $mime,
        'tmp_name' => $tmp,
        'error' => UPLOAD_ERR_OK,
        'size' => strlen($bytes),
    ];
}

function tinyJpeg(): string
{
    return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9" . random_bytes(8);
}

function tinyMp4(): string
{
    return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . random_bytes(16);
}

$failures = 0;
function scenario(string $name, callable $run): void
{
    global $failures;
    DB::exec('SAVEPOINT track_c_case');
    try {
        $run();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        ++$failures;
        echo "FAIL $name — {$e->getMessage()}\n";
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT track_c_case');
        DB::exec('RELEASE SAVEPOINT track_c_case');
        Auth::actAs('owner');
        Rules::forget();
    }
}

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();

try {
    foreach ([
        'auto_accept_when_all_match' => false,
        'proforma_kg_tolerance_kg' => 2,
        'rate_tolerance_per_kg' => 0,
        'weight_shortage_tolerance_kg' => 50,
        'weight_shortage_tolerance_pct' => 0.5,
        'ocr_min_confidence' => 0.7,
        'mill_lat' => 10,
        'mill_lng' => 77,
        'gps_max_km_from_mill' => 2,
        'tare_diff_tolerance_kg' => 50,
        'gross_diff_tolerance_kg' => 50,
        'enforce_strict_yard_gate' => false,
        'operator_batta_deduction_inr' => 200,
        'operator_check_grace_hours' => 2,
    ] as $k => $v) {
        DB::exec('UPDATE rules SET value = ?::jsonb WHERE key = ?', [json_encode($v, JSON_THROW_ON_ERROR), $k]);
    }
    Rules::forget();

    $tok = bin2hex(random_bytes(4));
    $seller = "Synthetic Track C Supplier $tok";
    $partyId = Books::ledgerId($seller, 'Sundry Creditors');
    $itemId = DB::insert('stock_items', [
        'name' => "Synthetic Track C FAQ Urad $tok",
        'kind' => 'raw',
        'commodity' => 'Urad',
        'grade' => 'FAQ',
        'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"),
    ]);

    $createDealAndLorry = function (?string $plate = null, ?int $opUserId = null, array $weights = []) use ($partyId, $itemId): array {
        $po = Purchase::create([
            'party_ledger_id' => $partyId,
            'item_id' => $itemId,
            'qty_kg' => 100000,
            'rate_input' => 92,
            'order_date' => '2026-11-10',
            'delivery_place' => 'theni',
        ]);
        $poId = (int)$po['id'];
        Purchase::setChecklist($poId, null, null);
        if (!$plate) {
            do {
                $plate = 'TN60TC' . random_int(1000, 9999);
            } while (DB::value('SELECT 1 FROM vehicles WHERE regn_no = ?', [$plate]));
        }
        $load = Loads::create($poId, [
            'vehicle_no' => $plate,
            'bags' => 400,
            'origin_net_kg' => $weights['origin_net_kg'] ?? 20000,
            'theni_net_kg' => $weights['theni_net_kg'] ?? 19980,
            'operator_user_id' => $opUserId,
        ], 'screen');
        return [(int)$load['id'], $plate, $poId];
    };

    $attachCoreDocs = function (int $loadId, string $plate, array $override = []) use ($seller): array {
        $docs = [
            'proforma' => ['vehicle_no' => $plate, 'proforma_no' => "PF-$loadId", 'date' => '2026-11-10', 'seller' => $seller, 'item' => 'FAQ Urad', 'bags' => 400, 'qty' => 200, 'qty_unit' => 'qtl', 'rate' => 9200, 'rate_unit' => 'qtl', 'amount' => 1840000],
            'lorry_receipt' => ['lr_no' => "LR-$loadId", 'date' => '2026-11-10', 'vehicle_no' => $plate, 'transporter' => 'TrackC Transport', 'from' => 'Chennai', 'to' => 'Theni', 'weight_ton' => 20, 'freight' => 0],
            'origin_weighbridge' => ['vehicle_no' => $plate, 'material' => 'Black Gram', 'gross' => 30000, 'tare' => 10000, 'net' => 20000, 'at' => '2026-11-10 08:00'],
            'theni_weighbridge' => ['vehicle_no' => $plate, 'gross' => 29980, 'tare' => 10000, 'net' => 19980, 'at' => '2026-11-10 18:00'],
            'gps_photo' => ['plate' => $plate, 'at' => '2026-11-10 18:20', 'lat' => 10, 'lng' => 77, 'place' => 'Theni'],
            'tax_invoice' => ['bill_no' => "INV-$loadId", 'bill_date' => '2026-11-11', 'vehicle_no' => $plate, 'seller' => $seller, 'item' => 'Black Matpe FAQ', 'bags' => 400, 'kg' => 20000, 'rate_per_kg' => 92, 'amount' => 1840000, 'is_original' => true, 'proforma_no' => "PF-$loadId"],
        ];
        foreach ($override as $k => $v) $docs[$k] = array_replace($docs[$k] ?? [], $v);
        $ids = [];
        foreach ($docs as $type => $fields) {
            $ids[$type] = DB::insert('documents', [
                'load_id' => $loadId,
                'doc_type' => $type,
                'fields' => $fields,
                'confidence' => 0.98,
                'status' => 'read',
                'mime' => 'application/pdf',
                'file_path' => 'test/trackc.pdf',
                'sha256' => bin2hex(random_bytes(32)),
                'uploaded_by' => Auth::id(),
            ]);
        }
        return $ids;
    };

    scenario('1. QC role has strictly zero price visibility across API, documents, search, and Agent', function () use ($createDealAndLorry, $attachCoreDocs) {
        [$loadId, $plate] = $createDealAndLorry();
        $docIds = $attachCoreDocs($loadId, $plate);
        Loads::crossCheck($loadId);

        Auth::actAs('qc');
        verify(!Auth::seesMoney(), 'QC role must never see money.');

        // Blocked commercial, accounts, stock, deals, reports, settings routes
        foreach (['/purchase/deals', '/stock', '/vouchers', '/reports/trial-balance', '/reports/staff-kpi', '/rules', '/settings/email', '/dashboard', '/staff/batta-recommendations', '/purchase/watchlist'] as $path) {
            refuses(fn() => Router::call('GET', $path), 403);
        }

        // Commercial documents (bill / proforma / LR) blocked directly & hidden from lorry get
        refuses(fn() => Router::call('GET', '/documents/' . $docIds['tax_invoice']), 403);
        refuses(fn() => Documents::path($docIds['tax_invoice']), 403);
        refuses(fn() => Router::call('GET', '/documents/' . $docIds['proforma']), 403);

        // Allowed QC queue and lorry detail contain zero price keys or bill_no
        $queue = Router::call('GET', '/purchase/qc/queue')['data'];
        assertNoPriceKeys($queue, 'qc_queue');
        verify(count(array_filter($queue, fn($r) => (int)$r['load_id'] === $loadId)) === 1, 'Lorry missing in QC queue.');

        $lorry = Router::call('GET', "/purchase/lorries/$loadId")['data'];
        assertNoPriceKeys($lorry, 'qc_lorry_detail');
        verify(!array_key_exists('bill_no', $lorry), 'QC must not see bill_no.');
        verify(array_filter($lorry['documents'], fn($d) => in_array($d['doc_type'], ['tax_invoice', 'proforma', 'lorry_receipt'], true)) === [], 'Commercial docs leaked in lorry detail.');

        // Search allows lorries/documents only and Agent blocks commercial datasets
        $search = Router::call('GET', '/search', ['q' => $plate])['data'];
        verify(array_column($search, 'kind') === ['lorries'], 'QC search must only match physical lorries.');
        refuses(fn() => DataSets::read('open_deals', []), 403);
        refuses(fn() => DataSets::read('stock', []), 403);
        $qcBrief = Briefing::read(null);
        verify(!empty($qcBrief['result']['counts']['qc_pending']), 'QC briefing missing qc_pending count.');
    });

    scenario('2. QC arrival alert, 50 kg permissible shortage math, issues_found claim, and owner review sync', function () use ($createDealAndLorry) {
        [$loadId, $plate] = $createDealAndLorry(null, null, ['origin_net_kg' => 20000, 'theni_net_kg' => 19880]);
        $arrivalAlert = DB::one("SELECT * FROM notifications WHERE kind = 'qc_arrival' AND link = ?", ["/purchase/lorries/$loadId"]);
        verify($arrivalAlert !== null && $arrivalAlert['role'] === 'qc' && str_contains($arrivalAlert['title'], 'Provide quality details for lorry'), 'QC arrival notification missing.');

        Auth::actAs('qc');
        $created = Router::call('POST', "/purchase/lorries/$loadId/qc-report", [], [
            'status' => 'issues_found',
            'origin_weight_kg' => 20000,
            'theni_weight_kg' => 19880,
            'small_grain' => true,
            'mud' => true,
            'moisture_pct' => 13.5,
            'suggested_deduction_per_kg' => 2.5,
            'notes' => 'High small grain and mud near tail end',
        ])['data'];
        verify((float)$created['shortage_kg'] === 120.0, 'Expected 120 kg shortage.');
        verify((float)$created['permissible_shortage_kg'] === 50.0, 'Expected 50 kg permissible shortage.');
        verify((float)$created['claimable_shortage_kg'] === 70.0, 'Expected 70 kg claimable shortage.');
        verify(!array_key_exists('suggested_deduction_per_kg', $created), 'QC must not see suggested_deduction_per_kg back.');
        verify(!array_key_exists('has_suggested_deduction', $created), 'QC must not see deduction hint fields.');

        $exId = (int)$created['claim_exception_id'];
        verify($exId > 0, 'QC issues_found must open a quality exception.');
        verify((bool)DB::value("SELECT 1 FROM notifications WHERE kind = 'qc_issue_alert' AND role = 'owner' AND link = ?", ["/purchase/lorries/$loadId"]), 'Owner QC alert missing.');

        Auth::actAs('owner');
        $ownerView = Router::call('GET', "/purchase/lorries/$loadId/qc-report")['data']['latest'];
        verify((float)$ownerView['suggested_deduction_per_kg'] === 2.5 && $ownerView['has_suggested_deduction'] === true, 'Owner must see suggested deduction.');
        Loads::decide($exId, 'alter', ['amount' => 1500], 'Agreed flat Rs 1500 deduction');
        $afterDecide = QualityControl::getForLoad($loadId)['latest'];
        verify(!empty($afterDecide['owner_reviewed_at']), 'Owner decision must stamp owner_reviewed_at.');
    });

    scenario('3. Problem Creating Box, Watchlist auto-alert on next arrival, and owner clear', function () use ($createDealAndLorry) {
        [$load1, $plate] = $createDealAndLorry();
        Auth::actAs('mill');
        $inc = Router::call('POST', '/purchase/lorry-incidents', [], [
            'vehicle_no' => $plate,
            'load_id' => $load1,
            'category' => 'torn_tarpaulin',
            'driver_name' => 'Raju',
            'description' => 'Tarpaulin ripped along right side',
        ])['data'];
        verify($inc['owner_action'] === 'pending', 'New incident should be pending.');
        verify((bool)DB::value("SELECT 1 FROM notifications WHERE kind = 'lorry_incident' AND role = 'owner'"), 'Owner Problem Box notification missing.');

        refuses(fn() => Router::call('POST', "/purchase/lorry-incidents/{$inc['id']}/decide", [], ['action' => 'watchlisted']), 403);

        Auth::actAs('owner');
        $decided = Router::call('POST', "/purchase/lorry-incidents/{$inc['id']}/decide", [], [
            'action' => 'watchlisted',
            'note' => 'Inspect tarpaulin & seal before weighment',
        ])['data'];
        verify($decided['owner_action'] === 'watchlisted' && $decided['vehicle_watchlisted'] === true, 'Vehicle not watchlisted.');

        // New arrival with same vehicle_no triggers Watchlist alert + banner
        [$load2] = $createDealAndLorry($plate);
        verify((bool)DB::value("SELECT 1 FROM notifications WHERE kind = 'watchlist_lorry_arrival' AND link = ?", ["/purchase/lorries/$load2"]), 'Watchlist arrival alert missing.');
        $get2 = Loads::get($load2);
        verify(!empty($get2['watchlist_alert']['watchlisted']) && str_contains($get2['watchlist_alert']['reason'], 'tarpaulin'), 'watchlist_alert missing on Loads::get().');

        // Clear watchlist
        Router::call('POST', '/purchase/watchlist/clear', [], ['vehicle_no' => $plate]);
        [$load3] = $createDealAndLorry($plate);
        verify(Loads::get($load3)['watchlist_alert'] === null, 'Cleared vehicle must no longer show watchlist_alert.');
    });

    scenario('4. Lorry Ultra Scanner issue blocks posting even when strict gate is off, owner can waive', function () use ($createDealAndLorry, $attachCoreDocs) {
        [$loadId, $plate] = $createDealAndLorry(null, null, ['origin_net_kg' => 20000, 'theni_net_kg' => 20000]);
        $attachCoreDocs($loadId, $plate, [
            'theni_weighbridge' => ['gross' => 30000, 'tare' => 10000, 'net' => 20000],
        ]);
        QualityControl::submit($loadId, ['status' => 'ok', 'notes' => 'Clean sample']);

        Auth::actAs('mill');
        $afterIssue = Router::call('POST', "/purchase/lorries/$loadId/scanner-check", [], [
            'status' => 'issue',
            'notes' => 'False floor cavity spotted on scanner',
            'create_incident' => true,
        ])['data'];
        verify($afterIssue['scanner_status'] === 'issue' && !$afterIssue['can_post'], 'Scanner issue must block posting.');
        verify((bool)DB::value("SELECT 1 FROM notifications WHERE kind = 'lorry_scanner_issue' AND link = ?", ["/purchase/lorries/$loadId"]), 'Scanner issue notification missing.');
        verify((bool)DB::value("SELECT 1 FROM lorry_incidents WHERE load_id = ? AND category = 'theft_suspicion'", [$loadId]), 'Auto theft_suspicion incident missing.');

        Auth::actAs('owner');
        refuses(fn() => Loads::post($loadId), 409, 'Ultra Scanner');

        // Owner waives scanner anomaly
        $afterWaive = Router::call('POST', "/purchase/lorries/$loadId/scanner-check", [], [
            'status' => 'waived',
            'reason' => 'Re-scanned after unloading, toolbox caused shadow',
        ])['data'];
        verify($afterWaive['scanner_status'] === 'waived' && $afterWaive['can_post'], 'Owner waiver should unblock scanner issue.');
    });

    scenario('5. Tare & Gross +-50 kg check, backward compatibility when strict gate false vs true, and explanation flow', function () use ($createDealAndLorry, $attachCoreDocs) {
        [$loadId, $plate] = $createDealAndLorry(null, null, ['origin_net_kg' => 20000, 'theni_net_kg' => 20000]);
        $attachCoreDocs($loadId, $plate, [
            'origin_weighbridge' => ['gross' => 30000, 'tare' => 10000, 'net' => 20000],
            'theni_weighbridge' => ['gross' => 30080, 'tare' => 10080, 'net' => 20000],
        ]);
        QualityControl::submit($loadId, ['status' => 'ok']);
        $res = Loads::crossCheck($loadId);
        verify((float)$res['tare_diff_kg'] === 80.0 && (float)$res['gross_diff_kg'] === 80.0, 'Expected +80 kg tare/gross diff.');
        verify($res['yard_controls']['weights']['explanation_required'] === true, 'Expected explanation_required=true.');
        verify((bool)DB::value("SELECT 1 FROM notifications WHERE kind = 'weight_variance_alert' AND role = 'owner' AND link = ?", ["/purchase/lorries/$loadId"]), 'Weight variance owner alert missing.');
        // Non-strict keeps backward compatibility (can_post = true)
        verify($res['can_post'] === true, 'Non-strict mode must preserve backward compatibility.');

        // Turning ON strict yard gate blocks posting until explained
        DB::exec("UPDATE rules SET value = '\"true\"'::jsonb WHERE key = 'enforce_strict_yard_gate'");
        Rules::forget();
        $strictRes = Loads::crossCheck($loadId);
        verify(!$strictRes['can_post'], 'Strict gate must block unexplained weight variance.');
        refuses(fn() => Loads::post($loadId), 409, 'mandatory operator explanation');

        // Also submit GPS waivers & scanner so only explanation remains blocking under strict gate
        foreach (['gps_arrival_tarpaulin', 'gps_empty_lorry', 'gps_clean_area'] as $slot) {
            LoadEvidence::change($loadId, ['action' => 'waive', 'kind' => $slot, 'reason' => 'Test waiver']);
        }
        LorryControls::recordScannerCheck($loadId, ['status' => 'ok'], Auth::user());
        refuses(fn() => Loads::post($loadId), 409, 'mandatory operator explanation');

        Auth::actAs('mill');
        $explained = Router::call('POST', "/purchase/lorries/$loadId/weight-explanation", [], [
            'explanation' => 'Origin weighbridge included wet mud on mudguards before washing',
        ])['data'];
        verify($explained['yard_controls']['weights']['explained'] === true && !$explained['yard_controls']['weights']['explanation_required'], 'Explanation flag not cleared.');
        Auth::actAs('owner');
        $ownerAfterExplained = Loads::get($loadId);
        verify($ownerAfterExplained['can_post'] === true, 'Strict gate should allow posting once explained & GPS/scanner complete.');
        $posted = Loads::post($loadId);
        verify($posted['status'] === 'posted', 'Lorry failed to post under strict gate once all yard controls completed.');
    });

    scenario('6. Video upload on gps_clean_area bypasses Gemini OCR and syncs with strict yard gate', function () use ($createDealAndLorry) {
        [$loadId, $plate] = $createDealAndLorry();

        // Video upload rejected on non-clean slots
        refuses(fn() => Documents::upload(makeTempUpload(tinyMp4(), 'tarp.mp4', 'video/mp4'), $loadId, null, 'upload', null, false, null, false, 'gps_arrival_tarpaulin'), 422, 'Clean swept area');

        // Clean swept area accepts MP4 video with GPS metadata and bypasses Gemini OCR
        $vidDoc = Documents::upload(
            makeTempUpload(tinyMp4(), 'clean.mp4', 'video/mp4'),
            $loadId,
            null,
            'upload',
            null,
            false,
            null,
            false,
            'gps_clean_area',
            ['lat' => 10.0, 'lng' => 77.0, 'captured_at' => '2026-11-10T18:45:00Z']
        );
        verify($vidDoc['status'] === 'read' && $vidDoc['mime'] === 'video/mp4' && ($vidDoc['fields']['media'] ?? '') === 'video', 'Clean area video upload failed.');

        // Upload remaining 3 GPS slots as photos (including gps_unloading aliasing gps_photo)
        foreach (['gps_arrival_tarpaulin', 'gps_unloading', 'gps_empty_lorry'] as $slot) {
            $pDoc = Documents::upload(
                makeTempUpload(tinyJpeg(), "$slot.jpg", 'image/jpeg'),
                $loadId,
                null,
                'upload',
                null,
                false,
                null,
                false,
                $slot,
                ['lat' => 10.0, 'lng' => 77.0, 'captured_at' => '2026-11-10T18:30:00Z']
            );
            verify($pDoc['status'] === 'read', "GPS photo $slot failed.");
        }

        $load = Loads::get($loadId);
        verify($load['yard_controls']['gps_completed_count'] === 4, 'Expected 4/4 GPS slots completed.');
        verify(itemStatus($load, 'gps_photo') === 'verified', 'Legacy gps_photo alias must become verified via gps_unloading upload.');
    });

    scenario('7. Operator reminders, 2h grace Rs 200 batta recommendations, owner decision, and KPI leaderboard', function () use ($createDealAndLorry) {
        $millId = (int)DB::value("SELECT id FROM users WHERE login = 'mill'");
        $op2Id = DB::insert('users', ['name' => 'Yard Operator Two', 'login' => 'op2_' . bin2hex(random_bytes(3)), 'role' => 'store', 'password_hash' => 'unused']);

        // Lorry #1 of day for mill operator: 100% compliant (all 4 GPS waived/done + scanner ok)
        [$l1] = $createDealAndLorry(null, $millId);
        foreach (['gps_arrival_tarpaulin', 'gps_unloading', 'gps_empty_lorry', 'gps_clean_area'] as $slot) {
            LoadEvidence::change($l1, ['action' => 'waive', 'kind' => $slot, 'reason' => 'Done']);
        }
        LorryControls::recordScannerCheck($l1, ['status' => 'ok'], Auth::user());

        // Lorry #2 of day for mill operator: missed checks! (Tests later_lorry_score < first_lorry_score)
        [$l2] = $createDealAndLorry(null, $millId);
        // Lorry for op2: missed all checks
        [$l3] = $createDealAndLorry(null, $op2Id);
        DB::update('loads', $l1, ['lorry_sequence_of_day' => 1]);
        DB::update('loads', $l2, ['lorry_sequence_of_day' => 2]);
        DB::update('loads', $l3, ['lorry_sequence_of_day' => 1]);
        StaffKpi::evaluateLoad($l1);
        StaffKpi::evaluateLoad($l2);
        StaffKpi::evaluateLoad($l3);

        // At t=0: reminder fires once (idempotent on repeat), no batta cut before 2h grace period
        $r1 = Automations::operatorComplianceWatch(new DateTimeImmutable('now'));
        $r2 = Automations::operatorComplianceWatch(new DateTimeImmutable('now'));
        verify($r1['reminders'] >= 2 && $r2['reminders'] === 0, 'Reminders must be rate-limited on repeat run.');
        verify($r1['recommendations'] === 0, 'No batta cut before 2h grace period.');

        // At t=+3h: Rs 200 batta recommendation generated once per non-compliant lorry
        $r3 = Automations::operatorComplianceWatch(new DateTimeImmutable('+3 hours'));
        $r4 = Automations::operatorComplianceWatch(new DateTimeImmutable('+4 hours'));
        verify($r3['recommendations'] >= 2 && $r4['recommendations'] === 0, 'Batta recommendation must trigger once after grace period.');
        verify(!DB::value('SELECT 1 FROM staff_batta_recommendations WHERE load_id = ?', [$l1]), 'Compliant lorry must not get batta recommendation.');
        verify((bool)DB::value("SELECT 1 FROM notifications WHERE kind = 'batta_deduction_recommended' AND role = 'owner'"), 'Owner batta notification missing.');

        $recs = Router::call('GET', '/staff/batta-recommendations', ['status' => 'pending'])['data'];
        $forL2 = array_values(array_filter($recs, fn($x) => (int)$x['load_id'] === $l2))[0] ?? null;
        $forL3 = array_values(array_filter($recs, fn($x) => (int)$x['load_id'] === $l3))[0] ?? null;
        verify($forL2 && $forL3, 'Missing batta recommendation rows.');

        // Approve cut on l2, waive on l3
        Router::call('POST', "/staff/batta-recommendations/{$forL2['id']}/decide", [], ['decision' => 'approved', 'note' => 'Missed 2nd lorry checks']);
        Router::call('POST', "/staff/batta-recommendations/{$forL3['id']}/decide", [], ['decision' => 'waived', 'note' => 'First offense']);

        // Non-manager blocked from leaderboard
        Auth::actAs('mill');
        refuses(fn() => Router::call('GET', '/reports/staff-kpi'), 403);

        $mgrLogin = 'mgr_' . bin2hex(random_bytes(3));
        DB::insert('users', ['name' => 'Yard Manager', 'login' => $mgrLogin, 'role' => 'manager', 'password_hash' => 'unused']);
        Auth::actAs($mgrLogin);
        $kpi = Router::call('GET', '/reports/staff-kpi')['data'];
        $millRow = array_values(array_filter($kpi, fn($x) => (int)$x['user_id'] === $millId))[0] ?? null;
        verify($millRow && (float)$millRow['first_lorry_score'] === 100.0 && (float)$millRow['later_lorry_score'] < 100.0, 'First vs later lorry score tracking mismatch.');
        verify((float)$millRow['approved_batta_cuts_inr'] === 200.0, 'Expected Rs 200 approved batta cut for mill operator.');
    });

    scenario('8. Agent datasets and draft_erp_action flows work cleanly', function () use ($createDealAndLorry, $attachCoreDocs) {
        [$loadId, $plate] = $createDealAndLorry();
        $attachCoreDocs($loadId, $plate);

        Auth::actAs('qc');
        $qcCid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Track C QC Chat', 'approval_mode' => 'manual']);
        verify(count(DataSets::read('qc_queue', [])['result']['rows']) >= 1, 'Agent qc_queue dataset failed.');
        [, $qcCard] = Agent::runTool(Meta::ACTION_TOOL, [
            'action' => 'submit_qc_report',
            'load' => $plate,
            'qc_status' => 'issues_found',
            'small_grain' => 'yes',
            'notes' => 'Agent QC check',
        ], $qcCid);
        verify(!empty($qcCard['token']), 'submit_qc_report confirmation card not generated.');
        Agent::execute($qcCard['token']);
        verify(QualityControl::getForLoad($loadId)['latest']['status'] === 'issues_found', 'submit_qc_report execute failed.');

        [, $incCard] = Agent::runTool(Meta::ACTION_TOOL, [
            'action' => 'report_lorry_incident',
            'vehicle_no' => $plate,
            'incident_category' => 'rain_wet',
            'description' => 'Side bags wet',
        ], $qcCid);
        $incDone = Agent::execute($incCard['token']);
        $incId = (int)$incDone['record']['id'];
        verify($incId > 0, 'report_lorry_incident execute failed.');

        Auth::actAs('owner');
        $ownerCid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Track C Owner Chat', 'approval_mode' => 'manual']);
        verify(count(DataSets::read('lorry_incidents', [])['result']['rows']) >= 1, 'Agent lorry_incidents dataset failed.');
        [, $decCard] = Agent::runTool(Meta::ACTION_TOOL, [
            'action' => 'decide_lorry_incident',
            'incident' => (string)$incId,
            'incident_decision' => 'watchlisted',
            'note' => 'Watchlist via agent',
        ], $ownerCid);
        Agent::execute($decCard['token']);
        verify(count(DataSets::read('watchlist', [])['result']['rows']) >= 1, 'Agent watchlist dataset failed.');

        [, $scanCard] = Agent::runTool(Meta::ACTION_TOOL, [
            'action' => 'record_lorry_scanner',
            'load' => $plate,
            'scanner_status' => 'ok',
            'notes' => 'Scanner clear via agent',
        ], $ownerCid);
        Agent::execute($scanCard['token']);
        verify(Loads::get($loadId)['scanner_status'] === 'ok', 'record_lorry_scanner execute failed.');

        [, $wtCard] = Agent::runTool(Meta::ACTION_TOOL, [
            'action' => 'submit_weight_explanation',
            'load' => $plate,
            'explanation' => 'Verified tarpaulin weight gain in rain',
        ], $ownerCid);
        Agent::execute($wtCard['token']);
        verify(!empty(Loads::get($loadId)['yard_controls']['weights']['explained']), 'submit_weight_explanation execute failed.');

        verify(is_array(DataSets::read('staff_kpi', [])['result']['rows']), 'Agent staff_kpi dataset failed.');
        verify(is_array(DataSets::read('batta_recommendations', [])['result']['rows']), 'Agent batta_recommendations dataset failed.');
    });
} finally {
    $pdo->rollBack();
}

exit($failures > 0 ? 1 : 0);
