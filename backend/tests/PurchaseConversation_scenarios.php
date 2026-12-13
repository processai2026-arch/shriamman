<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Agent;
use App\Ai\LiveVoice;
use App\Ai\PurchaseConversation;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Books;
use App\Domain\Ledgers;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\PurchaseDeliverySchedule;

// Run against a disposable, freshly migrated database. No model provider is called.
if (env('APP_ENV') === 'production') throw new RuntimeException('Use a disposable test database.');

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function rejected(callable $call, int $status): void
{
    try {
        $call();
    } catch (HttpError $e) {
        check($e->status === $status, "Expected HTTP $status, got {$e->status}: {$e->getMessage()}");
        return;
    }
    throw new RuntimeException("Expected HTTP $status");
}

function chat(): int
{
    return DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Synthetic purchase chat', 'approval_mode' => 'auto']);
}

function tool(int $cid, string $name, array $args, string $words = ''): array
{
    [$result, $card, $action] = Agent::runTool($name, $args, $cid, 'agent', $words);
    check($action === isset($card['token']), 'Action and card token disagree');
    check(!isset($card['token']) || !str_contains(json_encode($result), $card['token']), 'Token leaked to model');
    return ($card ?? []) + ['result' => $result];
}

function tokenCount(int $cid): int
{
    return (int)DB::value('SELECT count(*) FROM ai_confirm_tokens WHERE conversation_id = ?', [$cid]);
}

