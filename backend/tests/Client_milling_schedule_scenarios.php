<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Agent;
use App\Ai\Briefing;
use App\Ai\DataSets;
use App\Ai\LiveVoice;
use App\Ai\PurchaseConversation;
use App\Ai\Providers\ScriptedProvider;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Rules;
use App\Domain\Books;
use App\Domain\LoadEvidence;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\PurchaseChecklist;
use App\Domain\PurchaseDeliverySchedule;
use App\Domain\PurchasePlanning;
use App\Domain\Stock;
use App\Jobs\Automations;

function check(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function refused(callable $fn, int $status): void
{
    try {
        $fn();
    } catch (HttpError $e) {
        check($e->status === $status, "Expected HTTP $status, got {$e->status}: {$e->getMessage()}");
        return;
    }
    throw new RuntimeException("Expected HTTP $status");
}

function makeChat(string $title = 'Track B test'): int
{
    return DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => $title, 'channel' => 'chat']);
}

function makeTempUser(string $role): string
{
    $login = "trackb_{$role}_" . bin2hex(random_bytes(3));
    DB::insert('users', [
        'name' => "TrackB $role",
        'login' => $login,
        'password_hash' => password_hash('TestPassword123!', PASSWORD_DEFAULT),
        'role' => $role,
    ]);
    return $login;
}

function attachAllEvidence(int $poId, int $loadId, string $plate, string $seller, float $kg, float $rate = 90): void
{
    LoadEvidence::change($loadId, ['action' => 'start']);
    $docs = [
        'proforma' => ['vehicle_no' => $plate, 'proforma_no' => "PF-$loadId", 'date' => '2026-12-01', 'seller' => $seller,
            'item' => 'FAQ Urad', 'bags' => (int)round($kg / 50), 'qty' => $kg, 'qty_unit' => 'kg', 'rate' => $rate, 'rate_unit' => 'kg', 'amount' => round($kg * $rate, 2)],
        'lorry_receipt' => ['vehicle_no' => $plate, 'lr_no' => "LR-$loadId", 'date' => '2026-12-02', 'transporter' => 'Track B Transport',
            'from' => 'Chennai', 'to' => 'Theni', 'weight_ton' => round($kg / 1000, 3), 'freight' => 0],
        'origin_weighbridge' => ['vehicle_no' => $plate, 'material' => 'Black Gram', 'net' => $kg, 'gross' => $kg + 10000, 'tare' => 10000, 'at' => '2026-12-02 08:00'],
        'theni_weighbridge' => ['vehicle_no' => $plate, 'net' => $kg, 'at' => '2026-12-02 17:00'],
        'gps_photo' => ['plate' => $plate, 'at' => '2026-12-02 17:30', 'lat' => 10, 'lng' => 77, 'place' => 'Theni'],
        'tax_invoice' => ['vehicle_no' => $plate, 'bill_no' => "INV-$loadId", 'bill_date' => '2026-12-02', 'seller' => $seller,
            'item' => 'FAQ Urad', 'bags' => (int)round($kg / 50), 'kg' => $kg, 'rate_per_kg' => $rate, 'amount' => round($kg * $rate, 2),
            'is_original' => true, 'proforma_no' => "PF-$loadId"],
    ];
    foreach ($docs as $type => $fields) {
        DB::insert('documents', ['load_id' => $loadId, 'doc_type' => $type, 'fields' => $fields, 'confidence' => 0.98,
            'status' => 'read', 'mime' => 'application/pdf', 'file_path' => 'test/track-b.pdf', 'sha256' => bin2hex(random_bytes(32)),
            'uploaded_by' => Auth::id()]);
    }
    LoadEvidence::change($loadId, ['action' => 'quality_ok']);
}

function makeReadyLoad(int $poId, string $seller, float $kg, float $rate = 90): array
{
    do {
        $plate = 'TN58TB' . random_int(1000, 9999);
    } while (DB::value('SELECT 1 FROM vehicles WHERE regn_no = ?', [$plate]));
    $load = Loads::create($poId, ['vehicle_no' => $plate, 'arrival_delivery_place' => 'theni'], 'screen');
    $loadId = (int)$load['id'];
    attachAllEvidence($poId, $loadId, $plate, $seller, $kg, $rate);
    Loads::crossCheck($loadId);
    return [$loadId, $plate];
}

