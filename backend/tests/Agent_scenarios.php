<?php
declare(strict_types=1);

// Kynetropo Agent foundation: metadata, its checker, speech, ERP state, card history and full-system reads.
// Synthetic data only; everything rolls back.

use App\Ai\Agent;
use App\Ai\AgentEval;
use App\Ai\AgentState;
use App\Ai\CorrectionFlow;
use App\Ai\DataSets;
use App\Ai\EntityReader;
use App\Ai\Meta;
use App\Ai\PurchaseConversation;
use App\Ai\PurchaseRules;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Router;
use App\Domain\Ledgers;

require __DIR__ . '/../src/bootstrap.php';

function check(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function refusal(callable $run, int $status, string $words = ''): void
{
    try {
        $run();
    } catch (HttpError $e) {
        check($e->status === $status && str_contains($e->getMessage(), $words), "Expected $status '$words', got {$e->status} {$e->getMessage()}");
        return;
    }
    throw new RuntimeException("Expected refusal $status '$words'");
}

function conversation(): int
{
    return DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Synthetic agent check', 'approval_mode' => 'manual']);
}

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
$failures = 0;
$scenario = function (string $name, callable $run) use (&$failures): void {
    DB::exec('SAVEPOINT agent_scenario');
    try {
        $run();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL $name. {$e->getMessage()}\n";
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT agent_scenario');
        DB::exec('RELEASE SAVEPOINT agent_scenario');
        Auth::actAs('owner');
    }
};

try {
    $scenario('1. The metadata files are consistent with the code and generate every agent tool', function () {
        $problems = Meta::check();
        check($problems === [], 'Metadata problems: ' . implode(' | ', $problems));
        $tools = Agent::tools();
        $names = array_column($tools, 'name');
        check(count($names) === count(array_unique($names)) && in_array('read_data', $names, true) && in_array('find_records', $names, true),
            'Tool names are duplicated or a read tool is missing.');
        check(count($tools) <= 20, 'More than 20 tools are exposed to the model at once.');
        foreach (Meta::workflows() as $tool => $w) {
            foreach (Meta::tool($tool)['schema']['properties'] as $field => $p) {
                check(trim((string)($p['description'] ?? '')) !== '', "$tool.$field has no description for the model.");
            }
            // Every catalogued tool reaches its handler: a call with no values asks, refuses or reads, but is never unknown.
            try {
                Agent::runTool($tool, [], conversation(), 'agent', '');
            } catch (HttpError $e) {
                check(!str_contains($e->getMessage(), 'Unknown'), "$tool has no handler: {$e->getMessage()}");
            } catch (TypeError|ValueError) {
            }
        }
        check(Meta::roles('send_supplier_claim') === ['owner'] && in_array('mill', Meta::roles('record_lorry_arrival'), true)
            && Meta::phrase('create_vendor') === 'confirm vendor' && Meta::toolFor('post_lorry') === 'post_lorry', 'Actions, roles or phrases changed.');
        $pan = Meta::tool('draft_vendor')['schema']['properties']['pan']['description'];
        check(str_contains($pan, '5 letters, 4 digits, 1 letter') && str_contains($pan, 'Optional'), 'The PAN format and optionality do not reach the model.');
        check(Meta::tool('draft_vendor')['schema']['properties']['skip']['items']['enum'] === Meta::optional('draft_vendor'), 'Skip is not limited to optional fields.');
    });

    $scenario('2. The checker catches a broken metadata edit before it can ship', function () {
        $all = Meta::all();
        $broken = $all;
        $wf = &$broken['workflows']['workflows'];
        $wf['draft_vendor']['approval_phrase'] = 'confirm purchase order';
        $wf['draft_vendor']['fields']['gstin']['pattern'] = '([A-Z';
        $wf['draft_vendor']['fields']['gstin']['when'] = ['gst_status' => 'maybe'];
        $wf['draft_vendor']['fields']['pan']['type'] = 'text';
        $wf['draft_purchase_plan']['required'][] = 'missing_field';
        $wf['draft_arrival_quality']['fields']['reason']['enum'][] = 'invented';
        $wf['post_lorry']['roles'] = ['boss'];
        unset($wf);
        $broken['entities']['datasets']['invented_screen'] = ['label' => 'Invented', 'description' => 'Not a route.', 'route' => '/invented/{id}'];
        $broken['entities']['datasets']['vouchers']['params'][] = 'unknown_param';
        $broken['glossary']['approval']['no'][] = 'yes';
        $broken['workflows']['actions']['record_customer_receipt']['roles'][] = 'mill';
        $broken['workflows']['actions']['record_expense_payment']['body']['narration'] = '{invented_field}';
        $broken['workflows']['actions']['repack_stock']['route'] = 'POST /invented/route';
        $text = implode("\n", Meta::problems($broken));
        foreach (['also used by', 'not a valid regular expression', 'when value maybe', 'type must be one of', 'required field missing_field',
            'Claims::QUALITY', 'roles must list known roles', 'needs the id parameter', 'is not an API route', 'unknown_param is not defined',
            'both yes and no', 'roles mill cannot use POST /vouchers/receipt', '{invented_field} is not a field',
            'POST /invented/route is not an API route'] as $expected) {
            check(str_contains($text, $expected), "The checker missed: $expected");
        }
        check(Meta::problems($all) === [], 'The checker flagged the unedited files.');
    });

    $scenario('3. Spoken digits, spelled codes and Tamil approval words are understood from the glossary', function () {
        check(Meta::spoken('nine eight double four twenty one') === '9 8 44 21', 'Spoken digits were not written as numbers.');
        check(Meta::heard('9844012345', 'it is nine eight four four zero one two three four five'), 'A spoken phone number was not heard.');
        check(Meta::heard('ABCDE1234F', 'pan is a b c d e one two three four f'), 'A spelled PAN was not heard.');
        check(Meta::heard('33ABCDE1234F1Z5', 'GST 33 ABCDE 1234 F1Z5'), 'A GSTIN said in groups was not heard.');
        check(!Meta::heard('ABCDE1234F', 'I will send the PAN later'), 'A value the user never said was treated as heard.');
        check(Meta::approval('ஆம்') === 'yes' && Meta::approval('Vendam.') === 'no' && Meta::approval('confirm vendor') === 'confirm vendor', 'Approval words changed.');
        check(Meta::isSkip('skip pannunga') && Meta::isSkip('இல்லை') && !Meta::isSkip('skip the pan'), 'Skip words are wrong.');
    });

    $scenario('4. A spelled or spoken GSTIN is kept and normalised; a value never said is reported, not silently dropped', function () {
        $cid = conversation();
        $name = 'Spoken Fixture ' . bin2hex(random_bytes(3));
        $first = Agent::runTool('draft_vendor', ['name' => $name, 'place' => 'Fixture Town', 'gst_status' => 'registered',
            'gstin' => '33 abcde 1234 f1z5'], $cid, 'voice', "Add $name from Fixture Town, registered, GST three three a b c d e one two three four f one z five");
        check($first[1]['field'] === 'pan' && !isset($first[0]['not_heard']), 'A spoken GSTIN was dropped: ' . json_encode($first[0]));
        $invented = Agent::runTool('draft_vendor', ['pan' => 'ZZZZZ9999Z'], $cid, 'voice', 'I will send the PAN later.');
        check($invented[1]['field'] === 'pan' && $invented[0]['not_heard'] === ['PAN'] && str_contains($invented[0]['say'], 'did not catch')
            && str_contains($invented[1]['note'], 'PAN'), 'A PAN the user never said was not reported.');
        $bad = Agent::runTool('draft_vendor', ['pan' => 'ABC12'], $cid, 'agent', 'PAN ABC12');
        check($bad[1]['field'] === 'pan' && str_contains($bad[1]['text'], '5 letters, 4 digits, 1 letter'), 'An invalid PAN did not explain the format.');
        $state = PurchaseConversation::state($cid);
        check($state['draft_vendor']['fields']['gstin'] === '33ABCDE1234F1Z5' || Meta::code($state['draft_vendor']['fields']['gstin']) === '33ABCDE1234F1Z5', 'GSTIN was not captured.');
    });

    $scenario('5. The ERP state tells the model the question, approval, last saved record and rules, and hides private values', function () {
        PurchaseRules::save(['stage' => 'order', 'category' => 'approval', 'instruction' => 'Read the supplier name back before approval.']);
        $cid = conversation();
        $name = 'State Fixture ' . bin2hex(random_bytes(3));
        check(AgentState::snapshot($cid) === ['workflow' => null], 'A new conversation should have no draft.');
        Agent::runTool('draft_vendor', ['name' => $name, 'place' => 'Fixture Town', 'gst_status' => 'unregistered'], $cid, 'agent', "Add $name, Fixture Town, unregistered");
        $asked = AgentState::snapshot($cid);
        check($asked['workflow']['tool'] === 'draft_vendor' && $asked['question']['field'] === 'pan' && $asked['question']['can_skip']
            && str_contains($asked['question']['format'], '5 letters') && $asked['captured']['Supplier name'] === $name
            && $asked['rules']['apply'][0]['instruction'] === 'Read the supplier name back before approval.', 'The question state is incomplete: ' . json_encode($asked));
        Agent::runTool('draft_vendor', ['phone' => '9876543210', 'skip' => ['pan', 'email', 'address', 'state_name', 'opening_balance']], $cid, 'agent',
            'Phone 9876543210, skip PAN, email, address, state and opening balance');
        $ready = AgentState::snapshot($cid);
        check(isset($ready['approval']) && $ready['approval']['confirm_phrase'] === 'confirm vendor' && $ready['approval']['lines']['Phone'] === 'entered'
            && !str_contains(json_encode($ready), '9876543210') && $ready['skipped'] === ['PAN', 'Email', 'Postal address', 'State', 'Opening balance'],
            'The approval state is wrong or leaks a phone number: ' . json_encode($ready));
        $token = PurchaseConversation::currentCard($cid)['token'];
        Agent::execute($token);
        $saved = AgentState::snapshot($cid);
        check($saved['workflow'] === null && $saved['last_saved']['action'] === 'create_vendor' && $saved['last_saved']['saved'] === true
            && str_contains($saved['last_saved']['text'], 'Supplier saved'), 'The last saved record is missing from the state.');
        Auth::actAs('accountant');
        check(PurchaseRules::forStage('order') !== [], 'Staff did not get the owner’s rules.');
    });

    $scenario('6. Conversation history keeps what each card asked, showed or approved', function () {
        $text = AgentState::describeCards([
            ['type' => 'purchase_question', 'text' => 'What is the supplier’s PAN?', 'choices' => [], 'skip' => true],
            ['type' => 'confirm', 'title' => 'Save purchase order?', 'lines' => [['Supplier', 'PARTY_01'], ['Order quantity', '120 t']]],
            ['type' => 'table', 'title' => 'Open deals', 'rows' => [[1], [2]]],
        ]);
        check(str_contains($text, '[ERP question] What is the supplier’s PAN? The user may skip it.')
            && str_contains($text, '[ERP approval card] Save purchase order? Supplier: PARTY_01; Order quantity: 120 t')
            && str_contains($text, '[ERP table] Open deals · 2 rows'), 'Card summaries are missing from history: ' . $text);
    });

    $scenario('7. The agent reads any catalogued screen with that screen’s role and money rules', function () {
        $supplier = Ledgers::create(['name' => 'Reader Town - Reader Fixture ' . bin2hex(random_bytes(3)), 'group' => 'Sundry Creditors']);
        $vouchers = DataSets::read('vouchers', ['from' => date('Y-m-01'), 'to' => date('Y-m-d')]);
        check(isset($vouchers['result']['rows']) && $vouchers['card']['type'] === 'table' && $vouchers['result']['link'] === '/vouchers', 'Vouchers were not read.');
        $ledgers = DataSets::read('ledgers', ['group' => 'Sundry Creditors', 'q' => 'Reader Fixture']);
        check(in_array((int)$supplier['id'], array_map('intval', array_column($ledgers['result']['rows'], 'id')), true), 'A new supplier ledger was not found.');
        $statement = DataSets::read('ledger_statement', ['id' => $supplier['id']]);
        check(isset($statement['result']['record']) && $statement['result']['link'] === '/ledgers/' . $supplier['id'], 'The ledger statement was not read.');
        refusal(fn() => DataSets::read('ledger_statement', []), 422, 'find_records');
        refusal(fn() => DataSets::read('sales_invoices', ['from' => '15-11-2026']), 422, 'YYYY-MM-DD');
        refusal(fn() => DataSets::read('register', ['kind' => 'expenses']), 422, 'purchase or sales');
        refusal(fn() => DataSets::read('invented', []), 422, 'Unknown dataset');
        Auth::actAs('mill');
        refusal(fn() => DataSets::read('vouchers', []), 403);
        refusal(fn() => DataSets::read('sales_invoices', []), 403);
        $stock = DataSets::read('stock_items', []);
        check(isset($stock['result']['rows']), 'Mill could not read the stock item master.');
    });

    $scenario('8. Every catalogued screen answers the agent without ending the request or changing data', function () {
        $before = DB::one('SELECT (SELECT count(*) FROM vouchers) v, (SELECT count(*) FROM purchase_orders) p, (SELECT count(*) FROM audit_log) a');
        $ids = ['purchase_order' => 'purchase_orders', 'purchase_clearance' => 'purchase_orders', 'purchase_verification' => 'purchase_orders',
            'purchase_settlement' => 'purchase_orders', 'purchase_delivery_schedule' => 'purchase_orders', 'lorry' => 'loads',
            'lorry_material_report' => 'loads', 'lorry_plan' => 'loads', 'claim_history' => 'exceptions', 'ledger_statement' => 'ledgers', 'supplier_position' => 'ledgers',
            'stock_item' => 'stock_items', 'stock_item_ledger' => 'stock_items', 'milling_batch' => 'milling_batches', 'voucher' => 'vouchers',
            'sales_order' => 'sales_orders', 'document' => 'documents'];
        foreach (Meta::datasets() as $key => $d) {
            if (!empty($d['builtin'])) continue;
            $filters = [];
            if (isset($d['kinds'])) $filters['kind'] = $d['kinds'][0];
            if (in_array('id', $d['params'] ?? [], true)) $filters['id'] = (int)(DB::value('SELECT min(id) FROM ' . $ids[$key]) ?? 999999999);
            try {
                $read = EntityReader::read($key, $filters);
                check(isset($read['result']['rows']) || array_key_exists('record', $read['result']), "$key returned no rows or record.");
                check(strlen(json_encode($read['result'])) <= 16000, "$key is too large for a model turn.");
            } catch (HttpError $e) {
                check(in_array($e->status, [404, 409, 422], true), "$key failed: {$e->status} {$e->getMessage()}");
            }
        }
        $after = DB::one('SELECT (SELECT count(*) FROM vouchers) v, (SELECT count(*) FROM purchase_orders) p, (SELECT count(*) FROM audit_log) a');
        check($before === $after, 'Reading a screen changed data.');
        check(Router::call('GET', '/health')['data']['ok'] === true, 'An internal route call did not return the route reply.');
    });

    $scenario('9. Chat answers the card on screen directly and hands free text to the model', function () {
        $cid = conversation();
        $name = 'Chat Fixture ' . bin2hex(random_bytes(3));
        $started = Agent::message($cid, "Create supplier $name");
        check($started['model'] !== null && $started['workflow_card']['workflow'] === 'Supplier draft', 'Free text did not go to the model.');
        $town = Agent::message($cid, 'Town: Fixture Town');
        check($town['model'] === null && $town['workflow_card']['field'] === 'gst_status', 'The card answer was not applied directly.');
        Agent::message($cid, 'GST registration: unregistered');
        $skipped = Agent::message($cid, 'Skip the PAN');
        check($skipped['model'] === null && $skipped['workflow_card']['field'] === 'phone' && $skipped['workflow_card']['skipped'] === ['PAN'],
            'Skipping the question on screen did not advance the draft.');
    });
    $scenario('11. ERP actions beyond purchase: resolve names, ask for what is missing, save only on approval through the screen route', function () {
        $tag = bin2hex(random_bytes(3));
        $customer = Ledgers::create(['name' => "Action Town - Action Buyer $tag", 'group' => 'Sundry Debtors']);
        Ledgers::create(['name' => "Twin Town - Twin Buyer A $tag", 'group' => 'Sundry Debtors']);
        Ledgers::create(['name' => "Twin Town - Twin Buyer B $tag", 'group' => 'Sundry Debtors']);
        $bank = Ledgers::create(['name' => "Fixture Bank $tag", 'group' => 'Bank Accounts']);
        $expense = Ledgers::create(['name' => "Electricity Fixture $tag", 'group' => 'Indirect Expenses']);
        $cid = conversation();
        $tool = Meta::ACTION_TOOL;
        [$partial] = Agent::runTool($tool, ['action' => 'record_customer_receipt', 'customer' => "Action Buyer $tag"], $cid);
        check(in_array('Amount', $partial['missing'], true) && in_array('Received into', $partial['missing'], true) && str_contains($partial['ask'], 'Amount'),
            'Missing receipt values were not asked for.');
        [$twins] = Agent::runTool($tool, ['action' => 'record_customer_receipt', 'customer' => "Twin Buyer $tag", 'amount' => 10, 'received_into' => "Fixture Bank $tag"], $cid);
        check(count($twins['choices']['Customer']) === 2, 'Two matching customers did not give a choice.');
        [$unknown] = Agent::runTool($tool, ['action' => 'record_customer_receipt', 'customer' => "Nobody Buyer $tag", 'amount' => 10, 'received_into' => "Fixture Bank $tag"], $cid);
        check(!isset($unknown['choices']) && str_contains(implode(' ', $unknown['missing']), 'create_customer'), 'An unknown customer listed other customers instead of offering a new one.');
        [$result, $card, $isAction] = Agent::runTool($tool, ['action' => 'record_customer_receipt', 'customer' => "Action Buyer $tag",
            'amount' => 1500, 'received_into' => "Fixture Bank $tag", 'note' => 'Synthetic receipt'], $cid);
        check($isAction && $card['workflow'] === 'Customer receipt' && array_column($card['lines'], 1, 0)['Amount'] === '₹1,500.00'
            && !DB::value("SELECT count(*) FROM vouchers WHERE party_ledger_id = ?", [$customer['id']]), 'The receipt card is wrong or saved early.');
        $state = AgentState::snapshot($cid);
        check($state['approval']['confirm_phrase'] === 'confirm receipt' && $state['workflow']['action'] === 'record_customer_receipt', 'The state lacks the receipt approval.');
        $saved = Agent::message($cid, 'Confirm receipt');
        $voucher = DB::one("SELECT v.id FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id WHERE v.party_ledger_id = ? AND t.base_type = 'Receipt'", [$customer['id']]);
        check($voucher && $saved['destination'] === '/vouchers/' . $voucher['id']
            && (float)DB::value('SELECT amount FROM voucher_entries WHERE voucher_id = ? AND ledger_id = ?', [$voucher['id'], $bank['id']]) === 1500.0,
            'The spoken confirm phrase did not post the receipt through its route.');
        check(AgentState::snapshot($cid)['last_saved']['action'] === 'record_customer_receipt', 'The receipt is not the last saved record.');

        [, $paid] = Agent::runTool($tool, ['action' => 'record_expense_payment', 'expense' => "Electricity Fixture $tag", 'amount' => 900,
            'paid_from' => "Fixture Bank $tag", 'note' => 'Synthetic EB bill'], $cid);
        $expenseVoucher = Agent::execute($paid['token']);
        $entries = DB::all('SELECT ledger_id, amount FROM voucher_entries WHERE voucher_id = ? ORDER BY amount DESC', [$expenseVoucher['record']['voucher_id']]);
        check(array_map(fn($e) => [(int)$e['ledger_id'], (float)$e['amount']], $entries) === [[(int)$expense['id'], 900.0], [(int)$bank['id'], -900.0]],
            'The expense was not booked as a payment from the bank.');

        $item = DB::insert('stock_items', ['name' => "Action Dal 30 kg $tag", 'kind' => 'finished', 'commodity' => 'urad dal',
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"), 'pack_kg' => 30, 'gst_rate' => 5]);
        [, $order] = Agent::runTool($tool, ['action' => 'create_sales_order', 'customer' => "Action Buyer $tag", 'item' => "action dal 30kg $tag",
            'bags' => 10, 'rate_per_kg' => 112.5], $cid);
        $placed = Agent::execute($order['token']);
        check(DB::value('SELECT status FROM sales_orders WHERE id = ?', [$placed['record']['id']]) === 'draft'
            && (float)DB::value('SELECT kg FROM sales_order_lines WHERE order_id = ?', [$placed['record']['id']]) === 300.0, 'The sales order was not saved as a draft of 10 bags.');

        [, $repack] = Agent::runTool($tool, ['action' => 'repack_stock', 'from_item' => "Action Dal 30 kg $tag", 'from_bags' => 5, 'to_item' => "Action Dal 30 kg $tag"], $cid);
        try {
            Agent::execute($repack['token']);
            throw new RuntimeException('A repack without stock was accepted.');
        } catch (HttpError $e) {
            check($e->status >= 400 && $e->status < 500, 'The route refusal was not passed on.');
        }
        check(!DB::value('SELECT used_at FROM ai_confirm_tokens WHERE token = ?', [$repack['token']]), 'A refused action used up its card.');

        [$badGst] = Agent::runTool($tool, ['action' => 'create_customer', 'name' => "New Buyer $tag", 'place' => 'Theni', 'gstin' => '33ABC'], $cid);
        check(str_contains(implode(' ', $badGst['missing']), 'GSTIN: it should be 15 characters'), 'A bad GSTIN was not explained.');
        [, $newCustomer] = Agent::runTool($tool, ['action' => 'create_customer', 'name' => "New Buyer $tag", 'place' => 'Theni', 'gstin' => '33 abcde 1234 f1z5'], $cid);
        $created = Agent::execute($newCustomer['token']);
        check(DB::value("SELECT g.name FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE l.name = ?", ["Theni - New Buyer $tag"]) === 'Sundry Debtors'
            && DB::value('SELECT gstin FROM ledgers WHERE name = ?', ["Theni - New Buyer $tag"]) === '33ABCDE1234F1Z5' && $created['text'] === 'Customer saved.',
            'The customer ledger was not created as Town - Name under Sundry Debtors.');
        [$again] = Agent::runTool($tool, ['action' => 'create_customer', 'name' => "New Buyer $tag", 'place' => 'Theni'], $cid);
        check(str_contains(implode(' ', $again['missing']), 'already exists'), 'A duplicate customer ledger was offered.');

        Auth::actAs('mill');
        refusal(fn() => Agent::runTool($tool, ['action' => 'record_customer_receipt', 'customer' => 'x', 'amount' => 1, 'received_into' => 'x'], conversation()), 403, 'role');
    });

    $scenario('12. The owner chooses the reply language and Live voice; the agent follows them and staff cannot change them', function () {
        $defaults = \App\Ai\AgentPreferences::get();
        check($defaults['reply_language'] === 'tanglish' && $defaults['live_voice'] === '' && count($defaults['voices']) === 30, 'Defaults are not Tanglish and Google’s voice.');
        check(str_contains(Agent::systemPrompt(), 'Always reply in Tanglish'), 'The Tanglish instruction is not in the prompt.');
        $saved = \App\Ai\AgentPreferences::save(['reply_language' => 'tamil', 'live_voice' => 'Kore']);
        check($saved['reply_language'] === 'tamil' && Meta::liveVoice() === 'Kore' && str_contains(Agent::systemPrompt(), 'Always reply in Tamil script')
            && str_contains(Agent::liveInstruction('manual'), 'Always reply in Tamil script'), 'The saved language did not reach Chat and Live Talk.');
        refusal(fn() => \App\Ai\AgentPreferences::save(['reply_language' => 'tamil', 'live_voice' => 'Robot']), 422, 'listed Live voices');
        refusal(fn() => Router::call('PUT', '/rules/agent_reply_language', [], ['value' => 'english']), 403, 'AI assistant');
        Auth::actAs('accountant');
        refusal(fn() => \App\Ai\AgentPreferences::save(['reply_language' => 'english', 'live_voice' => '']), 403, 'owner');
        Auth::actAs('owner');
        \App\Ai\AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '']);
        check(Meta::liveVoice() === null, 'Google’s default voice was not restored.');
    });

    $scenario('13. Saying hi gets the unfinished work and pending items, and the agent only offers what it can do', function () {
        $cid = conversation();
        $name = 'Brief Fixture ' . bin2hex(random_bytes(3));
        Agent::runTool('draft_vendor', ['name' => $name, 'place' => 'Fixture Town', 'gst_status' => 'unregistered'], $cid, 'agent', "Add $name, Fixture Town, unregistered");
        [$result, $card] = Agent::runTool('read_data', ['dataset' => 'briefing'], $cid);
        $first = $result['pending'][0] ?? [];
        check(($first['area'] ?? '') === 'Unfinished in this chat' && str_contains($first['item'], 'Supplier draft') && str_contains($first['item'], 'PAN')
            && $card['title'] === "What's pending" && str_contains($result['next'], 'which one to do'), 'The briefing does not lead with the unfinished supplier draft.');
        [$elsewhere] = Agent::runTool('read_data', ['dataset' => 'briefing'], conversation());
        check(in_array('Unfinished in another chat', array_column($elsewhere['pending'], 'area'), true), 'A draft left in another chat was not mentioned.');
        check(isset($elsewhere['counts']['decisions_waiting']) && isset($elsewhere['counts']['purchase_tasks_due']), 'The briefing lacks the pending counts.');
        $hi = Agent::message($cid, 'hi');
        check(str_contains(json_encode($hi, JSON_UNESCAPED_UNICODE), "What's pending") && str_contains(json_encode($hi), 'Edhai ippo pannalaam'),
            'Without an AI model, hi did not show the pending list and ask what to do: ' . json_encode($hi));
        $prompt = Agent::systemPrompt();
        check(str_contains($prompt, 'call read_data with dataset briefing') && str_contains($prompt, 'customer receipt')
            && str_contains($prompt, 'never pretend to do it') && str_contains($prompt, 'request_capability'), 'The greeting or the capability limits are missing from the prompt.');
    });

    $scenario('14. A draft sales order is confirmed through its screen route after approval', function () {
        $tag = bin2hex(random_bytes(3));
        Ledgers::create(['name' => "Order Town - Order Buyer $tag", 'group' => 'Sundry Debtors']);
        DB::insert('stock_items', ['name' => "Order Dal 30 kg $tag", 'kind' => 'finished', 'commodity' => 'urad dal',
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"), 'pack_kg' => 30, 'gst_rate' => 5]);
        $cid = conversation();
        [, $order] = Agent::runTool(Meta::ACTION_TOOL, ['action' => 'create_sales_order', 'customer' => "Order Buyer $tag", 'item' => "Order Dal 30 kg $tag",
            'bags' => 4, 'rate_per_kg' => 110], $cid);
        $id = Agent::execute($order['token'])['record']['id'];
        [, $confirm] = Agent::runTool(Meta::ACTION_TOOL, ['action' => 'confirm_sales_order', 'order' => "Order Buyer $tag"], $cid);
        $done = Agent::execute($confirm['token']);
        check(DB::value('SELECT status FROM sales_orders WHERE id = ?', [$id]) === 'confirmed' && $done['destination'] === "/sales/orders/$id",
            'The order was not confirmed through its route.');
    });

    $scenario('15. A Google Cloud key goes to Vertex AI; Best quality runs every task on Gemini 3.8 Flash and leaves Live Talk alone', function () {
        $gemini = 'https://generativelanguage.googleapis.com/v1beta';
        check(App\Ai\Providers\GeminiProvider::url($gemini, 'AQ.test-cloud-key', 'gemini-3.8-flash')
            === 'https://aiplatform.googleapis.com/v1/publishers/google/models/gemini-3.8-flash:generateContent'
            && App\Ai\Providers\GeminiProvider::url($gemini, 'AQ.test-free-studio-key', 'gemini-3.5-flash-lite', true) === "$gemini/models/gemini-3.5-flash-lite:generateContent"
            && App\Ai\Providers\GeminiProvider::url($gemini, 'AIza-test-studio-key', 'gemini-3.5-flash') === "$gemini/models/gemini-3.5-flash:generateContent",
            'Keys are not sent to the right Google endpoint.');
        $live = DB::value("SELECT model_ids FROM ai_routes WHERE task = 'voice_live'");
        $first = fn() => DB::all("SELECT r.task, m.model_id, p.key AS provider FROM ai_routes r JOIN ai_models m ON m.id = r.model_ids[1]
            JOIN ai_providers p ON p.id = m.provider_id WHERE r.task <> 'voice_live' ORDER BY r.task");
        // The installed free chains already have the second free model right after the first (migration 052).
        $apart = DB::all("SELECT r.task FROM ai_routes r, ai_models a, ai_models b WHERE r.task <> 'voice_live' AND a.model_id = 'gemini-3.5-flash-lite'
            AND b.model_id = 'gemini-3.1-flash-lite' AND a.id = ANY(r.model_ids)
            AND array_position(r.model_ids, b.id) IS DISTINCT FROM array_position(r.model_ids, a.id) + 1");
        check(!$apart && DB::value("SELECT is_free_tier AND in_usd = 0 FROM ai_models WHERE model_id = 'gemini-3.1-flash-lite'"),
            'These free chains have no second free model: ' . implode(', ', array_column($apart, 'task')));
        Router::call('PUT', '/ai/preset', [], ['preset' => 'quality']);
        $quality = $first();
        check(count($quality) === 8 && !array_filter($quality, fn($r) => $r['model_id'] !== 'gemini-3.8-flash' || $r['provider'] !== 'gemini_paid'),
            'Best quality does not start every task on Gemini 3.8 Flash with the paid key: ' . json_encode($quality));
        check((int)DB::value("SELECT count(*) FROM ai_routes WHERE task <> 'voice_live' AND model_ids[array_length(model_ids, 1)] <> (SELECT id FROM ai_models WHERE model_id = 'scripted-v1')") === 0,
            'A route lost the built-in answer at the end of its chain.');
        Router::call('PUT', '/ai/preset', [], ['preset' => 'free']);
        check((int)DB::value("SELECT count(*) FROM ai_routes r JOIN ai_models m ON m.id = ANY(r.model_ids) JOIN ai_providers p ON p.id = m.provider_id
            WHERE p.key = 'gemini_paid'") === 0, 'The free preset still uses the paid Google key.');
        foreach (['agent_chat', 'voice_thinker', 'ocr_document'] as $task) {
            $chain = array_column(DB::all('SELECT m.model_id FROM ai_routes r, unnest(r.model_ids) WITH ORDINALITY u(id, o) JOIN ai_models m ON m.id = u.id
                WHERE r.task = ? ORDER BY u.o', [$task]), 'model_id');
            check(array_slice($chain, 0, 2) === ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite'] && end($chain) === 'scripted-v1',
                "The free $task chain has no second free model: " . implode(', ', $chain));
        }
        check(DB::value("SELECT model_ids FROM ai_routes WHERE task = 'voice_live'") === $live, 'Changing the preset changed Live Talk.');
    });

    $scenario('16. The owner asks the agent to note a missing capability; it is queued for the Codex worker with its flow', function () {
        check(str_contains(Agent::systemPrompt(), 'request_capability'), 'The agent is not told it can note capability requests.');
        $cid = conversation();
        $tag = bin2hex(random_bytes(3));
        [$result, $card] = Agent::runTool(Meta::ACTION_TOOL, ['action' => 'request_capability', 'capability' => "Create stock items $tag",
            'asked' => 'Let the agent create a new stock item when I ask.', 'flow' => 'Ask the name, unit, GST rate and opening stock, then show a card.'], $cid);
        check(!empty($card['token']) && str_contains(json_encode($card, JSON_UNESCAPED_UNICODE), "Create stock items $tag"), 'No approval card for the capability request: ' . json_encode($result));
        $done = Agent::execute($card['token']);
        $row = DB::one("SELECT * FROM agent_corrections WHERE title = ?", ["Create stock items $tag"]);
        check($row && $row['kind'] === 'capability' && $row['status'] === 'queued' && str_contains($row['expected'], 'GST rate')
            && str_contains(json_encode($done, JSON_UNESCAPED_UNICODE), 'Noted for the developers'), 'The capability request was not queued: ' . json_encode($row));

        Auth::actAs('accountant');
        try {
            [, $staffCard] = Agent::runTool(Meta::ACTION_TOOL, ['action' => 'request_capability', 'capability' => "Staff request $tag", 'asked' => 'Something new.'], conversation());
            if (!empty($staffCard['token'])) Agent::execute($staffCard['token']);
        } catch (HttpError $e) {
            check($e->status === 403, 'Staff got the wrong refusal: ' . $e->getMessage());
        } finally {
            Auth::actAs('owner');
        }
        check(!DB::value('SELECT 1 FROM agent_corrections WHERE title = ?', ["Staff request $tag"]), 'Staff queued a code change.');

        putenv('CORRECTION_WORKER_TOKEN=' . str_repeat('w', 40));
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat('w', 40);
        try {
            DB::exec("UPDATE agent_corrections SET status = 'staged' WHERE status IN ('queued', 'working') AND id <> ?", [$row['id']]);
            $job = CorrectionFlow::claim();
            check(($job['id'] ?? null) == $row['id'] && $job['kind'] === 'capability' && $job['title'] === "Create stock items $tag"
                && !isset($job['conversation_id']), 'The worker did not receive the capability request as written.');
            CorrectionFlow::release((int)$job['id'], ['lease_token' => $job['lease_token']]);
        } finally {
            putenv('CORRECTION_WORKER_TOKEN');
            unset($_SERVER['HTTP_AUTHORIZATION']);
        }
    });

    $scenario('17. Closing the pinned step sets the draft aside: the agent stops pushing it, and asking resumes it with what was entered', function () {
        $cid = conversation();
        $name = 'Aside Fixture ' . bin2hex(random_bytes(3));
        Agent::runTool('draft_vendor', ['name' => $name, 'place' => 'Fixture Town', 'gst_status' => 'unregistered'], $cid, 'agent', "Add $name, Fixture Town, unregistered");
        check(PurchaseConversation::currentCard($cid) !== null, 'The supplier draft did not pin a step.');
        $closed = Router::call('POST', "/agent/conversations/$cid/set-aside")['data'];
        $state = AgentState::snapshot($cid);
        check(($closed['closed'] ?? null) === 'Supplier draft' && $closed['workflow_card'] === null && PurchaseConversation::currentCard($cid) === null,
            'Closing did not clear the pinned step: ' . json_encode($closed));
        check($state['workflow'] === null && ($state['set_aside']['name'] ?? null) === 'Supplier draft' && str_contains($state['set_aside']['how'], 'Do not bring it up'),
            'The agent is not told the draft was set aside: ' . json_encode($state));
        [$brief] = Agent::runTool('read_data', ['dataset' => 'briefing'], $cid);
        check(str_contains(json_encode($brief['pending']), 'set aside'), 'The briefing forgot the set-aside draft.');
        check(PurchaseConversation::setAside($cid) === null, 'Closing twice found something to close.');

        Agent::runTool('draft_vendor', ['skip' => ['pan']], $cid, 'agent', 'continue the supplier draft and skip the PAN');
        $after = PurchaseConversation::state($cid);
        check(($after['active'] ?? null) === 'draft_vendor' && ($after['draft_vendor']['fields']['name'] ?? null) === $name
            && !isset(AgentState::snapshot($cid)['set_aside']), 'Asking again did not resume the draft with its values.');

        PurchaseConversation::setAside($cid);
        PurchaseConversation::setFollowUp($cid, ['load_id' => 999999]);
        check(PurchaseConversation::setAside($cid) === 'Lorry follow-up' && !isset(PurchaseConversation::state($cid)['arrival_question']),
            'Closing a lorry follow-up did not hand it back to the checklist.');

        Auth::actAs('accountant');
        try {
            refusal(fn() => Router::call('POST', "/agent/conversations/$cid/set-aside"), 404, 'own chats');
        } finally {
            Auth::actAs('owner');
        }
    });

    $scenario('18. A new stock item is saved through Items only after approval', function () {
        $cid = conversation();
        $tag = bin2hex(random_bytes(3));
        $action = ['action' => 'create_stock_item'];
        [$missing, $card] = Agent::runTool(Meta::ACTION_TOOL, $action, $cid);
        check($card === null && $missing['missing'] === ['Item name (as in Tally)', 'Kind', 'Commodity'],
            'The stock item draft did not ask for the required details in screen order.');

        $name = "Fixture Urad Dal 30 kg $tag";
        $item = $action + ['item_name' => $name, 'kind' => 'finished', 'commodity' => 'Urad', 'grade' => 'FAQ',
            'brand' => 'Fixture', 'pack_kg' => 30, 'hsn' => '0713', 'gst_rate' => '5'];
        [$invalid, $card] = Agent::runTool(Meta::ACTION_TOOL, ['kind' => 'unknown', 'pack_kg' => -1, 'gst_rate' => '7'] + $item, $cid);
        check($card === null && count($invalid['missing']) === 3, 'Invalid kind, bag size or GST reached approval.');
        [$result, $card, $ready] = Agent::runTool(Meta::ACTION_TOOL, $item, $cid);
        check($ready && $card['type'] === 'confirm' && array_column($card['lines'], 1) === [$name, 'finished', 'Urad', 'FAQ', 'Fixture', '30', '0713', '5']
            && AgentState::snapshot($cid)['approval']['confirm_phrase'] === 'confirm stock item'
            && App\Ai\Screens::follow(Meta::ACTION_TOOL, $item, $result, $card) === '/inventory/items'
            && !DB::value('SELECT id FROM stock_items WHERE name = ?', [$name]), 'The item card is incomplete or saved early.');
        $saved = Agent::message($cid, 'Confirm stock item');
        $row = DB::one('SELECT i.*, u.symbol AS unit, a.symbol AS alt_unit FROM stock_items i JOIN units u ON u.id = i.unit_id
            JOIN units a ON a.id = i.alt_unit_id WHERE i.name = ?', [$name]);
        check($row && $saved['destination'] === '/inventory/items/' . $row['id'] && $row['kind'] === 'finished' && $row['commodity'] === 'Urad'
            && $row['grade'] === 'FAQ' && $row['brand'] === 'Fixture' && (float)$row['pack_kg'] === 30.0 && $row['hsn'] === '0713'
            && (float)$row['gst_rate'] === 5.0 && $row['unit'] === 'Bag' && $row['alt_unit'] === 'kgs'
            && !DB::value('SELECT 1 FROM stock_moves WHERE item_id = ?', [$row['id']]), 'The approved item did not match the Items screen.');

        $loose = $action + ['item_name' => "Fixture Loose Urad $tag", 'kind' => 'raw', 'commodity' => 'Urad'];
        [, $card] = Agent::runTool(Meta::ACTION_TOOL, $loose, $cid);
        Agent::execute($card['token'], ['decline' => true]);
        check(!DB::value('SELECT id FROM stock_items WHERE name = ?', [$loose['item_name']]), 'Declining created the item.');
        [, $card] = Agent::runTool(Meta::ACTION_TOOL, $loose, $cid);
        Agent::execute($card['token']);
        check((bool)DB::value('SELECT 1 FROM stock_items WHERE name = ? AND pack_kg IS NULL AND grade IS NULL AND brand IS NULL AND hsn IS NULL AND gst_rate = 0',
            [$loose['item_name']]), 'Skipped fields did not produce loose stock with the route defaults.');

        check(Meta::roles('create_stock_item') === ['manager'], 'Stock item access differs from the screen.');
        Auth::actAs('accountant');
        refusal(fn() => Agent::runTool(Meta::ACTION_TOOL, $item, conversation()), 403, 'role');
    });

    $scenario('19. Spoken "don\'t know" and "none" are taken as said; a real date is not mistaken for unknown', function () {
        check(Meta::says('unknown', 'Illa, athu exact-a theriyala. Naan varumbothu solren.') && Meta::says('unknown', 'தெரியல')
            && Meta::says('none', 'No cash cutting percent.') && !Meta::says('unknown', 'next week Monday'), 'The glossary phrases are not recognised.');
        $notHeard = function (array $a, string $words): array {
            [$result] = PurchaseConversation::prepare('draft_purchase_order', $a, conversation(), 'voice', $words);
            return $result['not_heard'] ?? [];
        };
        check($notHeard(['eta' => 'unknown'], 'Illa, athu exact-a theriyala. Naan varumbothu solren.') === [], 'Tanglish "theriyala" was not taken as an unknown date.');
        check($notHeard(['eta' => 'unknown'], "I don't have the date") === [], '"I don\'t have" was not taken as an unknown date.');
        check($notHeard(['cd_percent' => 0], 'No cash cutting percent.') === [], '"No cash cutting" was not taken as 0%.');
        check($notHeard(['eta' => 'unknown'], 'next week Monday') !== [], 'A real date was taken as unknown.');
        check($notHeard(['cd_percent' => 0], 'cash cutting is three percent') !== [], 'A stated rate was taken as none.');
        $live = (new ReflectionClassConstant(App\Ai\Agent::class, 'LIVE'))->getValue();
        check(str_contains($live, 'that you are confirming with or waiting for the ERP') && str_contains($live, 'call the workflow tool in the same turn')
            && substr_count(mb_strtolower($live), 'never say') === 1, 'Live Talk is not told, once, to stop claiming what the ERP did not do.');
        check(strlen(Agent::liveInstruction('manual')) < 9000, 'The Live instruction grew back towards the chat prompt.');
        check(\App\Ai\Meta::line('review_card') === \App\Ai\Meta::agent()['lines']['review_card'][\App\Ai\Meta::replyLanguage()] ?? 'english',
            'The card line ignores the reply language.');
    });

    $scenario('10. The real-sentence eval fits the metadata and scores the first tool call', function () {
        $set = AgentEval::load();
        check(AgentEval::validate($set) === [], 'Eval cases do not fit the metadata: ' . implode(' | ', AgentEval::validate($set)));
        check(count($set['cases']) >= 20 && count(array_unique(array_column($set['cases'], 'lang'))) >= 3, 'The eval needs English, Tamil and Tanglish cases.');
        $broken = $set;
        $broken['cases'][] = ['id' => 'renamed', 'state' => 'none', 'say' => 'x', 'expect' => ['tool' => 'draft_vendor', 'args' => ['vendor_name' => 'x']]];
        check(str_contains(implode(' ', AgentEval::validate($broken)), 'draft_vendor has no argument vendor_name'), 'A case using a renamed field was not caught.');
        $case = ['expect' => ['tool' => 'draft_vendor', 'args' => ['skip' => ['pan'], 'phone' => '9844012345']], 'never' => ['read_data']];
        check(AgentEval::score($case, [['name' => 'draft_vendor', 'args' => ['skip' => ['pan'], 'phone' => '98440 12345']]])['pass'], 'A matching call was scored as a failure.');
        check(!AgentEval::score($case, [['name' => 'draft_vendor', 'args' => ['skip' => ['pan', 'email'], 'phone' => '98440 12345']]])['pass'], 'A superset skip was scored as a pass.');
        check(!AgentEval::score($case, [['name' => 'draft_vendor', 'args' => ['skip' => 'email']]])['pass'], 'A wrong skip was scored as a pass.');
        check(!AgentEval::score($case, [['name' => 'read_data', 'args' => []]])['pass'], 'A forbidden tool was scored as a pass.');
        $run = AgentEval::run($set, 'po-new-supplier-en');
        check(count($run['results']) === 1 && $run['results'][0]['pass'], 'The eval could not run a case through the configured model: ' . json_encode($run['results']));
    });
    $scenario('16. The agent opens screens and the browser follows its work, within each role\'s screens', function () {
        $cid = conversation();
        [, $card] = Agent::runTool('open_screen', ['screen' => 'purchase_checklist'], $cid, 'agent', '');
        check(($card['type'] ?? null) === 'open_screen' && $card['path'] === '/purchase/checklist', 'open_screen did not return the checklist.');
        foreach (['https://example.com/', '/nowhere/1', '/purchase/deals/1"><x'] as $bad) {
            try { App\Ai\Screens::open(['link' => $bad]); check(false, "The link $bad was opened."); } catch (HttpError $e) { check($e->status === 422, "Wrong refusal for $bad."); }
        }
        $load = (int)DB::value('SELECT id FROM loads ORDER BY id LIMIT 1');
        $follow = function (string $tool, array $args) use ($cid) {
            [$result, $card] = Agent::runTool($tool, $args, $cid, 'agent', '');
            return App\Ai\Screens::follow($tool, $args, (array)$result, $card);
        };
        check($follow('read_data', ['dataset' => 'needs_you']) === '/needs-you', 'Needs you did not follow to its screen.');
        check($follow('read_data', ['dataset' => 'lorry', 'filters' => ['id' => $load]]) === "/purchase/lorries/$load", 'A lorry read did not open the lorry.');
        check($follow('post_lorry', ['load_id' => $load]) === "/purchase/lorries/$load", 'Posting did not follow to the lorry.');
        check($follow('draft_purchase_order', ['party' => 'Fixture Follow', 'start_new' => 'yes']) === '/purchase/deals', 'A purchase draft did not follow to Deals.');
        check($follow('read_data', ['dataset' => 'briefing']) === null, 'The greeting brief moved the screen.');
        check(App\Ai\Screens::follow('decide_exception', [], [], null) === '/needs-you', 'A screen template without its value did not fall back to the list.');
        Auth::actAs('mill');
        try { Agent::runTool('open_screen', ['screen' => 'day_book'], $cid, 'agent', ''); check(false, 'Mill opened the Day Book.'); } catch (HttpError $e) { check($e->status === 403, 'Wrong refusal for mill.'); }
        check(App\Ai\Screens::follow('read_data', ['dataset' => 'books_summary'], [], null) === null, 'Mill was sent to a money screen.');
        check(App\Ai\Screens::follow('read_data', ['dataset' => 'stock'], [], null) === '/stock', 'Mill did not follow to stock.');
    });
    $scenario('17. Greeting briefing deduplicates items, exposes interactive Start and Another task actions, and handles another-task handoff', function () {
        $cid = conversation();
        $loadId = (int)DB::value('SELECT id FROM loads ORDER BY id LIMIT 1');
        $opId = (int)DB::value('SELECT id FROM users ORDER BY id LIMIT 1');
        DB::insert('lorry_incidents', ['vehicle_no' => 'TN60ZZ9999', 'load_id' => $loadId, 'category' => 'torn_tarpaulin',
            'description' => 'Fixture tarpaulin tear', 'reported_by' => $opId, 'owner_action' => 'pending']);
        DB::insert('staff_batta_recommendations', ['load_id' => $loadId, 'operator_user_id' => $opId,
            'missed_items' => ['gps_clean_area'], 'recommended_amount' => 200, 'reason' => 'Missed clean area photo', 'status' => 'pending']);
        [$result, $card] = Agent::runTool('read_data', ['dataset' => 'briefing'], $cid);
        check(($card['briefing'] ?? false) === true && !empty($card['items']) && ($card['other_task_prompt'] ?? '') !== '',
            'Briefing card must expose interactive briefing items and other_task_prompt.');
        check(!empty($result['top_items']) && count($result['top_items']) <= 4,
            'Briefing must return concise top_items (<= 4) for short spoken replies.');
        $areas = array_column($result['pending'], 'area');
        $hasDecisionIncident = (bool)array_filter($result['pending'], fn($r) => ($r['area'] ?? '') === 'Decision waiting' && str_contains((string)$r['item'], 'Problem Box incident'));
        $hasDecisionBatta = (bool)array_filter($result['pending'], fn($r) => ($r['area'] ?? '') === 'Decision waiting' && str_contains((string)$r['item'], 'Batta cut review'));
        check(!($hasDecisionIncident && in_array('Problem Box', $areas, true))
            && !($hasDecisionBatta && in_array('Staff Batta', $areas, true)),
            'Briefing duplicated Problem Box or Staff Batta rows already shown in Decision waiting.');
        check(($result['counts']['lorry_incidents_pending'] ?? 0) >= 1 && ($result['counts']['batta_pending'] ?? 0) >= 1,
            'Briefing counts must track pending Problem Box and Staff Batta items.');
        check(!empty($card['items'][0]['prompt']), 'Every briefing item must provide an actionable prompt.');
        $other = Agent::message($cid, 'I want to do another task');
        $otherText = mb_strtolower((string)($other['message']['content'] ?? ''), 'UTF-8');
        check(str_contains($otherText, 'task') || str_contains($otherText, 'sollunga'),
            'Saying another task should invite the user to name their task: ' . json_encode($other));
    });
    $scenario('18. Context capped at 272k, Create Broker (#9) and safe Cancel Draft Orders (#8)', function () {
        $maxCtx = (int)DB::value('SELECT MAX(context_tokens) FROM ai_models');
        check($maxCtx > 0 && $maxCtx <= 272000, "Expected ai_models.context_tokens <= 272000, got $maxCtx");
        $cid = conversation();
        $bName = 'Broker Cap9 ' . bin2hex(random_bytes(3));
        [, $bCard] = Agent::runTool(Meta::ACTION_TOOL, ['action' => 'create_broker', 'name' => $bName], $cid, 'agent', "Create broker $bName");
        check(($bCard['type'] ?? null) === 'confirm' && ($bCard['title'] ?? '') === 'Create this broker ledger?',
            'create_broker did not return confirm card: ' . json_encode($bCard));
        $bExec = Agent::execute($bCard['token']);
        check((bool)DB::value('SELECT 1 FROM ledgers WHERE name = ? AND is_broker AND is_active', [$bName]),
            'Broker ledger was not created with is_broker=true: ' . json_encode($bExec));
        [$dupRes] = Agent::runTool(Meta::ACTION_TOOL, ['action' => 'create_broker', 'name' => $bName], $cid, 'agent', "Create broker $bName");
        check(str_contains(json_encode($dupRes), 'already exists'), 'Duplicate broker name was not refused.');

        // Safe draft PO cancel (#8): allowed when untouched, refused when a lorry exists, refused for non-owner
        $party = DB::value("SELECT l.id FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE g.name = 'Sundry Creditors' AND NOT l.is_broker LIMIT 1");
        $item = DB::value("SELECT id FROM stock_items WHERE kind = 'raw' LIMIT 1");
        $untouched = \App\Domain\Purchase::create(['party_ledger_id' => (int)$party, 'item_id' => (int)$item, 'qty_kg' => 5000,
            'rate_input' => 90, 'order_date' => date('Y-m-d'), 'delivery_place' => 'theni', 'payment_terms' => 'advance']);
        [, $cCard] = Agent::runTool(Meta::ACTION_TOOL, ['action' => 'cancel_draft_purchase_order', 'po_id' => 'Ref ' . $untouched['ref_no'],
            'reason' => 'Entered by mistake'], $cid, 'agent', 'Cancel Ref ' . $untouched['ref_no']);
        check(($cCard['type'] ?? null) === 'confirm', 'cancel_draft_purchase_order did not return confirm card.');
        Agent::execute($cCard['token']);
        check(DB::value('SELECT status FROM purchase_orders WHERE id = ?', [$untouched['id']]) === 'cancelled',
            'Untouched draft PO was not cancelled.');

        $poWithLoad = (int)DB::value("SELECT po_id FROM loads WHERE status <> 'rejected' LIMIT 1");
        try {
            \App\Domain\Purchase::cancelDraft($poWithLoad, 'Try unsafe delete');
            check(false, 'PO with lorry should never be cancellable via cancelDraft.');
        } catch (HttpError $e) {
            check($e->status === 409, "Expected 409 for PO with lorry, got {$e->status}");
        }
    });
} catch (Throwable $e) {
    $failures++;
    echo "FAIL scenario setup — {$e->getMessage()}\n";
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
exit($failures ? 1 : 0);