function item(string $commodity, string $grade = 'FAQ'): array
{
    $name = "Synthetic $grade $commodity " . bin2hex(random_bytes(3));
    $id = DB::insert('stock_items', ['name' => $name, 'kind' => 'raw', 'commodity' => $commodity, 'grade' => $grade, 'pack_kg' => 50,
        'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
    return ['id' => $id, 'name' => $name];
}

function supplier(): array
{
    return Ledgers::create(['name' => 'Fixture Town - Synthetic Supplier ' . bin2hex(random_bytes(3)), 'group' => 'Sundry Creditors']);
}

function order(array $supplier, array $item, string $date, float $quantity = 120000): array
{
    return Purchase::create(['party_ledger_id' => (int)$supplier['id'], 'item_id' => (int)$item['id'], 'order_date' => $date,
        'qty_kg' => $quantity, 'rate_input' => 9050, 'rate_unit' => 'qtl', 'delivery_place' => 'theni', 'payment_terms' => 'credit']);
}

function books(): array
{
    return DB::one('SELECT (SELECT count(*) FROM vouchers) AS vouchers,
        (SELECT count(*) FROM voucher_entries) AS entries, (SELECT count(*) FROM stock_moves) AS stock');
}

function live(int $cid): array
{
    DB::exec("UPDATE rules SET value = 'true' WHERE key = 'live_voice_enabled'");
    $id = DB::value('SELECT gen_random_uuid()');
    DB::insert('ai_live_sessions', ['id' => $id, 'conversation_id' => $cid, 'user_role' => Auth::user()['role'],
        'model_id' => DB::value('SELECT min(id) FROM ai_models'), 'prices' => ['label' => 'Synthetic'],
        'expires_at' => date('c', time() + 900)], false);
    return ['conversation_id' => $cid, 'session_id' => $id];
}

function liveTool(array $session, string $id, string $name, array $args, string $words = ''): array
{
    $response = LiveVoice::tool($session + ['id' => $id, 'name' => $name, 'args' => $args, 'user_words' => $words]);
    if (isset($response['card']['token'])) check(!str_contains(json_encode($response['result']), $response['card']['token']), 'Talk leaked a token to the model');
    return $response;
}

function spoken(array $session, string $id, string $words): array
{
    return LiveVoice::confirm($session + ['id' => $id, 'spoken' => $words]);
}

$pdo = DB::pdo();
$pdo->beginTransaction();
$failures = 0;
try {
    $suffix = bin2hex(random_bytes(4));
    $owner = "purchase_owner_$suffix";
    $mill = "purchase_mill_$suffix";
    $sales = "purchase_sales_$suffix";
    foreach ([$owner => 'owner', $mill => 'mill', $sales => 'sales'] as $login => $role) {
        DB::insert('users', ['name' => 'Synthetic test user', 'login' => $login, 'role' => $role, 'password_hash' => 'disabled-test-login']);
    }
    Auth::actAs($owner);
    $scenario = function (string $name, callable $run) use ($owner, &$failures): void {
        DB::exec('SAVEPOINT purchase_scenario');
        try {
            $run();
            echo "PASS $name\n";
        } catch (Throwable $e) {
            $failures++;
            echo "FAIL $name. {$e->getMessage()}\n";
        } finally {
            DB::exec('ROLLBACK TO SAVEPOINT purchase_scenario');
            DB::exec('RELEASE SAVEPOINT purchase_scenario');
            Auth::actAs($owner);
        }
    };

    $scenario('A new zero-balance supplier is found by name when opening a purchase', function () {
        $alias = 'Company Z ' . bin2hex(random_bytes(3));
        $before = books();
        $supplier = Ledgers::create(['name' => "Fixture Town - $alias", 'group' => 'Sundry Creditors']);
        check((float)DB::value('SELECT balance FROM ledger_balances WHERE ledger_id = ?', [$supplier['id']]) === 0.0, 'Expected a newly created supplier with zero balance.');
        $cid = chat();
        $command = "Please create a new purchase order for $alias";
        // The model (here the built-in one) reads the request and starts the draft; the ERP resolves the supplier master.
        $result = Agent::message($cid, $command);
        $card = $result['workflow_card'];
        check($card['field'] === 'commodity' && array_column($card['draft_lines'], 1, 0)['Supplier'] === $supplier['name'],
            'Chat did not find the supplier master and advance to commodity.');
        [$found] = Agent::runTool('find_records', ['kind' => 'suppliers', 'query' => strtolower($alias)], $cid);
        check(array_column($found['records'], 'id') === [(int)$supplier['id']], 'Directory did not find the supplier independent of its transactions.');
        $voice = live(chat());
        $talk = liveTool($voice, 'new-order', 'draft_purchase_order', ['party' => $alias, 'start_new' => 'yes'], $command);
        check($talk['card']['field'] === 'commodity' && $talk['result']['supplier']['id'] === (int)$supplier['id']
            && $talk['result']['record_saved'] === false && $talk['result']['erp_state']['question']['field'] === 'commodity',
            'The explicit Talk request did not resolve the supplier to a draft.');
        // A wrong read is answered truthfully: the state shows no draft was started, so the model cannot claim one.
        $read = liveTool(live(chat()), 'read-by-mistake', 'read_data', ['dataset' => 'party_balances'], "Create new purchase orde for $alias");
        check(!$read['workflow'] && $read['result']['erp_state']['workflow'] === null, 'A read was reported as a purchase draft.');
        check(books() === $before && !DB::value('SELECT id FROM purchase_orders WHERE party_ledger_id = ?', [$supplier['id']]), 'Starting a draft created a purchase or touched the books.');
        Ledgers::create(['name' => "Other Place - $alias", 'group' => 'Sundry Creditors']);
        $ambiguous = Agent::message(chat(), "Create a PO for $alias")['workflow_card'];
        check($ambiguous['field'] === 'party' && count($ambiguous['choices']) === 2, 'Two supplier ledgers with the same name should require a choice.');
        $missing = Agent::message(chat(), 'Create a PO for Definitely Unknown Fixture Party')['workflow_card'];
        check($missing['field'] === 'party' && str_contains($missing['text'], 'supplier master'), 'Unknown supplier silently fell back to past transactions.');
    });

    $scenario('ERP directory searches only records visible to the current role', function () use ($mill) {
        $cid = chat();
        $stock = item('Fixture Directory Grain');
        foreach (['suppliers', 'customers', 'brokers', 'stock_items', 'godowns', 'purchase_orders', 'lorries',
            'sales_orders', 'vouchers', 'milling_batches', 'documents'] as $kind) {
            [$results] = Agent::runTool('find_records', ['kind' => $kind], $cid);
            check(count($results['records']) <= 20, "Unexpected search response for $kind.");
        }
        [$items, $card] = Agent::runTool('find_records', ['kind' => 'stock_items', 'query' => $stock['name']], $cid);
        check($items['records'][0]['id'] === (int)$stock['id'] && $card['row_links'][0] === "/inventory/items/{$stock['id']}",
            'Stock search did not link to the matching record.');
        Auth::actAs($mill);
        rejected(fn() => Agent::runTool('find_records', ['kind' => 'vouchers'], $cid), 403);
        rejected(fn() => Agent::runTool('find_records', ['kind' => 'sales_orders'], $cid), 403);
    });

    $scenario('1. Chat collects actual terms across turns and alters an unsaved proposal', function () {
        $party = supplier();
        $item = item('syntheticchat');
        $cid = chat();
        $name = 'draft_purchase_order';
        $first = tool($cid, $name, ['party' => $party['name'], 'commodity' => $item['name'], 'qty_input' => 120,
            'qty_unit' => 'ton', 'rate_input' => 9050]);
        check($first['field'] === 'rate_unit' && tokenCount($cid) === 0, 'Incomplete order minted an action');
        $rate = Agent::message($cid, 'rate_unit: qtl');
        check($rate['message']['cards'][0]['field'] === 'delivery_place', 'Chat follow-up lost prior terms');
        $eta = tool($cid, $name, ['delivery_place' => 'spot', 'spot_location' => 'Fixture camp']);
        check($eta['field'] === 'eta' && tokenCount($cid) === 0, 'Missing ETA produced an action');
        $terms = ['delivery_from' => '2026-12-12', 'delivery_to' => '2026-12-15', 'payment_terms' => 'advance',
            'advance_terms' => '50000 before loading', 'cd_percent' => 2, 'skip' => 'broker,note'];
        $ready = tool($cid, $name, $terms, 'Advance 50000 before loading, CD 2%. Skip broker and note.');
        $changed = Agent::message($cid, 'Alter qty to 110 tonnes')['message']['cards'][0];
        rejected(fn() => Agent::execute($ready['token']), 409);
        check(array_column($changed['lines'], 1, 0)['Order quantity'] === '110 t', 'Alter did not replace reviewed quantity');
        $approved = Agent::message($cid, 'Yes');
        check($approved['message']['cards'][0]['type'] === 'checklist', 'Typed Yes did not return a checklist');
        $saved = Agent::execute($changed['token'], ['qty_kg' => 1, 'party_ledger_id' => 1]);
        $po = $saved['po'];
        check($approved['destination'] === '/purchase/deals/' . $po['id'], 'Typed approval did not return the saved deal page');
        check((float)$po['qty_kg'] === 110000.0 && (float)$po['rate_per_kg'] === 90.5 && $po['rate_unit'] === 'qtl', 'Saved quantity or explicit price unit differs from review');
        check($po['delivery_from'] === '2026-12-12' && $po['delivery_to'] === '2026-12-15' && $po['spot_location'] === 'Fixture camp'
            && str_contains($po['note'], '50000 before loading') && (float)$po['cd_percent'] === 2.0, 'Agreement terms were dropped');
        check((int)DB::value('SELECT count(*) FROM purchase_orders WHERE party_ledger_id = ?', [$party['id']]) === 1, 'Retry duplicated the deal');
    });

    $scenario('2. Supplier questions require explicit optional answers and grounded identifiers', function () {
        $item = item('syntheticvendor');
        $cid = chat();
        $session = live($cid);
        $party = 'Synthetic New Supplier ' . bin2hex(random_bytes(3));
        $name = 'draft_vendor';
        $purchase = tool($cid, 'draft_purchase_order', ['party' => $party, 'commodity' => $item['name'], 'qty_kg' => 5000,
            'rate_input' => 90, 'rate_unit' => 'kg', 'delivery_place' => 'theni', 'eta' => 'multiple_lorries',
            'payment_terms' => 'credit', 'credit_days' => 14, 'cd_percent' => 0, 'skip' => 'broker,note,advance_terms'],
            'Skip the broker, note and advance terms.');
        check($purchase['field'] === 'party' && tokenCount($cid) === 0, 'Unknown supplier issued a purchase token');
        $vendor = ['name' => $party, 'place' => 'Fixture Town', 'gst_status' => 'registered', 'gstin' => '99ZZZZZ9999Z9Z9'];
        $unheard = liveTool($session, 'vendor-unheard', $name, $vendor);
        check($unheard['card']['field'] === 'gstin' && $unheard['voice_confirmation'] === null, 'Invented GSTIN was accepted');
        $phone = liveTool($session, 'vendor-gst', $name, ['gstin' => $vendor['gstin'], 'skip' => 'pan,phone,email'], "GSTIN {$vendor['gstin']}. Skip PAN.");
        check($phone['card']['field'] === 'phone' && tokenCount($cid) === 0, 'Unstated optional skips were accepted');
        $email = liveTool($session, 'vendor-phone', 'purchase_answer', [], 'Phone: 6000000000');
        check($email['card']['field'] === 'email', 'The Live card answer did not update the shared workflow');
        $optional = liveTool($session, 'vendor-optional', $name, ['skip' => 'email,state_name'], 'Skip email.');
        check($optional['card']['field'] === 'address' && $optional['card']['skip'], 'Optional postal address was not asked');
        $invented = liveTool($session, 'vendor-invented-address', $name, ['address' => 'Invented address'], 'I will check it.');
        check($invented['card']['field'] === 'address' && !$invented['voice_confirmation'], 'Invented postal address was accepted');
        $address = '12 Synthetic Lane, Fixture District 000001';
        $postal = Agent::message($cid, "Postal address: $address")['message']['cards'][0];
        check($postal['field'] === 'state_name' && $postal['skip'], 'Optional state was not asked');
        check(!str_contains(DB::value("SELECT masked_content FROM ai_messages WHERE conversation_id = ? AND role = 'user' ORDER BY id DESC LIMIT 1", [$cid]), $address),
            'Postal address leaked to chat model history');
        $state = 'Tamil Nadu';
        $stateReply = liveTool($session, 'vendor-state', 'purchase_answer', [], "State: $state");
        check($stateReply['card']['field'] === 'opening_balance', 'Opening balance was not asked');
        $side = liveTool($session, 'vendor-opening', $name, ['opening_balance' => 300], 'Opening is 300.');
        check($side['card']['field'] === 'opening_side' && tokenCount($cid) === 0, 'Opening Dr/Cr was assumed');
        $vendorReady = liveTool($session, 'vendor-ready', $name, ['opening_side' => 'cr'], 'Credit.');
        rejected(fn() => spoken($session, 'vendor-ready', 'yes if needed'), 422);
        $approved = spoken($session, 'vendor-ready', 'Confirm vendor.');
        check($approved['resume_purchase'] && isset($approved['card']['token']), 'Supplier approval did not resume the pending order');
        $ledger = DB::one('SELECT * FROM ledgers WHERE name = ?', ["Fixture Town - $party"]);
        check($ledger['gstin'] === $vendor['gstin'] && $ledger['pan'] === null && $ledger['email'] === null
            && $ledger['phone'] === '6000000000' && $ledger['address'] === $address && $ledger['state_name'] === $state
            && (float)$ledger['opening_balance'] === -300.0, 'Supplier approval persisted incorrect terms');
        $fields = array_column($vendorReady['card']['lines'], 1, 0);
        check($fields['Postal address'] === $address && $fields['State'] === $state, 'The owner card did not show the postal details');
        foreach (['6000000000', $address, $state] as $private) {
            check(!str_contains(json_encode($vendorReady['result']), $private), 'Private supplier data was included in the voice review');
        }
        LiveVoice::end($session + ['transcript' => [
            ['role' => 'user', 'text' => "State: $state"], ['role' => 'tool', 'id' => 'vendor-state'],
        ]]);
        $masked = DB::value("SELECT masked_content FROM ai_messages WHERE conversation_id = ? AND role = 'user' AND content = ?", [$cid, "State: $state"]);
        check($masked === PurchaseConversation::VENDOR_POSTAL_REPLY_MASK, 'The typed Live state answer leaked to chat model history');
        $po = Agent::execute($approved['card']['token'])['po'];
        check(str_contains($po['note'], 'Multiple lorries') && (int)$po['credit_days'] === 14 && $po['delivery_from'] === null, 'Multiple-lorry ETA or credit terms were lost');
    });

    $scenario('Supplier postal fields can each be skipped and ledger creation validates submitted values', function () {
        $cid = chat();
        $name = 'Postal Skip Supplier';
        $first = tool($cid, 'draft_vendor', ['name' => $name, 'place' => 'Fixture Town', 'gst_status' => 'unregistered',
            'skip' => 'pan,phone,email,opening_balance'], 'Skip PAN, phone, email and opening balance.');
        check($first['field'] === 'address', 'Postal address was assumed or skipped');
        $next = Agent::message($cid, 'Postal address: skip')['message']['cards'][0];
        check($next['field'] === 'state_name' && !isset($next['token']), 'Skipping address also skipped state');
        $ready = Agent::message($cid, 'State: skip')['message']['cards'][0];
        Agent::execute($ready['token']);
        $ledger = DB::one('SELECT address, state_name FROM ledgers WHERE name = ?', ["Fixture Town - $name"]);
        check($ledger === ['address' => null, 'state_name' => null], 'Skipped postal fields were populated');
        $input = ['name' => 'Screen Postal Fixture', 'group' => 'Sundry Creditors'];
        rejected(fn() => Ledgers::create($input + ['address' => str_repeat('x', 501)]), 422);
        rejected(fn() => Ledgers::create($input + ['state_name' => ['Tamil Nadu']]), 422);
        rejected(fn() => Ledgers::create($input + ['state_name' => str_repeat('x', 121)]), 422);
        $direct = Ledgers::create($input + ['address' => "  5 Synthetic Road\nFixture City  ", 'state_name' => ' Tamil Nadu ']);
        check($direct['address'] === "5 Synthetic Road\nFixture City" && $direct['state_name'] === 'Tamil Nadu', 'Ledger creation dropped or altered postal details');
    });

    $scenario('3. Approved revision preserves captured draft status and negotiated history', function () {
        $party = supplier();
        $item = item('syntheticrevision');
        $po = order($party, $item, '2026-12-10');
        $cid = chat();
        $name = 'draft_purchase_revision';
        $args = ['ref_no' => (int)$po['ref_no'], 'qty_kg' => 125000, 'rate_input' => 91.25, 'rate_unit' => 'kg'];
        check(tool($cid, $name, $args)['field'] === 'reason' && tokenCount($cid) === 0, 'Revision without a reason was runnable');
        $review = tool($cid, $name, ['reason' => 'Supplier renegotiated']);
        check((float)Purchase::get((int)$po['id'])['qty_kg'] === 120000.0, 'Proposal updated the order');
        $updated = Agent::execute($review['token'])['po'];
        check((float)$updated['qty_kg'] === 125000.0 && (float)$updated['rate_per_kg'] === 91.25
            && in_array('Supplier renegotiated', array_column($updated['revisions'], 'reason'), true), 'Domain revision history missing');
        $doc = DB::insert('documents', ['doc_type' => 'voice_note', 'mime' => 'audio/webm', 'file_path' => 'synthetic-no-file',
            'sha256' => hash('sha256', random_bytes(16)), 'status' => 'read']);
        $draft = Purchase::createCapturedDraft(['party_ledger_id' => (int)$party['id'], 'item_id' => $item['id'],
            'qty_kg' => 120000, 'rate_input' => 9050, 'rate_unit' => 'qtl', 'order_date' => '2026-12-11'], $doc, 0, 'voice');
        $review = tool($cid, $name, ['ref_no' => (int)$draft['ref_no'], 'qty_kg' => 115000, 'reason' => 'Correct call quantity']);
        $edited = Agent::execute($review['token'])['po'];
        check($edited['status'] === 'draft' && (float)$edited['qty_kg'] === 115000.0, 'Revision opened the stored draft');
        DB::update('purchase_orders', (int)$po['id'], ['status' => 'settled']);
        check(tool($cid, $name, $args + ['reason' => 'Too late'])['field'] === 'ref_no', 'Settled order accepted a revision');
    });

    $scenario('4. Quantity-first chat resolves FAQ urad and selects the oldest eligible order', function () {
        DB::exec("UPDATE stock_items SET is_active = false WHERE kind = 'raw' AND lower(commodity) = 'urad'");
        $item = item('urad');
        item('urad', 'SQ');
        $owner = supplier();
        order($owner, $item, '2026-12-01', 10000);
        $old = order($owner, $item, '2026-12-02');
        $new = order($owner, $item, '2026-12-03');
        $cid = chat();
        $first = Agent::message($cid, 'I am receiving 30 tonnes of FAQ urad')['message']['cards'][0];
        $initialLines = array_column($first['lines'], 1, 0);
        check($initialLines['Ref'] === (string)$old['ref_no'] && $initialLines['Ordered'] === '120 t' && $initialLines['Receiving'] === '30 t'
            && !isset($initialLines['Delivery for this lorry']),
            'Quantity-first confirmation did not match the eligible order and weight.');
        $loadsBefore = (int)DB::value('SELECT count(*) FROM loads');
        $selected = Agent::execute($first['token']);
        check(!isset($selected['destination']), 'Order selection navigated before a lorry was saved');
        check($selected['card']['field'] === 'vehicle_no' && (int)DB::value('SELECT count(*) FROM loads') === $loadsBefore,
            'Order selection did not keep the receipt pending registration.');
        tool($cid, 'draft_lorry_arrival', ['vehicle_no' => 'ZZ99PX1001']);
        $delivery = tool($cid, 'draft_lorry_arrival', ['proforma_no' => 'SYNTH-ARRIVAL', 'delivery_place' => 'theni'], 'Proforma SYNTH-ARRIVAL.');
        check($delivery['field'] === 'delivery_place' && !isset($delivery['token']) && str_contains($delivery['text'], 'ZZ99PX1001'),
            'The assistant assumed the delivery terms from the default');
        $review = Agent::message($cid, 'Delivery place: Theni delivery')['message']['cards'][0];
        $lines = array_column($review['lines'], 1, 0);
        check($lines['Ref'] === (string)$old['ref_no'] && $lines['Ordered'] === '120 t'
            && $lines['Received on this lorry'] === '30 t' && $lines['Remaining after this lorry'] === '90 t'
            && $lines['Delivery for this lorry'] === 'Theni delivery', 'Approval did not retain the actual weight and confirmed terms');
        $override = tool($cid, 'draft_lorry_arrival', ['ref_no' => (int)$new['ref_no']]);
        check($override['field'] === 'delivery_place' && str_contains($override['text'], "Ref {$new['ref_no']}"), 'Changed Ref reused stale delivery confirmation');
        rejected(fn() => Agent::execute($review['token']), 409);
        PurchaseDeliverySchedule::addPlans((int)$new['id'], [
            ['expected_from' => '2026-12-12', 'qty_kg' => 30000],
            ['expected_from' => '2026-12-19', 'qty_kg' => 30000],
        ]);
        $question = tool($cid, 'draft_lorry_arrival', []);
        check($question['field'] === 'delivery_plan_no' && count($question['choices']) === 3, 'Multiple plans did not ask for a lorry.');
        $planned = Agent::message($cid, $question['choices'][1])['message']['cards'][0];
        check($planned['field'] === 'delivery_place', 'Linking a plan silently answered the delivery question');
        $chosen = Agent::message($cid, 'Spot delivery')['message']['cards'][0];
        check(str_starts_with(array_column($chosen['lines'], 1, 0)['Link planned lorry'], '2 ·'), 'Selected plan was not shown for confirmation.');
        $before = books();
        $result = Agent::execute($chosen['token']);
        check($result['card']['load']['status'] === 'arriving' && books() === $before, 'Arrival posted a voucher or stock');
        check((int)DB::value('SELECT po_id FROM loads WHERE id = ?', [$result['card']['load']['id']]) === (int)$new['id'], 'Lorry attached to the wrong order');
        check((int)DB::value('SELECT actual_load_id FROM purchase_delivery_schedule WHERE po_id = ? AND plan_no = 2', [$new['id']])
            === (int)$result['card']['load']['id'], 'The confirmed actual lorry did not close the selected plan.');
    });

    $scenario('5. Candidate parties, unknown catalog entries and insufficient quantity remain questions', function () {
        $item = item('syntheticarrival');
        $first = supplier();
        $second = supplier();
        order($first, $item, '2026-12-01');
        $target = order($second, $item, '2026-12-03');
        $cid = chat();
        $name = 'draft_lorry_arrival';
        $loading = ['commodity' => $item['name'], 'theni_net_kg' => 30000, 'vehicle_no' => 'ZZ99PX1002', 'proforma_no' => 'SYNTH-CANDIDATES'];
        $multi = tool($cid, $name, $loading, 'Proforma SYNTH-CANDIDATES.');
        check($multi['field'] === 'vendor' && count($multi['choices']) === 2 && tokenCount($cid) === 0, 'Distinct suppliers did not require a real choice');
        check(tool($cid, $name, ['vendor' => 'Imaginary supplier'])['field'] === 'vendor' && tokenCount($cid) === 0, 'Unknown vendor fell back to a guessed choice');
        $ready = tool($cid, $name, ['vendor' => $second['name'], 'delivery_place' => 'theni'], 'Theni delivery. Proforma SYNTH-CANDIDATES.');
        check(array_column($ready['lines'], 1, 0)['Ref'] === (string)$target['ref_no'], 'Choice did not resolve to the eligible order');
        $large = tool($cid, $name, ['theni_net_kg' => 130000]);
        check($large['field'] === 'ref_no' && !isset($large['token']), 'Over-receipt remained runnable');
        rejected(fn() => Agent::execute($ready['token']), 409);
        check(tool($cid, $name, ['commodity' => 'Unknown synthetic commodity'])['field'] === 'commodity', 'Unknown commodity guessed an item');
    });

    $scenario('6. Phased receipt, competing reservations, shared spoken/manual approval and role/expiry checks', function () use ($owner, $mill, $sales) {
        $item = item('syntheticphase');
        $po = order(supplier(), $item, '2026-12-01');
        $name = 'draft_lorry_arrival';
        $args = ['ref_no' => (int)$po['ref_no'], 'vehicle_no' => 'ZZ99PX1003', 'theni_net_kg' => 30000];
        $before = books();
        Auth::actAs($sales);
        $salesChat = chat();
        rejected(fn() => tool($salesChat, $name, $args), 403);
        Auth::actAs($mill);
        $cid = chat();
        $session = live($cid);
        $incomplete = liveTool($session, 'need-evidence', $name, $args);
        check($incomplete['card']['field'] === 'proforma_no' && $incomplete['voice_confirmation'] === null && tokenCount($cid) === 0, 'Incomplete spoken receipt exposed approval');
        $waiting = liveTool($session, 'await-documents', $name, ['evidence' => 'await'], 'Await evidence.');
        check($waiting['card']['field'] === 'delivery_place' && !$waiting['voice_confirmation'], 'Awaiting evidence skipped delivery confirmation');
        $ready = liveTool($session, 'await', 'purchase_answer', [], 'Delivery place: Theni delivery');
        $same = liveTool($session, 'await', 'purchase_answer', [], 'Delivery place: Theni delivery');
        check($same == $ready, 'Live tool retry has changed the token');
        rejected(fn() => spoken($session, 'await', 'confirm purchase order'), 422);
        $token = $ready['card']['token'];
        Auth::actAs($owner);
        rejected(fn() => Agent::execute($token), 403);
        Auth::actAs($mill);
        $otherChat = chat();
        $competing = tool($otherChat, $name, ['ref_no' => (int)$po['ref_no'], 'vehicle_no' => 'ZZ99PX1004',
            'theni_net_kg' => 100000, 'proforma_no' => 'SYNTH-COMPETE', 'delivery_place' => 'theni'], 'Theni delivery. Proforma SYNTH-COMPETE.');
        $manually = Agent::execute($token);
        $voice = spoken($session, 'await', 'Confirm arrival.');
        check($manually['card'] == $voice['card'] && $voice == spoken($session, 'await', 'confirm arrival'), 'Talk and manual approval do not share an idempotent result');
        $loadId = $voice['card']['load']['id'];
        $row = DB::one('SELECT * FROM loads WHERE id = ?', [$loadId]);
        check($row['proforma_no'] === null && (float)$row['theni_net_kg'] === 30000.0 && $row['status'] === 'arriving'
            && books() === $before, 'Awaiting-evidence save fabricated data or posted books');
        check(!isset($voice['card']['load']['bill_amount']), 'Mill received money fields');
        rejected(fn() => Agent::execute($competing['token']), 409);
        check(DB::value('SELECT used_at FROM ai_confirm_tokens WHERE token = ?', [$competing['token']]) === null, 'Failed approval consumed the retry token');
        $attach = liveTool($session, 'attach-proof', $name, ['proforma_no' => 'SYNTH-LATER'], 'Proforma is SYNTH-LATER.');
        check($attach['card']['field'] === 'evidence' && str_ends_with($attach['card']['link'], '/' . $loadId)
            && $attach['voice_confirmation'] === null, 'Later evidence was not handed off to the same lorry');
        $expiry = tool(chat(), $name, ['ref_no' => (int)$po['ref_no'], 'vehicle_no' => 'ZZ99PX1005',
            'theni_net_kg' => 1000, 'proforma_no' => 'SYNTH-EXPIRED', 'delivery_place' => 'theni'], 'Theni delivery. Proforma SYNTH-EXPIRED.');
        DB::exec("UPDATE ai_confirm_tokens SET expires_at = clock_timestamp() - interval '1 second' WHERE token = ?", [$expiry['token']]);
        rejected(fn() => Agent::execute($expiry['token']), 410);
    });

    $scenario('7. Exact spoken No closes a draft and a complete existing lorry is reused', function () {
        $item = item('syntheticretry');
        $po = order(supplier(), $item, '2026-12-01');
        $vehicle = 'ZZ99PX1006';
        $proforma = 'SYNTH-REPLAY';
        $load = Loads::create((int)$po['id'], ['vehicle_no' => $vehicle, 'proforma_no' => $proforma, 'theni_net_kg' => 30000]);
        $session = live(chat());
        $args = ['ref_no' => (int)$po['ref_no'], 'vehicle_no' => $vehicle, 'proforma_no' => $proforma, 'theni_net_kg' => 30000, 'delivery_place' => 'spot'];
        $draft = liveTool($session, 'reject', 'draft_lorry_arrival', $args, 'Spot delivery.');
        $no = spoken($session, 'reject', 'No.');
        check($no['declined'] && $no == spoken($session, 'reject', 'no'), 'Voice decline was not idempotent');
        rejected(fn() => Agent::execute($draft['card']['token']), 409);
        liveTool($session, 'accept', 'draft_lorry_arrival', $args, 'Spot delivery.');
        $save = spoken($session, 'accept', 'confirm arrival');
        check((int)$save['card']['load']['id'] === (int)$load['id']
            && (int)DB::value('SELECT count(*) FROM loads WHERE po_id = ?', [$po['id']]) === 1, 'Existing arrival was duplicated');
        check(Loads::get((int)$load['id'])['delivery_place'] === 'spot' && Purchase::get((int)$po['id'])['delivery_place'] === 'theni',
            'Changing actual delivery affected the order default or failed to affect the original lorry');
        $repeat = tool(chat(), 'draft_lorry_arrival', $args, 'Spot delivery.');
        Agent::execute($repeat['token']);
        check((int)DB::value("SELECT count(*) FROM audit_log WHERE entity = 'load' AND entity_id = ? AND action = 'confirm arrival delivery'", [$load['id']]) === 1,
            'Reconfirming identical delivery terms repeated the audit entry');
    });

    $scenario('Changing the physical lorry or concurrently changing terms requires a fresh arrival review', function () {
        $po = order(supplier(), item('syntheticdeliveries'), '2026-12-01');
        $load = Loads::create((int)$po['id'], ['vehicle_no' => 'ZZ99PX1008', 'proforma_no' => 'SYNTH-TERMS', 'theni_net_kg' => 10000]);
        $args = ['ref_no' => (int)$po['ref_no'], 'vehicle_no' => $load['vehicle_no'], 'proforma_no' => $load['proforma_no'], 'theni_net_kg' => 10000];
        $name = 'draft_lorry_arrival';
        $cid = chat();
        $stale = tool($cid, $name, $args + ['delivery_place' => 'theni'], 'Theni delivery.');
        $spot = tool(chat(), $name, $args + ['delivery_place' => 'spot'], 'Spot delivery.');
        Agent::execute($spot['token']);
        rejected(fn() => Agent::execute($stale['token']), 409);
        check(Loads::get((int)$load['id'])['delivery_place'] === 'spot', 'A stale confirmation overwrote the lorry terms');
        $change = tool($cid, $name, ['vehicle_no' => 'ZZ99PX1009', 'proforma_no' => 'SYNTH-NEXT'], 'Proforma SYNTH-NEXT.');
        check($change['field'] === 'delivery_place' && !isset($change['token']), 'Another lorry inherited an earlier lorry’s explicit answer');
    });

    $scenario('Arrival approval reuses the same lorry when a proforma is attached during review', function () {
        $po = order(supplier(), item('syntheticattachduringreview'), '2026-12-01');
        $plate = 'ZZ99PX1010';
        $load = Loads::create((int)$po['id'], ['vehicle_no' => $plate, 'theni_net_kg' => 10000]);
        $args = ['ref_no' => (int)$po['ref_no'], 'vehicle_no' => $plate, 'evidence' => 'await', 'delivery_place' => 'spot'];
        $draft = tool(chat(), 'draft_lorry_arrival', $args, 'Spot delivery. Await evidence.');
        DB::update('loads', (int)$load['id'], ['proforma_no' => 'SYNTH-ATTACHED']);
        $saved = Agent::execute($draft['token']);
        check((int)$saved['card']['load']['id'] === (int)$load['id']
            && (int)DB::value('SELECT count(*) FROM loads WHERE po_id = ?', [$po['id']]) === 1, 'Attachment during review duplicated the lorry');
        check(Loads::get((int)$load['id'])['delivery_place'] === 'spot', 'The matched lorry missed the confirmed terms');
    });

    $scenario('8. Live purchase approvals post only the latest action and preserve the recorded payment', function () {
        $supplier = supplier();
        $po = order($supplier, item('syntheticapproval'), '2026-12-01');
        $bank = Books::ledgerId('Synthetic approval bank ' . bin2hex(random_bytes(3)), 'Bank Accounts');
        $load = Loads::create((int)$po['id'], ['vehicle_no' => 'ZZ99PX1007', 'theni_net_kg' => 30000], 'agent');
        $session = live(chat());
        $plan = liveTool($session, 'plan-draft', 'draft_purchase_plan', ['load_id' => (int)$load['id'],
            'disposition' => 'production', 'planned_on' => '2026-12-12']);
        check($plan['voice_confirmation'] === 'confirm material plan', 'Material plan has no spoken confirmation.');
        $before = books();
        $document = DB::insert('documents', ['doc_type' => 'supplier_payment_voucher', 'file_path' => 'synthetic/payment.pdf',
            'mime' => 'application/pdf', 'sha256' => hash('sha256', 'synthetic payment'), 'status' => 'read',
            'confidence' => 0.97, 'uploaded_by' => Auth::id(),
            'fields' => ['vendor' => $supplier['name'], 'amount' => 30000, 'paid_on' => '2026-12-11',
                'reference' => 'SYNTH-PAY', 'payment_kind' => 'advance']]);
        DB::exec("INSERT INTO ai_messages (conversation_id, role, content, attachments) VALUES (?, 'user', ?, ?::bigint[])",
            [$session['conversation_id'], 'Use this payment voucher.', DB::arr([$document])]);
        $payment = liveTool($session, 'payment-draft', 'draft_purchase_payment', [
            'document_id' => $document, 'bank_ledger_id' => $bank,
        ]);
        check($payment['voice_confirmation'] === 'confirm payment' && books() === $before, 'A draft payment changed the books.');
        rejected(fn() => spoken($session, 'plan-draft', 'confirm material plan'), 409);
        rejected(fn() => Agent::execute($plan['card']['token']), 409);
        $saved = spoken($session, 'payment-draft', 'confirm payment');
        check($saved == spoken($session, 'payment-draft', 'confirm payment'), 'Payment approval replay returned a different result.');
        check((int)books()['vouchers'] === (int)$before['vouchers'] + 1, 'Payment was missing or duplicated.');
        check((int)books()['stock'] === (int)$before['stock'], 'Payment changed stock.');
        check((bool)DB::value('SELECT 1 FROM purchase_payment_evidence WHERE document_id = ?', [$document]), 'Voucher evidence was not linked to the payment.');
    });
} finally {
    $pdo->rollBack();
}

exit($failures ? 1 : 0);