function ensureYieldStandardItems(): void
{
    $unitKg = (int)DB::value("SELECT id FROM units WHERE lower(symbol) IN ('kg','kgs') ORDER BY id LIMIT 1");
    $unitBag = (int)DB::value("SELECT id FROM units WHERE lower(name) = 'bag' ORDER BY id LIMIT 1") ?: $unitKg;
    $ensure = function (string $kind, string $name, string $itemKind, ?float $packKg) use ($unitKg, $unitBag): int {
        $existing = DB::value('SELECT item_id FROM yield_standards WHERE output_kind = ?', [$kind]);
        if ($existing) return (int)$existing;
        $match = DB::value('SELECT id FROM stock_items WHERE lower(name) = lower(?) LIMIT 1', [$name]);
        $itemId = $match ? (int)$match : DB::insert('stock_items', [
            'name' => $name,
            'kind' => $itemKind,
            'commodity' => 'Urad',
            'pack_kg' => $packKg,
            'unit_id' => $packKg ? $unitBag : $unitKg,
        ]);
        DB::exec('UPDATE yield_standards SET item_id = ? WHERE output_kind = ?', [$itemId, $kind]);
        return $itemId;
    };
    $ensure('dal', 'Test 30kg Orid Dhall', 'finished', 30);
    $ensure('split', 'Test Split Urad', 'byproduct', null);
    $ensure('kurunai', 'Test Kurunai', 'byproduct', null);
    $ensure('dust', 'Test Dust Urad', 'byproduct', null);
    $ensure('husk', 'Test Urad Husk', 'byproduct', null);
}

