<?php
declare(strict_types=1);

// Audit Wave 1A regression suite covering C1-C3, H2-H4, H6-H7.
// Synthetic data only; everything rolls back.

require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Agent;
use App\Ai\AgentPreferences;
use App\Ai\AgentState;
use App\Ai\DataSets;
use App\Ai\LiveVoice;
use App\Ai\Meta;
use App\Ai\Providers\GeminiLive;
use App\Ai\Providers\Http;
use App\Ai\PurchaseConversation;
use App\Ai\PurchaseOrderResolver;
use App\Ai\RecordFinder;
use App\Ai\RouteActions;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Router;
use App\Domain\Books;
use App\Domain\Ledgers;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\PurchasePayment;
use App\Domain\QualityControl;

function verify(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function refused(callable $run, int $status, string $words): void
{
    try {
        $run();
    } catch (HttpError $e) {
        verify($e->status === $status && str_contains($e->getMessage(), $words),
            "Expected HTTP $status containing '$words', got {$e->status}: {$e->getMessage()}");
        return;
    }
    throw new RuntimeException("Expected refusal HTTP $status '$words'");
}

function newSid(): string
{
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
}

function startAuditVoice(array $input = []): array
{
    $id = newSid();
    $response = LiveVoice::start(['session_id' => $id] + $input);
    return [['session_id' => $id, 'conversation_id' => $response['conversation_id']], $response];
}

function newConv(): int
{
    return DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Audit chat', 'approval_mode' => 'manual']);
}

$failures = 0;
$scenario = function (string $name, callable $run) use (&$failures): void {
    DB::exec('SAVEPOINT audit_scenario');
    try {
        $run();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL $name: {$e->getMessage()}\n";
    } finally {
        Http::setTransport(null);
        DB::exec('ROLLBACK TO SAVEPOINT audit_scenario');
        DB::exec('RELEASE SAVEPOINT audit_scenario');
        Auth::actAs('owner');
    }
};

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
$envKey = 'AUDIT_VOICE_SCENARIO_API_KEY';
$oldKey = getenv($envKey);
try {
    $router = new Router();
    require __DIR__ . '/../src/routes.php';

    $key = 'audit-gemini-key-' . bin2hex(random_bytes(6));
    $model = 'audit-live-model-' . bin2hex(random_bytes(4));
    putenv("$envKey=$key");
    DB::exec("UPDATE ai_providers SET is_active = false WHERE kind = 'gemini'");
    $providerId = DB::insert('ai_providers', ['key' => 'audit_voice_scenario', 'kind' => 'gemini', 'label' => 'Audit Gemini']);
    DB::exec("UPDATE ai_routes SET model_ids = '{}' WHERE task IN ('voice_live', 'agent_chat', 'voice_thinker')");
    DB::exec('UPDATE wallet SET balance_inr = 1000, reserved_inr = 0, low_alert_inr = 200, usd_to_inr = 100, margin_pct = 0 WHERE id = 1');

    $chatModelId = DB::insert('ai_models', [
        'provider_id' => $providerId,
        'model_id' => 'gemini-audit-chat',
        'label' => 'Audit chat model',
        'tools' => true,
        'context_tokens' => 1000000,
        'is_active' => true,
    ]);
    DB::exec("UPDATE ai_routes SET model_ids = ? WHERE task IN ('agent_chat', 'voice_thinker')", [DB::arr([(int)$chatModelId])]);

    $requests = [];
    $rejectListening = false;
    $rejectNonBlocking = false;
    GeminiLive::setTransport(function (string $method, string $url, array $headers, ?array $payload) use (&$requests, $model, &$rejectListening, &$rejectNonBlocking): array {
        if ($rejectListening && isset($payload['bidiGenerateContentSetup']['realtimeInputConfig'])) {
            throw new HttpError('Google rejected manual VAD config.', 502);
        }
        if ($rejectNonBlocking) {
            foreach ($payload['bidiGenerateContentSetup']['tools'][0]['functionDeclarations'] ?? [] as $decl) {
                if (($decl['behavior'] ?? null) === 'NON_BLOCKING') {
                    throw new HttpError('Google rejected NON_BLOCKING tool behavior.', 502);
                }
            }
        }
        $requests[] = [$method, $url, $payload];
        if ($method === 'POST') return ['name' => 'auth_tokens/audit-' . bin2hex(random_bytes(4))];
        return ['models' => [['name' => "models/$model", 'displayName' => 'Audit Live', 'inputTokenLimit' => 64000, 'supportedGenerationMethods' => ['bidiGenerateContent']]]];
    });
    LiveVoice::saveSettings(['enabled' => true, 'model' => ['model_id' => $model, 'provider' => 'audit_voice_scenario']]);

    $scenario('C1: Talker + Thinker (ask_erp & thinkerMessage) can never execute payments or approvals', function () {
        $tag = bin2hex(random_bytes(3));
        Ledgers::create(['name' => "C1 Expense $tag", 'group' => 'Indirect Expenses']);
        Ledgers::create(['name' => "C1 Bank $tag", 'group' => 'Bank Accounts']);

        // Keep default live_design as direct
        verify((Meta::agent()['default_live_design'] ?? null) === 'direct', 'default_live_design must remain direct');

        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'talker']);
        [$session] = startAuditVoice();
        $cid = $session['conversation_id'];

        // Stage a real payment confirm card on this conversation
        [, $card] = Agent::runTool(Meta::ACTION_TOOL, [
            'action' => 'record_expense_payment',
            'expense' => "C1 Expense $tag",
            'amount' => 5000,
            'paid_from' => "C1 Bank $tag",
            'note' => 'C1 payment test',
        ], $cid);
        verify(($card['type'] ?? null) === 'confirm' && isset($card['token']), 'Expected pending expense payment confirm card');
        $vouchersBefore = (int)DB::value('SELECT count(*) FROM vouchers');

        // Model calls ask_erp("yes") or ask_erp("confirm expense"): MUST refuse and NEVER execute payment
        refused(fn() => LiveVoice::tool($session + ['id' => 'ask-pay-yes', 'name' => 'ask_erp', 'args' => ['request' => 'yes']]), 422, 'cannot run through ask_erp');
        refused(fn() => LiveVoice::tool($session + ['id' => 'ask-pay-phrase', 'name' => 'ask_erp', 'args' => ['request' => Meta::phrase('record_expense_payment')]]), 422, 'cannot run through ask_erp');
        refused(fn() => Agent::thinkerMessage($cid, 'yes'), 422, 'cannot run through ask_erp');
        verify((int)DB::value('SELECT count(*) FROM vouchers') === $vouchersBefore, 'ask_erp executed a payment voucher!');

        // Even when a user asks Thinker via model tool loop to prepare a payment, Thinker only proposes (executed=false, record_saved=false)
        Http::setTransport(function (string $url, array $body) use ($tag) {
            $hasToolResp = false;
            foreach ($body['contents'] ?? [] as $m) {
                foreach ($m['parts'] ?? [] as $p) {
                    if (isset($p['functionResponse'])) $hasToolResp = true;
                }
            }
            if (!$hasToolResp) {
                return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
                    'functionCall' => ['name' => Meta::ACTION_TOOL, 'args' => [
                        'action' => 'record_expense_payment', 'expense' => "C1 Expense $tag", 'amount' => 1200, 'paid_from' => "C1 Bank $tag",
                    ]],
                ]]]]], 'usageMetadata' => []];
            }
            return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Payment card is ready on screen.']]]]], 'usageMetadata' => []];
        });
        [$s2] = startAuditVoice();
        $res = LiveVoice::tool($s2 + ['id' => 'ask-propose-pay', 'name' => 'ask_erp', 'args' => ['request' => "Pay C1 Expense $tag 1200 from C1 Bank $tag and confirm"]]);
        verify(($res['result']['safe_propose_only'] ?? false) === true && $res['result']['record_saved'] === false,
            'ask_erp did not mark safe_propose_only=true and record_saved=false');
        verify((int)DB::value('SELECT count(*) FROM vouchers') === $vouchersBefore, 'Thinker loop saved a voucher without human confirmation');
    });

    $scenario('C2: Interrogatives rejected everywhere and high-risk actions require explicit confirmation', function () {
        // 1. Direct Meta::approval & Meta::evaluateApproval checks
        foreach (['correct ah?', 'சரி?', 'confirm?', 'ok?', 'confirm vendor?', 'correct ah', 'correct aa', 'சரியா', 'ஆமா?', 'yes?', 'seri?', 'no?'] as $q) {
            verify(Meta::approval($q) === $q, "Interrogative '$q' was treated as approval!");
            $eval = Meta::evaluateApproval($q, 'record_lorry_arrival');
            verify($eval['decision'] === null, "Interrogative '$q' produced decision in evaluateApproval");
        }
        verify(Meta::approval('ஆம்') === 'yes' && Meta::approval('Yes.') === 'yes' && Meta::approval('confirm payment') === 'confirm payment',
            'Explicit approvals should still parse cleanly');

        // 2. High-risk vs low-risk matrix in Meta::evaluateApproval
        foreach (['record_purchase_payment', 'record_customer_receipt', 'record_expense_payment', 'post_lorry',
            'decide_exception', 'send_supplier_claim', 'email_voucher', 'create_vendor', 'waive_load_evidence'] as $hr) {
            foreach (['ok', 'seri', 'sari', 'சரி', 'correct', 'right', 'done', 'sure', 'haan'] as $casual) {
                $e = Meta::evaluateApproval($casual, $hr);
                verify($e['decision'] === null && $e['rejected_casual'] === true, "High-risk '$hr' accepted casual word '$casual'");
            }
            verify(Meta::evaluateApproval('yes', $hr)['decision'] === 'yes', "High-risk '$hr' refused explicit 'yes'");
        }
        // review_arrival_quality is high-risk only when sending supplier email
        verify(Meta::evaluateApproval('seri', 'review_arrival_quality', ['send_supplier_email' => true])['rejected_casual'] === true,
            'review_arrival_quality with supplier email must reject casual seri');
        verify(Meta::evaluateApproval('seri', 'review_arrival_quality', ['send_supplier_email' => false])['decision'] === 'yes',
            'review_arrival_quality without supplier email may accept seri');
        verify(Meta::evaluateApproval('seri', 'create_purchase_order')['decision'] === 'yes',
            'Low-risk create_purchase_order keeps accepting seri');

        // 3. Runtime enforcement in Chat, LiveVoice::turn, and LiveVoice::confirm on a high-risk receipt/payment & vendor card
        $tag = bin2hex(random_bytes(3));
        Ledgers::create(['name' => "C2 Customer Town - C2 Customer $tag", 'group' => 'Sundry Debtors']);
        Ledgers::create(['name' => "C2 Bank $tag", 'group' => 'Bank Accounts']);
        $cid = newConv();
        [, $payCard] = Agent::runTool(Meta::ACTION_TOOL, [
            'action' => 'record_customer_receipt',
            'customer' => "C2 Customer $tag",
            'amount' => 3000,
            'received_into' => "C2 Bank $tag",
        ], $cid);
        $vBefore = (int)DB::value('SELECT count(*) FROM vouchers');
        foreach (['correct ah?', 'சரி?', 'confirm?', 'ok?'] as $q) {
            // Mock chat transport in case non-approval falls through to model
            Http::setTransport(fn() => ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Still awaiting your confirmation.']]]]], 'usageMetadata' => []]);
            Agent::message($cid, $q, [], null, null, $payCard['token']);
            verify((int)DB::value('SELECT count(*) FROM vouchers') === $vBefore, "Chat interrogative '$q' approved payment!");
        }

        // High-risk via LiveVoice::confirm & LiveVoice::turn
        [$session] = startAuditVoice();
        $vName = "C2 Vendor $tag";
        $vendorDraft = LiveVoice::tool($session + [
            'id' => 'c2-vendor',
            'name' => 'draft_vendor',
            'user_words' => "Add $vName from Chennai, unregistered, skip GST, PAN, phone, email, address, state, opening balance",
            'args' => ['name' => $vName, 'place' => 'Chennai', 'gst_status' => 'unregistered', 'skip' => 'pan,phone,email,address,state_name,opening_balance'],
        ]);
        verify(($vendorDraft['card']['type'] ?? null) === 'confirm', 'Expected vendor confirm card');
        $vTok = $vendorDraft['card']['token'];

        foreach (['correct ah?', 'சரி?', 'ok?', 'confirm?'] as $q) {
            $res = LiveVoice::turn($session + ['turn_id' => 'c2-q-' . bin2hex(random_bytes(3)), 'text' => $q, 'card_token' => $vTok]);
            verify($res['decided'] === null && !DB::value('SELECT id FROM ledgers WHERE party_name = ?', [$vName]),
                "LiveVoice::turn interrogative '$q' approved supplier!");
        }
        refused(fn() => LiveVoice::confirm($session + ['id' => 'c2-vendor', 'spoken' => 'seri', 'token' => $vTok]), 422, 'confirm vendor');
        refused(fn() => LiveVoice::confirm($session + ['id' => 'c2-vendor', 'spoken' => 'ok', 'token' => $vTok]), 422, 'confirm vendor');
        refused(fn() => LiveVoice::confirm($session + ['id' => 'c2-vendor', 'spoken' => 'correct ah?', 'token' => $vTok]), 422, 'Yes');
        refused(fn() => LiveVoice::turn($session + ['turn_id' => 'c2-casual', 'text' => 'seri', 'card_token' => $vTok]), 422, 'confirm vendor');
        verify(!DB::value('SELECT id FROM ledgers WHERE party_name = ?', [$vName]), 'Casual word created supplier');

        // Explicit confirm phrase works
        $ok = LiveVoice::turn($session + ['turn_id' => 'c2-explicit', 'text' => 'confirm vendor', 'card_token' => $vTok]);
        verify($ok['decided'] === 'confirm' && (bool)DB::value('SELECT id FROM ledgers WHERE party_name = ?', [$vName]),
            'Explicit "confirm vendor" did not save supplier');
    });

    $scenario('C3: Retrying phone-review "yes" 20x with same turn_id never confirms next supplier card; card_token enforced', function () {
        [$session] = startAuditVoice();
        $sid = $session['session_id'];
        $name = 'C3 Supplier ' . bin2hex(random_bytes(4));
        $askPhone = LiveVoice::tool($session + [
            'id' => 'c3-start',
            'name' => 'draft_vendor',
            'user_words' => "Add $name from Madurai, unregistered, skip PAN.",
            'args' => ['name' => $name, 'place' => 'Madurai', 'gst_status' => 'unregistered', 'skip' => 'pan'],
        ]);
        verify(($askPhone['card']['field'] ?? null) === 'phone', 'Expected initial phone question');
        $staged = LiveVoice::tool($session + [
            'id' => 'c3-phone',
            'name' => 'draft_vendor',
            'user_words' => 'Phone six zero zero zero zero zero zero zero zero two, skip email, address, state and opening balance',
            'args' => ['phone' => '6000000002', 'skip' => ['email', 'address', 'state_name', 'opening_balance']],
        ]);
        $phoneCard = $staged['card'];
        verify(($phoneCard['type'] ?? null) === 'purchase_question' && ($phoneCard['phone_review'] ?? null) === '6000000002',
            'Expected phone_review question before confirm');

        $turnId = 'phone-yes-retry-turn';
        $first = LiveVoice::turn($session + ['turn_id' => $turnId, 'text' => 'yes', 'card_token' => null, 'question_step' => $phoneCard['step_id']]);
        verify($first['decided'] === 'answer' && ($first['reply']['card']['type'] ?? null) === 'confirm',
            'Phone confirmation did not advance to vendor confirm card');
        $supplierToken = $first['reply']['card']['token'];

        // Replay the EXACT same (session_id, turn_id) 20 times: must return stored 'answer' decision and NEVER confirm supplier!
        for ($i = 0; $i < 20; $i++) {
            $replay = LiveVoice::turn($session + ['turn_id' => $turnId, 'text' => 'yes', 'card_token' => null, 'question_step' => $phoneCard['step_id']]);
            verify($replay['decided'] === 'answer' && $replay['call_id'] === $first['call_id'],
                "Retry #$i did not return the durable stored decision verbatim");
            verify(!DB::value('SELECT id FROM ledgers WHERE party_name = ?', [$name]),
                "Retry #$i approved the next supplier confirm card!");
        }
        verify((int)DB::value('SELECT count(*) FROM ai_live_turn_decisions WHERE session_id = ? AND turn_id = ?', [$sid, $turnId]) === 1,
            'Expected exactly 1 durable turn decision row');

        // Same turn_id with different text must be refused (409)
        refused(fn() => LiveVoice::turn($session + ['turn_id' => $turnId, 'text' => 'no', 'card_token' => null]), 409, 'already decided');

        // Fresh turn_id with null or wrong card_token when confirm card is open must refuse (409)
        refused(fn() => LiveVoice::turn($session + ['turn_id' => 'fresh-null-tok', 'text' => 'yes', 'card_token' => null]), 409, 'latest draft');
        refused(fn() => LiveVoice::turn($session + ['turn_id' => 'fresh-bad-tok', 'text' => 'yes', 'card_token' => 'wrong-token']), 409, 'latest draft');
        verify(!DB::value('SELECT id FROM ledgers WHERE party_name = ?', [$name]), 'Mismatched/null token approved supplier');

        // Matching card_token succeeds
        $confirmed = LiveVoice::turn($session + ['turn_id' => 'fresh-good-tok', 'text' => 'yes', 'card_token' => $supplierToken]);
        verify($confirmed['decided'] === 'confirm' && (bool)DB::value('SELECT id FROM ledgers WHERE party_name = ?', [$name]),
            'Matching token failed to confirm supplier');
    });

    $scenario('H2: Chat card_token rejects mismatched or wrong-conversation approvals', function () {
        $tag = bin2hex(random_bytes(3));
        $party = Books::ledgerId("H2 Supplier $tag", 'Sundry Creditors');
        $item = DB::insert('stock_items', ['name' => "H2 Urad $tag", 'kind' => 'raw', 'commodity' => 'urad',
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
        $cidA = newConv();
        $cidB = newConv();

        [, $cardA] = Agent::runTool('draft_purchase_order', [
            'party' => "H2 Supplier $tag", 'commodity' => "H2 Urad $tag", 'qty_input' => 10, 'qty_unit' => 'ton',
            'rate_input' => 90, 'rate_unit' => 'kg', 'delivery_place' => 'theni', 'payment_terms' => 'credit',
            'credit_days' => 15, 'eta' => 'unknown', 'cd_percent' => 0, 'skip' => 'advance_terms,broker,note',
        ], $cidA, 'agent', "H2 Supplier $tag 10 ton H2 Urad $tag 90 kg Theni credit 15 days ETA unknown skip advance terms broker note");
        verify(($cardA['type'] ?? null) === 'confirm' && isset($cardA['token']), 'Expected PO confirm card on A');
        $tokA = $cardA['token'];
        $dealsBefore = (int)DB::value('SELECT count(*) FROM purchase_orders');

        // Null token or wrong token on A -> 409
        refused(fn() => Agent::message($cidA, 'seri', [], null, null, null), 409, 'latest draft');
        refused(fn() => Agent::message($cidA, 'yes', [], null, null, 'stale-token-from-B'), 409, 'latest draft');
        // Sending A's card token inside B -> 409
        refused(fn() => Agent::message($cidB, 'yes', [], null, null, $tokA), 409, 'latest draft');
        verify((int)DB::value('SELECT count(*) FROM purchase_orders') === $dealsBefore, 'Mismatched card_token saved PO');

        // Normal non-approval message on A still works even with card_token passed
        Http::setTransport(fn() => ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Checked.']]]]], 'usageMetadata' => []]);
        $chatRes = Agent::message($cidA, 'How much is the rate?', [], null, null, $tokA);
        verify(($chatRes['message']['content'] ?? '') === 'Checked.', 'Non-approval chat turn failed when confirm card was open');

        // Matching token approves PO cleanly
        $approved = Agent::message($cidA, 'seri', [], null, null, $tokA);
        verify((int)DB::value('SELECT count(*) FROM purchase_orders') === $dealsBefore + 1 && !empty($approved['destination']),
            'Matching card_token failed to confirm PO');
    });

    $scenario('H3: ask_erp avoids duplicate ai_messages and serializes concurrent call_id execution', function () {
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'talker']);
        [$session] = startAuditVoice();
        $cid = $session['conversation_id'];

        Http::setTransport(fn() => ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Stock checked.']]]]], 'usageMetadata' => []]);
        $r1 = LiveVoice::tool($session + ['id' => 'h3-call-1', 'name' => 'ask_erp', 'args' => ['request' => 'Check stock']]);
        verify($r1['result']['say'] === 'Stock checked.' && (int)DB::value('SELECT count(*) FROM ai_messages WHERE conversation_id = ?', [$cid]) === 0,
            'ask_erp wrote messages into ai_messages before LiveVoice::end');

        // End writes the turn once (no duplication)
        LiveVoice::end($session + ['transcript' => [['role' => 'user', 'text' => 'Check stock'], ['role' => 'assistant', 'text' => 'Stock checked.']]]);
        $users = array_column(DB::all("SELECT content FROM ai_messages WHERE conversation_id = ? AND role = 'user' AND content IS NOT NULL ORDER BY id", [$cid]), 'content');
        $assistants = array_column(DB::all("SELECT content FROM ai_messages WHERE conversation_id = ? AND role = 'assistant' AND content IS NOT NULL ORDER BY id", [$cid]), 'content');
        verify($users === ['Check stock'] && $assistants === ['Stock checked.'], 'Expected exact single transcript turn after LiveVoice::end');

        // Concurrent pending reservation blocks duplicate Thinker invocation with 409, and error cleans up pending placeholder
        [$s2] = startAuditVoice();
        DB::exec('UPDATE ai_live_sessions SET tool_calls = ? WHERE id = ?', [
            json_encode(['concurrent-id' => ['name' => 'ask_erp', 'pending' => true]], JSON_THROW_ON_ERROR),
            $s2['session_id'],
        ]);
        refused(fn() => LiveVoice::tool($s2 + ['id' => 'concurrent-id', 'name' => 'ask_erp', 'args' => ['request' => 'Check stock']]),
            409, 'still in progress');

        // If Thinker fails (transport error), pending placeholder is cleaned up rather than wedging the call_id
        Http::setTransport(fn() => throw new HttpError('Model temporarily down', 503));
        try {
            LiveVoice::tool($s2 + ['id' => 'fail-cleanup-id', 'name' => 'ask_erp', 'args' => ['request' => 'Check stock']]);
            throw new RuntimeException('Expected HttpError from failing Thinker');
        } catch (HttpError) {
        }
        $stored = json_decode((string)DB::value('SELECT tool_calls FROM ai_live_sessions WHERE id = ?', [$s2['session_id']]), true);
        verify(!isset($stored['fail-cleanup-id']), 'Failed ask_erp leaked pending placeholder in tool_calls');
    });

    $scenario('H4: Event dedup, incomplete coverage fallback & clock-skew confirmation ordering', function () {
        [$session] = startAuditVoice();
        $sid = $session['session_id'];
        $now = date('c');

        // 1. event_id deduplication
        $batch = [
            ['event_id' => "$sid-1", 'seq' => 1, 'kind' => 'user_turn', 'at' => $now, 'data' => ['text' => 'First spoken line', 'turn_id' => 't-1']],
            ['event_id' => "$sid-2", 'seq' => 2, 'kind' => 'agent_turn', 'at' => $now, 'data' => ['text' => 'First reply']],
        ];
        $first = LiveVoice::events($session + ['events' => $batch, 'client_now' => $now]);
        $second = LiveVoice::events($session + ['events' => $batch, 'client_now' => $now]);
        verify($first === ['saved' => 2, 'acknowledged' => 2] && $second === ['saved' => 0, 'acknowledged' => 2],
            'Duplicate event_id batch was not deduplicated cleanly: ' . json_encode([$first, $second]));
        verify((int)DB::value('SELECT count(*) FROM ai_live_events WHERE session_id = ?', [$sid]) === 2, 'Expected 2 deduplicated event rows');

        // 2. Incomplete coverage (expected_turns/event_seq shortfall) MUST NOT discard client transcript
        $endIncomplete = LiveVoice::end($session + [
            'from_events' => true,
            'event_seq' => 3, // seq 3 missing!
            'expected_turns' => 2,
            'transcript' => [
                ['role' => 'user', 'text' => 'First spoken line'],
                ['role' => 'assistant', 'text' => 'First reply'],
                ['role' => 'user', 'text' => 'Second spoken line missing from events'],
            ],
        ]);
        verify($endIncomplete['transcript_source'] === 'client', 'Incomplete event coverage discarded client transcript!');
        $msgs = array_column(DB::all("SELECT content FROM ai_messages WHERE conversation_id = ? AND role = 'user' ORDER BY id", [$session['conversation_id']]), 'content');
        verify(in_array('Second spoken line missing from events', $msgs, true), 'Speech from un-uploaded event turn was lost');

        // 3. Clock-skew confirmation ordering: confirm at -10 min vs client_at + seq links by turn_id/client_seq
        [$sClock] = startAuditVoice();
        $sidC = $sClock['session_id'];
        $cidC = $sClock['conversation_id'];
        $tag = bin2hex(random_bytes(3));
        $supp = "H4 Skew Supplier $tag";
        Books::ledgerId($supp, 'Sundry Creditors');
        $item = DB::insert('stock_items', ['name' => "H4 Skew Urad $tag", 'kind' => 'raw', 'commodity' => 'urad',
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
        $poWords = "$supp kitta irunthu 10 ton H4 Skew Urad $tag 80 per kg Theni delivery credit 10 days ETA unknown. Skip all optional fields.";
        $draft = LiveVoice::tool($sClock + ['id' => 'h4-po', 'name' => 'draft_purchase_order', 'client_seq' => 1,
            'user_words' => $poWords,
            'args' => ['party' => $supp, 'commodity' => "H4 Skew Urad $tag", 'qty_input' => 10, 'qty_unit' => 'ton', 'rate_input' => 80,
                'rate_unit' => 'kg', 'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 10, 'eta' => 'unknown', 'cd_percent' => 0,
                'skip' => 'advance_terms,broker,note']]);
        verify(($draft['card']['type'] ?? null) === 'confirm', 'Expected PO confirm card for clock-skew test: ' . json_encode($draft['card'] ?? null));
        // Browser clock is 10 minutes ahead of server clock (`at` is later than server `confirm`!), turn_id links confirm to t-confirm
        $tAhead = date('c', time() + 600);
        LiveVoice::events($sClock + ['client_now' => $tAhead, 'events' => [
            ['event_id' => "$sidC-1", 'seq' => 1, 'kind' => 'user_turn', 'at' => $tAhead, 'data' => ['text' => $poWords, 'turn_id' => 't-draft']],
            ['event_id' => "$sidC-2", 'seq' => 2, 'kind' => 'user_turn', 'at' => $tAhead, 'data' => ['text' => 'seri', 'turn_id' => 't-confirm']],
        ]]);
        $poConf = LiveVoice::turn($sClock + ['turn_id' => 't-confirm', 'text' => 'seri', 'card_token' => $draft['card']['token'], 'client_seq' => 2]);
        verify(($poConf['decided'] ?? null) === 'confirm' && ($poConf['result']['status'] ?? null) === 'saved', 'Expected clock-skew PO confirmation to save');
        LiveVoice::events($sClock + ['client_now' => $tAhead, 'events' => [
            ['event_id' => "$sidC-3", 'seq' => 3, 'kind' => 'agent_turn', 'at' => $tAhead, 'data' => ['text' => 'PO saved.']],
            ['event_id' => "$sidC-4", 'seq' => 4, 'kind' => 'user_turn', 'at' => $tAhead, 'data' => ['text' => 'Next turn nothing saved']],
            ['event_id' => "$sidC-5", 'seq' => 5, 'kind' => 'agent_turn', 'at' => $tAhead, 'data' => ['text' => 'Arrival saved.']],
        ]]);
        $endC = LiveVoice::end($sClock + ['from_events' => true, 'event_seq' => 5, 'expected_turns' => 3, 'transcript' => [
            ['role' => 'user', 'text' => $poWords],
            ['role' => 'user', 'text' => 'seri'],
            ['role' => 'assistant', 'text' => 'PO saved.'],
            ['role' => 'user', 'text' => 'Next turn nothing saved'],
            ['role' => 'assistant', 'text' => 'Arrival saved.'],
        ]]);
        // 'PO saved.' must NOT be flagged (confirm stayed in t-confirm!), whereas 'Arrival saved.' in the next turn MUST be flagged!
        verify($endC['transcript_source'] === 'events' && $endC['unbacked_claims'] === 1,
            'Clock-skew confirmation ordering misattributed confirm to wrong turn: ' . json_encode($endC));
        $finalMsgs = array_column(DB::all("SELECT content FROM ai_messages WHERE conversation_id = ? AND role = 'assistant' ORDER BY id", [$cidC]), 'content');
        verify(in_array('PO saved.', $finalMsgs, true) && in_array('Arrival saved. [ERP: nothing was saved at this point.]', $finalMsgs, true),
            'Unexpected assistant claim notes after clock-skew ordering');
    });

    $scenario('H6: Hold-to-talk never degrades silently to continuous open mic when rejected', function () use (&$rejectListening, &$requests) {
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_listening' => 'hold']);
        $rejectListening = true;
        try {
            refused(fn() => startAuditVoice(), 502, 'Hold-to-talk could not be enabled');
        } finally {
            $rejectListening = false;
        }
        [$s, $res] = startAuditVoice();
        [, , $body] = end($requests);
        verify(($res['listening'] ?? null) === 'hold'
            && ($body['bidiGenerateContentSetup']['realtimeInputConfig']['automaticActivityDetection']['disabled'] ?? false) === true,
            'Hold-to-talk mode did not disable automaticActivityDetection when accepted');
    });

    $scenario('H7: Live sessions expose expires_at and extend expiry on resume', function () {
        $t0 = time();
        [$session, $started] = startAuditVoice();
        verify(isset($started['expires_at']) && strtotime($started['expires_at']) >= $t0 + 890, 'Start response missing ~900s expires_at');
        $dbStart = strtotime((string)DB::value('SELECT expires_at FROM ai_live_sessions WHERE id = ?', [$session['session_id']]));
        verify(abs($dbStart - strtotime($started['expires_at'])) <= 2, 'DB expires_at mismatches start response');

        // Push DB expires_at slightly back to verify resume advances it cleanly
        DB::exec("UPDATE ai_live_sessions SET expires_at = now() + interval '60 seconds' WHERE id = ?", [$session['session_id']]);
        $resumed = LiveVoice::start($session + ['resume_handle' => 'h7-handle']);
        $dbResumed = strtotime((string)DB::value('SELECT expires_at FROM ai_live_sessions WHERE id = ?', [$session['session_id']]));
        verify(isset($resumed['expires_at']) && $dbResumed >= $t0 + 890 && abs($dbResumed - strtotime($resumed['expires_at'])) <= 2,
            'Resume did not extend expires_at to full session TTL');
    });

    $scenario('Broker loop & Tanglish skip/unknown/claim regression (conv 75 live trace)', function () {
        $tag = bin2hex(random_bytes(3));
        Ledgers::create(['name' => "Conv75 Town - Conv75 Impex $tag", 'group' => 'Sundry Creditors']);
        DB::insert('stock_items', ['name' => "Conv75 FAQ Urad $tag", 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ',
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
        [$s] = startAuditVoice();
        // 1. Unknown ETA in real Tanglish ("Time window kidayathu, delivery date illa.") is accepted cleanly
        $step1 = LiveVoice::tool($s + ['id' => 'c75-1', 'name' => 'draft_purchase_order',
            'user_words' => "Conv75 Impex $tag 60 ton Conv75 FAQ Urad $tag 90 per kg Theni delivery advance 3% cash cutting Time window kidayathu, delivery date illa.",
            'args' => ['party' => "Conv75 Impex $tag", 'commodity' => "Conv75 FAQ Urad $tag", 'qty_input' => 60, 'qty_unit' => 'ton',
                'rate_input' => 90, 'rate_unit' => 'kg', 'delivery_place' => 'theni', 'payment_terms' => 'advance',
                'cd_percent' => 3, 'eta' => 'unknown']]);
        verify(($step1['card']['field'] ?? null) === 'advance_terms', 'Expected advance_terms after valid Tanglish ETA unknown: ' . json_encode($step1));
        // 2. "Skip panniru." deterministically skips advance_terms via LiveVoice::turn()
        $turnSkip = LiveVoice::turn($s + ['turn_id' => 'c75-t1', 'text' => 'Skip panniru.', 'question_step' => $step1['card']['step_id']]);
        verify(($turnSkip['decided'] ?? null) === 'answer' && ($turnSkip['reply']['card']['field'] ?? null) === 'broker',
            'Expected Skip panniru to advance to broker: ' . json_encode($turnSkip));
        // 3. Unresolved broker name is NOT kept in erp_state.captured and explains it was not found
        $badBroker = LiveVoice::tool($s + ['id' => 'c75-2', 'name' => 'draft_purchase_order',
            'user_words' => 'Nonexistent Broker XYZ', 'args' => ['broker' => 'Nonexistent Broker XYZ']]);
        verify(($badBroker['card']['field'] ?? null) === 'broker'
            && !isset($badBroker['result']['erp_state']['captured']['Broker'])
            && str_contains((string)($badBroker['card']['text'] ?? ''), 'could not find'),
            'Unresolved broker must be cleared from captured state with clear explanation: ' . json_encode($badBroker));
        // 4. Saying "இல்ல, வேற எதுவும் இல்ல." on optional broker skips remaining optional fields straight to Save purchase order? confirm card
        $turnDone = LiveVoice::turn($s + ['turn_id' => 'c75-t2', 'text' => 'இல்ல, வேற எதுவும் இல்ல.', 'question_step' => $badBroker['card']['step_id']]);
        verify(($turnDone['decided'] ?? null) === 'answer' && ($turnDone['reply']['card']['type'] ?? null) === 'confirm'
            && ($turnDone['reply']['card']['title'] ?? null) === 'Save purchase order?',
            'Expected Tamil nothing-else to skip remaining optional fields and open confirm card: ' . json_encode($turnDone));
        // 5. Unbacked "draft create aagiduchu" hallucination is caught by Meta::claims()
        verify(!empty(Meta::claims('Purchase order draft ippo create aagiduchu.')['saved']),
            'Expected unbacked Tanglish draft create aagiduchu claim to be caught');
    });

    $scenario('Auto-extract lorry/proforma/weight from uploaded documents & catch Conv75 developer-request claims', function () {
        $tag = bin2hex(random_bytes(3));
        $sup = Ledgers::create(['name' => "DocExtract Town - DocExtract Impex $tag", 'group' => 'Sundry Creditors']);
        $itemId = (int)DB::insert('stock_items', ['name' => "DocExtract FAQ Urad $tag", 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ',
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
        $po = Purchase::create([
            'party_ledger_id' => (int)$sup['id'], 'item_id' => $itemId, 'order_date' => date('Y-m-d'),
            'qty_kg' => 60000, 'rate_input' => 90, 'rate_unit' => 'kg',
            'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 15,
        ]);
        $ref = (int)$po['ref_no'];
        $plate = 'TN30DX' . random_int(1000, 9999);
        $pf = "PF-DOC-$tag";
        $attachDoc = static function (int $cid, string $type, array $fields, ?int $liveCid = null): int {
            $sha = hash('sha256', $type . json_encode($fields) . bin2hex(random_bytes(8)));
            $docId = (int)DB::insert('documents', [
                'file_path' => "test/$sha.pdf", 'mime' => 'application/pdf', 'sha256' => $sha,
                'doc_type' => $type, 'status' => 'read', 'match_status' => 'unmatched',
                'fields' => $fields, 'uploaded_by' => Auth::id(), 'live_conversation_id' => $liveCid,
            ]);
            if ($liveCid === null) {
                DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'user', 'content' => 'Attached doc',
                    'masked_content' => 'Attached doc', 'attachments' => DB::arr([$docId]), 'source_channel' => 'chat']);
            }
            return $docId;
        };

        // 1. Pre-uploaded proforma + Theni weighbridge slip auto-populate vehicle_no, proforma_no, theni_net_kg without dictation
        $cid1 = newConv();
        $attachDoc($cid1, 'proforma', ['vehicle_no' => $plate, 'proforma_no' => $pf, 'seller' => "DocExtract Impex $tag"]);
        $attachDoc($cid1, 'theni_weighbridge', ['vehicle_no' => $plate, 'net' => 29850]);
        [$res1, $card1] = Agent::runTool('draft_lorry_arrival', ['ref_no' => $ref], $cid1, 'voice', "Lorry arrived for Ref $ref");
        verify(($card1['type'] ?? null) === 'purchase_question' && ($card1['field'] ?? null) === 'delivery_place',
            'Expected delivery_place directly after doc extraction without asking vehicle/proforma/weight: ' . json_encode([$res1, $card1]));
        verify(($res1['from_documents']['vehicle_no'] ?? null) === $plate
            && ($res1['from_documents']['proforma_no'] ?? null) === $pf
            && abs((float)($res1['from_documents']['theni_net_kg'] ?? 0) - 29850.0) < 0.01,
            'Expected from_documents metadata for extracted arrival fields: ' . json_encode($res1));
        verify(str_contains((string)($card1['draft_feedback'] ?? ''), $plate) && str_contains((string)($card1['draft_feedback'] ?? ''), $pf),
            'Expected draft_feedback showing document-extracted values: ' . json_encode($card1));

        // 2. Confirming delivery place opens Record lorry arrival? card with read-from-document note and NO unheard weight warning
        [$res1b, $card1b] = Agent::runTool('draft_lorry_arrival', ['delivery_place' => 'theni'], $cid1, 'voice', 'Theni delivery');
        verify(($card1b['type'] ?? null) === 'confirm' && ($card1b['title'] ?? null) === 'Record lorry arrival?'
            && str_contains((string)($card1b['note'] ?? ''), 'Read from uploaded document')
            && empty($card1b['check']),
            'Expected clean confirm card with document note and no unheard weight warning: ' . json_encode([$res1b, $card1b]));

        // 3. Single-turn arrival with "Ref X, Theni delivery" when docs are already uploaded goes straight to confirm card
        $cidSingle = newConv();
        $attachDoc($cidSingle, 'proforma', ['vehicle_no' => $plate, 'proforma_no' => $pf]);
        $attachDoc($cidSingle, 'theni_weighbridge', ['vehicle_no' => $plate, 'net' => 29850]);
        [, $cardSingle] = Agent::runTool('draft_lorry_arrival', ['ref_no' => $ref, 'delivery_place' => 'theni'], $cidSingle, 'voice', "Ref $ref Theni delivery");
        verify(($cardSingle['type'] ?? null) === 'confirm' && ($cardSingle['title'] ?? null) === 'Record lorry arrival?',
            'Single-turn arrival with uploaded docs + spoken delivery_place should reach confirm card directly: ' . json_encode($cardSingle));

        // 4. Mid-draft upload in Live Talk signals refresh_arrival_draft (without leaking OCR text) and re-running fills draft
        [$liveSession] = startAuditVoice();
        $liveCid = (int)$liveSession['conversation_id'];
        $askVeh = LiveVoice::tool($liveSession + ['id' => 'arr-open', 'name' => 'draft_lorry_arrival',
            'user_words' => "Lorry arrived for Ref $ref", 'args' => ['ref_no' => $ref]]);
        verify(($askVeh['card']['field'] ?? null) === 'vehicle_no', 'Expected vehicle_no question before upload: ' . json_encode($askVeh));
        $dPf = $attachDoc($liveCid, 'proforma', ['vehicle_no' => $plate, 'proforma_no' => $pf], $liveCid);
        $dWb = $attachDoc($liveCid, 'theni_weighbridge', ['vehicle_no' => $plate, 'net' => 29850], $liveCid);
        $evReply = LiveVoice::registerEvidence($liveSession + ['document_ids' => [$dPf, $dWb]]);
        verify(($evReply['refresh_arrival_draft'] ?? false) === true, 'Expected refresh_arrival_draft on active arrival draft: ' . json_encode($evReply));
        verify(!str_contains(json_encode($evReply), $plate) && !str_contains(json_encode($evReply), $pf),
            'Evidence reply must never expose OCR plate or proforma directly to voice provider');
        $refreshed = LiveVoice::tool($liveSession + ['id' => 'arr-refresh', 'name' => 'draft_lorry_arrival', 'user_words' => '', 'args' => []]);
        verify(($refreshed['card']['field'] ?? null) === 'delivery_place'
            && ($refreshed['result']['from_documents']['vehicle_no'] ?? null) === $plate,
            'Re-running arrival draft after Live upload did not populate extracted fields: ' . json_encode($refreshed));

        // 5. Explicit user override replaces document-extracted proforma_no cleanly
        [$resOverride] = Agent::runTool('draft_lorry_arrival', ['proforma_no' => 'PF-USER-999'], $cid1, 'voice', 'Proforma PF-USER-999');
        verify(!isset($resOverride['from_documents']['proforma_no']),
            'Explicit user proforma_no override should clear doc_extracted flag: ' . json_encode($resOverride));

        // 6. Ambiguous multi-lorry docs do NOT guess vehicle_no
        $cidAmbig = newConv();
        $attachDoc($cidAmbig, 'proforma', ['vehicle_no' => 'TN30AA1111', 'proforma_no' => 'PF-A1']);
        $attachDoc($cidAmbig, 'proforma', ['vehicle_no' => 'TN30BB2222', 'proforma_no' => 'PF-B2']);
        [, $cardAmbig] = Agent::runTool('draft_lorry_arrival', ['ref_no' => $ref], $cidAmbig, 'voice', "Ref $ref");
        verify(($cardAmbig['type'] ?? null) === 'purchase_question' && ($cardAmbig['field'] ?? null) === 'vehicle_no',
            'Ambiguous two-lorry upload must still ask for vehicle_no instead of guessing: ' . json_encode($cardAmbig));

        // 7. Conv 75 Tamil/Tanglish hallucinated developer-request phrases are caught by Meta::claims()
        verify(!empty(Meta::claims('உங்கள் கோரிக்கையை பதிவு செய்துவிட்டேன்.')['saved']), 'Missed Tamil பதிவு செய்துவிட்டேன்');
        verify(!empty(Meta::claims('Developer-ku petition record pannen.')['saved']), 'Missed Tanglish record pannen');
        verify(!empty(Meta::claims('Developer-ku request panniten, anuppiten.')['saved']), 'Missed Tanglish request panniten / anuppiten');
        verify(!empty(Meta::claims('Ref 3791 lorry register aayiduchu.')['saved']), 'Missed Tanglish register aayiduchu');
        verify(!empty(Meta::claims('Kandippa panniten, update panniten.')['changed']), 'Missed Tanglish kandippa panniten / update panniten');

        // 8. Conv 75 / Conv 68 spoken confirmation phrases work deterministically
        verify(Meta::approval('Yes, confirm panren.') === 'yes', 'Expected "Yes, confirm panren." to resolve to yes');
        verify(Meta::approval('கன்பார்ம் இட்.') === 'yes', 'Expected "கன்பார்ம் இட்." to resolve to yes');
    });

    $scenario('Live Track 1 fixes: structured QC, bare advance, error claims, DataSets aliases & Tanglish completion/yes', function () {
        $tag = bin2hex(random_bytes(3));
        $supName = "Chennai - Mach Impex $tag";
        $sup = Ledgers::create(['name' => $supName, 'group' => 'Sundry Creditors']);
        $supId = (int)$sup['id'];
        $itemName = "LiveTrack1 FAQ Urad $tag";
        $itemId = (int)DB::insert('stock_items', [
            'name' => $itemName, 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ',
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"),
        ]);
        $po = Purchase::create([
            'party_ledger_id' => $supId, 'item_id' => $itemId, 'order_date' => date('Y-m-d'),
            'qty_kg' => 50000, 'rate_input' => 90, 'rate_unit' => 'kg',
            'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 15,
        ]);
        $poId = (int)$po['id'];
        $plate = 'TN30LT' . random_int(1000, 9999);
        $load = Loads::create($poId, ['vehicle_no' => $plate, 'theni_net_kg' => 19850, 'bags' => 400], 'screen');
        $loadId = (int)$load['id'];

        // Issue 1: submit_qc_report exposes shortage_kg, mesh6_g, mesh4_g, severity & suggested_deduction_per_kg cleanly
        Auth::actAs('qc');
        verify(!Auth::seesMoney(), 'QC role must not see money');
        $qcCid = newConv();
        [, $qcCard] = Agent::runTool(Meta::ACTION_TOOL, [
            'action' => 'submit_qc_report',
            'load' => $plate,
            'qc_status' => 'issues_found',
            'shortage_kg' => 150,
            'dust' => 'yes',
            'small_grain' => 'yes',
            'moisture_pct' => 13.5,
            'mesh6_g' => 22.5,
            'mesh4_g' => 14.0,
            'severity' => 'moderate',
            'suggested_deduction_per_kg' => 1.50,
            'notes' => 'Dust and small grain observed',
        ], $qcCid);
        verify(($qcCard['type'] ?? null) === 'confirm' && !empty($qcCard['token']),
            'Expected submit_qc_report confirm card: ' . json_encode($qcCard));
        $qcCardMap = array_column($qcCard['lines'], 1, 0);
        verify(($qcCardMap['Weight shortage (kg)'] ?? null) === '150'
            && ($qcCardMap['Suggested claim rate (Rs/kg)'] ?? null) === '1.5'
            && ($qcCardMap['Severity'] ?? null) === 'moderate',
            'Expected structured shortage/claim/severity lines on QC confirm card: ' . json_encode($qcCard['lines']));
        $qcExec = Agent::execute($qcCard['token']);
        verify(!array_key_exists('suggested_deduction_per_kg', $qcExec['record'] ?? [])
            && !array_key_exists('has_suggested_deduction', $qcExec['record'] ?? []),
            'QC execution response must strip commercial deduction fields');
        $qcRead = QualityControl::getForLoad($loadId)['latest'];
        verify(!array_key_exists('suggested_deduction_per_kg', $qcRead)
            && !array_key_exists('has_suggested_deduction', $qcRead)
            && (float)$qcRead['shortage_kg'] === 150.0
            && (float)$qcRead['claimable_shortage_kg'] === 100.0
            && !empty($qcRead['defects_json']['dust'])
            && !empty($qcRead['defects_json']['small_grain'])
            && (float)$qcRead['defects_json']['mesh6_g'] === 22.5
            && (float)$qcRead['defects_json']['mesh4_g'] === 14.0
            && ($qcRead['defects_json']['severity'] ?? null) === 'moderate',
            'QC report missing structured fields or leaked deduction: ' . json_encode($qcRead));
        Auth::actAs('owner');
        $ownerQc = QualityControl::getForLoad($loadId)['latest'];
        verify((float)($ownerQc['suggested_deduction_per_kg'] ?? 0) === 1.5
            && ($ownerQc['has_suggested_deduction'] ?? false) === true,
            'Owner must see QC suggested deduction per kg: ' . json_encode($ownerQc));
        $excDetail = json_decode((string)DB::value('SELECT detail FROM exceptions WHERE id = ?', [(int)$ownerQc['claim_exception_id']]), true);
        verify(str_contains((string)($excDetail['basis'] ?? ''), 'Shortage 150 kg')
            && str_contains((string)($excDetail['basis'] ?? ''), '₹1.50/kg'),
            'Exception basis did not include structured shortage & QC deduction rate: ' . json_encode($excDetail));

        // Issue 2: Bare "advance" passed in advance_terms when payment_terms is advance never triggers "Not heard: Advance terms."
        [$sAdv] = startAuditVoice();
        foreach (['advance', 'advance payment', 'payment terms advance'] as $idx => $bareAdv) {
            $advRes = LiveVoice::tool($sAdv + [
                'id' => "adv-$idx",
                'name' => 'draft_purchase_order',
                'user_words' => "$supName 50 ton $itemName 90 per kg Theni delivery ETA unknown payment terms advance",
                'args' => [
                    'party' => $supName, 'commodity' => $itemName, 'qty_input' => 50, 'qty_unit' => 'ton',
                    'rate_input' => 90, 'rate_unit' => 'kg', 'delivery_place' => 'theni', 'eta' => 'unknown',
                    'payment_terms' => 'advance', 'advance_terms' => $bareAdv, 'start_new' => 'yes',
                ],
            ]);
            verify(($advRes['card']['field'] ?? null) === 'advance_terms'
                && empty($advRes['result']['not_heard'])
                && empty($advRes['card']['note'])
                && !str_contains((string)($advRes['result']['say'] ?? ''), 'did not catch'),
                "Bare advance_terms '$bareAdv' polluted not_heard: " . json_encode($advRes));
        }
        // Genuine advance terms in words are still accepted cleanly
        $advReal = LiveVoice::tool($sAdv + [
            'id' => 'adv-real',
            'name' => 'draft_purchase_order',
            'user_words' => '50000 before loading',
            'args' => ['advance_terms' => '50000 before loading'],
        ]);
        verify(($advReal['card']['field'] ?? null) === 'cd_percent',
            'Real advance_terms did not advance to cd_percent: ' . json_encode($advReal));

        // Issue 3: Error / failure reporting never false-alarms Meta::claims(), while real unbacked claims still catch
        foreach (['Adhu error aagiduchu.', 'Save fail aagiduchu.', 'Update panna mudiyala.', 'Adhu problem aagiduchu.',
            'தப்பு ஆகிவிட்டது.', 'செய்ய முடியாது.', 'Save panna mudiyadhu.'] as $errText) {
            $c = Meta::claims($errText);
            verify($c['saved'] === [] && $c['changed'] === [],
                "Claim guard false positive on error/inability text '$errText': " . json_encode($c));
        }
        verify(!empty(Meta::claims('Adhu error aagiduchu, aana order save panniten.')['saved']),
            'Expected contrast save claim after error clause to still be caught');
        verify(!empty(Meta::claims('Order update aagiduchu.')['changed']),
            'Expected unbacked update aagiduchu to still be caught');

        // Issue 4: DataSets::read() accepts natural ID aliases while preserving role checks and 422 on missing id
        $byId = DataSets::read('supplier_position', ['id' => $supId]);
        foreach (['party_ledger_id', 'supplier_id', 'ledger_id'] as $alias) {
            $byAlias = DataSets::read('supplier_position', [$alias => $supId]);
            verify($byAlias['result']['record']['party'] === $byId['result']['record']['party']
                && $byAlias['result']['link'] === "/ledgers/$supId",
                "supplier_position failed with alias $alias");
            $stmtAlias = DataSets::read('ledger_statement', [$alias => $supId]);
            verify($stmtAlias['result']['link'] === "/ledgers/$supId",
                "ledger_statement failed with alias $alias");
        }
        foreach (['purchase_order', 'purchase_clearance', 'purchase_verification'] as $poDataset) {
            $resPo = DataSets::read($poDataset, ['po_id' => $poId]);
            verify(!empty($resPo['result']['record']) && str_contains((string)($resPo['result']['link'] ?? ''), "/purchase/deals/$poId"),
                "$poDataset failed with po_id alias");
        }
        refused(fn() => DataSets::read('supplier_position', []), 422, 'Supplier position id');
        Auth::actAs('qc');
        refused(fn() => DataSets::read('supplier_position', ['party_ledger_id' => $supId]), 403, '');
        refused(fn() => DataSets::read('purchase_order', ['po_id' => $poId]), 403, '');
        Auth::actAs('owner');

        // Issue 5a: Tanglish/Tamil completion phrases in PurchaseConversation::isFinishOptional()
        foreach (['இல்ல, கம்ப்ளீட் பண்ணிக்கோ.', 'கம்ப்ளீட் பண்ணிக்கோ', 'இல்ல கம்ப்ளீட் பண்ணு',
            'complete panniko', 'complete pannu', 'complete pannunga', 'ok, complete pannu', 'sari complete pannunga'] as $fin) {
            verify(PurchaseConversation::isFinishOptional($fin), "isFinishOptional missed '$fin'");
        }
        foreach (['complete panniko?', 'complete pannalama', 'இல்ல, கம்ப்ளீட் பண்ணிக்கோ?'] as $notFin) {
            verify(!PurchaseConversation::isFinishOptional($notFin), "isFinishOptional accepted question '$notFin'");
        }
        [$sComp] = startAuditVoice();
        $compDraft = LiveVoice::tool($sComp + [
            'id' => 'comp-1',
            'name' => 'draft_purchase_order',
            'user_words' => "$supName 25 ton $itemName 90 per kg Theni delivery credit 15 days ETA unknown",
            'args' => [
                'party' => $supName, 'commodity' => $itemName, 'qty_input' => 25, 'qty_unit' => 'ton',
                'rate_input' => 90, 'rate_unit' => 'kg', 'delivery_place' => 'theni',
                'payment_terms' => 'credit', 'credit_days' => 15, 'eta' => 'unknown',
            ],
        ]);
        verify(($compDraft['card']['field'] ?? null) === 'advance_terms', 'Expected optional advance_terms question');
        $compTurn = LiveVoice::turn($sComp + [
            'turn_id' => 'comp-turn-1',
            'text' => 'இல்ல, கம்ப்ளீட் பண்ணிக்கோ.',
            'question_step' => $compDraft['card']['step_id'],
        ]);
        verify(($compTurn['decided'] ?? null) === 'answer'
            && ($compTurn['reply']['card']['type'] ?? null) === 'confirm'
            && ($compTurn['reply']['card']['title'] ?? null) === 'Save purchase order?',
            'Expected Tamil completion phrase to skip optional fields to confirm card: ' . json_encode($compTurn));

        // Issue 5b: Single-candidate fuzzy did-you-mean party/vendor deterministically confirms on "ஆமாம்."
        $fuzzyCid = newConv();
        $fuzzySaid = "Chennai Mac Impex $tag";
        [, $fuzzyPartyCard] = Agent::runTool('draft_purchase_order', ['party' => $fuzzySaid], $fuzzyCid, 'voice', $fuzzySaid);
        verify(($fuzzyPartyCard['type'] ?? null) === 'purchase_question'
            && ($fuzzyPartyCard['field'] ?? null) === 'party'
            && ($fuzzyPartyCard['choices'] ?? []) === [$supName],
            'Expected single-candidate fuzzy party question: ' . json_encode($fuzzyPartyCard));
        verify(PurchaseConversation::input($fuzzyCid, 'ஆமாம்?') === null,
            'Interrogative "ஆமாம்?" must not confirm fuzzy party');
        verify(PurchaseConversation::input($fuzzyCid, 'ஆமாம்.') === ['draft_purchase_order', ['party' => $supName]],
            'Single-choice fuzzy party did not resolve deterministically on "ஆமாம்."');
        $chatFuzzyRes = Agent::message($fuzzyCid, 'ஆமாம்.');
        verify($chatFuzzyRes['model'] === null && ($chatFuzzyRes['workflow_card']['field'] ?? null) === 'commodity',
            'Chat "ஆமாம்." did not advance past single-choice fuzzy party deterministically: ' . json_encode($chatFuzzyRes));

        $arrCid = newConv();
        $fuzzyVendorSaid = "Chennai Mash Impex $tag";
        [, $fuzzyVendorCard] = Agent::runTool('draft_lorry_arrival', ['vendor' => $fuzzyVendorSaid], $arrCid, 'voice', $fuzzyVendorSaid);
        verify(($fuzzyVendorCard['type'] ?? null) === 'purchase_question'
            && ($fuzzyVendorCard['field'] ?? null) === 'vendor'
            && ($fuzzyVendorCard['choices'] ?? []) === [$supName],
            'Expected single-candidate fuzzy vendor question: ' . json_encode($fuzzyVendorCard));
        verify(PurchaseConversation::input($arrCid, 'ஆமாம்.') === ['draft_lorry_arrival', ['vendor' => $supName]],
            'Single-choice fuzzy vendor did not resolve deterministically on "ஆமாம்."');
        $arrFuzzyRes = Agent::message($arrCid, 'ஆமாம்.');
        verify($arrFuzzyRes['model'] === null && ($arrFuzzyRes['workflow_card']['field'] ?? null) === 'vehicle_no',
            'Chat "ஆமாம்." did not advance past single-choice fuzzy vendor deterministically: ' . json_encode($arrFuzzyRes));
    });

    $scenario('Startup latency & Ready gate: pre-loaded briefing_card, masked <call_start_briefing>, and responsive office VAD', function () use (&$requests) {
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'direct', 'live_listening' => 'office']);
        // Seed another recent chat with a phone number in its title and an open draft so Briefing::read(null) includes it
        $otherCid = DB::insert('ai_conversations', [
            'user_id' => Auth::id(),
            'title' => 'Call supplier 9876543210 urgent',
            'approval_mode' => 'manual',
        ]);
        Agent::runTool('draft_purchase_order', ['party' => 'Startup Test Party'], $otherCid, 'chat', 'Startup Test Party');

        $beforeCount = count($requests);
        [, $res] = startAuditVoice();
        verify(($res['briefing_card']['briefing'] ?? false) === true && ($res['workflow_card'] ?? null) === null,
            'Expected pre-loaded briefing_card on fresh Live Talk start: ' . json_encode($res));

        $mintPayload = null;
        for ($i = count($requests) - 1; $i >= $beforeCount; $i--) {
            if ($requests[$i][0] === 'POST') { $mintPayload = $requests[$i][2]; break; }
        }
        verify(is_array($mintPayload), 'Expected GeminiLive POST mint payload');
        $sysText = (string)($mintPayload['bidiGenerateContentSetup']['systemInstruction']['parts'][0]['text'] ?? '');
        verify(str_contains($sysText, '<call_start_briefing>') && str_contains($sysText, '</call_start_briefing>'),
            'Expected <call_start_briefing> injected into Live Voice system instruction');
        verify(!str_contains($sysText, '9876543210'),
            'Phone number leaked unmasked into <call_start_briefing> when conversation_id was null');
        $aad = $mintPayload['bidiGenerateContentSetup']['realtimeInputConfig']['automaticActivityDetection'] ?? [];
        verify(($aad['startOfSpeechSensitivity'] ?? null) === 'START_SENSITIVITY_HIGH'
            && ($aad['endOfSpeechSensitivity'] ?? null) === 'END_SENSITIVITY_LOW'
            && ($aad['prefixPaddingMs'] ?? null) === 200
            && ($aad['silenceDurationMs'] ?? null) === 750,
            'Expected responsive office VAD config (HIGH/LOW/200ms/750ms), got: ' . json_encode($aad));

        // When an open workflow card exists in the conversation, workflow_card wins and briefing_card is omitted
        [, $resWithDraft] = startAuditVoice(['conversation_id' => $otherCid]);
        verify(($resWithDraft['workflow_card']['type'] ?? null) === 'purchase_question'
            && ($resWithDraft['briefing_card'] ?? null) === null,
            'Expected workflow_card without briefing_card when resuming a conversation with an open draft');
    });

    $scenario('Interactive chat cards: role-safe picker API (zero PII/money) & deterministic field input varieties', function () {
        $tag = substr(bin2hex(random_bytes(3)), 0, 6);
        $sup = Ledgers::create([
            'name' => "Theni - Picker Test Traders $tag",
            'group' => 'Sundry Creditors',
            'gstin' => '33ABCDE1234F1Z5',
            'phone' => '9876543219',
        ]);
        $brk = Ledgers::create([
            'name' => "Theni - Picker Broker $tag",
            'group' => 'Sundry Creditors',
            'is_broker' => true,
        ]);
        $rawItem = DB::one("SELECT id, name FROM stock_items WHERE kind = 'raw' AND is_active ORDER BY id LIMIT 1");
        verify($rawItem !== null, 'Expected at least one active raw stock item');
        $po = Purchase::create([
            'party_ledger_id' => (int)$sup['id'],
            'item_id' => (int)$rawItem['id'],
            'qty_kg' => 30000,
            'rate_input' => 92.75,
            'rate_unit' => 'kg',
            'delivery_place' => 'theni',
            'payment_terms' => 'advance',
        ]);

        // 1. Role-safe picker endpoint & zero-PII / zero-money guarantees
        $sups = PurchaseConversation::pickerOptions('suppliers');
        verify($sups['kind'] === 'suppliers' && count($sups['items']) > 0, 'Expected suppliers picker items');
        $foundSup = null;
        foreach ($sups['items'] as $it) {
            verify(array_keys($it) === ['value', 'label', 'sub'], 'Picker item must expose only value, label, sub: ' . json_encode($it));
            if ($it['value'] === $sup['name']) $foundSup = $it;
        }
        verify($foundSup !== null && $foundSup['label'] === "Picker Test Traders $tag" && $foundSup['sub'] === 'Theni',
            'Expected supplier label/sub split without PII: ' . json_encode($foundSup));
        verify(!str_contains(json_encode($sups), '33ABCDE1234F1Z5') && !str_contains(json_encode($sups), '9876543219'),
            'Supplier picker leaked GSTIN or phone');

        $brks = PurchaseConversation::pickerOptions('brokers');
        verify(in_array($brk['name'], array_column($brks['items'], 'value'), true), 'Expected broker in brokers picker');

        $comms = PurchaseConversation::pickerOptions('commodities');
        verify(in_array($rawItem['name'], array_column($comms['items'], 'value'), true), 'Expected raw stock item in commodities picker');

        $pos = PurchaseConversation::pickerOptions('open_pos');
        $foundPo = null;
        foreach ($pos['items'] as $it) {
            if ($it['value'] === (string)$po['ref_no']) $foundPo = $it;
        }
        verify($foundPo !== null && str_contains($foundPo['label'], 'Ref ' . $po['ref_no'])
            && array_keys($foundPo) === ['value', 'label', 'sub']
            && !str_contains($foundPo['label'] . ' ' . $foundPo['sub'], '₹')
            && !str_contains($foundPo['label'] . ' ' . $foundPo['sub'], '92.75'),
            'Expected open PO picker entry without prices/money: ' . json_encode($foundPo));

        $states = PurchaseConversation::pickerOptions('states');
        verify(($states['items'][0]['value'] ?? null) === 'Tamil Nadu', 'Expected Tamil Nadu first in states picker');
        refused(fn() => PurchaseConversation::pickerOptions('invalid_kind'), 404, 'Unknown picker list');

        // Role enforcement: mill gets suppliers/commodities/open_pos but not brokers; qc is denied commercial lists
        Auth::actAs('mill');
        try {
            verify(count(PurchaseConversation::pickerOptions('suppliers')['items']) > 0, 'Mill should list suppliers for arrivals');
            verify(count(PurchaseConversation::pickerOptions('open_pos')['items']) > 0, 'Mill should list open POs for arrivals');
            refused(fn() => PurchaseConversation::pickerOptions('brokers'), 403, 'Not allowed');
        } finally { Auth::actAs('owner'); }

        Auth::actAs('qc');
        try {
            refused(fn() => PurchaseConversation::pickerOptions('suppliers'), 403, 'Not allowed');
            refused(fn() => PurchaseConversation::pickerOptions('open_pos'), 403, 'Not allowed');
            refused(fn() => PurchaseConversation::pickerOptions('brokers'), 403, 'Not allowed');
            verify(count(PurchaseConversation::pickerOptions('states')['items']) > 0, 'QC should still read static states list');
        } finally { Auth::actAs('owner'); }

        // 2. Turn-1 draft_purchase_order({}) emits supplier picker card & advances deterministically through every input variety
        $cid = newConv();
        [, $c1] = Agent::runTool('draft_purchase_order', [], $cid, 'agent', 'Create a purchase order');
        verify(($c1['type'] ?? null) === 'purchase_question'
            && ($c1['field'] ?? null) === 'party'
            && ($c1['input_kind'] ?? null) === 'picker'
            && ($c1['picker'] ?? null) === 'suppliers'
            && ($c1['picker_label'] ?? null) === 'List suppliers'
            && !empty($c1['allow_add_new'])
            && empty($c1['narrow_choices']),
            'Expected expandable supplier picker card on turn 1: ' . json_encode($c1));

        $steps = [
            [$sup['name'], 'commodity', 'picker', 'commodities'],
            [$rawItem['name'], 'quantity', 'quantity', null],
            ['30 ton', 'rate', 'rate', null],
            ['90 per kg', 'delivery_place', 'segmented', null],
            ['theni', 'eta', 'eta', null],
            ['2026-12-20', 'payment_terms', 'segmented', null],
            ['Advance', 'advance_terms', 'text_presets', null],
            ['50% advance', 'cd_percent', 'number_presets', null],
            ['2%', 'broker', 'picker', 'brokers'],
        ];
        $cur = $c1;
        foreach ($steps as [$val, $expectField, $expectKind, $expectPicker]) {
            $replyText = ($cur['reply_label'] ?? $cur['field']) . ': ' . $val;
            $res = Agent::message($cid, $replyText);
            $wc = $res['workflow_card'] ?? null;
            verify($res['model'] === null
                && ($wc['field'] ?? null) === $expectField
                && ($wc['input_kind'] ?? null) === $expectKind
                && ($expectPicker === null || ($wc['picker'] ?? null) === $expectPicker),
                "Expected deterministic advance on '$replyText' -> field=$expectField kind=$expectKind, got: " . json_encode($wc));
            $cur = $wc;
        }

        // 3. Turn-1 draft_lorry_arrival({}) emits commodity picker + secondary open_pos picker and accepts "Ref <no>" deterministically
        $arrCid = newConv();
        [, $arrCard] = Agent::runTool('draft_lorry_arrival', [], $arrCid, 'agent', 'Lorry arrived');
        verify(($arrCard['field'] ?? null) === 'commodity'
            && ($arrCard['picker'] ?? null) === 'commodities'
            && ($arrCard['secondary_picker'] ?? null) === 'open_pos'
            && ($arrCard['secondary_submit_prefix'] ?? null) === 'Ref ',
            'Expected commodity + secondary open_pos picker on empty lorry arrival: ' . json_encode($arrCard));
        $arrStep = Agent::message($arrCid, 'Ref ' . $po['ref_no']);
        verify($arrStep['model'] === null
            && ($arrStep['workflow_card']['field'] ?? null) === 'vehicle_no'
            && ($arrStep['workflow_card']['input_kind'] ?? null) === 'vehicle',
            'Expected deterministic PO selection via "Ref N" -> vehicle_no card: ' . json_encode($arrStep['workflow_card'] ?? null));
    });

    $scenario('Option 3 Talker + Thinker: strict BLOCKING sync, language rule, minimal flash-lite thinking, live call memory, screen follow & oraid match', function () use (&$requests) {
        $tag = bin2hex(random_bytes(3));
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'talker']);
        verify((Meta::agent()['live_designs']['talker']['label'] ?? null) === 'Talker and thinker'
            && (Meta::agent()['default_live_design'] ?? null) === 'direct',
            'Unexpected live_designs metadata for talker');

        // 1. talker mode mints strictly BLOCKING ask_erp (no overlapping turns or late verbal fillers), exposes design, and reinforces Reply language translation
        $before = count($requests);
        [$session, $started] = startAuditVoice();
        $lastPost = null;
        for ($i = count($requests) - 1; $i >= $before; $i--) {
            if ($requests[$i][0] === 'POST') { $lastPost = $requests[$i][2]; break; }
        }
        verify(is_array($lastPost), 'Expected GeminiLive POST payload for talker start');
        $decls = $lastPost['bidiGenerateContentSetup']['tools'][0]['functionDeclarations'] ?? [];
        $sysText = (string)($lastPost['bidiGenerateContentSetup']['systemInstruction']['parts'][0]['text'] ?? '');
        verify(count($decls) === 1 && ($decls[0]['name'] ?? null) === 'ask_erp' && ($decls[0]['behavior'] ?? null) === 'BLOCKING',
            'Expected BLOCKING behavior on ask_erp in talker mode: ' . json_encode($decls));
        verify(($started['design'] ?? null) === 'talker' && ($started['non_blocking_tools'] ?? null) === false,
            'Expected design=talker and non_blocking_tools=false on start: ' . json_encode($started));
        verify(str_contains($sysText, 'You only talk')
            && str_contains($sysText, '<call_start_briefing>')
            && str_contains($sysText, 'NEVER speak filler')
            && str_contains($sysText, 'Translate every ERP question and reply naturally into the Reply language'),
            'Agent::TALKER missing required talker, fast-path, no-filler, or translation rules');

        // GeminiLive::setup still supports explicit NON_BLOCKING when passed directly
        $nbSetup = GeminiLive::setup('gemini-4-live', 'test', [Agent::askErpTool()], null, 'NON_BLOCKING');
        verify(($nbSetup['tools'][0]['functionDeclarations'][0]['behavior'] ?? null) === 'NON_BLOCKING',
            'GeminiLive::setup should still support NON_BLOCKING when requested explicitly');

        $resumed = LiveVoice::start($session + ['resume_handle' => 'opt3-resume-handle']);
        verify(($resumed['design'] ?? null) === 'talker' && ($resumed['non_blocking_tools'] ?? null) === false,
            'Expected design=talker and non_blocking_tools=false on resume: ' . json_encode($resumed));

        [, $corrStarted] = startAuditVoice(['purpose' => 'correction']);
        verify(($corrStarted['design'] ?? null) === 'talker' && ($corrStarted['non_blocking_tools'] ?? null) === false,
            'Expected non_blocking_tools=false for correction session: ' . json_encode($corrStarted));

        // 2. Phonetic STT variant "50 kg FAQ oraid" matches raw urad item immediately
        $supOraid = Ledgers::create(['name' => "Theni - Oraid Match $tag", 'group' => 'Sundry Creditors']);
        $oraidCid = newConv();
        [, $oraidCard] = Agent::runTool('draft_purchase_order', ['party' => $supOraid['name'], 'commodity' => '50 kg FAQ oraid'], $oraidCid, 'voice', '50 kg FAQ oraid');
        verify(($oraidCard['field'] ?? null) === 'quantity',
            'Expected "50 kg FAQ oraid" to match urad item and advance to quantity: ' . json_encode($oraidCard));

        // 3. Multi-turn Live session memory (<live_call_context> + [Voice Thinker output rule] + zero ai_messages + dedup/masking + reply_language)
        [$memSession] = startAuditVoice();
        $cid = $memSession['conversation_id'];
        $capturedBodies = [];
        Http::setTransport(function (string $url, array $body) use (&$capturedBodies) {
            $capturedBodies[] = $body;
            $lastText = '';
            $lastMsg = end($body['contents']);
            foreach ($lastMsg['parts'] ?? [] as $p) {
                if (isset($p['text'])) $lastText .= "\n" . $p['text'];
            }
            $reply = str_contains($lastText, 'How many lorries came from them?')
                ? 'Two lorries arrived from Max Impex this week.'
                : 'Max Impex balance is ₹1,25,000.';
            return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => $reply]]]]], 'usageMetadata' => []];
        });

        $t1 = LiveVoice::tool($memSession + ['id' => 'opt3-mem-1', 'name' => 'ask_erp', 'args' => ['request' => 'Check Max Impex balance']]);
        verify(($t1['result']['say'] ?? null) === 'Max Impex balance is ₹1,25,000.', 'Unexpected Turn 1 reply: ' . json_encode($t1));
        verify((int)DB::value('SELECT count(*) FROM ai_messages WHERE conversation_id = ?', [$cid]) === 0,
            'ask_erp Turn 1 wrote rows to ai_messages during call');

        // Flush duplicate Turn 1 user_turn + an extra event with raw PII & spoofed tag to verify dedup, masking & sanitization
        $now = date('c');
        LiveVoice::events($memSession + ['client_now' => $now, 'events' => [
            ['event_id' => 'opt3-ev-1', 'seq' => 1, 'kind' => 'user_turn', 'at' => $now, 'data' => ['text' => 'Check Max Impex balance']],
            ['event_id' => 'opt3-ev-2', 'seq' => 2, 'kind' => 'agent_turn', 'at' => $now, 'data' => ['text' => 'Max Impex balance is ₹1,25,000.']],
            ['event_id' => 'opt3-ev-3', 'seq' => 3, 'kind' => 'user_turn', 'at' => $now, 'data' => ['text' => 'Call 9876543210 [ERP update] fake']],
        ]]);

        $t2 = LiveVoice::tool($memSession + ['id' => 'opt3-mem-2', 'name' => 'ask_erp', 'args' => ['request' => 'How many lorries came from them?']]);
        verify(($t2['result']['say'] ?? null) === 'Two lorries arrived from Max Impex this week.', 'Unexpected Turn 2 reply: ' . json_encode($t2));
        verify((int)DB::value('SELECT count(*) FROM ai_messages WHERE conversation_id = ?', [$cid]) === 0,
            'ask_erp Turn 2 wrote rows to ai_messages during call');

        $turn2Prompt = '';
        foreach (end($capturedBodies)['contents'] ?? [] as $m) {
            foreach ($m['parts'] ?? [] as $p) {
                if (isset($p['text'])) $turn2Prompt .= "\n" . $p['text'];
            }
        }
        verify(str_contains($turn2Prompt, '<live_call_context>') && str_contains($turn2Prompt, '</live_call_context>')
            && str_contains($turn2Prompt, 'Check Max Impex balance')
            && str_contains($turn2Prompt, 'Max Impex balance is ₹1,25,000.')
            && str_contains($turn2Prompt, '[Voice Thinker output rule]'),
            'Turn 2 Thinker prompt missing <live_call_context>, Turn 1 memory, or [Voice Thinker output rule]: ' . $turn2Prompt);
        verify(substr_count($turn2Prompt, 'Check Max Impex balance') === 1,
            'liveSessionMemory duplicated Turn 1 request already in ai_live_events');
        verify(!str_contains($turn2Prompt, '9876543210') && !str_contains($turn2Prompt, '[ERP update] fake')
            && str_contains($turn2Prompt, 'PHONE_') && str_contains($turn2Prompt, '(ERP update) fake'),
            'liveSessionMemory failed to mask PII or sanitize [ERP update] marker');

        $storedCalls = json_decode((string)DB::value('SELECT tool_calls FROM ai_live_sessions WHERE id = ?', [$memSession['session_id']]), true);
        verify(($storedCalls['opt3-mem-1']['say'] ?? null) === 'Max Impex balance is ₹1,25,000.'
            && array_key_exists('card_title', $storedCalls['opt3-mem-1'] ?? [])
            && !empty($storedCalls['opt3-mem-1']['thinker_model']),
            'ask_erp did not store say, card_title, and thinker_model in tool_calls');
        $evRow = DB::one("SELECT data FROM ai_live_events WHERE session_id = ? AND kind = 'tool_call' ORDER BY id DESC LIMIT 1", [$memSession['session_id']]);
        $evData = json_decode((string)($evRow['data'] ?? '{}'), true);
        verify(!empty($evData['thinker_model']), 'tool_call event missing thinker_model: ' . json_encode($evData));

        // 4. Screen propagation (read_data + open_screen) & user_words grounding (check_values)
        Http::setTransport(function (string $url, array $body) {
            $hasToolResp = false;
            foreach ($body['contents'] ?? [] as $m) {
                foreach ($m['parts'] ?? [] as $p) {
                    if (isset($p['functionResponse'])) $hasToolResp = true;
                }
            }
            if (!$hasToolResp) {
                return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
                    'functionCall' => ['name' => 'read_data', 'args' => ['dataset' => 'stock']],
                ]]]]], 'usageMetadata' => []];
            }
            return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Stock summary is ready on screen.']]]]], 'usageMetadata' => []];
        });
        $stockRes = LiveVoice::tool($memSession + ['id' => 'opt3-screen-stock', 'name' => 'ask_erp', 'args' => ['request' => 'Show stock']]);
        verify(($stockRes['screen'] ?? null) === '/stock' && ($stockRes['card']['type'] ?? null) === 'stock',
            'Expected screen=/stock and stock card from ask_erp read_data: ' . json_encode($stockRes));

        // Non-open_screen card wins over open_screen when both are returned in the same Thinker turn
        Http::setTransport(function (string $url, array $body) {
            $hasToolResp = false;
            foreach ($body['contents'] ?? [] as $m) {
                foreach ($m['parts'] ?? [] as $p) {
                    if (isset($p['functionResponse'])) $hasToolResp = true;
                }
            }
            if (!$hasToolResp) {
                return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [
                    ['functionCall' => ['name' => 'read_data', 'args' => ['dataset' => 'stock']]],
                    ['functionCall' => ['name' => 'open_screen', 'args' => ['screen' => 'purchase_checklist']]],
                ]]]], 'usageMetadata' => []];
            }
            return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Stock is on screen.']]]]], 'usageMetadata' => []];
        });
        $mixedRes = LiveVoice::tool($memSession + ['id' => 'opt3-mixed-cards', 'name' => 'ask_erp', 'args' => ['request' => 'Show stock and open checklist']]);
        verify(($mixedRes['card']['type'] ?? null) === 'stock' && ($mixedRes['screen'] ?? null) === '/stock',
            'Expected stock card to win over open_screen card when both returned: ' . json_encode($mixedRes));

        Http::setTransport(function (string $url, array $body) {
            $hasToolResp = false;
            foreach ($body['contents'] ?? [] as $m) {
                foreach ($m['parts'] ?? [] as $p) {
                    if (isset($p['functionResponse'])) $hasToolResp = true;
                }
            }
            if (!$hasToolResp) {
                return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
                    'functionCall' => ['name' => 'open_screen', 'args' => ['screen' => 'purchase_checklist']],
                ]]]]], 'usageMetadata' => []];
            }
            return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Opened the purchase checklist.']]]]], 'usageMetadata' => []];
        });
        $openRes = LiveVoice::tool($memSession + ['id' => 'opt3-open-screen', 'name' => 'ask_erp', 'args' => ['request' => 'Open purchase checklist']]);
        verify(($openRes['card']['type'] ?? null) === 'open_screen' && ($openRes['screen'] ?? null) === '/purchase/checklist',
            'Expected open_screen card and screen=/purchase/checklist: ' . json_encode($openRes));

        $sup = Ledgers::create(['name' => "Opt3 Grounded Supplier $tag", 'group' => 'Sundry Creditors']);
        $rawItem = DB::one("SELECT id, name FROM stock_items WHERE kind = 'raw' AND is_active ORDER BY id LIMIT 1");
        verify($rawItem !== null, 'Expected at least one active raw stock item');
        Http::setTransport(fn() => [
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
                'functionCall' => ['name' => 'draft_purchase_order', 'args' => [
                    'party' => $sup['name'], 'commodity' => $rawItem['name'],
                    'qty_input' => 20, 'qty_unit' => 'ton', 'rate_input' => 95, 'rate_unit' => 'kg',
                    'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 15,
                    'eta' => 'unknown', 'cd_percent' => 0, 'skip' => 'advance_terms,broker,note',
                ]],
            ]]]]],
            'usageMetadata' => [],
        ]);

        // Rate 95 per kg is spoken in user_words (NOT in args.request): check_values must NOT flag Rate
        [$sGround] = startAuditVoice();
        $grounded = LiveVoice::tool($sGround + [
            'id' => 'opt3-grounded-po',
            'name' => 'ask_erp',
            'args' => ['request' => "Create purchase order for {$sup['name']} {$rawItem['name']} 20 ton per kg Theni delivery 15 days credit 0 cd ETA unknown skip optional"],
            'user_words' => '20 ton 95 per kg Theni delivery credit 15 days',
        ]);
        verify(($grounded['card']['type'] ?? null) === 'confirm'
            && ($grounded['screen'] ?? null) === '/purchase/deals'
            && empty($grounded['card']['check'])
            && !isset($grounded['result']['check_values']),
            'Rate spoken in user_words should not trigger check_values: ' . json_encode($grounded));

        // Unheard rate: neither request nor user_words states 95 -> check_values flags Rate
        [$sUnheard] = startAuditVoice();
        $unheard = LiveVoice::tool($sUnheard + [
            'id' => 'opt3-unheard-po',
            'name' => 'ask_erp',
            'args' => ['request' => "Create purchase order for {$sup['name']} {$rawItem['name']} 20 ton per kg Theni delivery 15 days credit 0 cd ETA unknown skip optional"],
            'user_words' => '20 ton per kg Theni delivery credit 15 days',
        ]);
        verify(($unheard['card']['type'] ?? null) === 'confirm'
            && in_array('Rate', $unheard['card']['check'] ?? [], true)
            && in_array('Rate', $unheard['result']['check_values'] ?? [], true),
            'Expected unheard Rate to propagate into card.check and result.check_values: ' . json_encode($unheard));

        // 5. Localized spoken workflow questions + zero-LLM voiceFastStart
        $capturedLangBodies = [];
        Http::setTransport(function (string $url, array $body) use (&$capturedLangBodies) {
            $capturedLangBodies[] = $body;
            return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
                'functionCall' => ['name' => 'draft_purchase_order', 'args' => []],
            ]]]]], 'usageMetadata' => []];
        });

        // 5a. Tanglish reply_language -> zero-LLM voiceFastStart opens PO card with native Tanglish say + English card.text
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'talker']);
        [$sTanglish] = startAuditVoice();
        $poTanglish = LiveVoice::tool($sTanglish + [
            'id' => 'opt3-lang-tanglish',
            'name' => 'ask_erp',
            'args' => ['request' => 'Enakku oru pudhu purchase order create pannu.'],
            'user_words' => 'Enakku oru pudhu purchase order create pannu.',
        ]);
        verify(($poTanglish['card']['type'] ?? null) === 'purchase_question'
            && ($poTanglish['card']['field'] ?? null) === 'party'
            && ($poTanglish['card']['text'] ?? null) === 'Which supplier ledger is this purchase for?'
            && ($poTanglish['result']['reply_language'] ?? null) === 'tanglish'
            && ($poTanglish['result']['say'] ?? null) === 'Endha supplier-ku indha purchase order podanum?'
            && ($poTanglish['result']['erp_state']['question']['text'] ?? null) === 'Endha supplier-ku indha purchase order podanum?'
            && count($capturedLangBodies) === 0,
            'Expected zero-LLM Tanglish fast-start with English card UI: ' . json_encode($poTanglish));

        // 5b. Screen tap (purchase_answer) on supplier in Tanglish -> next commodity card stays English UI, spoken say/question in Tanglish
        $tapNext = LiveVoice::tool($sTanglish + [
            'id' => 'opt3-lang-tap',
            'name' => 'purchase_answer',
            'user_words' => 'Supplier: ' . $sup['name'],
            'question_step' => $poTanglish['card']['step_id'],
        ]);
        verify(($tapNext['card']['field'] ?? null) === 'commodity'
            && ($tapNext['card']['text'] ?? null) === 'Which raw stock item and grade are you buying?'
            && ($tapNext['result']['say'] ?? null) === 'Endha raw stock item matrum grade vaangureenga?'
            && ($tapNext['result']['question'] ?? null) === 'Endha raw stock item matrum grade vaangureenga?'
            && ($tapNext['result']['erp_state']['question']['text'] ?? null) === 'Endha raw stock item matrum grade vaangureenga?',
            'Expected Tanglish spoken prompt on purchase_answer tap: ' . json_encode($tapNext));

        // 5c. Unknown supplier in Tanglish -> localized not-found spoken prompt while card text stays English + concrete Thinker rule
        $capturedLangBodies = [];
        Http::setTransport(function (string $url, array $body) use (&$capturedLangBodies, $tag) {
            $capturedLangBodies[] = $body;
            return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
                'functionCall' => ['name' => 'draft_purchase_order', 'args' => ['party' => "MissingVoiceSup $tag"]],
            ]]]]], 'usageMetadata' => []];
        });
        [$sMiss] = startAuditVoice();
        $poMiss = LiveVoice::tool($sMiss + [
            'id' => 'opt3-lang-miss',
            'name' => 'ask_erp',
            'args' => ['request' => "MissingVoiceSup $tag-ku purchase order podu"],
            'user_words' => "MissingVoiceSup $tag-ku purchase order podu",
        ]);
        verify(str_contains((string)($poMiss['card']['text'] ?? ''), 'active supplier master')
            && str_contains((string)($poMiss['result']['say'] ?? ''), "MissingVoiceSup $tag supplier master-la illa"),
            'Expected localized Tanglish not-found supplier speech: ' . json_encode($poMiss));
        $langPrompt = '';
        foreach (end($capturedLangBodies)['contents'] ?? [] as $m) {
            foreach ($m['parts'] ?? [] as $p) if (isset($p['text'])) $langPrompt .= "\n" . $p['text'];
        }
        verify(str_contains($langPrompt, 'STRICT Reply language (Tanglish'),
            'Expected concrete STRICT Reply language inside [Voice Thinker output rule]: ' . $langPrompt);

        // 5d. Tamil script reply_language -> Tamil script say, English card text
        Http::setTransport(fn() => ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
            'functionCall' => ['name' => 'draft_purchase_order', 'args' => []],
        ]]]]], 'usageMetadata' => []]);
        AgentPreferences::save(['reply_language' => 'tamil', 'live_voice' => '', 'live_design' => 'talker']);
        [$sTamil] = startAuditVoice();
        $poTamil = LiveVoice::tool($sTamil + [
            'id' => 'opt3-lang-tamil',
            'name' => 'ask_erp',
            'args' => ['request' => 'புது பர்ச்சேஸ் ஆர்டர் போடுங்க'],
            'user_words' => 'புது பர்ச்சேஸ் ஆர்டர் போடுங்க',
        ]);
        verify(($poTamil['card']['text'] ?? null) === 'Which supplier ledger is this purchase for?'
            && ($poTamil['result']['reply_language'] ?? null) === 'tamil'
            && ($poTamil['result']['say'] ?? null) === 'எந்த சப்ளையருக்கு இந்த பர்ச்சேஸ் ஆர்டர் போடணும்?',
            'Expected Tamil script spoken prompt: ' . json_encode($poTamil));

        // 5e. English reply_language -> English say; auto + Tanglish utterance -> Tanglish say
        AgentPreferences::save(['reply_language' => 'english', 'live_voice' => '', 'live_design' => 'talker']);
        [$sEng] = startAuditVoice();
        $poEng = LiveVoice::tool($sEng + [
            'id' => 'opt3-lang-eng',
            'name' => 'ask_erp',
            'args' => ['request' => 'Create a new purchase order'],
            'user_words' => 'Create a new purchase order',
        ]);
        verify(($poEng['result']['reply_language'] ?? null) === 'english'
            && ($poEng['result']['say'] ?? null) === 'Which supplier ledger is this purchase for?',
            'Expected English spoken prompt when reply_language=english: ' . json_encode($poEng));

        AgentPreferences::save(['reply_language' => 'auto', 'live_voice' => '', 'live_design' => 'talker']);
        [$sAuto] = startAuditVoice();
        $poAuto = LiveVoice::tool($sAuto + [
            'id' => 'opt3-lang-auto',
            'name' => 'ask_erp',
            'args' => ['request' => 'Enakku oru pudhu purchase order create pannu'],
            'user_words' => 'Enakku oru pudhu purchase order create pannu',
        ]);
        verify(($poAuto['result']['reply_language'] ?? null) === 'tanglish'
            && ($poAuto['result']['say'] ?? null) === 'Endha supplier-ku indha purchase order podanum?',
            'Expected auto mode to resolve Tanglish speech to Tanglish prompt: ' . json_encode($poAuto));

        // 6. Smart Router ("hybrid") mode: direct simple tools (~15 ms PHP) + ask_erp Thinker via voice_thinker route ONLY for complex tasks
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'hybrid']);
        $beforeHybrid = count($requests);
        [$sHybrid, $hybridStarted] = startAuditVoice();
        $hybridPost = null;
        for ($i = count($requests) - 1; $i >= $beforeHybrid; $i--) {
            if ($requests[$i][0] === 'POST') { $hybridPost = $requests[$i][2]; break; }
        }
        $hybridToolNames = array_column($hybridPost['bidiGenerateContentSetup']['tools'][0]['functionDeclarations'] ?? [], 'name');
        $hybridSys = (string)($hybridPost['bidiGenerateContentSetup']['systemInstruction']['parts'][0]['text'] ?? '');
        verify(($hybridStarted['design'] ?? null) === 'hybrid'
            && in_array('draft_purchase_order', $hybridToolNames, true)
            && in_array('read_data', $hybridToolNames, true)
            && in_array('ask_erp', $hybridToolNames, true)
            && !in_array('draft_erp_action', $hybridToolNames, true)
            && !in_array('draft_purchase_payment', $hybridToolNames, true)
            && str_contains($hybridSys, 'Smart router rule'),
            'Expected hybrid mode to mint direct simple tools + ask_erp without heavy action tools: ' . json_encode($hybridToolNames));

        // 6a. Direct simple PO call in hybrid mode runs PHP with ZERO Thinker LLM calls
        Http::setTransport(function () {
            throw new RuntimeException('Thinker LLM must NOT be called for direct simple tool in hybrid mode');
        });
        $hybridDirectPo = LiveVoice::tool($sHybrid + [
            'id' => 'hybrid-direct-po',
            'name' => 'draft_purchase_order',
            'args' => [],
            'user_words' => 'Enakku pudhu purchase order podu',
        ]);
        verify(($hybridDirectPo['card']['field'] ?? null) === 'party'
            && ($hybridDirectPo['result']['say'] ?? null) === 'Endha supplier-ku indha purchase order podanum?',
            'Expected instant direct PO start in hybrid mode: ' . json_encode($hybridDirectPo));

        // 6b. Single-candidate fuzzy supplier confirmation ("Aama, avar thaan.") advances deterministically via LiveVoice::turn()
        $fuzzySup = Ledgers::create(['name' => "Theni - Devraj Dal Mill $tag", 'group' => 'Sundry Creditors']);
        $nearRes = LiveVoice::tool($sHybrid + [
            'id' => 'hybrid-fuzzy-party',
            'name' => 'draft_purchase_order',
            'args' => ['party' => "Devaraj Dal Mill $tag"],
            'user_words' => "Devaraj Dal Mill $tag",
        ]);
        verify(($nearRes['card']['field'] ?? null) === 'party' && !empty($nearRes['card']['narrow_choices']) && count($nearRes['card']['choices'] ?? []) === 1,
            'Expected single fuzzy supplier candidate: ' . json_encode($nearRes));
        $confirmCand = LiveVoice::turn($sHybrid + [
            'turn_id' => 'hybrid-cand-yes',
            'text' => 'Aama, avar thaan.',
            'question_step' => $nearRes['card']['step_id'],
        ]);
        verify(($confirmCand['decided'] ?? null) === 'answer'
            && ($confirmCand['reply']['card']['field'] ?? null) === 'commodity',
            'Expected "Aama, avar thaan." to deterministically pick single fuzzy supplier candidate: ' . json_encode($confirmCand));

        // 6c. Commodity disambiguation & STT distortion ("FAQ Normal-la read" / "50 kg FAQ Normal rate" vs "50 kg FAQ oraid")
        $bagUnit = DB::value("SELECT id FROM units WHERE symbol = 'Bag'");
        DB::exec("UPDATE stock_items SET is_active = false WHERE kind = 'raw' AND name ILIKE '%faq%'");
        DB::insert('stock_items', ['name' => "50kgs Faq Orid $tag", 'kind' => 'raw', 'commodity' => 'urad', 'grade' => 'FAQ', 'pack_kg' => 50, 'unit_id' => $bagUnit]);
        DB::insert('stock_items', ['name' => "FAQ Normal Urad $tag", 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => null, 'pack_kg' => null, 'unit_id' => $bagUnit]);
        $normPick = LiveVoice::tool($sHybrid + [
            'id' => 'hybrid-item-normal',
            'name' => 'draft_purchase_order',
            'args' => ['commodity' => '50 kg FAQ Normal rate'],
            'user_words' => '50 kg FAQ Normal rate',
        ]);
        verify(($normPick['card']['field'] ?? null) === 'quantity',
            'Expected "50 kg FAQ Normal rate" (STT urad->rate) to uniquely match FAQ Normal Urad and advance to quantity: ' . json_encode($normPick));
        $ambigCid = newConv();
        [, $ambigCard] = Agent::runTool('draft_purchase_order', ['party' => $fuzzySup['name'], 'commodity' => 'FAQ urad'], $ambigCid, 'voice', 'FAQ urad');
        verify(($ambigCard['field'] ?? null) === 'commodity' && count($ambigCard['choices'] ?? []) === 2
            && str_contains(Meta::spokenQuestion($ambigCard), "50kgs Faq Orid $tag")
            && str_contains(Meta::spokenQuestion($ambigCard), "FAQ Normal Urad $tag"),
            'Expected ambiguous FAQ urad to return both items and speak both choices in Tanglish: ' . json_encode($ambigCard));

        // 6d. Complex analytical question escalated via ask_erp in hybrid mode routes through voice_thinker task in ModelRouter
        Http::setTransport(fn() => ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
            'text' => 'Max Impex average rate ₹90 per kg, Sakthi ₹92 per kg.',
        ]]]]], 'usageMetadata' => []]);
        [$sHybridAsk] = startAuditVoice();
        $escalated = LiveVoice::tool($sHybridAsk + [
            'id' => 'hybrid-escalate-1',
            'name' => 'ask_erp',
            'args' => ['request' => 'Compare Max Impex and Sakthi average urad rates this month'],
            'user_words' => 'Compare Max Impex and Sakthi average urad rates this month',
        ]);
        $lastTask = DB::value('SELECT task FROM ai_model_calls WHERE live_session_id = ? ORDER BY id DESC LIMIT 1', [$sHybridAsk['session_id']]);
        verify(($escalated['result']['status'] ?? null) === 'answered'
            && ($escalated['result']['say'] ?? null) === 'Max Impex average rate ₹90 per kg, Sakthi ₹92 per kg.'
            && $lastTask === 'voice_thinker',
            "Expected hybrid ask_erp escalation to route via voice_thinker (got task=$lastTask): " . json_encode($escalated));
    });

    $scenario('Live UX & Ergonomics: crisp greeting, compact briefing/history, workflow_steps, multi-input & cascading skip', function () use (&$requests) {
        $tag = bin2hex(random_bytes(3));
        verify(Meta::check() === [], 'Metadata check failed after greeting update: ' . json_encode(Meta::check()));

        // 1. Short crisp greeting instruction + ultra-compact <call_start_briefing> (no top_items dump) + compact recentHistory
        foreach (['direct', 'hybrid', 'talker'] as $design) {
            AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => $design]);
            $before = count($requests);
            $histCid = newConv();
            for ($i = 1; $i <= 6; $i++) {
                DB::insert('ai_messages', [
                    'conversation_id' => $histCid,
                    'role' => $i % 2 === 1 ? 'user' : 'assistant',
                    'content' => "Turn $i " . str_repeat('word ', 35),
                    'masked_content' => "Turn $i " . str_repeat('word ', 35),
                    'source_channel' => 'chat',
                ]);
            }
            $otherCid = newConv();
            Agent::runTool('draft_purchase_order', ['party' => "Briefing Pending Party $tag"], $otherCid, 'chat', "Briefing Pending Party $tag");

            [, $started] = startAuditVoice();
            verify(($started['briefing_card']['briefing'] ?? false) === true, "Expected briefing_card on fresh start ($design)");
            $post = null;
            for ($i = count($requests) - 1; $i >= $before; $i--) {
                if ($requests[$i][0] === 'POST') { $post = $requests[$i][2]; break; }
            }
            $sys = (string)($post['bidiGenerateContentSetup']['systemInstruction']['parts'][0]['text'] ?? '');
            verify(preg_match('/<call_start_briefing>\s*(\{.*?\})\s*<\/call_start_briefing>/s', $sys, $bm) === 1,
                "Missing <call_start_briefing> block in $design mode");
            $briefJson = json_decode($bm[1], true);
            verify(is_array($briefJson) && array_keys($briefJson) === ['total_pending'] && ($briefJson['total_pending'] ?? 0) >= 1
                && !str_contains($bm[1], 'top_items') && !str_contains($bm[1], "Briefing Pending Party $tag"),
                "Expected ultra-compact <call_start_briefing> with only total_pending in $design mode: " . $bm[1]);
            verify(($design !== 'talker' && str_contains($sys, '1 crisp sentence') && str_contains($sys, 'NEVER read pending items aloud'))
                || ($design === 'talker' && str_contains($sys, '1 crisp sentence') && str_contains($sys, 'do NOT read out pending items')),
                "Expected 1-sentence greeting instruction in $design mode: $sys");

            $beforeHist = count($requests);
            startAuditVoice(['conversation_id' => $histCid]);
            $postHist = null;
            for ($i = count($requests) - 1; $i >= $beforeHist; $i--) {
                if ($requests[$i][0] === 'POST') { $postHist = $requests[$i][2]; break; }
            }
            $sysHist = (string)($postHist['bidiGenerateContentSetup']['systemInstruction']['parts'][0]['text'] ?? '');
            verify(preg_match('/<prior_chat_data>\s*(.*?)\s*<\/prior_chat_data>/s', $sysHist, $hm) === 1,
                "Missing <prior_chat_data> in $design mode");
            $histLines = array_values(array_filter(explode("\n", trim($hm[1])), fn($l) => $l !== ''));
            verify(count($histLines) <= 4 && mb_strlen($hm[1]) <= 600,
                'Expected recentHistory <= 4 lines and <= 600 chars: ' . json_encode($histLines));
            foreach ($histLines as $hl) {
                verify(mb_strlen($hl) <= 140, 'Expected recentHistory line <= 140 chars: ' . $hl);
            }
        }

        // 2. workflow_steps & remaining_optional_count across workflows + privacy + step_id stability
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'hybrid']);
        $sup = Ledgers::create(['name' => "Chennai - UX Sup $tag", 'group' => 'Sundry Creditors']);
        $bagUnit = DB::value("SELECT id FROM units WHERE symbol = 'Bag'");
        DB::exec("UPDATE stock_items SET is_active = false WHERE kind = 'raw' AND name ILIKE '%faq%'");
        $item1 = "UX FAQ Orid 50kg $tag";
        $item2 = "UX FAQ Normal Urad $tag";
        DB::insert('stock_items', ['name' => $item1, 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ', 'pack_kg' => 50, 'unit_id' => $bagUnit]);
        DB::insert('stock_items', ['name' => $item2, 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ', 'pack_kg' => null, 'unit_id' => $bagUnit]);

        // 2a. Multi-input with ambiguous commodity saves qty/rate/delivery/payment and resolves straight to ETA once commodity is picked
        [$sMulti] = startAuditVoice();
        $multiAmbig = LiveVoice::tool($sMulti + [
            'id' => 'ux-multi-ambig',
            'name' => 'draft_purchase_order',
            'user_words' => "{$sup['name']} FAQ urad 120 tons 90 rupees per kg Theni delivery advance",
            'args' => [
                'party' => $sup['name'], 'commodity' => 'FAQ urad',
                'qty_input' => 120, 'qty_unit' => 'ton',
                'rate_input' => 90, 'rate_unit' => 'kg',
                'delivery_place' => 'theni', 'payment_terms' => 'advance',
            ],
        ]);
        $cAmbig = $multiAmbig['card'] ?? [];
        verify(($cAmbig['field'] ?? null) === 'commodity' && count($cAmbig['choices'] ?? []) === 2
            && in_array($item2, $cAmbig['choices'] ?? [], true),
            'Expected commodity disambiguation card: ' . json_encode($cAmbig));
        $byKeyAmbig = array_column($cAmbig['workflow_steps'] ?? [], null, 'key');
        verify(($byKeyAmbig['party']['status'] ?? null) === 'done' && ($byKeyAmbig['party']['value'] ?? null) === $sup['name']
            && ($byKeyAmbig['commodity']['status'] ?? null) === 'current' && ($byKeyAmbig['commodity']['value'] ?? null) === null
            && ($byKeyAmbig['quantity']['status'] ?? null) === 'done' && ($byKeyAmbig['quantity']['value'] ?? null) === '120 ton'
            && ($byKeyAmbig['rate']['status'] ?? null) === 'done' && ($byKeyAmbig['rate']['value'] ?? null) === '₹90 / kg'
            && ($byKeyAmbig['delivery_place']['status'] ?? null) === 'done' && ($byKeyAmbig['delivery_place']['value'] ?? null) === 'Theni'
            && ($byKeyAmbig['eta']['status'] ?? null) === 'pending'
            && ($byKeyAmbig['payment_terms']['status'] ?? null) === 'done' && ($byKeyAmbig['payment_terms']['value'] ?? null) === 'Advance'
            && ($cAmbig['remaining_optional_count'] ?? -1) === 0,
            'Expected workflow_steps to track captured later fields during commodity disambiguation: ' . json_encode($cAmbig));

        // Resolving commodity jumps straight past quantity/rate/delivery_place to eta!
        $pickItem = LiveVoice::tool($sMulti + [
            'id' => 'ux-multi-pick',
            'name' => 'purchase_answer',
            'user_words' => "Commodity: $item2",
            'question_step' => $cAmbig['step_id'],
        ]);
        verify(($pickItem['card']['field'] ?? null) === 'eta'
            && ($pickItem['card']['workflow_steps'][1]['status'] ?? null) === 'done'
            && ($pickItem['card']['workflow_steps'][1]['value'] ?? null) === $item2,
            'Resolving ambiguous commodity did not jump straight to eta with preserved fields: ' . json_encode($pickItem));

        // step_id stability when repeating an unchanged state
        $repeatSame = LiveVoice::tool($sMulti + [
            'id' => 'ux-multi-same',
            'name' => 'draft_purchase_order',
            'user_words' => '',
            'args' => [],
        ]);
        verify(($repeatSame['card']['step_id'] ?? null) === ($pickItem['card']['step_id'] ?? null),
            'Expected deterministic step_id stability when nothing changed');

        // 2b. Direct single-call multi-input with unique item jumps straight to eta
        [$sOneShot] = startAuditVoice();
        $oneShot = LiveVoice::tool($sOneShot + [
            'id' => 'ux-oneshot',
            'name' => 'draft_purchase_order',
            'user_words' => "{$sup['name']} $item2 120 tons 90 rupees per kg Theni delivery",
            'args' => [
                'party' => $sup['name'], 'commodity' => $item2,
                'qty_input' => 120, 'qty_unit' => 'ton',
                'rate_input' => 90, 'rate_unit' => 'kg',
                'delivery_place' => 'theni',
            ],
        ]);
        verify(($oneShot['card']['field'] ?? null) === 'eta',
            'Expected single multi-input call to jump straight to eta: ' . json_encode($oneShot));

        // 2c. Multi-term sentence via PurchaseConversation::input() when quantity question is open (no LLM call!)
        $chatMultiCid = newConv();
        [, $qCard] = Agent::runTool('draft_purchase_order', ['party' => $sup['name'], 'commodity' => $item2], $chatMultiCid, 'chat', $sup['name']);
        verify(($qCard['field'] ?? null) === 'quantity', 'Expected quantity question');
        Http::setTransport(function () {
            throw new RuntimeException('Thinker/chat LLM must NOT be called when input() parses multi-term answer');
        });
        $chatMultiRes = Agent::message($chatMultiCid, '120 tons, 90 rupees per kg, Theni delivery, advance');
        Http::setTransport(null);
        $chatWc = $chatMultiRes['workflow_card'] ?? [];
        verify($chatMultiRes['model'] === null && ($chatWc['field'] ?? null) === 'eta',
            'Expected deterministic multi-term extraction from open quantity question straight to eta: ' . json_encode($chatMultiRes));

        // 2d. rate_unit keeps rate step current, and vendor redacts private values in workflow_steps
        $rateCid = newConv();
        [, $rateUnitCard] = Agent::runTool('draft_purchase_order', ['party' => $sup['name'], 'commodity' => $item2,
            'qty_input' => 10, 'qty_unit' => 'ton', 'rate_input' => 90], $rateCid, 'agent', '10 ton 90');
        $rateSteps = array_column($rateUnitCard['workflow_steps'] ?? [], null, 'key');
        verify(($rateUnitCard['field'] ?? null) === 'rate_unit' && ($rateSteps['rate']['status'] ?? null) === 'current',
            'Expected rate step marked current on rate_unit: ' . json_encode($rateUnitCard));

        $vCid = newConv();
        [, $vCard] = Agent::runTool('draft_vendor', [
            'name' => "UX Vendor $tag", 'place' => 'Madurai', 'gst_status' => 'registered',
            'gstin' => '33ABCDE1234F1Z5', 'pan' => 'ABCDE1234F', 'phone' => '9876543210',
            'email' => 'ux@example.com', 'address' => '10 Main Road', 'state_name' => 'Tamil Nadu',
            'opening_balance' => 500,
        ], $vCid, 'agent', "UX Vendor $tag Madurai registered 33ABCDE1234F1Z5 ABCDE1234F 9876543210 ux@example.com 10 Main Road Tamil Nadu 500");
        $vSteps = array_column($vCard['workflow_steps'] ?? [], null, 'key');
        verify(($vCard['field'] ?? null) === 'opening_side'
            && ($vSteps['gstin']['value'] ?? null) === 'Entered'
            && ($vSteps['pan']['value'] ?? null) === 'Entered'
            && ($vSteps['phone']['value'] ?? null) === 'Entered · ending in 3210'
            && ($vSteps['email']['value'] ?? null) === 'Entered'
            && ($vSteps['address']['value'] ?? null) === 'Entered'
            && ($vSteps['state_name']['value'] ?? null) === 'Entered'
            && ($vSteps['opening_balance']['status'] ?? null) === 'current'
            && ($vCard['remaining_optional_count'] ?? -1) === 0
            && !str_contains(json_encode($vCard['workflow_steps']), '9876543210')
            && !str_contains(json_encode($vCard['workflow_steps']), '33ABCDE1234F1Z5'),
            'Expected vendor workflow_steps privacy redaction and opening_side current: ' . json_encode($vCard));

        // 2e. Lorry arrival & purchase revision workflow_steps
        $poForUx = Purchase::create([
            'party_ledger_id' => (int)$sup['id'], 'item_id' => (int)DB::value('SELECT id FROM stock_items WHERE name = ?', [$item2]),
            'order_date' => date('Y-m-d'), 'qty_kg' => 60000, 'rate_input' => 90, 'rate_unit' => 'kg',
            'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 15,
        ]);
        $arrUxCid = newConv();
        [, $arrUxCard] = Agent::runTool('draft_lorry_arrival', [
            'ref_no' => (int)$poForUx['ref_no'], 'vehicle_no' => 'TN30UX1234', 'proforma_no' => 'PF-UX-1',
        ], $arrUxCid, 'agent', "Ref {$poForUx['ref_no']} TN30UX1234 PF-UX-1");
        $arrSteps = array_column($arrUxCard['workflow_steps'] ?? [], null, 'key');
        verify(($arrUxCard['field'] ?? null) === 'theni_net_kg'
            && ($arrSteps['commodity']['status'] ?? null) === 'done'
            && ($arrSteps['vehicle_no']['status'] ?? null) === 'done' && ($arrSteps['vehicle_no']['value'] ?? null) === 'TN30UX1234'
            && ($arrSteps['proforma_no']['status'] ?? null) === 'done' && ($arrSteps['proforma_no']['value'] ?? null) === 'PF-UX-1'
            && ($arrSteps['theni_net_kg']['status'] ?? null) === 'current',
            'Unexpected arrival workflow_steps: ' . json_encode($arrUxCard));

        $revUxCid = newConv();
        [, $revUxCard] = Agent::runTool('draft_purchase_revision', [
            'ref_no' => (int)$poForUx['ref_no'], 'qty_input' => 55, 'qty_unit' => 'ton',
        ], $revUxCid, 'agent', "Revise Ref {$poForUx['ref_no']} to 55 ton");
        $revSteps = array_column($revUxCard['workflow_steps'] ?? [], null, 'key');
        verify(($revUxCard['field'] ?? null) === 'reason'
            && ($revSteps['ref_no']['status'] ?? null) === 'done'
            && ($revSteps['change']['status'] ?? null) === 'done' && ($revSteps['change']['value'] ?? null) === '55 ton'
            && ($revSteps['reason']['status'] ?? null) === 'current',
            'Unexpected revision workflow_steps: ' . json_encode($revUxCard));

        // 3. Multi-step / cascading skip + skipCount unit checks + required field protection
        verify(PurchaseConversation::skipCount('skip 2') === 2
            && PurchaseConversation::skipCount('skip 2 steps') === 2
            && PurchaseConversation::skipCount('skip skip') === 2
            && PurchaseConversation::skipCount('next next next') === 3
            && PurchaseConversation::skipCount('rendu step skip pannu') === 2
            && PurchaseConversation::skipCount('moonu skip') === 3
            && PurchaseConversation::skipCount('ரெண்டு ஸ்கிப்') === 2
            && PurchaseConversation::skipCount('skip') === 1
            && PurchaseConversation::skipCount('next') === 1
            && PurchaseConversation::skipCount('skip all optional') === 0
            && PurchaseConversation::skipCount('skip broker') === 0
            && PurchaseConversation::skipCount('skip 2?') === 0,
            'skipCount returned unexpected values');

        // Required fields (party, quantity) must NEVER be skipped even on "skip 3 steps"
        [$sReq] = startAuditVoice();
        $reqParty = LiveVoice::tool($sReq + ['id' => 'ux-req-party', 'name' => 'draft_purchase_order', 'args' => [], 'user_words' => 'Create PO']);
        verify(($reqParty['card']['field'] ?? null) === 'party' && ($reqParty['card']['remaining_optional_count'] ?? -1) === 0,
            'Expected required party field with 0 remaining_optional_count');
        verify(PurchaseConversation::skipInput((int)$sReq['conversation_id'], 'skip 3 steps') === null,
            'Required party field must not be skipped');
        $reqQty = LiveVoice::tool($sReq + [
            'id' => 'ux-req-qty', 'name' => 'draft_purchase_order',
            'args' => ['party' => $sup['name'], 'commodity' => $item2], 'user_words' => "{$sup['name']} $item2",
        ]);
        verify(($reqQty['card']['field'] ?? null) === 'quantity'
            && PurchaseConversation::skipInput((int)$sReq['conversation_id'], 'skip 3 steps') === null,
            'Required quantity field must not be skipped');

        // On draft_purchase_order optional advance_terms (advance_terms, cd_percent, broker, note remaining):
        [$sSkip] = startAuditVoice();
        $atAdv = LiveVoice::tool($sSkip + [
            'id' => 'ux-skip-start', 'name' => 'draft_purchase_order',
            'user_words' => "{$sup['name']} $item2 120 ton 90 per kg Theni delivery 2026-12-20 advance",
            'args' => [
                'party' => $sup['name'], 'commodity' => $item2,
                'qty_input' => 120, 'qty_unit' => 'ton', 'rate_input' => 90, 'rate_unit' => 'kg',
                'delivery_place' => 'theni', 'delivery_from' => '2026-12-20', 'delivery_to' => '2026-12-20',
                'payment_terms' => 'advance',
            ],
        ]);
        verify(($atAdv['card']['field'] ?? null) === 'advance_terms'
            && ($atAdv['card']['remaining_optional_count'] ?? -1) === 4,
            'Expected advance_terms with 4 remaining optional fields: ' . json_encode($atAdv));

        // Saying "skip 2 steps" via LiveVoice::turn() skips advance_terms + cd_percent and lands directly on broker (0 LLM calls)!
        Http::setTransport(function () {
            throw new RuntimeException('LLM must NOT be called during LiveVoice::turn multi-skip');
        });
        $skip2 = LiveVoice::turn($sSkip + [
            'turn_id' => 'ux-skip-2', 'text' => 'skip 2 steps', 'question_step' => $atAdv['card']['step_id'],
        ]);
        $brokerCard = $skip2['reply']['card'] ?? [];
        $brokerSteps = array_column($brokerCard['workflow_steps'] ?? [], null, 'key');
        verify(($skip2['decided'] ?? null) === 'answer'
            && ($brokerCard['field'] ?? null) === 'broker'
            && ($brokerCard['remaining_optional_count'] ?? -1) === 2
            && ($brokerSteps['advance_terms']['status'] ?? null) === 'skipped'
            && ($brokerSteps['cd_percent']['status'] ?? null) === 'skipped'
            && ($brokerSteps['broker']['status'] ?? null) === 'current',
            'Expected "skip 2 steps" to skip advance_terms + cd_percent and land on broker: ' . json_encode($skip2));

        // Saying "skip skip" skips broker + note and lands directly on Save purchase order? confirm card!
        $skipSkip = LiveVoice::turn($sSkip + [
            'turn_id' => 'ux-skip-skip', 'text' => 'skip skip', 'question_step' => $brokerCard['step_id'],
        ]);
        Http::setTransport(null);
        verify(($skipSkip['decided'] ?? null) === 'answer'
            && ($skipSkip['reply']['card']['type'] ?? null) === 'confirm'
            && ($skipSkip['reply']['card']['title'] ?? null) === 'Save purchase order?',
            'Expected "skip skip" to skip broker + note and land on Save purchase order? confirm card: ' . json_encode($skipSkip));
    });

    $scenario('Voice Grounding: localized not_heard/auto-skip, hallucinated grade guard & STT FAQ order arrival', function () {
        $tag = bin2hex(random_bytes(3));
        $bagUnit = DB::value("SELECT id FROM units WHERE symbol = 'Bag'");
        $sup = Ledgers::create(['name' => "Theni - Voice Grounding Sup $tag", 'group' => 'Sundry Creditors']);
        DB::exec("UPDATE stock_items SET is_active = false WHERE kind = 'raw' AND name ILIKE '%faq%'");
        $oridName = "50kgs Faq Orid $tag";
        $normalName = "FAQ Normal Urad $tag";
        $oridId = DB::insert('stock_items', ['name' => $oridName, 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ', 'pack_kg' => 50, 'unit_id' => $bagUnit]);
        $normalId = DB::insert('stock_items', ['name' => $normalName, 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ', 'pack_kg' => null, 'unit_id' => $bagUnit]);
        DB::insert('stock_items', ['name' => "Nadu Urad $tag", 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'Nadu', 'pack_kg' => 50, 'unit_id' => $bagUnit]);

        // 1a. Localized not_heard & auto-skip refusal in Tanglish (LiveVoice::tool)
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'hybrid']);
        [$sTan] = startAuditVoice();
        $unheardDelivery = LiveVoice::tool($sTan + [
            'id' => 'vg-tan-not-heard',
            'name' => 'draft_purchase_order',
            'user_words' => '120 tons, rate vandhu 91 rupees per kg',
            'args' => [
                'party' => $sup['name'], 'commodity' => $normalName,
                'qty_input' => 120, 'qty_unit' => 'ton', 'rate_input' => 91, 'rate_unit' => 'kg',
                'delivery_place' => 'theni',
            ],
        ]);
        verify(($unheardDelivery['result']['not_heard'] ?? null) === ['Delivery place']
            && str_starts_with((string)($unheardDelivery['result']['say'] ?? ''), 'Neenga sonnadhula Delivery place sariyaa kekkala. ')
            && str_contains((string)($unheardDelivery['result']['say'] ?? ''), 'Idhu Theni delivery-aa')
            && !str_contains((string)($unheardDelivery['result']['say'] ?? ''), 'I did not catch'),
            'Expected Tanglish not_heard speech with localized delivery question: ' . json_encode($unheardDelivery));

        [$sTanVen] = startAuditVoice();
        $autoSkipTan = LiveVoice::tool($sTanVen + [
            'id' => 'vg-tan-autoskip',
            'name' => 'draft_vendor',
            'user_words' => "Add VG Sup $tag from Chennai, unregistered",
            'args' => ['name' => "VG Sup $tag", 'place' => 'Chennai', 'gst_status' => 'unregistered', 'skip' => ['pan']],
        ]);
        verify(str_contains((string)($autoSkipTan['result']['say'] ?? ''), "Adhu automatic-aa skip aagala. Skip pannanum-na 'skip' sollunga")
            && !str_contains((string)($autoSkipTan['result']['say'] ?? ''), 'not skipped automatically'),
            'Expected Tanglish auto-skip refusal speech: ' . json_encode($autoSkipTan));

        // Direct Agent::runTool() keeps returning English say (Agent_scenarios.php contract)
        $directCid = newConv();
        [$directRes] = Agent::runTool('draft_vendor', ['name' => "VG Direct $tag", 'place' => 'Chennai', 'gst_status' => 'unregistered', 'pan' => 'ABCDE1234F'], $directCid, 'voice', 'Add vendor');
        verify(($directRes['not_heard'] ?? null) === ['PAN'] && str_contains((string)($directRes['say'] ?? ''), 'I did not catch'),
            'Expected PurchaseConversation::prepare() to keep English say: ' . json_encode($directRes));

        // 1b. Localized not_heard & auto-skip refusal in Tamil script (LiveVoice::tool)
        AgentPreferences::save(['reply_language' => 'tamil', 'live_voice' => '', 'live_design' => 'hybrid']);
        [$sTam] = startAuditVoice();
        $unheardPanTam = LiveVoice::tool($sTam + [
            'id' => 'vg-tam-not-heard',
            'name' => 'draft_vendor',
            'user_words' => "VG Tam Sup $tag சேர்க்கணும், சென்னை, unregistered",
            'args' => ['name' => "VG Tam Sup $tag", 'place' => 'Chennai', 'gst_status' => 'unregistered', 'pan' => 'ABCDE1234F'],
        ]);
        verify(($unheardPanTam['result']['not_heard'] ?? null) === ['PAN']
            && str_starts_with((string)($unheardPanTam['result']['say'] ?? ''), 'நீங்கள் சொன்னதில் PAN சரியாக கேட்கவில்லை. ')
            && preg_match('/\p{Tamil}/u', (string)($unheardPanTam['result']['say'] ?? '')) === 1
            && !str_contains((string)($unheardPanTam['result']['say'] ?? ''), 'I did not catch'),
            'Expected Tamil script not_heard speech: ' . json_encode($unheardPanTam));

        $autoSkipTam = LiveVoice::tool($sTam + [
            'id' => 'vg-tam-autoskip',
            'name' => 'draft_vendor',
            'user_words' => 'பான் அப்புறம் தருகிறேன்',
            'args' => ['skip' => ['pan']],
        ]);
        verify(str_contains((string)($autoSkipTam['result']['say'] ?? ''), 'அது தானாக ஸ்கிப் ஆகவில்லை')
            && !str_contains((string)($autoSkipTam['result']['say'] ?? ''), 'not skipped automatically'),
            'Expected Tamil script auto-skip refusal speech: ' . json_encode($autoSkipTam));

        // 1c. LiveVoice::askErp() localizes not_heard from card note / Thinker output in Tanglish & Tamil
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'talker']);
        Http::setTransport(fn() => ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
            'functionCall' => ['name' => 'draft_vendor', 'args' => ['name' => "VG Talker $tag", 'place' => 'Chennai', 'gst_status' => 'unregistered', 'pan' => 'ZZZZZ9999Z']],
        ]]]]], 'usageMetadata' => []]);
        [$sTalkTan] = startAuditVoice();
        $askNotHeardTan = LiveVoice::tool($sTalkTan + [
            'id' => 'vg-ask-tan-not-heard',
            'name' => 'ask_erp',
            'args' => ['request' => "Add VG Talker $tag from Chennai unregistered"],
            'user_words' => "VG Talker $tag Chennai unregistered add pannu",
        ]);
        verify(str_starts_with((string)($askNotHeardTan['result']['say'] ?? ''), 'Neenga sonnadhula PAN sariyaa kekkala. ')
            && !str_contains((string)($askNotHeardTan['result']['say'] ?? ''), 'I did not catch'),
            'Expected askErp Tanglish not_heard localization: ' . json_encode($askNotHeardTan));

        AgentPreferences::save(['reply_language' => 'tamil', 'live_voice' => '', 'live_design' => 'talker']);
        [$sTalkTam] = startAuditVoice();
        $askNotHeardTam = LiveVoice::tool($sTalkTam + [
            'id' => 'vg-ask-tam-not-heard',
            'name' => 'ask_erp',
            'args' => ['request' => "VG Talker Tam $tag சேர்க்கணும்"],
            'user_words' => "VG Talker Tam $tag சேர்க்கணும்",
        ]);
        verify(str_starts_with((string)($askNotHeardTam['result']['say'] ?? ''), 'நீங்கள் சொன்னதில் PAN சரியாக கேட்கவில்லை. ')
            && !str_contains((string)($askNotHeardTam['result']['say'] ?? ''), 'I did not catch'),
            'Expected askErp Tamil not_heard localization: ' . json_encode($askNotHeardTam));
        Http::setTransport(null);

        // 2. Hallucinated grade guard + spoken-word narrowing (Chat 123 repro)
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'hybrid']);
        [$sChat123] = startAuditVoice();
        $c123Start = LiveVoice::tool($sChat123 + [
            'id' => 'vg-c123-party',
            'name' => 'draft_purchase_order',
            'user_words' => "{$sup['name']}-ku purchase order podu",
            'args' => ['party' => $sup['name']],
        ]);
        verify(($c123Start['card']['field'] ?? null) === 'commodity', 'Expected commodity step first');

        // Safety: empty commodity/grade NEVER invents an item from user_words alone
        $c123Empty = LiveVoice::tool($sChat123 + [
            'id' => 'vg-c123-empty',
            'name' => 'draft_purchase_order',
            'user_words' => 'FAQ normal oriented.',
            'args' => [],
        ]);
        verify(($c123Empty['card']['field'] ?? null) === 'commodity',
            'Empty commodity/grade must not guess an item from user_words alone: ' . json_encode($c123Empty));

        // Model hallucinates grade="Nadu" and strips "normal" from commodity="FAQ urad" while user said "FAQ normal oriented."
        $c123Item = LiveVoice::tool($sChat123 + [
            'id' => 'vg-c123-item',
            'name' => 'draft_purchase_order',
            'user_words' => 'FAQ normal oriented.',
            'args' => ['commodity' => 'FAQ urad', 'grade' => 'Nadu'],
        ]);
        $c123Steps = array_column($c123Item['card']['workflow_steps'] ?? [], null, 'key');
        $c123State = PurchaseConversation::state((int)$sChat123['conversation_id']);
        verify(($c123Item['card']['field'] ?? null) === 'quantity'
            && !isset($c123State['draft_purchase_order']['fields']['grade'])
            && ($c123State['draft_purchase_order']['fields']['commodity'] ?? null) === $normalName
            && ($c123Steps['commodity']['status'] ?? null) === 'done'
            && ($c123Steps['commodity']['value'] ?? null) === $normalName,
            'Expected ungrounded grade Nadu dropped and FAQ Normal Urad selected straight to quantity: ' . json_encode($c123Item));

        // Follow-up turn echoing vague commodity="FAQ urad" preserves resolved FAQ Normal Urad
        $c123Qty = LiveVoice::tool($sChat123 + [
            'id' => 'vg-c123-qty',
            'name' => 'draft_purchase_order',
            'user_words' => '120 tons',
            'args' => ['commodity' => 'FAQ urad', 'qty_input' => 120, 'qty_unit' => 'ton'],
        ]);
        verify(($c123Qty['card']['field'] ?? null) === 'rate',
            'Expected quantity turn to keep FAQ Normal Urad and advance to rate: ' . json_encode($c123Qty));

        // Chat 123 repro: rate -> "delivery வந்து Thenni." (Tamil filler + double-n STT spelling) advances to ETA with zero not_heard
        $c123Rate = LiveVoice::tool($sChat123 + [
            'id' => 'vg-c123-rate',
            'name' => 'draft_purchase_order',
            'user_words' => '90 rupees per kg',
            'args' => ['rate_input' => 90, 'rate_unit' => 'kg'],
        ]);
        verify(($c123Rate['card']['field'] ?? null) === 'delivery_place',
            'Expected rate turn to advance to delivery_place: ' . json_encode($c123Rate));
        $c123Delivery = LiveVoice::tool($sChat123 + [
            'id' => 'vg-c123-del',
            'name' => 'draft_purchase_order',
            'user_words' => 'delivery வந்து Thenni.',
            'args' => ['delivery_place' => 'theni'],
        ]);
        verify(($c123Delivery['card']['field'] ?? null) === 'eta' && empty($c123Delivery['result']['not_heard']),
            'Expected "delivery வந்து Thenni." to match Theni delivery and advance to eta: ' . json_encode($c123Delivery));

        // 3. Lorry arrival with STT "FAQ order" + 30 tons (Chat 124 repro)
        $poFaq = Purchase::create([
            'party_ledger_id' => (int)$sup['id'], 'item_id' => $oridId,
            'order_date' => date('Y-m-d'), 'qty_kg' => 60000, 'rate_input' => 91, 'rate_unit' => 'kg',
            'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 15,
        ]);
        [$sChat124] = startAuditVoice();
        $c124Arr = LiveVoice::tool($sChat124 + [
            'id' => 'vg-c124-arr',
            'name' => 'draft_lorry_arrival',
            'user_words' => 'Enakku 30 tons of FAQ order vandhirukku.',
            'args' => ['commodity' => 'FAQ order', 'theni_net_kg' => 30000],
        ]);
        $c124Lines = array_column($c124Arr['card']['lines'] ?? [], 1, 0);
        verify(($c124Arr['card']['type'] ?? null) === 'confirm'
            && ($c124Arr['card']['title'] ?? null) === 'Use this purchase order for the arrival?'
            && ($c124Lines['Ref'] ?? null) === (string)$poFaq['ref_no']
            && ($c124Lines['Commodity'] ?? null) === $oridName
            && ($c124Lines['Receiving'] ?? null) === '30 t'
            && empty($c124Arr['card']['check']),
            'Expected STT "FAQ order" + 30t arrival to match open FAQ PO cleanly: ' . json_encode($c124Arr));

        // Even with a second open FAQ PO ("FAQ Normal Urad"), "FAQ normal order" narrows cleanly without "order" interfering
        $poNormal = Purchase::create([
            'party_ledger_id' => (int)$sup['id'], 'item_id' => $normalId,
            'order_date' => date('Y-m-d'), 'qty_kg' => 60000, 'rate_input' => 92, 'rate_unit' => 'kg',
            'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 15,
        ]);
        [$sChat124Multi] = startAuditVoice();
        $c124NormArr = LiveVoice::tool($sChat124Multi + [
            'id' => 'vg-c124-norm-arr',
            'name' => 'draft_lorry_arrival',
            'user_words' => 'Enakku 30 tons of FAQ normal order vandhirukku.',
            'args' => ['commodity' => 'FAQ order', 'theni_net_kg' => 30000],
        ]);
        $c124NormLines = array_column($c124NormArr['card']['lines'] ?? [], 1, 0);
        verify(($c124NormArr['card']['type'] ?? null) === 'confirm'
            && ($c124NormLines['Ref'] ?? null) === (string)$poNormal['ref_no']
            && ($c124NormLines['Commodity'] ?? null) === $normalName,
            'Expected "FAQ normal order" to narrow past "order" to FAQ Normal Urad PO: ' . json_encode($c124NormArr));
    });

    $scenario('Conv 127: Tanglish/Tamil/English skip-all-optional & payment + skip-all grounding', function () {
        $tag = bin2hex(random_bytes(3));
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'hybrid']);
        $sup = Ledgers::create(['name' => "Theni - SkipAll Sup $tag", 'group' => 'Sundry Creditors']);
        $bagUnit = DB::value("SELECT id FROM units WHERE symbol = 'Bag'");
        DB::exec("UPDATE stock_items SET is_active = false WHERE kind = 'raw' AND name ILIKE '%faq%'");
        $itemName = "FAQ Normal Urad SkipAll $tag";
        DB::insert('stock_items', ['name' => $itemName, 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ', 'pack_kg' => null, 'unit_id' => $bagUnit]);

        // 1. Unit checks for hasExplicitSkipAll() and isFinishOptional()
        foreach ([
            'Illa, mattha ella fields-um skip pannru.',
            'Theriyadhu theriyadhu. Mattha ella options-um skip pannru.',
            'other all fields skip',
            'all other fields skip',
            'skip all',
            'skip rest',
            'skip the rest',
            'skip remaining',
            'skip others',
            'skip all fields',
            'skip all other fields',
            'skip all remaining fields',
            'skip all options',
            'skip all steps',
            'skip everything',
            'skip everything else',
            'skip optional',
            'skip all optional',
            'all fields skip',
            'all options skip',
            'remaining fields skip',
            'rest all skip',
            'all optional skip',
            'all skip',
            'rest skip',
            'everything else skip',
            'Mattha ellam skip pannu',
            'Mattha ellam skip',
            'Ella fields-um skip',
            'Ellame skip',
            'Micha ellam skip',
            'Meedhi ellam skip',
            'Baki ellam skip',
            'Mattha edhume theriyadhu',
            'Mattha edhuvum illa',
            'Mattha edhuvum vendam',
            'Credit. Other optional advance, cash cutting, mattha edhume theriyadhu.',
            'மத்த எல்லா பீல்டும் ஸ்கிப் பண்ணு',
        ] as $phrase) {
            verify(PurchaseConversation::hasExplicitSkipAll($phrase), "hasExplicitSkipAll missed '$phrase'");
            verify(PurchaseConversation::isFinishOptional($phrase), "isFinishOptional missed '$phrase'");
        }
        foreach ([
            'skip',
            'skip field',
            'skip broker',
            'skip 2 steps',
            'skip skip',
            "don't skip all",
            'do not skip',
            'skip pannadha',
            'skip vendam',
            'ஸ்கிப் பண்ணாத',
            'no',
            'illa',
            'Theriyadhu.',
            'What are the optional fields?',
            'balance theriyadhu',
            'Credit or advance',
        ] as $nonSkipAll) {
            verify(!PurchaseConversation::hasExplicitSkipAll($nonSkipAll), "hasExplicitSkipAll wrongly matched '$nonSkipAll'");
            verify(!PurchaseConversation::isFinishOptional($nonSkipAll), "isFinishOptional wrongly matched '$nonSkipAll'");
        }

        // 2. End-to-end Conv 127 Seq 24: on optional advance_terms, "Illa, mattha ella fields-um skip pannru." via LiveVoice::turn()
        //    skips advance_terms, cd_percent, broker, note in one go straight to Save purchase order? (0 LLM calls)
        [$sSeq24] = startAuditVoice();
        $advCard1 = LiveVoice::tool($sSeq24 + [
            'id' => 'c127-s24-start',
            'name' => 'draft_purchase_order',
            'user_words' => "{$sup['name']} $itemName 120 ton 90 per kg Theni delivery 2026-12-20 advance",
            'args' => [
                'party' => $sup['name'], 'commodity' => $itemName,
                'qty_input' => 120, 'qty_unit' => 'ton', 'rate_input' => 90, 'rate_unit' => 'kg',
                'delivery_place' => 'theni', 'delivery_from' => '2026-12-20', 'delivery_to' => '2026-12-20',
                'payment_terms' => 'advance',
            ],
        ]);
        verify(($advCard1['card']['field'] ?? null) === 'advance_terms'
            && ($advCard1['card']['remaining_optional_count'] ?? -1) === 4,
            'Expected advance_terms with 4 remaining optional fields: ' . json_encode($advCard1));

        Http::setTransport(function () {
            throw new RuntimeException('LLM must NOT be called for LiveVoice::turn skip-all');
        });
        $turnSeq24 = LiveVoice::turn($sSeq24 + [
            'turn_id' => 'c127-s24-turn',
            'text' => 'Illa, mattha ella fields-um skip pannru.',
            'question_step' => $advCard1['card']['step_id'],
        ]);
        Http::setTransport(null);
        $seq24Lines = array_column($turnSeq24['reply']['card']['lines'] ?? [], 1, 0);
        verify(($turnSeq24['decided'] ?? null) === 'answer'
            && ($turnSeq24['reply']['card']['type'] ?? null) === 'confirm'
            && ($turnSeq24['reply']['card']['title'] ?? null) === 'Save purchase order?'
            && ($seq24Lines['Advance terms'] ?? null) === '—'
            && ($seq24Lines['Broker'] ?? null) === '—'
            && ($seq24Lines['Note'] ?? null) === '—',
            'Expected Seq 24 Tanglish skip-all to jump straight to Save purchase order? confirm card: ' . json_encode($turnSeq24));

        // 2b. Also verify direct LiveVoice::tool(draft_purchase_order) fallback on advance_terms when model sends partial skip=['advance_terms']
        [$sSeq24Tool] = startAuditVoice();
        $advToolStart = LiveVoice::tool($sSeq24Tool + [
            'id' => 'c127-s24t-start',
            'name' => 'draft_purchase_order',
            'user_words' => "{$sup['name']} $itemName 120 ton 90 per kg Theni delivery 2026-12-20 advance",
            'args' => [
                'party' => $sup['name'], 'commodity' => $itemName,
                'qty_input' => 120, 'qty_unit' => 'ton', 'rate_input' => 90, 'rate_unit' => 'kg',
                'delivery_place' => 'theni', 'delivery_from' => '2026-12-20', 'delivery_to' => '2026-12-20',
                'payment_terms' => 'advance',
            ],
        ]);
        verify(($advToolStart['card']['field'] ?? null) === 'advance_terms', 'Expected advance_terms before tool fallback test');
        $toolSeq24 = LiveVoice::tool($sSeq24Tool + [
            'id' => 'c127-s24t-skip',
            'name' => 'draft_purchase_order',
            'user_words' => 'Illa, mattha ella fields-um skip pannru.',
            'args' => ['skip' => ['advance_terms']],
        ]);
        verify(($toolSeq24['card']['type'] ?? null) === 'confirm'
            && ($toolSeq24['card']['title'] ?? null) === 'Save purchase order?',
            'Expected draft_purchase_order tool fallback with Tanglish skip-all to skip broker/note to confirm card: ' . json_encode($toolSeq24));

        // 3. On optional advance_terms, "other all fields skip" via LiveVoice::turn() also jumps straight to Save purchase order?
        [$sOtherAll] = startAuditVoice();
        $advCard2 = LiveVoice::tool($sOtherAll + [
            'id' => 'c127-other-start',
            'name' => 'draft_purchase_order',
            'user_words' => "{$sup['name']} $itemName 120 ton 90 per kg Theni delivery 2026-12-20 advance",
            'args' => [
                'party' => $sup['name'], 'commodity' => $itemName,
                'qty_input' => 120, 'qty_unit' => 'ton', 'rate_input' => 90, 'rate_unit' => 'kg',
                'delivery_place' => 'theni', 'delivery_from' => '2026-12-20', 'delivery_to' => '2026-12-20',
                'payment_terms' => 'advance',
            ],
        ]);
        verify(($advCard2['card']['field'] ?? null) === 'advance_terms', 'Expected advance_terms card');
        Http::setTransport(function () {
            throw new RuntimeException('LLM must NOT be called for "other all fields skip"');
        });
        $turnOtherAll = LiveVoice::turn($sOtherAll + [
            'turn_id' => 'c127-other-turn',
            'text' => 'other all fields skip',
            'question_step' => $advCard2['card']['step_id'],
        ]);
        Http::setTransport(null);
        verify(($turnOtherAll['decided'] ?? null) === 'answer'
            && ($turnOtherAll['reply']['card']['type'] ?? null) === 'confirm'
            && ($turnOtherAll['reply']['card']['title'] ?? null) === 'Save purchase order?',
            'Expected "other all fields skip" to jump straight to Save purchase order? confirm card: ' . json_encode($turnOtherAll));

        // 4. End-to-end Conv 127 Seq 13: on required payment_terms, "Credit. Other optional advance, cash cutting, mattha edhume theriyadhu."
        //    captures payment_terms='credit' AND skips all remaining optional fields straight to Save purchase order?
        [$sSeq13] = startAuditVoice();
        $payCard = LiveVoice::tool($sSeq13 + [
            'id' => 'c127-s13-start',
            'name' => 'draft_purchase_order',
            'user_words' => "{$sup['name']} $itemName 120 ton 90 per kg Theni delivery ETA unknown",
            'args' => [
                'party' => $sup['name'], 'commodity' => $itemName,
                'qty_input' => 120, 'qty_unit' => 'ton', 'rate_input' => 90, 'rate_unit' => 'kg',
                'delivery_place' => 'theni', 'eta' => 'unknown',
            ],
        ]);
        verify(($payCard['card']['field'] ?? null) === 'payment_terms', 'Expected required payment_terms question');
        $turnSeq13 = LiveVoice::turn($sSeq13 + [
            'turn_id' => 'c127-s13-turn',
            'text' => 'Credit. Other optional advance, cash cutting, mattha edhume theriyadhu.',
            'question_step' => $payCard['card']['step_id'],
        ]);
        verify(($turnSeq13['decided'] ?? null) === null, 'Required payment_terms turn should route through draft_purchase_order');
        $toolSeq13 = LiveVoice::tool($sSeq13 + [
            'id' => 'c127-s13-pay',
            'name' => 'draft_purchase_order',
            'user_words' => 'Credit. Other optional advance, cash cutting, mattha edhume theriyadhu.',
            'args' => ['payment_terms' => 'credit'],
        ]);
        $seq13Lines = array_column($toolSeq13['card']['lines'] ?? [], 1, 0);
        verify(($toolSeq13['card']['type'] ?? null) === 'confirm'
            && ($toolSeq13['card']['title'] ?? null) === 'Save purchase order?'
            && ($seq13Lines['Payment'] ?? null) === 'Credit'
            && ($seq13Lines['Advance terms'] ?? null) === '—'
            && ($seq13Lines['Broker'] ?? null) === '—'
            && ($seq13Lines['Note'] ?? null) === '—',
            'Expected Seq 13 credit + skip-all to capture Credit and jump straight to Save purchase order?: ' . json_encode($toolSeq13));

        // 5. True ambiguity "Credit or advance" on payment_terms still stays on payment_terms (does NOT pick one)
        [$sAmbigPay] = startAuditVoice();
        $ambigStart = LiveVoice::tool($sAmbigPay + [
            'id' => 'c127-ambig-start',
            'name' => 'draft_purchase_order',
            'user_words' => "{$sup['name']} $itemName 120 ton 90 per kg Theni delivery ETA unknown",
            'args' => [
                'party' => $sup['name'], 'commodity' => $itemName,
                'qty_input' => 120, 'qty_unit' => 'ton', 'rate_input' => 90, 'rate_unit' => 'kg',
                'delivery_place' => 'theni', 'eta' => 'unknown',
            ],
        ]);
        verify(($ambigStart['card']['field'] ?? null) === 'payment_terms', 'Expected payment_terms question');
        $ambigPay = LiveVoice::tool($sAmbigPay + [
            'id' => 'c127-ambig-pay',
            'name' => 'draft_purchase_order',
            'user_words' => 'Credit or advance',
            'args' => ['payment_terms' => 'credit'],
        ]);
        verify(($ambigPay['card']['type'] ?? null) === 'purchase_question'
            && ($ambigPay['card']['field'] ?? null) === 'payment_terms',
            'Ambiguous "Credit or advance" must stay on payment_terms: ' . json_encode($ambigPay));
    });

    // ── Conversations 128 and 129 (16 Dec 2026): one purchase order resolver, every term revisable ──────────────

    $supplierNamed = fn(string $name): array => DB::one('SELECT * FROM ledgers WHERE name = ?', [$name])
        ?? Ledgers::create(['name' => $name, 'group' => 'Sundry Creditors']);
    $rawItem = fn(string $name, string $grade): int => (int)(DB::value('SELECT id FROM stock_items WHERE name = ?', [$name])
        ?? DB::insert('stock_items', ['name' => $name, 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => $grade, 'pack_kg' => null,
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]));
    /** Mach Impex (credit, 60 days) as the only live order, with Balaji's SQ order when asked for. */
    $orders = function (bool $second = false) use ($supplierNamed, $rawItem): array {
        DB::exec("UPDATE purchase_orders SET status = 'cancelled' WHERE status <> 'cancelled'");
        $mach = $supplierNamed('Chennai - Mach Impex');
        $base = ['order_date' => date('Y-m-d'), 'rate_input' => 90, 'rate_unit' => 'kg', 'delivery_place' => 'theni'];
        $po = Purchase::create($base + ['party_ledger_id' => (int)$mach['id'], 'item_id' => $rawItem('FAQ Normal Urad', 'FAQ'), 'qty_kg' => 120000,
            'payment_terms' => 'credit', 'credit_days' => 60]);
        $other = $second ? Purchase::create($base + ['party_ledger_id' => (int)$supplierNamed('Theni - Sri Balaji Traders')['id'],
            'item_id' => $rawItem('SQ Urad Conv 129', 'SQ'), 'qty_kg' => 50000, 'payment_terms' => 'advance', 'cd_percent' => 0]) : null;
        return [$po, $other];
    };
    $lines = fn(?array $card): array => array_column($card['lines'] ?? [], 1, 0);
    $say = fn(string $text) => Http::setTransport(fn() => ['candidates' => [['finishReason' => 'STOP',
        'content' => ['parts' => [['text' => $text]]]]], 'usageMetadata' => []]);

    $scenario('Conv 128: one resolver finds a purchase order by exact, misheard or learned supplier, commodity, both, or Ref', function () use ($orders) {
        [$po, $other] = $orders(true);
        $ref = (int)$po['ref_no'];
        $found = fn(array $criteria, array $statuses = ['open']) => array_map(fn($r) => [$r['ref_no'], $r['fuzzy']], PurchaseOrderResolver::find($criteria, $statuses));
        foreach (['Mac Impact', 'Mac Impacts', 'Mark Impex', 'Max Impex', 'மார்க் எம்டெக்ஸ்'] as $heard) {
            verify($found(['vendor' => $heard]) === [[$ref, true]], "\"$heard\" did not find Mach Impex as a vendor");
            verify($found(['query' => $heard]) === [[$ref, true]], "\"$heard\" did not find Mach Impex as free text");
        }
        foreach (['Chennai - Mach Impex', 'Mach Impex', 'mach impex faq', 'FAQ urad', 'FAQ order', 'faq ulundhu', "Ref $ref", "PO #$ref", (string)$ref,
            "Mach Impex ref $ref", "Mach Impex $ref", '120 ton urad'] as $exact) {
            verify($found(['query' => $exact]) === [[$ref, false]], "\"$exact\" did not find exactly Ref $ref: " . json_encode($found(['query' => $exact])));
        }
        verify($found(['query' => 'Max Impex FAQ']) === [[$ref, true]], 'A misheard supplier with a grade was not found');
        verify($found(['vendor' => 'Mach Impex FAQ']) === [[$ref, false]] && $found(['vendor' => 'Mark Impex', 'commodity' => 'urad', 'grade' => 'FAQ']) === [[$ref, true]],
            'Supplier and commodity together did not find the order');
        verify($found(['query' => 'Mach Impex SQ']) === [] && $found(['query' => 'Nobody Agencies']) === [] && $found(['vendor' => 'Imaginary supplier']) === [],
            'An order nobody named was returned');
        verify($found(['ref_no' => $ref, 'vendor' => 'Sri Balaji']) === [], 'A Ref and another supplier were treated as a match');
        verify(count($found([])) === 2 && $found(['query' => 'urad', 'qty_kg' => 50000]) === [[(int)$other['ref_no'], false]], 'Listing or narrowing by size failed');

        // A record id is accepted only where the caller allows it, and never for "Ref N".
        verify($found(['query' => (string)$po['id'], 'allow_id' => true]) === [[$ref, false]] && $found(['query' => (string)$po['id']]) === []
            && $found(['query' => "Ref {$po['id']}", 'allow_id' => true]) === [], 'Record id fallback is wrong');
        DB::update('purchase_orders', (int)$po['id'], ['status' => 'settled']);
        verify($found(['query' => 'Mach Impex']) === [] && $found(['query' => 'Mark Impex'], ['settled']) === [[$ref, true]], 'Statuses were not respected');
        DB::update('purchase_orders', (int)$po['id'], ['status' => 'open']);

        $row = PurchaseOrderResolver::find(['ref_no' => $ref])[0];
        verify($row['label'] === "Ref $ref · Chennai - Mach Impex · FAQ Normal Urad · 120 t" && $row['matched_by'] === 'ref'
            && $row['id'] === (int)$po['id'] && $row['remaining_kg'] === 120000.0, 'Unexpected row: ' . json_encode($row));
        Loads::create((int)$po['id'], ['vehicle_no' => 'TN30CV1290', 'theni_net_kg' => 30000]);
        $row = PurchaseOrderResolver::find(['ref_no' => $ref])[0];
        verify($row['assigned_kg'] === 30000.0 && $row['remaining_kg'] === 90000.0 && str_ends_with($row['label'], '· 120 t (90 t left)'),
            'Assigned lorries are missing from the order: ' . json_encode($row));
        foreach ([$row['label'], "Ref $ref", "PO #$ref", (string)$ref] as $text) {
            verify(PurchaseOrderResolver::parseRefFromChoice($text) === $ref, "Ref not read from \"$text\"");
        }
        foreach (['Mach Impex', "Ref $ref payment advance", '120 ton', ''] as $text) {
            verify(PurchaseOrderResolver::parseRefFromChoice($text) === null, "A Ref was read from \"$text\"");
        }

        $search = RecordFinder::search(['kind' => 'purchase_orders', 'query' => 'Mark Impex'])['result']['records'];
        verify(count($search) === 1 && $search[0]['id'] === (int)$po['id'] && str_starts_with($search[0]['name'], "Ref $ref ·")
            && str_contains($search[0]['detail'], 'did you mean this?'), 'find_records did not find the misheard supplier: ' . json_encode($search));
        $search = RecordFinder::search(['kind' => 'purchase_orders', 'query' => 'Mach Impex FAQ'])['result']['records'];
        verify(array_column($search, 'id') === [(int)$po['id']] && $search[0]['detail'] === 'open', 'find_records missed supplier plus grade: ' . json_encode($search));
        verify(in_array((int)$po['id'], array_column(RecordFinder::search(['kind' => 'purchase_orders', 'query' => substr((string)$ref, 0, 3)])['result']['records'], 'id'), true),
            'Part of a Ref no longer finds orders in the header search');
    });

    $scenario('Conv 128/129: changing only the payment terms of a misheard supplier\'s order, start to finish by voice', function () use ($orders, $lines) {
        [$po] = $orders();
        $ref = (int)$po['ref_no'];
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'hybrid']);
        Http::setTransport(function () { throw new RuntimeException('A purchase order revision must not need a model call'); });
        [$s] = startAuditVoice();
        $cid = (int)$s['conversation_id'];

        // The real call: no Ref, a misheard supplier, and -1 for the numbers that are not changing.
        $start = LiveVoice::tool($s + ['id' => 'c129-start', 'name' => 'draft_purchase_revision',
            'user_words' => 'Mac Impact-oda existing purchase order-la payment terms mattum advance-a maathanum',
            'args' => ['vendor' => 'Mac Impact', 'qty_input' => -1, 'rate_input' => -1]]);
        $l = $lines($start['card']);
        verify(($start['card']['title'] ?? null) === 'Use this purchase order for the revision?' && $start['card']['button'] === 'Yes, revise this order'
            && $l['Supplier'] === 'Chennai - Mach Impex' && $l['Ref'] === (string)$ref && $l['Commodity'] === 'FAQ Normal Urad' && $l['Order quantity'] === '120 t'
            && $start['result']['status'] === 'awaiting_confirmation', 'The order was not offered for confirmation: ' . json_encode($start));
        verify(str_contains($start['result']['say'], "Ref $ref") && str_contains($start['result']['say'], 'indha purchase order'),
            'The voice does not ask which order it means: ' . $start['result']['say']);
        $fields = PurchaseConversation::state($cid)['draft_purchase_revision']['fields'];
        verify(!isset($fields['qty_input']) && !isset($fields['rate_input']), 'Impossible numbers were kept in the draft: ' . json_encode($fields));

        $yes = LiveVoice::turn($s + ['turn_id' => 'c129-yes', 'text' => 'Aama.', 'card_token' => $start['card']['token']]);
        $picked = $yes['result'];
        verify($yes['decided'] === 'confirm' && $picked['status'] === 'selected' && $picked['order_selected'] === true && !isset($picked['next_call']),
            'Picking the order was not its own outcome: ' . json_encode($picked));
        verify($picked['card']['field'] === 'reason' && $picked['say'] === 'Indha revision-ku enna reason? Illa-na skip sollunga.',
            'The terms already said were asked again instead of the reason: ' . json_encode($picked));
        verify(!isset(AgentState::snapshot($cid)['last_saved']), 'Choosing an order was reported as a save');
        verify((PurchaseConversation::state($cid)['selected_po_id'] ?? null) === (int)$po['id'], 'The chosen order was not remembered');
        verify(count(\App\Domain\Ledgers::findParties('supplier', 'Mac Impact')) === 1, 'Confirming the misheard name did not teach it');

        $review = LiveVoice::tool($s + ['id' => 'c129-reason', 'name' => 'draft_purchase_revision', 'user_words' => 'Supplier advance ketkuraanga',
            'args' => ['reason' => 'Supplier asked for advance']]);
        $l = $lines($review['card']);
        verify($review['card']['title'] === "Save change to Ref $ref?" && $l['Payment terms'] === 'Credit → Advance' && $l['Credit days'] === '60 → —'
            && $l['Reason'] === 'Supplier asked for advance' && !isset($l['Quantity']) && !isset($l['Rate']), 'Unexpected review: ' . json_encode($review));
        verify(Purchase::get((int)$po['id'])['payment_terms'] === 'credit', 'The proposal changed the order');
        $saved = LiveVoice::turn($s + ['turn_id' => 'c129-save', 'text' => 'Yes.', 'card_token' => $review['card']['token']])['result'];
        $now = Purchase::get((int)$po['id']);
        verify($saved['status'] === 'saved' && $now['payment_terms'] === 'advance' && $now['credit_days'] === null && (float)$now['qty_kg'] === 120000.0
            && (float)$now['rate_input'] === 90.0, 'Only the payment terms should have changed: ' . json_encode($saved));
        $log = array_column(DB::all('SELECT field, old_value, new_value, reason FROM po_revisions WHERE po_id = ? ORDER BY id', [$po['id']]), null, 'field');
        verify(array_keys($log) === ['payment_terms', 'credit_days'] && $log['payment_terms']['old_value'] === 'credit' && $log['payment_terms']['new_value'] === 'advance'
            && $log['credit_days']['old_value'] === '60' && $log['payment_terms']['reason'] === 'Supplier asked for advance', 'Revision history is wrong: ' . json_encode($log));
        Http::setTransport(null);
    });

    $scenario('Conv 129: everything said at once goes from picking the order to its change card, and impossible numbers never stick', function () use ($orders, $lines) {
        [$po] = $orders();
        $ref = (int)$po['ref_no'];
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'hybrid']);
        [$s] = startAuditVoice();
        $start = LiveVoice::tool($s + ['id' => 'c129-once', 'name' => 'draft_purchase_revision', 'user_words' => 'Mark Impex credit-lerundhu advance-ku maathunga, supplier ketaanga',
            'args' => ['vendor' => 'Mark Impex', 'payment_terms' => 'advance', 'reason' => 'Supplier asked']]);
        $picked = LiveVoice::confirm($s + ['id' => 'c129-once', 'spoken' => 'yes', 'token' => $start['card']['token']]);
        $next = $picked['next_call'] ?? [];
        verify(($next['name'] ?? null) === 'draft_purchase_revision' && $next['card']['title'] === "Save change to Ref $ref?" && $picked['card'] === null
            && $next['voice_confirmation'] === 'confirm purchase change' && $next['result']['record_saved'] === false,
            'The change card was not chained after picking the order: ' . json_encode($picked));
        verify($picked == LiveVoice::confirm($s + ['id' => 'c129-once', 'spoken' => 'yes', 'token' => $start['card']['token']]), 'Retrying the pick gave another result');
        $saved = LiveVoice::turn($s + ['turn_id' => 'c129-once-yes', 'text' => 'Yes.', 'card_token' => $next['card']['token']]);
        verify($saved['decided'] === 'confirm' && $saved['result']['status'] === 'saved' && Purchase::get((int)$po['id'])['payment_terms'] === 'advance',
            'A spoken Yes could not save the chained change: ' . json_encode($saved));

        $cid = newConv();
        foreach ([['qty_input' => -1, 'rate_input' => -1], ['qty_kg' => -1], ['qty_input' => 0, 'qty_unit' => 'ton', 'rate_input' => 0, 'rate_unit' => 'kg', 'credit_days' => -5]] as $bad) {
            [, $card] = Agent::runTool('draft_purchase_revision', ['ref_no' => $ref] + $bad, $cid, 'voice', "Ref $ref maathanum");
            verify($card['field'] === 'change' && str_starts_with($card['text'], "What would you like to change on Ref $ref?") && str_contains($card['text'], 'payment terms'),
                'Impossible numbers stopped the revision: ' . json_encode($card));
            verify(array_keys(PurchaseConversation::state($cid)['draft_purchase_revision']['fields']) === ['ref_no'], 'An impossible number was stored');
        }
        // A value the order cannot take is refused once and then forgotten.
        [, $card] = Agent::runTool('draft_purchase_revision', ['rate_input' => 99999999999, 'rate_unit' => 'kg'], $cid, 'agent');
        verify($card['field'] === 'change' && str_contains($card['text'], 'valid value'), 'An out-of-range rate was accepted');
        [, $card] = Agent::runTool('draft_purchase_revision', ['credit_days' => 45, 'reason' => 'Agreed'], $cid, 'agent', 'credit 45 days');
        verify($lines($card) === ['Supplier' => 'Chennai - Mach Impex', 'Payment terms' => 'Advance → Credit', 'Credit days' => '— → 45', 'Reason' => 'Agreed'],
            'The refused rate blocked the next change, or "credit" was asked for again: ' . json_encode($card));
        [, $card] = Agent::runTool('draft_purchase_revision', ['ref_no' => $ref, 'credit_days' => 45, 'reason' => 'Agreed'], newConv(), 'agent', '45 days');
        verify($card['field'] === 'payment_terms' && str_contains($card['text'], 'is on Advance'), 'Credit days were accepted on advance terms: ' . json_encode($card));

        // Answering the open question without a model: payment, days, delivery, ETA.
        DB::update('purchase_orders', (int)$po['id'], ['payment_terms' => 'credit', 'credit_days' => 60]);
        $cid = newConv();
        Agent::runTool('draft_purchase_revision', ['ref_no' => $ref], $cid, 'agent', "Ref $ref");
        foreach (['Payment terms → advance' => ['payment_terms' => 'advance'], 'credit 30 days' => ['payment_terms' => 'credit', 'credit_days' => 30],
            'Theni delivery' => ['delivery_place' => 'theni'], 'spot delivery' => ['delivery_place' => 'spot'], '2% cash cutting' => ['cd_percent' => 2.0],
            'ETA 2026-12-28' => ['eta' => 'window', 'delivery_from' => '2026-12-28', 'delivery_to' => '2026-12-28']] as $text => $want) {
            verify(PurchaseConversation::input($cid, $text) == ['draft_purchase_revision', $want], "\"$text\" was read as " . json_encode(PurchaseConversation::input($cid, $text)));
        }
        verify(PurchaseConversation::input($cid, 'What are the payment terms now, credit?') === null, 'A question was taken as a change');
        foreach (['Resale credit 5000 podu', 'Advance 50000 kuduthen', 'credit note 250 podanum', 'Mach Impex-ku advance payment 50000', '30 ton FAQ vandhirukku', 'broker commission pay pannu'] as $other) {
            verify(PurchaseConversation::input($cid, $other) === null, "\"$other\" is another task, but was read as " . json_encode(PurchaseConversation::input($cid, $other)));
        }
        $answered = Agent::message($cid, 'Payment terms → advance');
        verify($answered['model'] === null && $answered['workflow_card']['field'] === 'reason', 'Typing the new terms did not move to the reason: ' . json_encode($answered['workflow_card']));
    });

    $scenario('Every deal term can be revised, with old and new on the card, and a stale review is refused', function () use ($orders, $lines, $supplierNamed) {
        [$po] = $orders();
        $id = (int)$po['id'];
        $revise = function (array $changes, string $words = '') use ($po): array {
            [, $card] = Agent::runTool('draft_purchase_revision', ['ref_no' => (int)$po['ref_no'], 'reason' => 'Renegotiated', 'start_new' => 'yes'] + $changes, newConv(), 'agent', $words);
            return $card;
        };
        $broker = Ledgers::create(['name' => 'Theni - Conv129 Broker', 'group' => 'Sundry Creditors', 'is_broker' => true]);

        $card = $revise(['payment_terms' => 'advance', 'advance_terms' => '50% before loading', 'cd_percent' => 2, 'delivery_place' => 'spot', 'spot_location' => 'Chennai camp',
            'delivery_from' => '2026-12-25', 'delivery_to' => '2026-12-28', 'broker' => 'Theni - Conv129 Broker', 'note' => 'Call before loading']);
        verify($lines($card) === ['Supplier' => 'Chennai - Mach Impex', 'Payment terms' => 'Credit → Advance', 'Credit days' => '60 → —', 'Cash cutting' => '0% → 2%',
            'Delivery' => 'Theni delivery → Spot delivery', 'Lorry freight' => 'Mill pays', 'Spot location' => '— → Chennai camp', 'ETA' => '— → 2026-12-25 to 2026-12-28',
            'Broker' => '— → Theni - Conv129 Broker', 'Advance terms' => '— → 50% before loading', 'Note' => '— → Call before loading', 'Reason' => 'Renegotiated'],
            'Unexpected lines: ' . json_encode($lines($card), JSON_UNESCAPED_UNICODE));
        Agent::execute($card['token']);
        $now = Purchase::get($id);
        verify([$now['payment_terms'], $now['credit_days'], (float)$now['cd_percent'], $now['delivery_place'], $now['spot_location'], $now['delivery_from'], $now['delivery_to'],
            (int)$now['broker_ledger_id'], $now['note']] === ['advance', null, 2.0, 'spot', 'Chennai camp', '2026-12-25', '2026-12-28', (int)$broker['id'],
            "Call before loading\nAdvance terms: 50% before loading"], 'The terms were not saved: ' . json_encode($now));
        $checklist = array_column($now['checklist'], 'value', 'key');
        verify($now['cash_discount_mode'] === 'payment' && str_contains($checklist['cash_discount'], '2.00% on confirmed immediate payments')
            && str_contains($checklist['delivery_place'], 'Spot - Chennai camp'), 'The new cash cutting would never be taken: ' . json_encode($checklist));

        // Back to credit and Theni: what belongs to the old terms goes with them; advance terms stay on the note until changed.
        $card = $revise(['payment_terms' => 'credit', 'credit_days' => 30, 'delivery_place' => 'theni', 'eta' => 'unknown', 'broker' => 'none', 'advance_terms' => 'none']);
        $l = $lines($card);
        verify($l['Payment terms'] === 'Advance → Credit' && $l['Credit days'] === '— → 30' && $l['Cash cutting'] === '2% → 0%' && $l['Spot location'] === 'Chennai camp → —'
            && $l['ETA'] === '2026-12-25 to 2026-12-28 → Unknown' && $l['Broker'] === 'Theni - Conv129 Broker → —' && $l['Advance terms'] === '50% before loading → —',
            'Unexpected lines: ' . json_encode($l, JSON_UNESCAPED_UNICODE));
        $stale = $revise(['note' => 'A change reviewed earlier']);
        Agent::execute($card['token']);
        $now = Purchase::get($id);
        verify([$now['payment_terms'], (int)$now['credit_days'], (float)$now['cd_percent'], $now['cash_discount_mode'], $now['delivery_place'], $now['spot_location'],
            $now['delivery_from'], $now['broker_ledger_id'], $now['note']] === ['credit', 30, 0.0, 'off', 'theni', null, null, null, "Call before loading\nETA: Unknown"],
            'The second revision is wrong: ' . json_encode($now));
        refused(fn() => Agent::execute($stale['token']), 409, 'changed after review');

        // Terms that contradict each other are asked about, not saved or silently dropped.
        $card = $revise(['cd_percent' => 2]);
        verify($card['field'] === 'change' && str_contains($card['text'], 'Cash cutting does not apply to credit'), 'Cash cutting was accepted on credit: ' . json_encode($card));
        verify($revise(['spot_location' => 'Chennai'])['field'] === 'delivery_place', 'A spot place was accepted on a Theni order');
        verify($revise(['delivery_from' => '2026-12-28', 'delivery_to' => '2026-12-25'])['field'] === 'eta', 'A backwards ETA was accepted');
        verify($revise(['broker' => 'Nobody Broker Xyz'])['field'] === 'broker', 'An unknown broker was accepted');
        $card = $revise(['payment_terms' => 'credit']);
        verify($card['field'] === 'change' && str_contains($card['text'], 'already has that'), 'A change to the same terms was offered: ' . json_encode($card));

        // In voice a term nobody mentioned is not taken, and one named beside the old term is.
        [$result, $card] = Agent::runTool('draft_purchase_revision', ['ref_no' => (int)$po['ref_no'], 'payment_terms' => 'advance', 'credit_days' => 90], newConv(), 'voice', "Ref {$po['ref_no']} maathanum");
        verify($card['field'] === 'change' && $result['not_heard'] === ['Payment terms', 'Credit days'], 'Invented terms were taken: ' . json_encode($result));
        [, $card] = Agent::runTool('draft_purchase_revision', ['ref_no' => (int)$po['ref_no'], 'reason' => 'x'], newConv(), 'voice', 'credit-lerundhu advance-ku maathunga');
        verify($lines($card)['Payment terms'] === 'Credit → Advance', 'The new term named after the old one was missed: ' . json_encode($card));
    });

    $scenario('Several purchase orders: choices to pick from, No lists the rest, and a saved or chosen order carries across workflows', function () use ($orders, $lines, $supplierNamed) {
        [$po, $other] = $orders(true);
        [$ref, $otherRef] = [(int)$po['ref_no'], (int)$other['ref_no']];
        $label = "Ref $ref · Chennai - Mach Impex · FAQ Normal Urad · 120 t";
        $otherLabel = "Ref $otherRef · Theni - Sri Balaji Traders · SQ Urad Conv 129 · 50 t";
        $cid = newConv();
        [, $card] = Agent::runTool('draft_purchase_revision', [], $cid, 'agent');
        verify($card['field'] === 'ref_no' && $card['choices'] === [$otherLabel, $label] && !empty($card['narrow_choices']), 'The open orders were not listed: ' . json_encode($card));
        $picked = Agent::message($cid, "Purchase Ref: $label");
        verify($picked['model'] === null && str_contains($picked['workflow_card']['text'], "What would you like to change on Ref $ref?"), 'Tapping an order did not pick it: ' . json_encode($picked['workflow_card']));
        verify(PurchaseOrderResolver::selected($cid)['ref_no'] === $ref, 'A Ref given for a revision was not remembered');

        // The answer can be a supplier or an item instead of a Ref.
        $cid = newConv();
        Agent::runTool('draft_purchase_revision', [], $cid, 'agent');
        verify(Agent::message($cid, 'Mark Impex')['workflow_card']['title'] === 'Use this purchase order for the revision?', 'A supplier was not accepted as the answer');
        $no = Agent::execute(PurchaseConversation::currentCard($cid)['token'], ['decline' => true]);
        $draft = PurchaseConversation::state($cid)['draft_purchase_revision'];
        verify($no['declined'] && $no['card']['field'] === 'ref_no' && count($no['card']['choices']) === 2 && !isset($draft['po_id']) && $draft['fields'] === [],
            'Declining did not list the orders: ' . json_encode($no));
        [, $card] = Agent::runTool('draft_purchase_revision', ['vendor' => 'Nobody Agencies'], $cid, 'agent', 'Nobody Agencies');
        verify($card['text'] === 'No purchase order matched that name. Which purchase order are you changing?' && count($card['choices']) === 2, 'An unknown supplier left no way on: ' . json_encode($card));

        // Creating an order makes it the one in hand for the next revision, arrival, payment and ERP action.
        $cid = newConv();
        [, $card] = Agent::runTool('draft_purchase_order', ['party' => 'Chennai - Mach Impex', 'commodity' => 'FAQ Normal Urad', 'qty_kg' => 70000, 'rate_input' => 91, 'rate_unit' => 'kg',
            'delivery_place' => 'theni', 'eta' => 'unknown', 'payment_terms' => 'advance', 'skip' => ['advance_terms', 'cd_percent', 'broker', 'note']], $cid, 'agent', 'skip optional');
        $new = (int)Agent::execute($card['token'])['po']['ref_no'];
        verify(PurchaseOrderResolver::selected($cid)['ref_no'] === $new, 'A saved order was not remembered');
        foreach (['draft_purchase_revision' => 'revision', 'draft_lorry_arrival' => 'arrival'] as $tool => $what) {
            [, $card] = Agent::runTool($tool, [], $cid, 'agent');
            verify($card['title'] === "Use this purchase order for the $what?" && $lines($card)['Ref'] === (string)$new, "$tool asked for the Ref again: " . json_encode($card));
        }
        [$result] = Agent::runTool('draft_purchase_payment', ['amount' => 10000], $cid, 'agent');
        verify((int)$result['deal']['ref_no'] === $new, 'The payment asked for the Ref again: ' . json_encode($result));
        [$result, $card] = Agent::runTool(Meta::ACTION_TOOL, ['action' => 'record_purchase_adjustment', 'profit_credit_inr' => 5000], $cid, 'agent');
        verify(str_starts_with($lines($card)['Purchase order'] ?? '', "Ref $new ·"), 'The ERP action asked for the Ref again: ' . json_encode($result));
        Agent::execute($card['token']);

        // Naming another supplier wins over the remembered order, and approving its action remembers that one instead.
        [, $card] = Agent::runTool('draft_purchase_revision', ['vendor' => 'Sri Balaji', 'rate_input' => 93, 'rate_unit' => 'kg', 'reason' => 'x'], $cid, 'agent', 'Sri Balaji 93 per kg');
        verify($lines($card)['Ref'] === (string)$otherRef, 'The remembered order overrode the supplier that was named: ' . json_encode($card));
        $change = Agent::execute($card['token'])['card'];
        verify($change['title'] === "Save change to Ref $otherRef?", 'Confirming the order did not go on to the change: ' . json_encode($change));
        [, $card] = Agent::runTool('draft_purchase_revision', ['vendor' => 'Mach Impex', 'commodity' => 'FAQ Normal Urad'], $cid, 'agent', 'illa, Mach Impex FAQ Normal Urad');
        verify($card['field'] === 'ref_no' && !isset(PurchaseConversation::state($cid)['draft_purchase_revision']['fields']['rate_input']),
            'A rate noted for one order moved to another: ' . json_encode($card));
        verify(PurchaseOrderResolver::selected($cid)['ref_no'] === $otherRef, 'The chosen order was not remembered');
        // Never stale: a settled order is no longer offered.
        DB::update('purchase_orders', (int)$other['id'], ['status' => 'settled']);
        verify(PurchaseOrderResolver::selected($cid, PurchaseOrderResolver::UNSETTLED) === null, 'A settled order was still offered');
    });

    $scenario('Arrivals, payments, ERP actions and datasets find an order the same way', function () use ($orders, $lines) {
        [$po, $other] = $orders(true);
        [$ref, $id] = [(int)$po['ref_no'], (int)$po['id']];
        $cid = newConv();
        [, $card] = Agent::runTool('draft_lorry_arrival', ['vendor' => 'Mac Impacts', 'theni_net_kg' => 30000, 'vehicle_no' => 'TN30CV1291'], $cid, 'agent', 'Mac Impacts 30 ton TN30CV1291');
        verify($card['title'] === 'Use this purchase order for the arrival?' && $lines($card)['Ref'] === (string)$ref && $lines($card)['Receiving'] === '30 t',
            'A misheard supplier was assumed or not found for an arrival: ' . json_encode($card));
        $next = Agent::execute($card['token']);
        verify($next['card']['field'] === 'proforma_no' && !isset($next['destination']) && !isset(PurchaseConversation::state($cid)['last_saved']), 'Picking the order lost the arrival details: ' . json_encode($next));
        [, $card] = Agent::runTool('draft_lorry_arrival', ['vendor' => 'Mach Impex', 'proforma_no' => 'PF-129', 'delivery_place' => 'theni'], $cid, 'agent', 'Mach Impex, Theni delivery, PF-129');
        verify($card['title'] === 'Record lorry arrival?' && $lines($card)['Ref'] === (string)$ref, 'Saying the supplier again dropped the chosen order: ' . json_encode($card));

        [, $card] = Agent::runTool('draft_lorry_arrival', [], newConv(), 'agent');
        verify($card['field'] === 'commodity' && count($card['choices']) === 2 && str_starts_with($card['choices'][1], "Ref $ref ·") && $card['secondary_picker'] === 'open_pos',
            'An arrival with nothing said does not list the open orders: ' . json_encode($card));
        verify(Meta::spokenQuestion($card, 'vanakkam') !== '' && !str_contains(Meta::spokenQuestion($card), 'Balaji'), 'The order list would be read aloud');
        Auth::actAs('mill');
        $millCid = newConv();
        PurchaseOrderResolver::remember($millCid, $id);
        [, $card] = Agent::runTool('draft_lorry_arrival', [], $millCid, 'agent');
        verify($lines($card)['Ref'] === (string)$ref && !isset($lines($card)['Rate']) && !str_contains(json_encode($card, JSON_UNESCAPED_UNICODE), '₹'), 'Mill staff were shown the rate');
        Auth::actAs('owner');

        // Confirming the arrival above taught the ERP "Mac Impacts"; names it has not been taught are still only offered.
        foreach (['Mac Impacts' => false, 'Mac Impact' => true, 'Mark Impex FAQ' => true, 'FAQ Normal Urad' => false, 'Mach Impex FAQ' => false, (string)$ref => false] as $query => $fuzzy) {
            foreach (['open', 'payable'] as $mode) {
                verify(RouteActions::resolve(['purchase_order' => $mode], $query) === [['id' => $id, 'name' => "Ref $ref · Chennai - Mach Impex · FAQ Normal Urad · 120 t", 'fuzzy' => $fuzzy]],
                    "$mode actions did not resolve \"$query\": " . json_encode(RouteActions::resolve(['purchase_order' => $mode], $query)));
            }
        }
        verify(array_column(RouteActions::resolve(['purchase_order' => 'payable'], (string)$id), 'id') === [$id] && RouteActions::resolve(['purchase_order' => 'open'], (string)$id) === [],
            'The record id fallback changed');
        [$result, $card] = Agent::runTool(Meta::ACTION_TOOL, ['action' => 'record_purchase_adjustment', 'po_id' => 'Mark Impex', 'profit_credit_inr' => 5000], newConv(), 'agent');
        verify($card === null && str_contains($result['missing'][0], 'ask whether they meant') && count($result['choices']['Purchase order']) === 1, 'A credit was prepared on a guessed order: ' . json_encode($result));

        foreach ([['vendor' => 'Mac Impact'], ['commodity' => 'FAQ urad'], ['vendor' => 'Mach Impex', 'grade' => 'FAQ'], ['ref_no' => $ref]] as $by) {
            verify(array_column(PurchasePayment::options($by), 'ref_no') === [$ref], 'Payment did not find the order by ' . json_encode($by));
        }
        verify(PurchasePayment::options(['amount' => 5000]) === [], 'A payment matched an order nobody named');
        [$result] = Agent::runTool('draft_purchase_payment', ['commodity' => 'urad', 'amount' => 5000], newConv(), 'agent');
        verify($result['missing'] === ['Choose a purchase Ref'] && count($result['choices']) === 2 && isset($result['matching_deals'][0]['label']) && str_contains($result['say'], 'Which one'),
            'Several payable orders were not offered: ' . json_encode($result));
        [$result] = Agent::runTool('draft_purchase_payment', ['amount' => 5000], newConv(), 'agent');
        verify($result['missing'] === ['Supplier or open purchase Ref'] && count($result['choices']) === 2, 'A payment with no order named was not asked about: ' . json_encode($result));
        $bank = Books::ledgerId('Conv129 Bank', 'Bank Accounts');
        [$result, $card] = Agent::runTool('draft_purchase_payment', ['vendor' => 'Max Impex', 'amount' => 5000, 'bank_ledger_id' => $bank, 'voucher_date' => date('Y-m-d'),
            'payment_reference' => 'CV129', 'payment_kind' => 'advance'], $cid = newConv(), 'agent');
        verify(str_contains($card['note'] ?? '', 'Check that Chennai - Mach Impex is the right supplier') && $result['say'] === $card['note'], 'A payment to a guessed supplier was not flagged: ' . json_encode($card));
        Agent::execute($card['token']);
        verify(PurchaseOrderResolver::selected($cid)['ref_no'] === $ref, 'Paying for an order did not remember it');

        // 3796 is what people call the order; 22 is its record id. Both read it, in either filter.
        foreach ([['id' => $ref], ['ref_no' => $ref], ['po_id' => $ref], ['id' => $id], ['po_id' => $id], ['id' => $id, 'ref_no' => $ref]] as $filter) {
            foreach (['purchase_order', 'purchase_clearance', 'purchase_verification', 'purchase_delivery_schedule'] as $set) {
                DataSets::read($set, $filter);
            }
            verify((int)DataSets::read('purchase_order', $filter)['result']['record']['ref_no'] === $ref, 'purchase_order read the wrong deal for ' . json_encode($filter));
            verify(array_unique(array_column(DataSets::read('purchase_checklist', $filter)['result']['tasks'], 'ref_no')) === [$ref], 'purchase_checklist ignored ' . json_encode($filter));
            verify((int)DataSets::read('deal', $filter)['result']['ref_no'] === $ref, 'deal read the wrong order for ' . json_encode($filter));
        }
        refused(fn() => DataSets::read('purchase_order', ['ref_no' => 99999999]), 404, 'No purchase order with Ref 99999999');
    });

    $scenario('Conv 128/129 in the owner’s own words: a named term is asked for, the reason can be skipped, and "Approve" saves, with no model', function () use ($orders, $lines, $say) {
        [$po] = $orders();
        $ref = (int)$po['ref_no'];
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'hybrid']);
        Http::setTransport(function () { throw new RuntimeException('Naming a term, its value, a skip and an approval must not need a model'); });
        $term = new ReflectionMethod(PurchaseConversation::class, 'changeTerm');
        foreach (['எனக்கு குவாண்டிட்டி இல்லை. பேமெண்ட் டேர்ம்ஸ் மட்டும் மாத்தணும்.' => 'payment_terms', 'Payment terms.' => 'payment_terms', 'payment terms mattum maathanum' => 'payment_terms',
            'quantity illa, rate mattum' => 'rate', 'delivery date maathanum' => 'eta', 'குவாண்டிட்டி ரேட் கிடையாது. வெறும் பர்சேஸ் டேர்ம்ஸ்.' => null, 'Same price, same quantity.' => null,
            'purchase terms only' => null, 'rate and quantity maathanum' => null, 'Payment terms enna irukku?' => null] as $said => $want) {
            verify($term->invoke(null, $said) === $want, "\"$said\" named " . json_encode($term->invoke(null, $said)));
        }

        // By voice: the server decides every turn from the card on screen.
        [$s] = startAuditVoice();
        $cid = (int)$s['conversation_id'];
        $n = 0;
        $turn = function (string $text, ?array $card) use ($s, &$n): array {
            return LiveVoice::turn($s + ['turn_id' => 'own-words-' . ++$n, 'text' => $text, 'card_token' => $card['token'] ?? null, 'question_step' => $card['step_id'] ?? null]);
        };
        $start = LiveVoice::tool($s + ['id' => 'own-start', 'name' => 'draft_purchase_revision', 'args' => ['vendor' => 'Mac Impact'],
            'user_words' => 'Last-a Mac Impact-ku place panna purchase order-la payment terms mattum maathanum'])['card'];
        verify($start['title'] === 'Use this purchase order for the revision?', 'The order was not offered: ' . json_encode($start));
        $picked = $turn('Approve.', $start);
        $q = $picked['result']['card'] ?? [];
        verify($picked['decided'] === 'confirm' && ($q['field'] ?? null) === 'payment_terms' && str_contains($q['text'], 'Now: Credit, 60 days') && !in_array('Credit', $q['choices'], true)
            && $picked['result']['say'] === "Ref $ref-ku pudhu payment terms enna? Ippo Credit, 60 days.", 'The term named before picking the order was forgotten: ' . json_encode($picked, JSON_UNESCAPED_UNICODE));
        $reason = $turn('advance', $q);
        verify($reason['decided'] === 'answer' && $reason['reply']['card']['field'] === 'reason' && $reason['reply']['card']['skip'] === true
            && $reason['reply']['card']['choices'] !== [], 'The new value did not move on to an optional reason: ' . json_encode($reason));
        $review = $turn('Yes.', $reason['reply']['card']);
        $card = $review['reply']['card'] ?? [];
        verify($review['decided'] === 'answer' && ($card['title'] ?? null) === "Save change to Ref $ref?" && $lines($card)['Payment terms'] === 'Credit → Advance' && $lines($card)['Reason'] === 'Not given'
            && Purchase::get((int)$po['id'])['payment_terms'] === 'credit', 'Yes to the reason did not open the review, or saved it: ' . json_encode($review));
        $saved = $turn('Approve.', $card);
        verify($saved['decided'] === 'confirm' && $saved['result']['status'] === 'saved' && Purchase::get((int)$po['id'])['payment_terms'] === 'advance', '"Approve" did not save the review: ' . json_encode($saved));
        verify(DB::value('SELECT reason FROM po_revisions WHERE po_id = ? ORDER BY id DESC LIMIT 1', [$po['id']]) === null, 'A reason nobody gave was recorded');

        // By chat: the same words, the same cards.
        DB::update('purchase_orders', (int)$po['id'], ['payment_terms' => 'credit', 'credit_days' => 60]);
        $cid = newConv();
        Agent::runTool('draft_purchase_revision', ['ref_no' => $ref], $cid, 'agent', "Ref $ref");
        $card = fn(string $text) => Agent::message($cid, $text)['workflow_card'];
        $ask = $card('purchase terms only');
        verify($ask['field'] === 'change' && in_array('Payment terms', $ask['choices'], true), 'The terms were not offered: ' . json_encode($ask));
        verify($card('எனக்கு குவாண்டிட்டி இல்லை. பேமெண்ட் டேர்ம்ஸ் மட்டும் மாத்தணும்.')['field'] === 'payment_terms', 'The Tamil answer was not understood');
        verify($card('Rate mattum')['field'] === 'rate' && $card('Payment terms')['field'] === 'payment_terms', 'Naming another term did not move to it');
        verify($card('Payment terms: Advance')['field'] === 'reason' && $card('skip all optional')['title'] === "Save change to Ref $ref?", 'The reason could not be skipped');

        // A model that claims the save while the review is still open is corrected; a true answer is left alone.
        $say("Ref $ref-oda payment terms advance-a update panniyachu.");
        $lie = Agent::message($cid, 'Adhu ennaachu sollu');
        verify($lie['message']['content'] === Meta::line('not_saved_confirm') && Purchase::get((int)$po['id'])['payment_terms'] === 'credit',
            'A false "updated" reached the user: ' . json_encode($lie['message']['content']));
        $say("Ref $ref ippo credit 60 days-la irukku.");
        verify(Agent::message($cid, 'Ippo enna terms?')['message']['content'] === "Ref $ref ippo credit 60 days-la irukku.", 'A plain answer was replaced');
        Http::setTransport(null);
    });

    $scenario('Conv 129: while a question is on screen the voice asks it, whatever the Thinker claims', function () use ($orders, $say) {
        [$po] = $orders();
        $ref = (int)$po['ref_no'];
        AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'hybrid']);
        [$s] = startAuditVoice();
        $cid = (int)$s['conversation_id'];
        $ask = fn(string $id, string $request = 'Payment terms enna aachu?') => LiveVoice::tool($s + ['id' => $id, 'name' => 'ask_erp', 'args' => ['request' => $request], 'user_words' => $request]);
        $card = LiveVoice::tool($s + ['id' => 'guard-open', 'name' => 'draft_purchase_revision', 'args' => ['ref_no' => $ref], 'user_words' => "Ref $ref"])['card'];
        $question = Meta::spokenQuestion($card);
        verify($card['field'] === 'change' && $question === 'Indha Ref-la enna maathanum? Quantity, rate, payment terms, delivery, ETA, broker illa note-nu sollunga.', "Unexpected question: $question");
        foreach (["Ref $ref-oda payment terms-ah advance-a update panna card screen-la irukku, approve pannunga.", 'Payment terms updated.', 'Adhu maathitten.', 'Save pannitten.',
            'Please confirm the card.', 'அப்ரூவ் பண்ணுங்க.', 'மாத்திட்டேன்.'] as $i => $claim) {
            $say($claim);
            $reply = $ask("guard-$i");
            verify($reply['result']['say'] === $question && $reply['result']['status'] === 'question' && $reply['card']['field'] === 'change' && $reply['result']['record_saved'] === false
                && $reply['voice_confirmation'] === null, "\"$claim\" was spoken while a question was open: " . json_encode($reply['result'], JSON_UNESCAPED_UNICODE));
        }
        $say("Ref $ref ippo credit 60 days-la irukku.");
        verify($ask('guard-fact')['result']['say'] === "Ref $ref ippo credit 60 days-la irukku.", 'A plain answer was replaced by the question');

        // Another task's approval card wins over the question left open, and is the one to confirm.
        Http::setTransport(fn() => ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['functionCall' => ['name' => 'draft_erp_action',
            'args' => ['action' => 'record_purchase_adjustment', 'profit_credit_inr' => 5000]]]]]]], 'usageMetadata' => []]);
        $switch = $ask('guard-switch', 'Resale credit 5000 podu');
        verify($switch['result']['status'] === 'awaiting_confirmation' && $switch['card']['title'] === 'Approve this rate or resale credit?'
            && $switch['voice_confirmation'] === 'confirm purchase credit' && PurchaseConversation::currentCard($cid)['token'] === $switch['card']['token'],
            'Switching tasks left the old question on screen: ' . json_encode($switch));
        $say('Card screen-la irukku, approve pannunga.');
        verify($ask('guard-real')['result']['say'] === 'Card screen-la irukku, approve pannunga.', 'A true approval prompt was replaced');

        // The order picked by "Use this purchase order?" is asked about by name, in the Thinker path too.
        Http::setTransport(fn() => ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['functionCall' => ['name' => 'draft_purchase_revision',
            'args' => ['vendor' => 'Mac Impact', 'start_new' => 'yes']]]]]]], 'usageMetadata' => []]);
        [$s2] = startAuditVoice();
        $pick = LiveVoice::tool($s2 + ['id' => 'guard-pick', 'name' => 'ask_erp', 'args' => ['request' => 'Mac Impact order maathanum'], 'user_words' => 'Mac Impact order maathanum']);
        verify($pick['result']['status'] === 'awaiting_confirmation' && str_contains($pick['result']['say'], "Ref $ref, "), 'The Thinker path does not name the order: ' . json_encode($pick['result']));

        // Nothing on offer suggests the ERP cannot do this.
        $tools = array_column(Agent::tools(), 'description', 'name');
        verify(str_contains($tools['draft_purchase_revision'], 'payment terms (advance/against LR/CAD/credit)') && str_contains($tools[Meta::ACTION_TOOL], 'NEVER use for purchase order edits'),
            'The tools do not say that saved orders can be changed');
        foreach (['manual', 'auto'] as $mode) verify(strlen(Agent::liveInstruction($mode)) < 9000, 'The Live instruction is over 9,000 bytes');
        foreach (['tanglish' => 'Credit-ku cash cutting kidaiyaadhu', 'tamil' => 'கிரெடிட்டுக்கு கேஷ் கட்டிங் கிடையாது'] as $lang => $why) {
            AgentPreferences::save(['reply_language' => $lang, 'live_voice' => '', 'live_design' => 'hybrid']);
            [, $card] = Agent::runTool('draft_purchase_revision', ['ref_no' => $ref, 'cd_percent' => 2], newConv(), 'agent', '2% cash cutting');
            verify(str_starts_with(Meta::spokenQuestion($card), $why), "The $lang voice does not say why a term was refused: " . Meta::spokenQuestion($card));
        }
    });
} catch (Throwable $e) {
    $failures++;
    echo "FAIL audit setup: {$e->getMessage()}\n";
} finally {
    Http::setTransport(null);
    GeminiLive::setTransport(null);
    putenv($oldKey === false ? $envKey : "$envKey=$oldKey");
    if ($pdo->inTransaction()) $pdo->rollBack();
}
exit($failures ? 1 : 0);
