<?php
declare(strict_types=1);

// Audit Wave 1A regression suite covering C1-C3, H2-H4, H6-H7.
// Synthetic data only; everything rolls back.

require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Agent;
use App\Ai\AgentPreferences;
use App\Ai\LiveVoice;
use App\Ai\Meta;
use App\Ai\Providers\GeminiLive;
use App\Ai\Providers\Http;
use App\Ai\PurchaseConversation;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Router;
use App\Domain\Books;
use App\Domain\Ledgers;
use App\Domain\Purchase;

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
    DB::exec("UPDATE ai_routes SET model_ids = '{}' WHERE task IN ('voice_live', 'agent_chat')");
    DB::exec('UPDATE wallet SET balance_inr = 1000, reserved_inr = 0, low_alert_inr = 200, usd_to_inr = 100, margin_pct = 0 WHERE id = 1');

    $chatModelId = DB::insert('ai_models', [
        'provider_id' => $providerId,
        'model_id' => 'gemini-audit-chat',
        'label' => 'Audit chat model',
        'tools' => true,
        'context_tokens' => 1000000,
        'is_active' => true,
    ]);
    DB::exec('UPDATE ai_routes SET model_ids = ? WHERE task = ?', [DB::arr([(int)$chatModelId]), 'agent_chat']);

    $requests = [];
    $rejectListening = false;
    GeminiLive::setTransport(function (string $method, string $url, array $headers, ?array $payload) use (&$requests, $model, &$rejectListening): array {
        if ($rejectListening && isset($payload['bidiGenerateContentSetup']['realtimeInputConfig'])) {
            throw new HttpError('Google rejected manual VAD config.', 502);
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