$scenarios = [
    'Req 4: post_lorry confirm card and lorryCard show concise PO progress before and after posting' => function () {
        $tag = bin2hex(random_bytes(4));
        $seller = "TrackB Supplier $tag";
        $party = Books::ledgerId($seller, 'Sundry Creditors');
        $rawItem = (int)DB::value("SELECT id FROM stock_items WHERE kind = 'raw' ORDER BY id LIMIT 1");
        $po = Purchase::create(['party_ledger_id' => $party, 'item_id' => $rawItem, 'qty_kg' => 10000,
            'rate_input' => 90, 'order_date' => '2026-12-01', 'delivery_place' => 'theni']);
        $poId = (int)$po['id'];
        Purchase::setChecklist($poId, null, null);
        [$loadId, $plate] = makeReadyLoad($poId, $seller, 4000, 90);

        $cid = makeChat('Req 4 test');
        DB::tx(function () use ($cid, $loadId, $po, $plate) {
            PurchaseConversation::lock($cid);
            [$toolRes, $card, $isConfirm] = Agent::runTool('post_lorry', ['load_id' => $loadId], $cid);
            check($isConfirm && ($card['type'] ?? '') === 'confirm', 'Expected post_lorry confirm card');
            check(str_contains((string)($card['note'] ?? ''), "Order: Ref {$po['ref_no']}"), 'Confirm card note missing Order Ref summary');
            check(str_contains((string)$card['note'], 'Ordered 10,000 kg') && str_contains((string)$card['note'], 'This lorry 4,000 kg')
                && str_contains((string)$card['note'], 'Remaining after posting 6,000 kg'),
                'Confirm card note missing PO progress figures: ' . ($card['note'] ?? ''));
            check(($toolRes['po_progress']['remaining_kg'] ?? null) === 6000.0, 'Tool result po_progress remaining_kg should be 6000');
            PurchaseConversation::activate($cid, 'post_lorry', $card['token'], $card);
            $cardBefore = Agent::lorryCard(Loads::get($loadId));
            check(($cardBefore['po_progress']['this_lorry_kg'] ?? 0) === 4000.0 && ($cardBefore['po_progress']['remaining_kg'] ?? 0) === 6000.0,
                'lorryCard po_progress mismatch before posting');
            Agent::execute($card['token']);
        });
        $after = Agent::lorryCard(Loads::get($loadId));
        check(($after['po_progress']['received_kg'] ?? 0) === 4000.0 && ($after['po_progress']['remaining_kg'] ?? 0) === 6000.0,
            'lorryCard po_progress should stay accurate after posting');
    },

    'Req 5: partially received PO tracks remaining balance silently without nagging while unstarted or overdue PO still alerts' => function () {
        check(Rules::get('po_silent_remaining_tracking') === true, 'Migration 048 should seed po_silent_remaining_tracking = true');
        $tag = bin2hex(random_bytes(4));
        $rawItem = (int)DB::value("SELECT id FROM stock_items WHERE kind = 'raw' ORDER BY id LIMIT 1");
        $partyA = Books::ledgerId("Partial Silent Supplier $tag", 'Sundry Creditors');
        $partyB = Books::ledgerId("Unstarted Quiet Supplier $tag", 'Sundry Creditors');
        $partyC = Books::ledgerId("Overdue Partial Supplier $tag", 'Sundry Creditors');

        // A: 10000 kg ordered, 4000 kg posted, future window -> remaining 6000 kg silent
        $poA = Purchase::create(['party_ledger_id' => $partyA, 'item_id' => $rawItem, 'qty_kg' => 10000,
            'rate_input' => 90, 'order_date' => '2026-12-01', 'delivery_place' => 'theni',
            'delivery_from' => '2026-12-01', 'delivery_to' => '2030-12-31']);
        Purchase::setChecklist((int)$poA['id'], null, null);
        [$loadA] = makeReadyLoad((int)$poA['id'], "Partial Silent Supplier $tag", 4000, 90);
        Loads::post($loadA, 'screen');
        PurchasePlanning::save($loadA, ['action' => 'storage', 'planned_on' => '2030-12-31']);
        DB::exec("UPDATE purchase_orders SET last_activity_at = now() - interval '72 hours' WHERE id = ?", [(int)$poA['id']]);

        // B: unstarted PO (0 received), quiet > 48h -> must still trigger po_watch & needsYou inactive_deal
        $poB = Purchase::create(['party_ledger_id' => $partyB, 'item_id' => $rawItem, 'qty_kg' => 10000,
            'rate_input' => 90, 'order_date' => '2026-12-01', 'delivery_place' => 'theni']);
        DB::exec("UPDATE purchase_orders SET last_activity_at = now() - interval '72 hours' WHERE id = ?", [(int)$poB['id']]);

        // C: partial PO with overdue delivery schedule -> must still emit due arrival task & po_watch
        $poC = Purchase::create(['party_ledger_id' => $partyC, 'item_id' => $rawItem, 'qty_kg' => 10000,
            'rate_input' => 90, 'order_date' => '2026-12-01', 'delivery_place' => 'theni']);
        Purchase::setChecklist((int)$poC['id'], null, null);
        $plansC = PurchaseDeliverySchedule::addPlans((int)$poC['id'], [
            ['expected_from' => '2026-12-01', 'expected_to' => '2026-12-02', 'qty_kg' => 5000],
            ['expected_from' => '2026-12-05', 'expected_to' => '2026-12-06', 'qty_kg' => 5000],
        ], 'screen');
        [$loadC] = makeReadyLoad((int)$poC['id'], "Overdue Partial Supplier $tag", 5000, 90);
        PurchaseDeliverySchedule::link((int)$poC['id'], (int)$plansC[0]['id'], ['actual_load_id' => $loadC, 'confirmed' => true], 'screen');
        Loads::post($loadC, 'screen');
        PurchasePlanning::save($loadC, ['action' => 'storage', 'planned_on' => '2030-12-31']);
        DB::exec("UPDATE purchase_orders SET last_activity_at = now() - interval '72 hours' WHERE id = ?", [(int)$poC['id']]);

        $chkA = PurchaseChecklist::read('2026-12-10', (int)$poA['id']);
        $arrivalA = array_filter($chkA['tasks'], fn($t) => $t['kind'] === 'arrival');
        check(empty($arrivalA), 'Partially received PO should not emit arrival nag when po_silent_remaining_tracking is enabled');
        check(($chkA['deals'][0]['remaining_kg'] ?? null) === 6000.0 && ($chkA['deals'][0]['received_kg'] ?? null) === 4000.0,
            'Checklist must still track ordered/received/remaining kg accurately');

        $dealData = DataSets::read('deal', ['ref_no' => $poA['ref_no']])['result'];
        check(($dealData['ordered_kg'] ?? $dealData['qty_kg'] ?? 0) == 10000 && ($dealData['remaining_kg'] ?? 0) === 6000.0,
            'AI deal query must still return exact remaining_kg when asked directly');

        $chkC = PurchaseChecklist::read('2026-12-10', (int)$poC['id']);
        $arrivalC = array_values(array_filter($chkC['tasks'], fn($t) => $t['kind'] === 'arrival'));
        check(count($arrivalC) > 0 && $arrivalC[0]['due'] === true, 'Overdue delivery schedule on partial PO must still alert');

        $watch = Automations::poWatch();
        $poANotified = DB::value("SELECT count(*) FROM notifications WHERE kind = 'po_watch' AND link = ?", ["/purchase/deals/{$poA['id']}"]);
        $poBNotified = DB::value("SELECT count(*) FROM notifications WHERE kind = 'po_watch' AND link = ?", ["/purchase/deals/{$poB['id']}"]);
        $poCNotified = DB::value("SELECT count(*) FROM notifications WHERE kind = 'po_watch' AND link = ?", ["/purchase/deals/{$poC['id']}"]);
        check((int)$poANotified === 0, 'Partial active PO without overdue schedule should not notify po_watch');
        check((int)$poBNotified === 1 && (int)$poCNotified === 1, 'Unstarted and overdue POs must still notify po_watch (got watch reminders=' . $watch['reminders'] . ')');

        $needs = DataSets::read('needs_you', [])['result']['items'];
        $inactiveRefs = array_column(array_filter($needs, fn($i) => $i['kind'] === 'inactive_deal'), 'ref_no');
        check(!in_array((int)$poA['ref_no'], array_map('intval', $inactiveRefs), true), 'Partial silent PO must not appear in Needs You inactive_deal');
        check(in_array((int)$poB['ref_no'], array_map('intval', $inactiveRefs), true), 'Unstarted quiet PO must appear in Needs You inactive_deal');
    },

    'Req 6: post-arrival wait timer, snooze, Tanglish input, due watch, Briefing, and immediate start_milling chain' => function () {
        $tag = bin2hex(random_bytes(4));
        $seller = "Schedule Supplier $tag";
        $party = Books::ledgerId($seller, 'Sundry Creditors');
        $rawItem = (int)DB::value("SELECT id FROM stock_items WHERE kind = 'raw' ORDER BY id LIMIT 1");
        $po = Purchase::create(['party_ledger_id' => $party, 'item_id' => $rawItem, 'qty_kg' => 10000,
            'rate_input' => 90, 'order_date' => '2026-12-01', 'delivery_place' => 'theni']);
        $poId = (int)$po['id'];
        Purchase::setChecklist($poId, null, null);
        [$load1] = makeReadyLoad($poId, $seller, 3000, 90);
        Loads::post($load1, 'screen');
        [$load2] = makeReadyLoad($poId, $seller, 2500, 90);
        Loads::post($load2, 'screen');

        // 1. Follow-up on posted load: after payment "Later", offers quick choices + Tanglish parsing ("rendu naal wait", "oru naal wait")
        $cid = makeChat('Req 6 schedule test');
        DB::tx(function () use ($cid, $load1) {
            PurchaseConversation::lock($cid);
            PurchaseConversation::setFollowUp($cid, ['load_id' => $load1]);
            PurchaseConversation::paymentLater($cid);
        });
        $follow = PurchaseConversation::followUp($cid);
        check($follow && ($follow['card']['choices'] ?? []) === ['Process immediately', 'Wait 1 day', 'Wait 2 days', 'Storage (choose date)'],
            'Posted lorry follow-up must offer immediate, wait 1d, wait 2d, storage choices');
        check($follow['card']['text'] === 'When will you process this material?', 'Expected concise schedule question');

        $intent1 = PurchaseConversation::parseScheduleIntent('oru naal wait');
        $intent2 = PurchaseConversation::parseScheduleIntent('rendu naal wait');
        check(($intent1['wait_days'] ?? null) === 1 && ($intent2['wait_days'] ?? null) === 2, 'Tanglish wait days failed');

        // Answer in Tanglish -> creates draft_purchase_plan confirm card without extra date question
        $resolved = PurchaseConversation::input($cid, 'rendu naal wait');
        check($resolved && $resolved[0] === 'draft_purchase_plan' && ($resolved[1]['wait_days'] ?? null) === 2, 'input() did not parse rendu naal wait');
        [, $planCard, $isConfirm] = DB::tx(function () use ($cid, $resolved) {
            PurchaseConversation::lock($cid);
            $r = Agent::runTool('draft_purchase_plan', $resolved[1], $cid);
            PurchaseConversation::activate($cid, 'draft_purchase_plan', $r[1]['token'], $r[1]);
            return $r;
        });
        check($isConfirm && ($planCard['type'] ?? '') === 'confirm', 'Expected save_purchase_plan confirm card');
        $execRes = Agent::execute($planCard['token']);
        check(str_contains($execRes['text'], '2 days'), 'Expected confirmation text mentioning 2 days: ' . $execRes['text']);

        // Move remind_at into the past, verify Briefing/NeedsYou & Automations::millingScheduleDueWatch() (idempotent)
        DB::exec("UPDATE purchase_load_plans SET remind_at = clock_timestamp() - interval '2 hours', planned_on = CURRENT_DATE WHERE load_id = ?", [$load1]);
        $needsWait = array_filter(DataSets::read('needs_you', [])['result']['items'], fn($i) => ($i['kind'] ?? '') === 'processing_wait_due' && (int)$i['load_id'] === $load1);
        check(count($needsWait) === 1, 'Expected processing_wait_due item in Needs You');
        $brief = Briefing::read(null);
        check(($brief['result']['counts']['processing_wait_due'] ?? 0) >= 1, 'Briefing must count processing_wait_due');

        $w1 = Automations::millingScheduleDueWatch();
        $w2 = Automations::millingScheduleDueWatch();
        check($w1['reminders'] === 1 && $w2['reminders'] === 0, 'millingScheduleDueWatch must notify once idempotently');
        check((int)DB::value("SELECT count(*) FROM notifications WHERE kind = 'milling_schedule_due' AND link = ?", ["/purchase/lorries/$load1"]) === 1,
            'Expected one milling_schedule_due notification');

        // Snooze wait timer by 2 days -> clears reminded_at and pushes remind_at out
        $snoozed = PurchasePlanning::snooze($load1, 2);
        check((int)$snoozed['wait_days'] === 2 && $snoozed['reminded_at'] === null, 'Snooze should reset reminded_at and set wait_days=2');
        $wAfterSnooze = Automations::millingScheduleDueWatch();
        check($wAfterSnooze['reminders'] === 0, 'Future snoozed load must not trigger due watch');

        // 2. Immediate mode on load2 -> save_purchase_plan returns start_milling confirm card automatically -> confirms 48h batch & links plan
        $cidImm = makeChat('Req 6 immediate test');
        DB::tx(function () use ($cidImm, $load2) {
            PurchaseConversation::lock($cidImm);
            PurchaseConversation::setFollowUp($cidImm, ['load_id' => $load2]);
            PurchaseConversation::paymentLater($cidImm);
        });
        $immInput = PurchaseConversation::input($cidImm, 'Process immediately');
        check($immInput && ($immInput[1]['mode'] ?? '') === 'immediate', 'Process immediately not recognized');
        [, $immCard] = DB::tx(function () use ($cidImm, $immInput) {
            PurchaseConversation::lock($cidImm);
            $r = Agent::runTool('draft_purchase_plan', $immInput[1], $cidImm);
            PurchaseConversation::activate($cidImm, 'draft_purchase_plan', $r[1]['token'], $r[1]);
            return $r;
        });
        $immSaved = Agent::execute($immCard['token']);
        check(($immSaved['next_action'] ?? null) === 'start_milling' && ($immSaved['card']['type'] ?? '') === 'confirm' && ($immSaved['card']['title'] ?? '') === 'Start milling',
            'Immediate processing confirmation should chain a Start milling confirm card');
        $batchStarted = Agent::execute($immSaved['card']['token']);
        check(!empty($batchStarted['batch_id']) && ($batchStarted['alert_hours'] ?? 0) === 48 && str_contains($batchStarted['text'], '48-hour'),
            'Start milling should report 48-hour timer: ' . $batchStarted['text']);

        $linkedBatch = (int)DB::value('SELECT milling_batch_id FROM purchase_load_plans WHERE load_id = ?', [$load2]);
        check($linkedBatch === (int)$batchStarted['batch_id'], 'purchase_load_plans.milling_batch_id should link to started batch');
    },

    'Req 7: 48h milling timer, pre-filled yield box, snooze, ready watch, Agent read_data, finish stock/ledger post & role checks' => function () {
        ensureYieldStandardItems();
        $tag = bin2hex(random_bytes(4));
        $seller = "Milling Yield Supplier $tag";
        $party = Books::ledgerId($seller, 'Sundry Creditors');
        $rawItem = (int)DB::value("SELECT id FROM stock_items WHERE kind = 'raw' ORDER BY id LIMIT 1");
        $po = Purchase::create(['party_ledger_id' => $party, 'item_id' => $rawItem, 'qty_kg' => 10000,
            'rate_input' => 90, 'order_date' => '2026-12-01', 'delivery_place' => 'theni']);
        $poId = (int)$po['id'];
        Purchase::setChecklist($poId, null, null);
        [$loadId] = makeReadyLoad($poId, $seller, 1000, 90);
        Loads::post($loadId, 'screen');
        PurchasePlanning::save($loadId, ['action' => 'immediate']);

        $batch = Stock::startMilling(['lots' => [['load_id' => $loadId, 'kg' => 1000]]], 'screen');
        $batchId = (int)$batch['id'];
        check((int)$batch['alert_hours'] === 48, 'Default milling alert_hours should be 48, got ' . $batch['alert_hours']);

        // Before 48h: should NOT trigger millingReadyWatch
        $early = Automations::millingReadyWatch();
        check($early['reminders'] === 0, 'Fresh batch under 48h must not notify millingReadyWatch');

        // Backdate started_at & expected_end past 48h
        DB::exec("UPDATE milling_batches SET started_at = clock_timestamp() - interval '49 hours', expected_end = clock_timestamp() - interval '1 hour' WHERE id = ?", [$batchId]);
        $due = Automations::millingReadyWatch();
        $dueRepeat = Automations::millingReadyWatch();
        check($due['reminders'] === 1 && $dueRepeat['reminders'] === 0, '48h watch must notify once and stay idempotent');
        check((int)DB::value("SELECT count(*) FROM notifications WHERE kind = 'milling_batch_ready' AND link = ?", ["/milling/$batchId"]) === 1,
            'Expected one milling_batch_ready notification');

        // Store role cannot snooze milling ready alert
        $storeLogin = makeTempUser('store');
        $salesLogin = makeTempUser('sales');
        $managerLogin = makeTempUser('manager');

        Auth::actAs($storeLogin);
        refused(fn() => Stock::snoozeMillingReady($batchId, 6, Auth::user()), 403);

        // Mill supervisor can snooze for 6 hours -> hides from needs_you & resets notification when snooze expires
        Auth::actAs('mill');
        $snoozed = Stock::snoozeMillingReady($batchId, 6, Auth::user());
        check(($snoozed['hours'] ?? 0) === 6 && !empty($snoozed['ready_snoozed_until']), 'Snooze should set ready_snoozed_until');
        $needsWhileSnoozed = array_filter(DataSets::read('needs_you', [])['result']['items'], fn($i) => ($i['kind'] ?? '') === 'milling_ready' && (int)$i['batch_id'] === $batchId);
        check(empty($needsWhileSnoozed), 'Snoozed milling batch must be suppressed in Needs You until snooze expires');

        // Advance past snooze expiry -> re-surfaces in Needs You, Briefing, and re-alerts once
        DB::exec("UPDATE milling_batches SET ready_snoozed_until = clock_timestamp() - interval '10 minutes' WHERE id = ?", [$batchId]);
        $needsAfterSnooze = array_filter(DataSets::read('needs_you', [])['result']['items'], fn($i) => ($i['kind'] ?? '') === 'milling_ready' && (int)$i['batch_id'] === $batchId);
        check(count($needsAfterSnooze) === 1, 'Expired snooze milling batch must re-surface in Needs You');
        $reWatch1 = Automations::millingReadyWatch();
        $reWatch2 = Automations::millingReadyWatch();
        check($reWatch1['reminders'] === 1 && $reWatch2['reminders'] === 0, 'Expired snooze must trigger one fresh reminder and remain idempotent');

        // Yield proposal & Agent read_data(milling_yield_proposal) & ScriptedProvider routing
        $prop = Stock::yieldProposal($batchId);
        check(($prop['input_kg'] ?? 0) === 1000.0 && count($prop['rows']) === 6 && ($prop['defaults']['dal'] ?? 0) === 760.0
            && ($prop['total_suggested_kg'] ?? 0) === 1000.0 && ($prop['is_ready'] ?? false) === true,
            'yieldProposal must pre-fill all 6 standard categories summing to input_kg=1000');

        $ds = DataSets::read('milling_yield_proposal', ['id' => $batchId]);
        check(($ds['card']['type'] ?? '') === 'milling_yield_box' && ($ds['result']['defaults']['dal'] ?? 0) === 760.0,
            'DataSets milling_yield_proposal must return milling_yield_box card');

        $sp = new ScriptedProvider();
        $spReply = $sp->chat([], ['tools' => [['name' => 'read_data']], 'messages' => [['parts' => [['text' => "Finish milling batch $batchId yield box"]]]]], '');
        check(($spReply['tool_calls'][0]['name'] ?? '') === 'read_data' && ($spReply['tool_calls'][0]['args']['dataset'] ?? '') === 'milling_yield_proposal',
            'ScriptedProvider should route finish milling yield prompt to milling_yield_proposal');

        // Sales role cannot read milling_yield_proposal
        Auth::actAs($salesLogin);
        refused(fn() => DataSets::read('milling_yield_proposal', ['id' => $batchId]), 403);

        // Manager edits slightly and finishes milling using pre-filled defaults -> posts FG stock & Processing voucher
        Auth::actAs($managerLogin);
        $edited = $prop['defaults'];
        $edited['dal'] = 755.0;
        $edited['dust'] = round($edited['dust'] + 5.0, 3);
        $finished = Stock::finishMilling($batchId, $edited, 'screen');
        check(($finished['batch']['status'] ?? '') === 'done' && ($finished['dal_pct'] ?? 0) === 75.5,
            'finishMilling with edited yield box weights should close batch at 75.5% dal');
        $fgDalItem = (int)DB::value("SELECT item_id FROM yield_standards WHERE output_kind = 'dal'");
        $fgBal = Stock::available($fgDalItem, (int)$prop['fg_godown_id'], 'finished');
        check((float)$fgBal['kg'] >= 755.0, 'Finished goods godown must receive 755 kg dal stock');

        // After finish, batch no longer shows in Needs You milling_ready
        $needsPostFinish = array_filter(DataSets::read('needs_you', [])['result']['items'], fn($i) => ($i['kind'] ?? '') === 'milling_ready' && (int)$i['batch_id'] === $batchId);
        check(empty($needsPostFinish), 'Completed batch must leave Needs You');
    },
];

$failed = 0;
Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
try {
    foreach (['auto_accept_when_all_match' => false, 'proforma_kg_tolerance_kg' => 2, 'rate_tolerance_per_kg' => 0,
        'weight_shortage_tolerance_kg' => 50, 'weight_shortage_tolerance_pct' => 0.5, 'ocr_min_confidence' => 0.7,
        'mill_lat' => 10, 'mill_lng' => 77, 'gps_max_km_from_mill' => 2] as $key => $val) {
        DB::exec('UPDATE rules SET value = ?::jsonb WHERE key = ?', [json_encode($val, JSON_THROW_ON_ERROR), $key]);
    }
    Rules::forget();
    foreach ($scenarios as $name => $fn) {
        $pdo->exec('SAVEPOINT track_b_case');
        try {
            $fn();
            echo "PASS $name\n";
        } catch (Throwable $e) {
            $failed++;
            echo "FAIL $name — {$e->getMessage()}\n";
        } finally {
            $pdo->exec('ROLLBACK TO SAVEPOINT track_b_case');
            $pdo->exec('RELEASE SAVEPOINT track_b_case');
            Auth::actAs('owner');
            Rules::forget();
        }
    }
} finally {
    $pdo->rollBack();
}
exit($failed ? 1 : 0);
