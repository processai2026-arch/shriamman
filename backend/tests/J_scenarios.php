<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Agent;
use App\Ai\Documents;
use App\Ai\LiveVoice;
use App\Ai\PurchaseAssistant;
use App\Ai\PurchaseConversation;
use App\Ai\Providers\GeminiLive;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Router;
use App\Domain\Books;

function verify(bool $condition, string $reason): void
{
    if (!$condition) throw new RuntimeException($reason);
}

function refused(callable $run, int $status, string $words): void
{
    try {
        $run();
    } catch (HttpError $e) {
        verify($e->status === $status && str_contains($e->getMessage(), $words), "Expected HTTP $status with '$words', got {$e->status}: {$e->getMessage()}");
        return;
    }
    throw new RuntimeException("Expected refusal with '$words'");
}

function sessionId(): string
{
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
}

function startVoice(array $input = []): array
{
    $id = sessionId();
    $response = LiveVoice::start(['session_id' => $id] + $input);
    return [['session_id' => $id, 'conversation_id' => $response['conversation_id']], $response];
}

function bookCounts(): array
{
    return DB::one('SELECT (SELECT count(*) FROM purchase_orders) AS deals, (SELECT count(*) FROM vouchers) AS vouchers,
        (SELECT count(*) FROM voucher_entries) AS entries, (SELECT count(*) FROM stock_moves) AS moves');
}

function syntheticLorry(): array
{
    $suffix = bin2hex(random_bytes(5));
    $party = Books::ledgerId("Invented Evidence Supplier $suffix", 'Sundry Creditors');
    $item = DB::insert('stock_items', ['name' => "Invented Evidence Urad $suffix", 'kind' => 'raw', 'commodity' => 'urad',
        'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
    $po = DB::insert('purchase_orders', ['party_ledger_id' => $party, 'item_id' => $item, 'qty_kg' => 1000, 'rate_per_kg' => 50, 'status' => 'open']);
    do { $plate = 'ZZ99EE' . random_int(1000, 9999); } while (DB::value('SELECT 1 FROM loads WHERE vehicle_no = ?', [$plate]));
    return [$po, $plate];
}

function syntheticPdf(array $session, string $contents): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'live-fixture-');
    file_put_contents($tmp, "%PDF-1.4\n% Synthetic fixture $contents\n%%EOF\n");
    try {
        return LiveVoice::uploadEvidence(['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'name' => '6000000000-invented@example.test.pdf'],
            $session + ['category' => 'store_only']);
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}

$failures = 0;
$scenario = function (string $name, callable $run) use (&$failures): void {
    DB::exec('SAVEPOINT voice_scenario');
    try {
        $run();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL $name: {$e->getMessage()}\n";
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT voice_scenario');
        DB::exec('RELEASE SAVEPOINT voice_scenario');
        Auth::actAs('owner');
    }
};

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
$envKey = 'J_VOICE_SCENARIO_API_KEY';
$oldKey = getenv($envKey);
try {
    $router = new Router();
    require __DIR__ . '/../src/routes.php';
    $key = 'invented-gemini-key-' . bin2hex(random_bytes(8));
    $model = 'invented-live-' . bin2hex(random_bytes(5));
    $token = 'auth_tokens/invented-one-use-token';
    $requests = [];
    putenv("$envKey=$key");
    DB::exec("UPDATE ai_providers SET is_active = false WHERE kind = 'gemini'");
    DB::insert('ai_providers', ['key' => 'j_voice_scenario', 'kind' => 'gemini', 'label' => 'Invented Gemini connection']);
    DB::exec("UPDATE ai_routes SET model_ids = '{}' WHERE task = 'voice_live'");
    DB::exec('UPDATE wallet SET balance_inr = 1000, reserved_inr = 0, low_alert_inr = 200, usd_to_inr = 100, margin_pct = 0 WHERE id = 1');
    $rejectDurable = false;
    $rejectListening = false;
    GeminiLive::setTransport(function (string $method, string $url, array $headers, ?array $payload) use (&$requests, $key, $model, $token, &$rejectDurable, &$rejectListening): array {
        verify(in_array('x-goog-api-key: ' . $key, $headers, true), 'Google request lacks the API key header');
        if ($rejectDurable && isset($payload['bidiGenerateContentSetup']['contextWindowCompression'])) {
            throw new HttpError('Google could not answer. Check the Gemini key and Live voice model in AI settings, then try again.', 502);
        }
        if ($rejectListening && isset($payload['bidiGenerateContentSetup']['realtimeInputConfig'])) {
            throw new HttpError('Google could not answer. Check the Gemini key and Live voice model in AI settings, then try again.', 502);
        }
        verify(!str_contains($url . json_encode($payload), $key), 'API key escaped the header');
        $requests[] = [$method, $url, $payload];
        if ($method === 'POST') {
            verify($url === 'https://generativelanguage.googleapis.com/v1alpha/auth_tokens', 'Wrong token endpoint');
            return ['name' => $token];
        }
        verify($method === 'GET' && str_starts_with($url, 'https://generativelanguage.googleapis.com/v1beta/models?'), 'Wrong list endpoint');
        if (str_contains($url, 'pageToken=invented-next-page')) return ['models' => [
            ['name' => 'models/invented-embedder', 'supportedGenerationMethods' => ['embedContent']],
            ['name' => "models/$model", 'displayName' => 'Invented Live model', 'inputTokenLimit' => 64000, 'supportedGenerationMethods' => ['bidiGenerateContent']],
        ]];
        return ['models' => [
            ['name' => 'models/invented-text-model', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/invented-unknown-methods'],
        ], 'nextPageToken' => 'invented-next-page'];
    });
    $selectModel = fn() => LiveVoice::saveSettings(['enabled' => true, 'model' => ['model_id' => $model, 'provider' => 'j_voice_scenario']]);

    $scenario('1. Live voice off, empty wallet, low wallet, missing model and missing key are refused', function () use ($selectModel, $envKey, $key, &$requests) {
        LiveVoice::saveSettings(['enabled' => false]);
        $before = count($requests);
        refused(fn() => startVoice(), 422, 'Live voice is off');
        LiveVoice::saveSettings(['enabled' => true]);
        DB::exec('UPDATE wallet SET balance_inr = 0 WHERE id = 1');
        refused(fn() => startVoice(), 402, 'wallet is empty');
        DB::exec('UPDATE wallet SET balance_inr = 199 WHERE id = 1');
        refused(fn() => startVoice(), 402, 'low balance limit');
        DB::exec('UPDATE wallet SET balance_inr = 200 WHERE id = 1');
        refused(fn() => startVoice(), 422, 'Choose a Gemini Live voice model');
        verify(count($requests) === $before, 'A refused session contacted Google');
        $selectModel();
        putenv($envKey);
        try { refused(fn() => startVoice(), 422, 'Connect the Gemini key'); }
        finally { putenv("$envKey=$key"); }
    });

    $scenario('2. Session locks Gemini audio, transcription, instruction and all tools without exposing the API key', function () use ($selectModel, $model, $key, $token, &$requests) {
        $selectModel();
        $cid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Invented voice check', 'approval_mode' => 'auto']);
        $start = time();
        [, $response] = startVoice(['conversation_id' => $cid]);
        [$method, , $body] = end($requests);
        verify($method === 'POST' && $body['uses'] === 1, 'Expected a single-use ephemeral token');
        verify(abs(strtotime($body['newSessionExpireTime']) - $start - 60) <= 2, 'New-session expiry is wrong');
        verify(abs(strtotime($body['expireTime']) - $start - 900) <= 2, 'Session expiry is wrong');
        $setup = $body['bidiGenerateContentSetup'];
        verify($setup['model'] === "models/$model" && $setup['generationConfig']['responseModalities'] === ['AUDIO'], 'Model or modality incorrect');
        verify(is_object($setup['inputAudioTranscription']) && is_object($setup['outputAudioTranscription']), 'Transcription not enabled');
        $instruction = $setup['systemInstruction']['parts'][0]['text'];
        foreach (['Kynetropo Agent', 'Tanglish', 'auto approval mode', 'card', 'numbers clearly'] as $words) verify(str_contains($instruction, $words), "Instruction missing '$words'");
        $tools = $setup['tools'][0]['functionDeclarations'];
        foreach (Agent::liveTools() as $i => $tool) {
            verify($tools[$i]['name'] === $tool['name'] && $tools[$i]['parameters'] === $tool['schema'], 'A tool declaration differs from Live Talk');
        }
        verify(count($tools) === count(Agent::liveTools()), 'Tool declarations were added or omitted');
        $mask = explode(',', $body['fieldMask']);
        verify($mask === ['model', 'generationConfig.responseModalities', 'inputAudioTranscription', 'outputAudioTranscription', 'systemInstruction', 'tools',
            'realtimeInputConfig', 'contextWindowCompression', 'sessionResumption'], 'Session constraints are not all locked');
        // The owner's listening profile (default: quiet office) decides when the user has finished; tools block the reply.
        $vad = $setup['realtimeInputConfig']['automaticActivityDetection'] ?? [];
        verify($vad === ['disabled' => false, 'startOfSpeechSensitivity' => 'START_SENSITIVITY_HIGH', 'endOfSpeechSensitivity' => 'END_SENSITIVITY_LOW',
            'prefixPaddingMs' => 200, 'silenceDurationMs' => 750], 'The listening profile was not sent');
        verify(array_unique(array_column($tools, 'behavior')) === ['BLOCKING'], 'Tools are not declared blocking');
        verify(($response['listening'] ?? null) === 'auto', 'The browser was not told how Google listens');
        verify(isset($setup['contextWindowCompression']['slidingWindow']) && is_object($setup['sessionResumption']), 'The session cannot outlast 15 minutes or resume');
        verify(is_string($response['expires_at'] ?? null) && strtotime($response['expires_at']) > time(), 'Live start omitted valid expires_at');
        verify(($response['briefing_card']['briefing'] ?? false) === true, 'Live start omitted pre-loaded briefing_card');
        verify($response === ['token' => $token, 'model' => "models/$model", 'conversation_id' => (int)$cid,
            'ws_url' => GeminiLive::WS_URL, 'workflow_card' => null, 'briefing_card' => $response['briefing_card'],
            'meta_version' => App\Ai\Meta::version(), 'listening' => 'auto', 'claim_words' => App\Ai\Meta::glossary()['claims'],
            'expires_at' => $response['expires_at'], 'design' => 'direct', 'non_blocking_tools' => false, 'durable' => true], 'Unexpected token response fields');
        verify(!str_contains(json_encode($response), $key), 'API key leaked to the browser');
        verify(DB::value('SELECT channel FROM ai_conversations WHERE id = ?', [$cid]) === 'voice', 'Existing chat was not marked as voice');
        verify((bool)DB::value("SELECT 1 FROM audit_log WHERE action = 'live_start' AND entity = 'ai_conversation' AND entity_id = ?", [$cid]), 'Session start was not audited');
    });

    $scenario('3. Lorry lookup masks identifiers, a deal requires confirmation, and tools enforce roles', function () use ($selectModel, $router) {
        $selectModel();
        $suffix = bin2hex(random_bytes(6));
        $party = "Invented Voice Supplier $suffix";
        $ledger = Books::ledgerId($party, 'Sundry Creditors');
        $item = DB::insert('stock_items', ['name' => "Invented Urad $suffix", 'kind' => 'raw', 'commodity' => 'urad',
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
        $po = DB::insert('purchase_orders', ['party_ledger_id' => $ledger, 'item_id' => $item, 'qty_kg' => 1000, 'rate_per_kg' => 50, 'status' => 'open']);
        do { $plate = 'ZZ99QJ' . random_int(1000, 9999); } while (DB::value('SELECT 1 FROM loads WHERE vehicle_no = ?', [$plate]));
        $load = DB::insert('loads', ['po_id' => $po, 'load_no' => 1, 'vehicle_no' => $plate]);
        $ids = ['gstin' => '99ZZZZZ9999Z9Z9', 'phone' => '6000000000', 'account_no' => 12345000001, 'aadhaar' => '0000-0000-1111'];
        DB::insert('exceptions', ['load_id' => $load, 'kind' => 'other', 'detail' => $ids]);
        $books = bookCounts();
        [$owner] = startVoice(['approval_mode' => 'auto']);
        $find = LiveVoice::tool(['conversation_id' => $owner['conversation_id'], 'id' => 'find-1', 'name' => 'find_lorry', 'args' => ['vehicle_no' => $plate]]);
        verify((int)$find['result']['load_id'] === $load && $find['card']['type'] === 'lorry', 'Lorry lookup failed');
        verify($find['result']['party'] === $party, 'Party name was hidden from the voice model');
        foreach ($ids as $secret) verify(!str_contains(json_encode($find['result']), (string)$secret), 'An identifier escaped masking');

        $itemName = DB::value('SELECT name FROM stock_items WHERE id = ?', [$item]);
        $args = ['party' => $party, 'commodity' => $itemName, 'qty_kg' => 1000, 'rate_input' => 50, 'rate_unit' => 'kg',
            'payment_terms' => 'credit', 'credit_days' => 15, 'delivery_place' => 'theni', 'eta' => 'unknown',
            'cd_percent' => 0, 'skip' => 'advance_terms,broker,note'];
        $draft = ['id' => 'draft-1', 'name' => 'draft_purchase_order', 'args' => $args,
            'user_words' => '50 per kg, Theni delivery, 15 days credit, ETA unknown. Skip all optional fields.'];
        $proposal = LiveVoice::tool($owner + $draft);
        verify($proposal['card']['type'] === 'confirm' && $proposal['result']['confirmation_required'] === true, 'Draft did not require confirmation');
        $token = $proposal['card']['token'];
        verify(!str_contains(json_encode($proposal['result']), $token), 'Confirmation token was exposed to the voice model');
        verify($token === LiveVoice::tool($owner + $draft)['card']['token'], 'A repeated tool call minted a second confirmation token');
        verify((bool)DB::value('SELECT 1 FROM ai_confirm_tokens WHERE token = ? AND used_at IS NULL', [$token]), 'Token was missing or used');
        verify(bookCounts() === $books, 'Voice tool changed deals, vouchers or stock');

        Auth::actAs('mill');
        refused(fn() => LiveVoice::tool($owner + $draft), 404, 'session is unavailable');
        [$mill] = startVoice();
        refused(fn() => LiveVoice::tool($mill + $draft), 403, 'Your role cannot do this');
        refused(fn() => $router->dispatch('GET', '/ai/live-voice/models'), 403, 'do not have access');
    });

    $scenario('Vendor and purchase drafts accept Yes or the displayed spoken phrase on the latest card', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        $party = 'Invented Talk Vendor ' . bin2hex(random_bytes(5));
        $ledgerName = "Fixture Town - $party";
        $vendor = ['id' => 'vendor-01', 'name' => 'draft_vendor',
            'user_words' => 'PAN ZZZZZ9000Z, email supplier@example.test, phone 6000000000, skip address, state and opening balance.', 'args' => [
            'name' => $party, 'place' => 'Fixture Town', 'gst_status' => 'unregistered',
            'pan' => 'ZZZZZ9000Z', 'email' => 'supplier@example.test', 'phone' => '6000000000', 'skip' => 'address,state_name,opening_balance',
        ]];
        $registered = $vendor;
        $registered['id'] = 'vendor-registered';
        $registered['args']['gst_status'] = 'registered';
        $gstQuestion = LiveVoice::tool($session + $registered);
        verify(($gstQuestion['card']['field'] ?? null) === 'gstin' && $gstQuestion['voice_confirmation'] === null, 'Missing GSTIN should be a question.');
        $draft = LiveVoice::tool($session + $vendor);
        verify($draft['voice_confirmation'] === 'confirm vendor', 'Vendor has no spoken approval');
        verify(!str_contains(json_encode($draft['result']), $draft['card']['token']), 'Token reached Gemini');
        verify(!DB::value('SELECT id FROM ledgers WHERE name = ?', [$ledgerName]), 'Draft saved a ledger');
        $confirm = fn(string $id, string $words) => LiveVoice::confirm($session + ['id' => $id, 'spoken' => $words]);
        refused(fn() => $confirm('vendor-01', 'do not confirm vendor'), 422, 'confirmation phrase');
        $newer = LiveVoice::tool($session + ['id' => 'v2'] + $vendor);
        verify($newer['voice_confirmation'] === 'confirm vendor', 'Replacement draft has no approval');
        refused(fn() => $confirm('vendor-01', 'confirm vendor'), 409, 'latest draft');
        refused(fn() => $confirm('vendor-01', 'ஆம்'), 409, 'latest draft');
        // A reply made only of approval words is an approval ("yes please", "sari", "seri correct"); a mixed or longer one is not.
        foreach (['yes please', 'sari', 'seri correct', 'ok seri', 'aama'] as $yes) verify(Agent::approvalWords($yes) === 'yes', "'$yes' is not an approval");
        foreach (['thappu', 'no no', 'venda'] as $no) verify(Agent::approvalWords($no) === 'no', "'$no' is not a refusal");
        foreach (['ஆமாம் வேண்டாம்', 'aama illa', 'vendam, confirm vendor', 'இல்லை ஆனால் ஆமாம்', 'yes but change the rate'] as $unsafe) {
            refused(fn() => $confirm('v2', $unsafe), 422, 'confirmation phrase');
        }
        verify(!DB::value('SELECT used_at FROM ai_confirm_tokens WHERE token = ?', [$newer['card']['token']]), 'An invalid reply consumed the latest card');
        $saved = $confirm('v2', 'ஆமாம்.');
        verify($saved === $confirm('v2', 'confirm vendor'), 'Repeated confirmation returned a different result');
        $ledger = DB::one('SELECT id, pan, email, phone FROM ledgers WHERE name = ?', [$ledgerName]);
        verify($ledger && $ledger['pan'] === 'ZZZZZ9000Z' && $ledger['phone'] === '6000000000'
            && $ledger['email'] === 'supplier@example.test', 'Vendor details did not persist');
        verify($saved['destination'] === '/purchase/suppliers/' . $ledger['id'], 'Talk did not return the saved supplier page');
        $duplicate = LiveVoice::tool($session + ['id' => 'v3'] + $vendor);
        verify($duplicate['voice_confirmation'] === null && str_contains($duplicate['card']['text'], 'existing supplier ledger'), 'Duplicate supplier could be approved.');
        $itemName = "Invented Talk Urad $party";
        DB::insert('stock_items', ['name' => $itemName, 'kind' => 'raw', 'commodity' => 'urad',
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
        $order = ['name' => 'draft_purchase_order', 'user_words' => 'Theni delivery, 10 days credit, ETA unknown. Skip all optional fields.',
            'args' => ['party' => $ledgerName, 'commodity' => $itemName,
            'qty_kg' => 1000, 'rate_input' => 1500, 'payment_terms' => 'credit', 'delivery_place' => 'theni',
            'credit_days' => 10, 'eta' => 'unknown', 'cd_percent' => 0, 'skip' => 'advance_terms,broker,note']];
        $incomplete = LiveVoice::tool($session + ['id' => 'incomplete'] + $order);
        verify($incomplete['voice_confirmation'] === null, 'Draft could be approved without an explicit rate unit');
        refused(fn() => $confirm('incomplete', 'confirm purchase order'), 422, 'confirmation phrase');
        $order['args']['rate_unit'] = 'kg';
        $order['user_words'] = '1500 per kg, Theni delivery, 10 days credit, ETA unknown. Skip all optional fields.';
        $complete = LiveVoice::tool($session + ['id' => 'complete'] + $order);
        verify($complete['voice_confirmation'] === 'confirm purchase order', 'Complete order has no spoken approval');
        $declined = $confirm('complete', 'Illai.');
        verify($declined['declined'] && $declined === $confirm('complete', 'வேண்டாம்'), 'Exact decline was not idempotent on the same card');
        verify(!DB::value('SELECT id FROM purchase_orders WHERE party_ledger_id = ?', [$ledger['id']]), 'Decline saved a purchase');
        LiveVoice::tool($session + ['id' => 'complete-again'] + $order);
        $approved = $confirm('complete-again', 'Aama!');
        verify($approved['card']['type'] === 'checklist' && $approved == $confirm('complete-again', 'confirm purchase order'), 'Order approval did not return its checklist');
        $rows = DB::all('SELECT rate_unit, rate_per_kg FROM purchase_orders WHERE party_ledger_id = ?', [$ledger['id']]);
        verify(count($rows) === 1 && $rows[0]['rate_unit'] === 'kg' && (float)$rows[0]['rate_per_kg'] === 1500.0, 'Purchase was duplicated or the agreed rate unit changed');
    });

    $scenario('Live purchase asks for unspoken terms and saves the completed order once', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        [$fixture] = syntheticLorry();
        $terms = DB::one('SELECT i.name AS item, l.name AS supplier FROM purchase_orders p
            JOIN stock_items i ON i.id = p.item_id JOIN ledgers l ON l.id = p.party_ledger_id WHERE p.id = ?', [$fixture]);
        $draft = fn($id, $args, $words) => LiveVoice::tool($session + [
            'id' => $id, 'name' => 'draft_purchase_order', 'args' => $args, 'user_words' => $words,
        ]);
        $first = $draft('partial', ['party' => $terms['supplier'], 'commodity' => $terms['item'], 'qty_kg' => 500,
            'rate_input' => 50, 'rate_unit' => 'kg', 'delivery_place' => 'spot', 'payment_terms' => 'advance',
            'eta' => 'unknown', 'advance_terms' => 'None', 'note' => 'None', 'cd_percent' => 0],
            'I am buying 500 kg from the supplier at 50.');
        verify($first['card']['field'] === 'rate_unit' && !$first['voice_confirmation'], 'The model filled in an unspoken rate unit.');
        $first = $draft('rate-unit', ['rate_unit' => 'kg'], 'Per kg.');
        verify($first['card']['field'] === 'delivery_place', 'The model filled in unspoken freight terms.');
        $next = $draft('delivery', ['delivery_place' => 'theni', 'payment_terms' => 'cad'], 'Theni delivery.');
        verify($next['card']['field'] === 'eta', 'The order skipped the delivery timing.');
        $next = $draft('timing', ['eta' => 'unknown'], 'The date is unknown.');
        verify($next['card']['field'] === 'payment_terms', 'The order accepted unspoken payment terms.');
        $next = $draft('credit', ['payment_terms' => 'credit', 'credit_days' => 30], 'Credit.');
        verify($next['card']['field'] === 'credit_days', 'The model supplied credit days that were not spoken.');
        $next = $draft('days', ['credit_days' => 15], '15 days.');
        verify($next['card']['field'] === 'advance_terms', 'The order skipped the advance question.');
        $ready = $draft('ready', [], 'Skip all optional fields.');
        verify($ready['voice_confirmation'] === 'confirm purchase order'
            && array_column($ready['card']['lines'], 1, 0)['Lorry freight'] === 'Supplier pays', 'The review did not show freight and approval.');
        $approve = fn() => LiveVoice::confirm($session + ['id' => 'ready', 'spoken' => 'Yes']);
        $saved = $approve();
        verify($saved['card']['type'] === 'checklist' && $saved == $approve(), 'Spoken approval did not save once and return the checklist.');
    });

    $scenario('A spoken PAN skip updates the ERP draft and survives reopening the conversation', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        $initial = LiveVoice::tool($session + ['id' => 'supplier', 'name' => 'draft_vendor',
            'args' => ['name' => 'Visible Test Supplier', 'place' => 'Fixture Town', 'gst_status' => 'unregistered']]);
        $question = $initial['card'];
        verify($question['field'] === 'pan' && $question['workflow'] === 'Supplier draft', 'Expected the supplier PAN question.');
        $count = (int)DB::value('SELECT count(*) FROM ledgers');
        // The model hears "skip the PAN" and sends the skip; the ERP checks the user said it.
        $input = $session + ['id' => 'spoken-skip', 'name' => 'draft_vendor', 'args' => ['skip' => ['pan']], 'user_words' => 'Please skip the PAN.'];
        $next = LiveVoice::tool($input);
        verify($next['card']['field'] === 'phone' && $next['card']['skipped'] === ['PAN'] && $next['result']['record_saved'] === false
            && $next['result']['erp_state']['question']['field'] === 'phone' && $next['result']['erp_state']['skipped'] === ['PAN'],
            'The spoken skip did not update the current ERP draft and its state.');
        verify($next == LiveVoice::tool($input), 'Retrying the same spoken answer changed the draft.');
        $unsaid = LiveVoice::tool($session + ['id' => 'unsaid-skip', 'name' => 'draft_vendor', 'args' => ['skip' => ['phone']], 'user_words' => 'Let me check the number.']);
        verify($unsaid['card']['field'] === 'phone', 'A skip the user never said was applied.');
        refused(fn() => LiveVoice::tool($session + ['id' => 'stale-skip', 'name' => 'purchase_answer', 'user_words' => 'PAN: skip',
            'question_step' => $question['step_id']]), 409, 'current question');
        [, $opened] = startVoice(['conversation_id' => $session['conversation_id']]);
        verify($opened['workflow_card']['step_id'] === $next['card']['step_id']
            && (int)DB::value('SELECT count(*) FROM ledgers') === $count, 'The next question was lost or the supplier was saved early.');
    });

    $scenario('A dictated supplier phone is shown, verified and committed only to its current draft', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        $cid = $session['conversation_id'];
        $name = 'Phone review fixture ' . bin2hex(random_bytes(4));
        $start = LiveVoice::tool($session + ['id' => 'vendor-phone-start', 'name' => 'draft_vendor',
            'args' => ['name' => $name, 'place' => 'Fixture Town', 'gst_status' => 'unregistered', 'skip' => 'pan'],
            'user_words' => 'Skip PAN.']);
        $ask = $start['card'];
        verify($ask['field'] === 'phone' && !isset($ask['phone_review']), 'Expected an empty phone question.');
        // The model sends the dictated number; the card's answers and the user's yes or no come back as purchase_answer.
        $model = fn($id, $args, $words) => LiveVoice::tool($session + ['id' => $id, 'name' => 'draft_vendor', 'args' => $args, 'user_words' => $words]);
        $answer = fn($id, $words, $step) => LiveVoice::tool($session + ['id' => $id, 'name' => 'purchase_answer',
            'user_words' => $words, 'question_step' => $step]);
        $invented = $model('phone-not-said', ['phone' => '6000000009'], 'Yes');
        verify($invented['card']['field'] === 'phone' && !isset($invented['card']['phone_review']) && $invented['result']['not_heard'] === ['Phone'],
            'A phone number the user never said was staged.');
        $number = 'The supplier phone number is +91 (60000) 00001.';
        $staged = $model('phone-dictated', ['phone' => '+916000000001'], $number);
        $first = $staged['card'];
        verify($first['phone_review'] === '+916000000001' && $staged['result']['phone_confirmation_pending']
            && !str_contains(json_encode($staged['result']), '+916000000001')
            && !isset(App\Ai\PurchaseConversation::state($cid)['draft_vendor']['fields']['phone']),
            'The ERP did not stage a private phone candidate on the review card.');
        refused(fn() => $answer('phone-stale-yes', 'Phone: Use this number', $ask['step_id']), 409, 'current question');
        $retry = $answer('phone-declined', 'Phone: Enter a different number', $first['step_id'])['card'];
        verify($retry['field'] === 'phone' && !isset($retry['phone_review']) && !in_array('Phone', $retry['skipped'], true),
            'Rejecting the candidate skipped the next phone question.');
        $spoken = 'six zero zero zero zero zero zero zero zero two';
        $corrected = $model('phone-replacement', ['phone' => '6000000002'], $spoken)['card'];
        verify($corrected['phone_review'] === '6000000002', 'The corrected spoken digits were not shown.');
        $accepted = $model('phone-confirmed', ['phone' => '6111111111'], "$spoken\nYes, correct.");
        verify($accepted['result']['draft_field_confirmed'] === 'Phone' && $accepted['card']['field'] === 'email'
            && App\Ai\PurchaseConversation::state($cid)['draft_vendor']['fields']['phone'] === '6000000002',
            'Yes did not use the number actually shown or advance to Email.');
        verify($accepted == $model('phone-confirmed', ['phone' => '6111111111'], "$spoken\nYes, correct.")
            && !DB::value('SELECT id FROM ledgers WHERE party_name = ?', [$name]), 'Retrying phone confirmation created a supplier.');
        LiveVoice::end($session + ['transcript' => [
            ['role' => 'user', 'text' => $number], ['role' => 'tool', 'id' => 'phone-dictated'],
            ['role' => 'user', 'text' => $spoken], ['role' => 'tool', 'id' => 'phone-replacement'],
        ]]);
        $masked = DB::all("SELECT masked_content FROM ai_messages WHERE conversation_id = ? AND role = 'user' ORDER BY id", [$cid]);
        verify(array_column($masked, 'masked_content') === array_fill(0, 2, App\Ai\PurchaseConversation::VENDOR_PHONE_REPLY_MASK),
            'Dictated phone digits were sent back to the model in chat history.');
    });

    $scenario('Live evidence stays in its own conversation, omits private text, and links only after review', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice(['approval_mode' => 'auto']);
        [$other] = startVoice();
        $cid = $session['conversation_id'];
        $suffix = bin2hex(random_bytes(8));
        $paths = [];
        try {
            $doc = syntheticPdf($session, $suffix . '-bundle');
            [$paths[]] = Documents::path($doc['id']);
            $unreadable = syntheticPdf($session, $suffix . '-unreadable');
            [$paths[]] = Documents::path($unreadable['id']);
            verify($doc['status'] === 'queued' && $doc === syntheticPdf($session, $suffix . '-bundle'), 'Retry did not reuse its stored upload');
            refused(fn() => syntheticPdf($other, $suffix . '-bundle'), 409, 'another conversation');
            refused(fn() => LiveVoice::registerEvidence($other + ['document_ids' => [$doc['id']]]), 404, 'from this Live Talk');
            refused(fn() => LiveVoice::registerEvidence(['session_id' => $other['session_id'], 'conversation_id' => $cid, 'document_ids' => [$doc['id']]]), 404, 'session is unavailable');
            Auth::actAs('mill');
            [$mill] = startVoice();
            refused(fn() => syntheticPdf($mill, $suffix . '-bundle'), 404, 'unavailable');
            refused(fn() => LiveVoice::registerEvidence($session + ['document_ids' => [$doc['id']]]), 404, 'session is unavailable');
            Auth::actAs('owner');

            [$po, $plate] = syntheticLorry();
            $load = DB::insert('loads', ['po_id' => $po, 'load_no' => 1, 'vehicle_no' => $plate]);
            $root = DB::one('SELECT file_path, sha256 FROM documents WHERE id = ?', [$doc['id']]);
            DB::update('documents', $doc['id'], ['doc_type' => 'other', 'status' => 'read']);
            $page = DB::insert('documents', $root + ['parent_id' => $doc['id'], 'page_no' => 1, 'uploaded_by' => Auth::id(), 'mime' => 'application/pdf',
                'doc_type' => 'lorry_receipt', 'status' => 'read', 'fields' => ['vehicle_no' => $plate, 'note' => 'Private fixture note']]);
            Documents::matchRead($page, false);
            DB::update('documents', $unreadable['id'], ['status' => 'failed', 'error' => 'Private fixture error']);
            refused(fn() => LiveVoice::registerEvidence($session + ['document_ids' => [$doc['id'], $page]]), 404, 'available uploads');
            verify(!PurchaseAssistant::attachments($cid), 'An invalid batch partially registered evidence');
            $batch = $session + ['document_ids' => [$doc['id'], $unreadable['id']]];
            $evidence = LiveVoice::registerEvidence($batch);
            verify($evidence === LiveVoice::registerEvidence($batch), 'Evidence retry changed the response');
            verify((int)DB::value("SELECT count(*) FROM ai_messages WHERE conversation_id = ? AND cardinality(attachments) > 0", [$cid]) === 1, 'Evidence retry duplicated the message');
            $byId = array_column($evidence['documents'], null, 'id');
            verify($byId[$page]['match_status'] === 'unmatched' && $byId[$unreadable['id']]['status'] === 'failed', 'Usefulness of document evidence was lost');
            foreach ([$plate, 'Private fixture', '6000000000', 'example.test'] as $private) {
                verify(!str_contains(json_encode($evidence), $private), 'Private document text reached the Live provider payload');
            }
            DB::insert('ai_messages', ['conversation_id' => $other['conversation_id'], 'role' => 'user', 'attachments' => DB::arr([$doc['id'], $page])]);
            verify(!PurchaseAssistant::attachments($other['conversation_id']), 'Chat could reuse evidence reserved for Live Talk');
            $books = bookCounts();
            $link = LiveVoice::tool($session + ['id' => 'link', 'name' => 'draft_attach_lorry_documents', 'args' => ['load_id' => $load, 'document_ids' => [$page]]]);
            verify($link['voice_confirmation'] === 'confirm lorry documents' && !DB::value('SELECT load_id FROM documents WHERE id = ?', [$page]), 'Link bypassed approval');
            $saved = LiveVoice::confirm($session + ['id' => 'link', 'spoken' => 'ஆம்']);
            verify((int)$saved['card']['load']['id'] === $load && (int)DB::value('SELECT load_id FROM documents WHERE id = ?', [$page]) === $load, 'Approval did not attach the page');
            verify(bookCounts() === $books, 'Attaching evidence posted into the books');
            LiveVoice::end($session + ['transcript' => []]);
            refused(fn() => LiveVoice::registerEvidence($batch), 410, 'has ended');
            verify(count(PurchaseAssistant::attachments($cid)) === 3, 'Evidence disappeared when Talk ended');
        } finally {
            foreach ($paths as $path) if (is_file($path)) unlink($path);
        }
    });

    $scenario('Live arrival asks for quality, disposition and date on the actual load', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        [$po, $plate] = syntheticLorry();
        $books = bookCounts();
        $call = fn(string $id, string $name, array $args = [], string $words = '') => LiveVoice::tool($session + ['id' => $id, 'name' => $name, 'args' => $args, 'user_words' => $words]);
        $confirm = fn(string $id, string $words = 'Yes') => LiveVoice::confirm($session + ['id' => $id, 'spoken' => $words]);
        $draft = $call('arrival', 'draft_lorry_arrival', ['ref_no' => (int)DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$po]),
            'vehicle_no' => $plate, 'theni_net_kg' => 350, 'proforma_no' => 'INVENTED-LIVE-ARRIVAL', 'delivery_place' => 'theni'],
            'Theni delivery, proforma INVENTED-LIVE-ARRIVAL');
        verify($draft['voice_confirmation'] === 'confirm arrival', 'No arrival approval');
        $saved = $confirm('arrival');
        $load = (int)$saved['card']['load']['id'];
        verify($saved['follow_up']['load_id'] === $load && $saved['follow_up']['card']['field'] === 'Quality', 'Quality question was not tied to the saved arrival');
        $early = $call('too-early', 'draft_purchase_plan', ['load_id' => $load, 'disposition' => 'storage']);
        verify($early['card']['field'] === 'Quality' && str_contains($early['card']['text'], 'quality first') && $early['voice_confirmation'] === null
            && $early['card']['step_id'] === $saved['follow_up']['card']['step_id'], 'Planning before the quality review did not ask for the review first');
        $quality = $call('quality', 'purchase_answer', [], 'Quality: No dispute');
        verify($quality['voice_confirmation'] === 'confirm quality review', 'No quality approval');
        verify(!DB::value('SELECT quality_checked_at FROM loads WHERE id = ?', [$load]), 'Quality was recorded before confirmation');
        $planned = $confirm('quality', 'Aamaa');
        verify($planned['follow_up']['card']['choices'] === ['Production', 'Storage'], 'The material plan question was omitted');
        $question = $call('storage', 'purchase_answer', [], 'Material plan: Storage');
        verify($question['voice_confirmation'] === null && $question['card']['field'] === 'Plan date', 'A plan could be confirmed without asking for its date');
        $plan = $call('date', 'purchase_answer', [], 'Plan date: 2030-01-15');
        verify($plan['voice_confirmation'] === 'confirm material plan' && !DB::value('SELECT 1 FROM purchase_load_plans WHERE load_id = ?', [$load]), 'The plan bypassed confirmation');
        $done = $confirm('date');
        verify(!isset($done['follow_up']) && DB::one('SELECT disposition, planned_on FROM purchase_load_plans WHERE load_id = ?', [$load])
            === ['disposition' => 'storage', 'planned_on' => '2030-01-15'], 'The plan did not save the selected date and disposition');
        verify(bookCounts() === $books, 'Arrival follow-up posted into the books');
    });

    $scenario('Documents uploaded before the arrival get one attach card after it is saved, confirmed by voice, never replaying the arrival', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        [$po, $plate] = syntheticLorry();
        $suffix = bin2hex(random_bytes(8));
        $paths = [];
        try {
            // A multi-page PDF (its root is stored as "other") and a single lorry receipt, both read before the lorry exists.
            $bundle = syntheticPdf($session, $suffix . '-bundle');
            $single = syntheticPdf($session, $suffix . '-single');
            foreach ([$bundle, $single] as $d) [$paths[]] = Documents::path($d['id']);
            $root = DB::one('SELECT file_path, sha256 FROM documents WHERE id = ?', [$bundle['id']]);
            DB::update('documents', $bundle['id'], ['doc_type' => 'other', 'status' => 'read']);
            $page = DB::insert('documents', $root + ['parent_id' => $bundle['id'], 'page_no' => 1, 'uploaded_by' => Auth::id(), 'mime' => 'application/pdf',
                'doc_type' => 'origin_weighbridge', 'status' => 'read', 'match_status' => 'unmatched']);
            DB::update('documents', $single['id'], ['doc_type' => 'lorry_receipt', 'status' => 'read', 'match_status' => 'unmatched']);
            $before = LiveVoice::registerEvidence($session + ['document_ids' => [$bundle['id'], $single['id']]]);
            verify(!isset($before['attach']), 'An attach card was offered before any lorry existed');

            $call = fn(string $id, string $name, array $args = [], string $words = '') => LiveVoice::tool($session + ['id' => $id, 'name' => $name, 'args' => $args, 'user_words' => $words]);
            $draft = $call('arrival', 'draft_lorry_arrival', ['ref_no' => (int)DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$po]),
                'vehicle_no' => $plate, 'theni_net_kg' => 350, 'proforma_no' => "INVENTED-ATTACH-$suffix", 'delivery_place' => 'theni'], "Theni delivery, 350 kg, proforma INVENTED-ATTACH-$suffix");
            verify($draft['voice_confirmation'] === 'confirm arrival', 'No arrival approval');
            $saved = LiveVoice::confirm($session + ['id' => 'arrival', 'spoken' => 'seri', 'token' => $draft['card']['token']]);
            $load = (int)DB::value('SELECT id FROM loads WHERE vehicle_no = ?', [$plate]);
            verify($load > 0 && (int)($saved['card']['load']['id'] ?? 0) === $load, 'The arrival was not saved, or was undone by the multi-page PDF');
            $attach = $saved['attach_call'] ?? null;
            verify($attach && $attach['voice_confirmation'] === 'confirm lorry documents' && $attach['workflow'] === true && !isset($saved['follow_up']),
                'The attach card is not the next card to answer');
            $lines = array_column($attach['card']['lines'], 1);
            verify(in_array("Origin weighbridge #$page", $lines, true) && in_array("Lorry receipt #{$single['id']}", $lines, true)
                && !in_array("Other #{$bundle['id']}", $lines, true), 'The attach card offered the wrong documents');
            verify(str_contains($attach['result']['erp_state']['last_saved']['note'] ?? '', 'not saved yet'), 'The arrival receipt could be read as the attach card being saved');
            $retry = LiveVoice::confirm($session + ['id' => 'arrival', 'spoken' => 'yes']);
            verify(($retry['attach_call']['id'] ?? null) === $attach['id'], 'A retried arrival confirmation made a second attach card');
            refused(fn() => LiveVoice::confirm($session + ['id' => $attach['id'], 'spoken' => 'yes', 'token' => 'invented-other-card']), 409, 'latest draft');
            verify(!DB::value('SELECT load_id FROM documents WHERE id = ?', [$page]), 'Documents were attached before the attach card was confirmed');
            $linked = LiveVoice::confirm($session + ['id' => $attach['id'], 'spoken' => 'yes', 'token' => $attach['card']['token']]);
            verify(str_contains($linked['text'], 'Documents attached') && (int)DB::value('SELECT load_id FROM documents WHERE id = ?', [$page]) === $load
                && (int)DB::value('SELECT load_id FROM documents WHERE id = ?', [$single['id']]) === $load, 'Confirming the attach card did not attach the documents');
            verify(($linked['follow_up']['card']['field'] ?? null) === 'Quality', 'The quality question did not follow the attach card');
            verify((int)DB::value('SELECT count(*) FROM loads WHERE vehicle_no = ?', [$plate]) === 1, 'The arrival was recorded twice');
        } finally {
            foreach ($paths as $path) if (is_file($path)) unlink($path);
        }
    });

    $scenario('In chat, an arrival with a waiting multi-page PDF or matched document is saved and offers only attachable documents', function () {
        [$po, $plate] = syntheticLorry();
        $cid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Invented chat arrival']);
        $doc = fn(array $row) => DB::insert('documents', $row + ['file_path' => 'invented/' . bin2hex(random_bytes(6)) . '.pdf', 'mime' => 'application/pdf',
            'sha256' => bin2hex(random_bytes(32)), 'uploaded_by' => Auth::id(), 'status' => 'read']);
        $bundle = $doc(['doc_type' => 'other']);
        $page = $doc(['doc_type' => 'theni_weighbridge', 'parent_id' => $bundle, 'page_no' => 2, 'match_status' => 'unmatched']);
        $matched = $doc(['doc_type' => 'lorry_receipt', 'match_status' => 'matched', 'po_id' => $po]);
        $other = $doc(['doc_type' => 'other', 'match_status' => 'unmatched']);
        DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'user', 'content' => 'Read these', 'attachments' => DB::arr([$bundle, $matched, $other])]);
        verify(PurchaseConversation::waitingDocuments($cid, 1)['document_ids'] === [$page], 'Waiting documents include ones the attach card refuses');
        [, $card] = Agent::runTool('draft_lorry_arrival', ['ref_no' => (int)DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$po]),
            'vehicle_no' => $plate, 'theni_net_kg' => 350, 'proforma_no' => 'INVENTED-CHAT-ARRIVAL', 'delivery_place' => 'theni'], $cid, 'agent', 'Theni delivery, proforma INVENTED-CHAT-ARRIVAL');
        $saved = Agent::execute($card['token'], []);
        $load = (int)DB::value('SELECT id FROM loads WHERE vehicle_no = ?', [$plate]);
        verify($load > 0 && ($saved['card']['type'] ?? null) === 'confirm' && $saved['attach']['document_ids'] === [$page]
            && ($saved['workflow_card']['token'] ?? null) === $saved['card']['token'], 'Chat did not save the arrival and offer the attach card');
        Agent::execute($saved['card']['token'], []);
        verify((int)DB::value('SELECT load_id FROM documents WHERE id = ?', [$page]) === $load && !DB::value('SELECT load_id FROM documents WHERE id = ?', [$other]),
            'Chat attach linked the wrong documents');
        // A document the attach card would refuse never undoes the arrival: the card is simply not offered.
        [$po2, $plate2] = syntheticLorry();
        $cid2 = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Invented chat arrival 2']);
        $late = $doc(['doc_type' => 'rc', 'match_status' => 'unmatched']);
        DB::insert('ai_messages', ['conversation_id' => $cid2, 'role' => 'user', 'content' => 'RC', 'attachments' => DB::arr([$late])]);
        [, $card2] = Agent::runTool('draft_lorry_arrival', ['ref_no' => (int)DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$po2]),
            'vehicle_no' => $plate2, 'theni_net_kg' => 300, 'proforma_no' => 'INVENTED-CHAT-ARRIVAL-2', 'delivery_place' => 'theni'], $cid2, 'agent', 'Theni delivery, proforma INVENTED-CHAT-ARRIVAL-2');
        DB::update('documents', $late, ['status' => 'failed']); // unreadable by the time the arrival is confirmed
        $saved2 = Agent::execute($card2['token'], []);
        verify((bool)DB::value('SELECT 1 FROM loads WHERE vehicle_no = ?', [$plate2]) && !isset($saved2['attach']), 'An unreadable upload undid or changed the arrival');
    });

    $scenario('A quality dispute can be raised later, after the lorry is posted', function () {
        $agent = json_decode(file_get_contents(__DIR__ . '/../src/Ai/Metadata/workflows.json'), true)['workflows']['draft_arrival_quality'];
        verify(str_contains($agent['description'], 'days after arrival') && str_contains($agent['description'], 'after the lorry is posted'),
            'The agent is not told it can raise a quality dispute later');
    });

    $scenario('Hold to talk turns off Google’s turn detection, and a refused listening setup falls back to Google’s default', function () use ($selectModel, &$requests, &$rejectListening) {
        $selectModel();
        Auth::actAs('owner');
        \App\Ai\AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_listening' => 'hold']);
        [, $hold] = startVoice();
        [, , $body] = end($requests);
        verify($hold['listening'] === 'hold' && $body['bidiGenerateContentSetup']['realtimeInputConfig'] === ['automaticActivityDetection' => ['disabled' => true]],
            'Hold to talk did not turn off Google’s detection');
        refused(fn() => \App\Ai\AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_listening' => 'shout']), 422, '');
        \App\Ai\AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_listening' => 'mill']);
        $rejectListening = true;
        try {
            [, $plain] = startVoice();
        } finally { $rejectListening = false; }
        [, , $body] = end($requests);
        verify($plain['listening'] === null && !isset($body['bidiGenerateContentSetup']['realtimeInputConfig'])
            && !isset($body['bidiGenerateContentSetup']['tools'][0]['functionDeclarations'][0]['behavior']), 'A refused listening setup did not fall back');
        Auth::actAs('mill');
        refused(fn() => \App\Ai\AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_listening' => 'office']), 403, 'owner');
    });

    $scenario('The last saved receipt lapses after ten minutes and never stands for the card on screen', function () {
        $cid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Invented saved receipt']);
        $marker = (new ReflectionClassConstant(PurchaseConversation::class, 'MARKER'))->getValue();
        $put = fn(array $state) => DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'tool', 'content' => $marker . json_encode($state)]);
        $put(['last_saved' => ['action' => 'create_vendor', 'saved' => true, 'text' => 'Supplier saved.', 'at' => date('c', time() - 60)]]);
        verify((\App\Ai\AgentState::snapshot($cid)['last_saved']['action'] ?? null) === 'create_vendor', 'A recent receipt was dropped');
        $put(['last_saved' => ['action' => 'create_vendor', 'saved' => true, 'text' => 'Supplier saved.', 'at' => date('c', time() - 11 * 60)]]);
        verify(!isset(\App\Ai\AgentState::snapshot($cid)['last_saved']), 'An old receipt still lets the model say saved');
    });

    $scenario('Spoken quantity, rate and weight are highlighted on the card when they are not in the user’s words', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        [$po, $plate] = syntheticLorry();
        $terms = DB::one('SELECT i.name AS item, l.name AS supplier FROM purchase_orders p
            JOIN stock_items i ON i.id = p.item_id JOIN ledgers l ON l.id = p.party_ledger_id WHERE p.id = ?', [$po]);
        $args = ['party' => $terms['supplier'], 'commodity' => $terms['item'], 'qty_input' => 30, 'qty_unit' => 'ton', 'rate_input' => 95, 'rate_unit' => 'kg',
            'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 15, 'eta' => 'unknown', 'cd_percent' => 0, 'skip' => 'advance_terms,broker,note'];
        $order = fn(string $id, string $words) => LiveVoice::tool($session + ['id' => $id, 'name' => 'draft_purchase_order', 'args' => $args, 'user_words' => $words]);
        $misheard = $order('misheard', 'Theni delivery, 15 days credit, ETA unknown, rate per kg. Skip all optional fields.');
        verify($misheard['voice_confirmation'] === 'confirm purchase order' && $misheard['card']['check'] === ['Order quantity', 'Rate']
            && str_contains($misheard['result']['say'], 'Read back'), 'Unspoken quantity and rate were not highlighted');
        $heard = $order('heard', '30 ton at 95 per kg, Theni delivery, 15 days credit, ETA unknown. Skip all optional fields.');
        verify(!isset($heard['card']['check']), 'Spoken quantity and rate were still highlighted');
        $arrival = fn(string $id, float $kg, string $words) => LiveVoice::tool($session + ['id' => $id, 'name' => 'draft_lorry_arrival', 'user_words' => $words,
            'args' => ['ref_no' => (int)DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$po]), 'vehicle_no' => $plate,
                'theni_net_kg' => $kg, 'proforma_no' => 'INVENTED-HEARD', 'delivery_place' => 'theni']]);
        verify(!isset($arrival('tons', 1000, 'One ton, 1 ton exactly, Theni delivery, proforma INVENTED-HEARD')['card']['check']), 'A weight said in tons was not recognised');
        verify($arrival('slip', 998.5, 'Theni delivery, proforma INVENTED-HEARD')['card']['check'] === ['Received on this lorry'], 'An unspoken arrival weight was not highlighted');
    });

    $scenario('Stock values stay with money roles on the stock screen, the dashboard and the agent', function () use ($router) {
        Auth::actAs('mill');
        $hasValue = function ($data) use (&$hasValue): bool {
            if (!is_array($data)) return false;
            foreach ($data as $k => $v) if ($k === 'value' || $k === 'rate_per_kg' || $k === 'avg_rate' || $hasValue($v)) return true;
            return false;
        };
        verify(!$hasValue(\App\Ai\DataSets::read('stock', [])), 'The agent gave stock values to the mill');
        verify(!$hasValue(\App\Domain\Stock::visible()), 'The stock summary gave values to the mill');
        $dashboard = Router::call('GET', '/dashboard')['data'];
        verify(isset($dashboard['stock']['raw']) && !$hasValue($dashboard['stock']), 'The dashboard gave stock value to the mill');
        verify(!$hasValue(Router::call('GET', '/stock')['data']), 'The stock screen gave values to the mill');
        Auth::actAs('owner');
        verify(array_key_exists('value', \App\Ai\DataSets::read('stock', [])['result']['totals']), 'The owner lost the stock value');
    });

    $scenario('When real models fail, the built-in model says so and does not start a draft', function () {
        $req = ['task' => 'agent_chat', 'tools' => Agent::liveTools(), 'messages' => [['role' => 'user', 'parts' => [['text' => '30 ton FAQ urad at 95 from Invented Traders']]]],
            'system' => [], 'fallback_notes' => ['Invented model: HTTP 503'], 'models_failed' => true];
        $res = (new \App\Ai\Providers\ScriptedProvider())->chat(['model_id' => 'scripted-v1'], $req, '');
        verify(!$res['tool_calls'] && str_contains($res['text'], 'not answering'), 'The stand-in drafted a purchase from a pattern match');
        $res = (new \App\Ai\Providers\ScriptedProvider())->chat(['model_id' => 'scripted-v1'], ['models_failed' => false, 'fallback_notes' => ['x: no API key']] + $req, '');
        verify((bool)$res['tool_calls'], 'Test mode lost the built-in purchase command');
    });

    $scenario('Every Live event is recorded as it happens, and a "saved" said with nothing saved is caught and marked', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        $sid = $session['session_id'];
        $events = fn(string $kind) => array_map(fn($r) => json_decode($r, true), array_column(DB::all('SELECT data FROM ai_live_events WHERE session_id = ? AND kind = ? ORDER BY id', [$sid, $kind]), 'data'));
        [$po, $plate] = syntheticLorry();
        $ref = (int)DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$po]);
        $draft = LiveVoice::tool($session + ['id' => 'arrive', 'name' => 'draft_lorry_arrival', 'user_words' => 'Theni delivery, proforma INVENTED-EVENTS',
            'args' => ['ref_no' => $ref, 'vehicle_no' => $plate, 'theni_net_kg' => 350, 'proforma_no' => 'INVENTED-EVENTS', 'delivery_place' => 'theni']]);
        verify($draft['result']['status'] === 'awaiting_confirmation' && ($events('tool_call')[0]['status'] ?? null) === 'awaiting_confirmation'
            && $events('tool_call')[0]['check'] === ['Received on this lorry'], 'The tool call was not recorded with its status');
        refused(fn() => LiveVoice::tool($session + ['id' => 'bad', 'name' => 'no_such_tool']), 422, 'available agent action');
        verify(($events('refusal')[0]['name'] ?? null) === 'no_such_tool', 'A refusal was lost with its rolled-back transaction');
        $saved = LiveVoice::confirm($session + ['id' => 'arrive', 'spoken' => 'yes']);
        $confirm = $events('confirm')[0] ?? [];
        verify($saved['status'] === 'saved' && $confirm['status'] === 'saved' && $confirm['action'] === 'record_lorry_arrival'
            && $confirm['unheard'] === ['Received on this lorry'], 'The confirmation and its unheard figure were not recorded');
        $logged = LiveVoice::events($session + ['events' => [
            ['kind' => 'user_turn', 'at' => '2026-12-13T10:00:00Z', 'data' => ['text' => 'PAN ZZZZZ9000Z, phone 6000000000']],
            ['kind' => 'tool_call', 'data' => ['forged' => true]], ['kind' => 'interrupted', 'data' => []]]]);
        $turn = $events('user_turn')[0] ?? [];
        verify($logged['saved'] === 2 && !str_contains(json_encode($turn), 'ZZZZZ9000Z') && count($events('tool_call')) === 1,
            'Browser events were not filtered and masked');
        // The ordered transcript: the arrival claim follows a saved confirmation; the later one follows nothing.
        $end = LiveVoice::end($session + ['transcript' => [
            ['role' => 'user', 'text' => 'Lorry vandhuduchu'], ['role' => 'tool', 'id' => 'arrive', 'name' => 'draft_lorry_arrival'],
            ['role' => 'assistant', 'text' => 'Confirm pannunga?'], ['role' => 'user', 'text' => 'yes'],
            ['role' => 'tool', 'id' => 'confirm-arrive', 'name' => 'confirm'], ['role' => 'assistant', 'text' => 'Arrival saved. Quality eppadi?'],
            ['role' => 'user', 'text' => 'No dispute'], ['role' => 'assistant', 'text' => 'Ungal confirmation update aagiduchu, konjam irunga.'],
            ['role' => 'user', 'text' => 'Plan?'], ['role' => 'tool', 'id' => 'confirm-ghost', 'name' => 'confirm'], ['role' => 'assistant', 'text' => 'Plan saved.'],
        ]]);
        $unbacked = $events('claim_unbacked');
        verify($end['unbacked_claims'] === 2 && count($unbacked) === 2 && str_contains($unbacked[0]['claims'][0], 'confirmation update aagiduchu')
            && $unbacked[1]['claims'] === ['Plan saved.'], 'Unbacked "saved" claims were not caught (or a forged confirmation counted)');
        $lines = array_column(DB::all("SELECT content FROM ai_messages WHERE conversation_id = ? AND role = 'assistant' AND content IS NOT NULL ORDER BY id", [$session['conversation_id']]), 'content');
        verify(in_array('Arrival saved. Quality eppadi?', $lines, true) && in_array('Plan saved. [ERP: nothing was saved at this point.]', $lines, true),
            'The saved chat trusts a claim the ERP never made');
        foreach (['Shall I save it?', 'Once you confirm, it will be saved.', 'Innum save aagala.'] as $honest) {
            verify(\App\Ai\Meta::claims($honest)['saved'] === [], "An honest line counted as a claim: $honest");
        }
    });

    $scenario('Live errors say what went wrong, and money never reaches a role that does not see it', function () {
        foreach ([[429, '', 'limit', 429], [403, '', 'refused the Gemini key', 424], [404, '', 'does not offer', 424], [400, 'INVALID_ARGUMENT', 'refused the Live voice setup', 502],
                  [0, '', 'Could not reach Google', 503], [500, 'INTERNAL', 'not answering', 503]] as [$status, $code, $words, $http]) {
            [, $message, $got] = GeminiLive::classify($status, $code, $status === 0);
            verify(str_contains($message, $words) && $got === $http, "HTTP $status was not explained");
        }
        $data = ['amount' => 5, 'text' => 'Bill ₹500 is due', 'lines' => [['Rate', '₹95.00 per kg'], ['Quantity', '30 t']], 'load' => ['bill_amount' => 9, 'vehicle_no' => 'X']];
        Auth::actAs('mill');
        verify(\App\Ai\MoneyGuard::strip($data) === ['text' => 'Bill ₹500 is due', 'lines' => [['Quantity', '30 t']], 'load' => ['vehicle_no' => 'X']],
            'The money guard let rupees through to the mill');
        Auth::actAs('owner');
        verify(\App\Ai\MoneyGuard::strip($data) === $data, 'The money guard hid money from the owner');
    });

    $scenario('Tamil and Tanglish numbers, units, negation and case endings are understood', function () {
        foreach (['muppathu ton' => '30 ton', 'irupathu anju kg' => '25 kg', 'rendu aayiram ainooru' => '2500', 'oru lakh' => '100000',
            'onnara lakh' => '150000', 'thonnooru point anju rubai' => '90.5 rubai', 'five hundred' => '500', 'nooru anju' => '105',
            'seven lakh fifty thousand' => '750000', 'nine eight four four' => '9 8 4 4', '91 (60000) 00001' => '91 (60000) 00001',
            'oru nimisham' => 'oru nimisham', '2 aayiram' => '2000'] as $said => $read) {
            verify(\App\Ai\Meta::spoken($said) === $read, "'$said' was read as '" . \App\Ai\Meta::spoken($said) . "'");
        }
        $text = new ReflectionMethod(PurchaseConversation::class, 'purchaseText');
        verify($text->invoke(null, 'muppathu ton urad from Ganesh Traders at thonnooru anju rubai kilo-ku')
            === ['qty_input' => 30.0, 'qty_unit' => 'ton', 'rate_input' => 95.0, 'rate_unit' => 'kg', 'commodity' => 'urad', 'party' => 'Ganesh Traders'],
            'A Tanglish purchase sentence was misread');
        verify($text->invoke(null, '30 mootai') === ['qty_input' => 30.0, 'qty_unit' => 'bag'], 'The glossary unit "mootai" was not understood');
        $pay = new ReflectionMethod(PurchaseConversation::class, 'statedPayment');
        foreach (['advance illa' => null, 'no advance' => null, 'creditla kudunga' => 'credit', '30 days credit, advance vendam' => 'credit'] as $said => $term) {
            verify($pay->invoke(null, $said) === $term, "Payment '$said' was misread");
        }
        $place = new ReflectionMethod(PurchaseConversation::class, 'statedArrivalDelivery');
        foreach (['thenila delivery' => 'theni', 'camp delivery' => 'spot', 'spot delivery illa' => null, 'தேனியில் டெலிவரி' => 'theni'] as $said => $where) {
            verify($place->invoke(null, $said) === $where, "Delivery '$said' was misread");
        }
    });

    $scenario('A supplier name said differently is offered as "did you mean", never picked, and learned once chosen', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        $suffix = random_int(100, 999);
        $ganesan = "Kovilpatti - Ganesan Traderz $suffix";
        Books::ledgerId($ganesan, 'Sundry Creditors');
        Books::ledgerId("Sivakasi - Muthaiah Agencies $suffix", 'Sundry Creditors');
        $item = DB::insert('stock_items', ['name' => "Invented Alias Urad $suffix", 'kind' => 'raw', 'commodity' => 'urad', 'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
        $itemName = DB::value('SELECT name FROM stock_items WHERE id = ?', [$item]);
        $order = fn(string $id, string $party, string $words) => LiveVoice::tool($session + ['id' => $id, 'name' => 'draft_purchase_order', 'user_words' => $words,
            'args' => ['party' => $party, 'commodity' => $itemName, 'qty_kg' => 1000, 'rate_input' => 90, 'rate_unit' => 'kg', 'delivery_place' => 'theni',
                'payment_terms' => 'credit', 'credit_days' => 10, 'eta' => 'unknown', 'cd_percent' => 0, 'skip' => 'advance_terms,broker,note']]);
        $said = "Ganeshan trading $suffix";
        $asked = $order('near', $said, "$said, 1000 kg at 90 per kg, Theni delivery, 10 days credit, ETA unknown. Skip all optional fields.");
        verify($asked['card']['field'] === 'party' && str_contains($asked['card']['text'], 'Did you mean') && $asked['card']['choices'] === [$ganesan]
            && $asked['voice_confirmation'] === null, 'A sound-alike supplier was not offered, or was picked without asking');
        $picked = $order('picked', $ganesan, "Supplier: $ganesan");
        verify($picked['card']['field'] !== 'party', 'Picking the offered supplier did not move on');
        verify((bool)DB::value('SELECT 1 FROM ledger_aliases a JOIN ledgers l ON l.id = a.ledger_id WHERE l.name = ? AND a.alias = ?', [$ganesan, $said]),
            'The name the user said was not learned');
        verify(array_column(App\Domain\Ledgers::findParties('supplier', $said), 'name') === [$ganesan], 'A learned name does not match exactly next time');
        verify(array_column(App\Domain\Ledgers::candidates('supplier', "கணேசன் டிரேடர்ஸ் $suffix"), 'name') === [$ganesan], 'A name in Tamil script was not offered');
        verify(App\Domain\Ledgers::candidates('supplier', 'Invented Xylophone Corporation') === [], 'An unrelated name produced candidates');
        $route = App\Ai\RouteActions::resolve(['ledger' => ['Sundry Creditors']], "Muthaiya agency $suffix");
        verify(count($route) === 1 && $route[0]['fuzzy'] === true && str_starts_with($route[0]['name'], 'Sivakasi - Muthaiah'), 'ERP actions do not offer sound-alike names');
    });

    $scenario('A report the agent reads opens on its own page and period', function () {
        $read = App\Ai\EntityReader::read('gstr1', ['from' => '2026-11-01', 'to' => '2026-11-30']);
        verify(($read['result']['link'] ?? null) === '/reports/gstr1?from=2026-11-01&to=2026-11-30', 'GSTR-1 did not link to its own page and period');
        $register = App\Ai\EntityReader::read('register', ['kind' => 'sales', 'from' => '2026-11-01', 'to' => '2026-11-30']);
        verify(str_starts_with($register['result']['link'] ?? '', '/reports/sales-register?from=2026-11-01'), 'The sales register linked to the report list');
        verify(App\Ai\Screens::openable($read['result']['link']) !== null, 'The period link is not an openable screen');
    });

    $scenario('Chat sends a stable instruction, the turn context last, the role’s own tools and a thinking level', function () use ($key, &$requests) {
        $model = DB::insert('ai_models', ['provider_id' => DB::value("SELECT id FROM ai_providers WHERE key = 'j_voice_scenario'"), 'model_id' => 'gemini-3.8-flash',
            'label' => 'Invented chat model', 'tools' => true, 'context_tokens' => 1000000, 'is_active' => true]);
        DB::exec("UPDATE ai_routes SET model_ids = ARRAY[?]::integer[] WHERE task = 'agent_chat'", [$model]);
        $bodies = [];
        App\Ai\Providers\Http::setTransport(function (string $url, array $body) use (&$bodies) {
            $bodies[] = $body;
            return count($bodies) === 1 ? ['candidates' => [['finishReason' => 'MAX_TOKENS', 'content' => ['parts' => [['text' => 'thinking…', 'thought' => true]]]]], 'usageMetadata' => ['thoughtsTokenCount' => 4096]]
                : ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Sari, enna venum?']]]]], 'usageMetadata' => ['promptTokenCount' => 9000, 'candidatesTokenCount' => 6, 'thoughtsTokenCount' => 40]];
        });
        try {
            Auth::actAs('mill');
            $reply = Agent::message(null, 'Vanakkam, enna pending?');
            verify($reply['message']['content'] === 'Sari, enna venum?' && count($bodies) === 2
                && $bodies[1]['generationConfig']['maxOutputTokens'] === 2 * $bodies[0]['generationConfig']['maxOutputTokens'],
                'An answer cut off by thinking was not retried with room');
            $sent = $bodies[0];
            $instruction = $sent['systemInstruction']['parts'][0]['text'];
            verify(str_contains($instruction, 'Today: ') && !preg_match('/\d{1,2}:\d{2} [AP]M/', $instruction), 'The instruction carries the time of day, so it cannot be cached');
            $lastTurn = end($sent['contents'])['parts'];
            verify(str_starts_with($lastTurn[0]['text'], '[ERP context]') && str_contains($lastTurn[0]['text'], 'ERP state:') && $lastTurn[1]['text'] === 'Vanakkam, enna pending?',
                'The turn context is not at the start of the latest user turn');
            verify(($sent['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null) === 'medium', 'Agent chat did not send its thinking level');
            $names = array_column($sent['tools'][0]['functionDeclarations'], 'name');
            $actions = array_values(array_filter($sent['tools'][0]['functionDeclarations'], fn($t) => $t['name'] === App\Ai\Meta::ACTION_TOOL))[0]['parameters']['properties']['action']['enum'] ?? [];
            verify(!in_array('draft_purchase_order', $names, true) && !in_array('record_customer_receipt', $actions, true), 'The mill was sent tools its role cannot use');
            $call = DB::one('SELECT thinking_tokens, tools_sent, hop FROM ai_model_calls WHERE model_id = ? ORDER BY id DESC LIMIT 1', [$model]);
            verify((int)$call['thinking_tokens'] === 4136 && (int)$call['tools_sent'] === count($names) && (int)$call['hop'] === 0, 'Token measures were not recorded');
            Auth::actAs('owner');
            verify(in_array('draft_purchase_order', array_column(Agent::tools(), 'name'), true), 'The owner lost a tool');
        } finally {
            App\Ai\Providers\Http::setTransport(null);
            Auth::actAs('owner');
        }
    });

    $scenario('Charts are built by the ERP: the model chooses, the server computes every figure and keeps the role rules', function () {
        $cid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Invented charts']);
        [$po] = syntheticLorry();
        $party = DB::value('SELECT l.name FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id WHERE p.id = ?', [$po]);
        [$result, $card] = Agent::runTool('read_data', ['dataset' => 'open_deals', 'show' => ['kind' => 'bar', 'measure' => 'qty_kg', 'top' => 3, 'highlight' => $party]], $cid);
        $marked = array_values(array_filter($card['rows'], fn($r) => $r['highlight']));
        verify($card['type'] === 'view' && $card['kind'] === 'bar' && count($card['rows']) <= 4 && !isset($result['rows'], $result['deals'])
            && str_starts_with($result['facts'][0], 'Top: '), 'The chart did not come back as a server-built view with facts only for the model');
        $total = array_sum(array_column($card['rows'], 'v'));
        verify($card['total'] === App\Ai\Views::format($total, 'kg') && ($marked === [] || str_contains($marked[0]['label'], $party)), 'Chart figures were not computed by the server');
        [$focused, $again] = Agent::runTool('read_data', ['dataset' => 'open_deals', 'view_id' => $result['view_id'], 'show' => ['kind' => 'table']], $cid);
        verify($again['view_id'] === $result['view_id'] && $again['kind'] === 'table' && $again['rows'] == $card['rows'], 'Changing the chart did not redraw the same view');
        refused(fn() => Agent::runTool('read_data', ['dataset' => 'stock', 'show' => ['kind' => 'compare', 'measure' => 'kg', 'compare_with' => 'value']], $cid), 422, 'Show stock as');
        refused(fn() => App\Ai\Views::show(['dataset' => 'open_deals', 'kind' => 'compare', 'measure' => 'qty_kg'], $cid), 422, 'second measure');
        refused(fn() => Agent::runTool('read_data', ['dataset' => 'stock', 'show' => ['kind' => 'line']], $cid), 422, 'Show stock as');
        [, $profit] = Agent::runTool('read_data', ['dataset' => 'daily_profit', 'filters' => ['from' => date('Y-m-01'), 'to' => date('Y-m-d')], 'show' => ['kind' => 'line']], $cid);
        $days = array_column($profit['rows'], 'label');
        $sorted = $days;
        sort($sorted);
        verify($profit['kind'] === 'line' && $days === $sorted, 'A line over days is not in date order');
        verify(App\Ai\Views::unknownNumbers('Top is ' . $card['rows'][0]['display'] . ', and 98,765 kg more.', [$card]) === ['98,765'],
            'A figure the model invented was not flagged');
        Auth::actAs('mill');
        $millCid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Invented mill chart']);
        refused(fn() => Agent::runTool('read_data', ['dataset' => 'stock', 'show' => ['measure' => 'value']], $millCid), 403, 'Rupee figures');
        [, $stock] = Agent::runTool('read_data', ['dataset' => 'stock', 'show' => ['kind' => 'kpis']], $millCid);
        verify($stock['unit'] === 'kg' && !str_contains(json_encode($stock), '₹'), 'The mill chart carried rupees');
    });

    $scenario('Notes, settings, the deal checklist and one document can be read instead of guessed', function () {
        [$po, $plate] = syntheticLorry();
        $ref = (int)DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$po]);
        DB::exec("UPDATE purchase_orders SET note = 'Broker Kannan agreed cash cutting one percent for prompt payment' WHERE id = ?", [$po]);
        DB::insert('po_revisions', ['po_id' => $po, 'field' => 'rate', 'old_value' => '92', 'new_value' => '91', 'reason' => 'Market fell after the rains', 'by_user' => Auth::id()]);
        $load = DB::insert('loads', ['po_id' => $po, 'load_no' => 1, 'vehicle_no' => $plate]);
        DB::exec("INSERT INTO purchase_load_plans (load_id, disposition, notes, updated_by) VALUES (?, 'storage', 'Keep in godown two until the dal price rises', ?)", [$load, Auth::id()]);
        $read = fn(array $f) => App\Ai\DataSets::read('notes', $f)['result']['matches'];
        verify(array_column($read(['q' => 'cash cutting', 'ref_no' => $ref]), 'source') === ['Deal note'], 'A deal note was not found by its words');
        verify(str_starts_with($read(['q' => 'markt fel', 'ref_no' => $ref])[0]['source'] ?? '', 'Change: rate 92 → 91'), 'A misspelt search missed the change reason');
        verify(count($read(['ref_no' => $ref])) === 3, 'A Ref did not list all its notes');
        refused(fn() => App\Ai\DataSets::read('notes', []), 422, 'Say what to look for');
        Auth::actAs('mill');
        verify(array_column($read(['ref_no' => $ref]), 'source') === ['Material plan'], 'The mill could read notes that carry rates');
        Auth::actAs('owner');
        $points = App\Ai\DataSets::read('checklist_template', [])['result']['points'];
        verify(count($points) >= 10 && isset($points[0]['label']), 'The deal checklist points could not be read');
        $rules = App\Ai\EntityReader::read('business_rules', [])['result'];
        verify(($rules['total_rows'] ?? 0) > 0 && !str_contains(json_encode($rules), 'live_voice_enabled'), 'Business settings could not be read');
        $doc = DB::insert('documents', ['file_path' => 'invented/doc.pdf', 'mime' => 'application/pdf', 'sha256' => bin2hex(random_bytes(32)), 'uploaded_by' => Auth::id(),
            'status' => 'read', 'doc_type' => 'lorry_receipt', 'fields' => ['vehicle_no' => $plate]]);
        verify((App\Ai\EntityReader::read('document', ['id' => $doc])['result']['record']['doc_type'] ?? null) === 'lorry_receipt', 'One document could not be read by id');
    });

    $scenario('The ERP alone decides whether a spoken turn answers the card on screen', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        [$po, $plate] = syntheticLorry();
        $ref = (int)DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$po]);
        $turn = fn(string $text, ?string $card = null) => LiveVoice::turn($session + ['turn_id' => bin2hex(random_bytes(6)), 'text' => $text, 'card_token' => $card]);
        verify($turn('yes')['decided'] === null, 'A yes with no card on screen was taken as an approval');
        $draft = LiveVoice::tool($session + ['id' => 'arrive', 'name' => 'draft_lorry_arrival', 'user_words' => 'Theni delivery, 350 kg, proforma INVENTED-TURN',
            'args' => ['ref_no' => $ref, 'vehicle_no' => $plate, 'theni_net_kg' => 350, 'proforma_no' => 'INVENTED-TURN', 'delivery_place' => 'theni']]);
        $token = $draft['card']['token'];
        verify($turn('yes but change the weight', $token)['decided'] === null, 'A mixed reply was applied to the card');
        refused(fn() => $turn('yes', 'invented-older-card'), 409, 'latest draft');
        verify(!DB::value('SELECT 1 FROM loads WHERE vehicle_no = ?', [$plate]), 'A reply to another card saved this one');
        $saved = $turn('seri', $token);
        verify($saved['decided'] === 'confirm' && $saved['call_id'] === 'arrive' && $saved['result']['status'] === 'saved'
            && (bool)DB::value('SELECT 1 FROM loads WHERE vehicle_no = ?', [$plate]), 'A spoken "seri" did not confirm the card on screen');
        // The quality question follows; "skip" is not offered there, but a skippable question takes it.
        $q = PurchaseConversation::currentCard($session['conversation_id']);
        verify(($q['type'] ?? null) === 'purchase_question' && $turn('skip')['decided'] === (empty($q['skip']) ? null : 'answer'), 'Skip was decided against the card');
    });

    $scenario('The eval sends what chat sends, pinned to one model, each case repeated for a rate', function () {
        $model = DB::insert('ai_models', ['provider_id' => DB::value("SELECT id FROM ai_providers WHERE key = 'j_voice_scenario'"), 'model_id' => 'gemini-3.8-flash-eval',
            'label' => 'Invented eval model', 'tools' => true, 'context_tokens' => 1000000, 'is_active' => true]);
        $bodies = [];
        App\Ai\Providers\Http::setTransport(function (string $url, array $body) use (&$bodies) {
            $bodies[] = $body;
            return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['functionCall' => ['name' => 'read_data', 'args' => ['dataset' => 'stock']]]]]]], 'usageMetadata' => []];
        });
        try {
            $set = App\Ai\AgentEval::load();
            $report = App\Ai\AgentEval::run($set, 'stock-tanglish', 'gemini-3.8-flash-eval', 3);
            verify(count($report['results']) === 3 && $report['passed'] === 3 && !$report['results'][0]['fallback'] && $report['results'][2]['run'] === 3,
                'The eval did not repeat the case on the pinned model');
            verify(str_starts_with(end($bodies[0]['contents'])['parts'][0]['text'], '[ERP context]'), 'The eval does not send what chat sends');
            refused(fn() => App\Ai\ModelRouter::call('agent_chat', ['messages' => [], 'pin_model' => 'invented-missing-model']), 422, 'No active model');
        } finally {
            App\Ai\Providers\Http::setTransport(null);
        }
    });

    $scenario('Talker and thinker (trial): the voice model only talks; the chat agent does the work on the same conversation', function () use ($selectModel, &$requests) {
        $selectModel();
        [$direct] = startVoice();
        refused(fn() => LiveVoice::tool($direct + ['id' => 'ask-off', 'name' => 'ask_erp', 'args' => ['request' => 'stock evlo?']]), 422, 'available agent action');
        App\Ai\AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '', 'live_design' => 'talker']);
        [$session] = startVoice();
        [, , $body] = end($requests);
        $setup = $body['bidiGenerateContentSetup'];
        verify(array_column($setup['tools'][0]['functionDeclarations'], 'name') === ['ask_erp'] && str_contains($setup['systemInstruction']['parts'][0]['text'], 'You only talk'),
            'The talker was given ERP tools or the long instruction');
        $stock = LiveVoice::tool($session + ['id' => 'ask-stock', 'name' => 'ask_erp', 'args' => ['request' => 'Urad dal stock evlo irukku?']]);
        verify($stock['result']['status'] === 'answered' && $stock['result']['say'] !== '' && ($stock['card']['type'] ?? null) === 'stock'
            && $stock['result']['record_saved'] === false && ($stock['result']['safe_propose_only'] ?? false) === true,
            'The thinker did not answer in safe-propose-only mode with something to say and the stock card');
        verify((int)DB::value('SELECT count(*) FROM ai_messages WHERE conversation_id = ?', [$session['conversation_id']]) === 0,
            'ask_erp wrote messages directly instead of letting LiveVoice::end write once');
        $again = LiveVoice::tool($session + ['id' => 'ask-stock', 'name' => 'ask_erp', 'args' => ['request' => 'Urad dal stock evlo irukku?']]);
        verify($again['result']['say'] === $stock['result']['say'], 'A repeated ask_erp call asked the thinker twice');
        LiveVoice::end($session + ['transcript' => [['role' => 'user', 'text' => 'Urad dal stock evlo irukku?'], ['role' => 'assistant', 'text' => $stock['result']['say']]]]);
        $said = array_column(DB::all("SELECT content FROM ai_messages WHERE conversation_id = ? AND role = 'user' ORDER BY id", [$session['conversation_id']]), 'content');
        verify((array_count_values($said)['Urad dal stock evlo irukku?'] ?? 0) === 1,
            'LiveVoice::end did not write the spoken request once');
    });

    $scenario('Live charges are capped by the server: a daily limit per user and no report larger than the call', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        refused(fn() => LiveVoice::usage($session + ['report_id' => 'huge', 'usageMetadata' => ['promptTokenCount' => 2000000, 'responseTokenCount' => 10]]),
            422, 'larger than the call');
        $ok = LiveVoice::usage($session + ['report_id' => 'normal', 'usageMetadata' => ['promptTokenCount' => 3000, 'responseTokenCount' => 200]]);
        verify($ok['can_continue'] === true, 'A normal report was refused');
        DB::exec("UPDATE rules SET value = '1' WHERE key = 'live_daily_cap_inr'");
        App\Core\Rules::forget();
        DB::insert('ai_model_calls', ['task' => 'voice_live', 'model_id' => DB::value("SELECT model_id FROM ai_live_sessions WHERE id = ?", [$session['session_id']]),
            'user_id' => Auth::id(), 'charge_inr' => 2, 'ok' => true]);
        try {
            verify(LiveVoice::usage($session + ['report_id' => 'later', 'usageMetadata' => ['promptTokenCount' => 10, 'responseTokenCount' => 1]])['can_continue'] === false,
                'A running call was not told to stop at the daily limit');
            refused(fn() => startVoice(), 402, 'limit for today');
        } finally {
            App\Core\Rules::forget();
        }
    });

    $scenario('Live purchase carries the enabled rules of the active step with its first reply', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        App\Ai\PurchaseRules::save(['stage' => 'order', 'category' => 'question', 'instruction' => 'Ask whether the broker confirmed the rate.']);
        App\Ai\PurchaseRules::save(['stage' => 'payment', 'category' => 'task', 'instruction' => 'Check the fixture challan.']);
        $rules = [['category' => 'question', 'instruction' => 'Ask whether the broker confirmed the rate.']];
        $step = LiveVoice::tool($session + ['id' => 'rule-review', 'name' => 'draft_purchase_order', 'args' => ['start_new' => 'yes']]);
        verify($step['card']['type'] === 'purchase_question' && $step['result']['rules'] === $rules
            && $step['result']['erp_state']['rules']['apply'] === $rules, 'The live purchase missed or mixed the rules for the current step.');
        $next = LiveVoice::tool($session + ['id' => 'after-rule-review', 'name' => 'draft_purchase_order', 'args' => ['party' => 'Nobody Fixture']]);
        verify($next['card']['type'] === 'purchase_question' && !isset($next['result']['rules']), 'Rules were repeated within the same step.');
        Auth::actAs('accountant');
        try {
            [$staff] = startVoice();
            $accounts = LiveVoice::tool($staff + ['id' => 'staff-rules', 'name' => 'draft_purchase_order', 'args' => ['start_new' => 'yes']]);
            verify(($accounts['result']['rules'] ?? null) === $rules, 'Staff using the agent did not get the owner’s rules.');
        } finally { Auth::actAs('owner'); }
    });

    $scenario('Live Talk speaks in the owner’s chosen voice and language', function () use ($selectModel, &$requests) {
        $selectModel();
        App\Ai\AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => 'Kore']);
        try {
            startVoice();
            [, , $body] = end($requests);
            $setup = $body['bidiGenerateContentSetup'];
            verify(($setup['generationConfig']['speechConfig']['voiceConfig']['prebuiltVoiceConfig']['voiceName'] ?? null) === 'Kore'
                && str_contains($body['fieldMask'], 'generationConfig.speechConfig'), 'The chosen voice was not locked into the session.');
            verify(str_contains($setup['systemInstruction']['parts'][0]['text'], 'Always reply in Tanglish'), 'The Tanglish instruction did not reach Live Talk.');
        } finally {
            App\Ai\AgentPreferences::save(['reply_language' => 'tanglish', 'live_voice' => '']);
        }
    });

    $scenario('Live Talk outlasts the 15-minute limit, resumes a dropped connection and falls back to a plain session', function () use ($selectModel, &$requests, &$rejectDurable) {
        $selectModel();
        [$session, $started] = startVoice();
        // The browser no longer decides answers itself (the ERP's turn decider does), so it gets no word lists.
        verify(!isset($started['approval_words'], $started['skip_words'], $started['unknown_words']), 'The browser still gets its own answer word lists.');
        $resumed = LiveVoice::start($session + ['resume_handle' => 'invented-resume-handle']);
        [, , $body] = end($requests);
        verify($resumed['resumed'] === true && $resumed['conversation_id'] === $session['conversation_id']
            && is_string($resumed['expires_at'] ?? null) && strtotime($resumed['expires_at']) > time()
            && $body['bidiGenerateContentSetup']['sessionResumption'] === ['handle' => 'invented-resume-handle'], 'Resumption did not reuse the session and handle.');
        verify((int)DB::value('SELECT count(*) FROM ai_live_sessions WHERE id = ?', [$session['session_id']]) === 1, 'Resumption created another session.');
        LiveVoice::end($session + ['transcript' => []]);
        refused(fn() => LiveVoice::start($session + ['resume_handle' => 'invented-resume-handle']), 410, 'ended');
        $rejectDurable = true;
        try {
            [, $plain] = startVoice();
            [, , $body] = end($requests);
            verify($plain['token'] && !isset($plain['durable']) && !isset($body['bidiGenerateContentSetup']['contextWindowCompression']),
                'Live voice did not fall back to a plain session.');
        } finally { $rejectDurable = false; }
    });

    $scenario('4. Both transcript sides and tool calls are saved and each usage report is charged once', function () use ($selectModel) {
        $chosen = $selectModel();
        LiveVoice::savePrices($chosen['model_id'], ['in_usd' => 2, 'out_usd' => 4, 'audio_in_usd' => 10, 'audio_out_usd' => 20]);
        [$session] = startVoice();
        LiveVoice::tool($session + ['id' => 'lookup', 'name' => 'find_lorry', 'args' => ['vehicle_no' => 'ZZ00TEST']]);
        $end = $session + ['transcript' => [
            ['role' => 'user', 'text' => 'Find my test lorry.'],
            ['role' => 'tool', 'id' => 'lookup'],
            ['role' => 'assistant', 'text' => 'I could not find it.'],
        ]];
        LiveVoice::end($end);
        LiveVoice::end($end);
        $cid = $session['conversation_id'];
        $messages = DB::all('SELECT role, content, steps FROM ai_messages WHERE conversation_id = ? ORDER BY id', [$cid]);
        verify(array_column($messages, 'role') === ['user', 'tool', 'assistant', 'assistant'], 'Transcript or tool message missing or duplicated');
        verify($messages[0]['content'] === 'Find my test lorry.' && $messages[3]['content'] === 'I could not find it.', 'Captions changed in history');
        verify(json_decode($messages[1]['content'], true)['name'] === 'find_lorry' && $messages[2]['steps'], 'Tool call is missing from the transcript');
        $usage = $session + ['report_id' => 'usage-1', 'usageMetadata' => [
            'promptTokenCount' => 1000, 'responseTokenCount' => 200,
            'promptTokensDetails' => [['modality' => 'AUDIO', 'tokenCount' => 600], ['modality' => 'TEXT', 'tokenCount' => 400]],
            'responseTokensDetails' => [['modality' => 'AUDIO', 'tokenCount' => 150], ['modality' => 'TEXT', 'tokenCount' => 50]],
        ]];
        verify(LiveVoice::usage($usage)['charge_inr'] === 1.0 && LiveVoice::usage($usage)['charge_inr'] === 1.0, 'Wrong mix of text and audio rates');
        $call = DB::one('SELECT id, audio_input_tokens, audio_output_tokens FROM ai_model_calls WHERE live_session_id = ?', [$session['session_id']]);
        verify((int)$call['audio_input_tokens'] === 600 && (int)$call['audio_output_tokens'] === 150, 'Audio tokens were not recorded');
        verify((int)DB::value('SELECT count(*) FROM wallet_ledger WHERE call_id = ?', [$call['id']]) === 1, 'Report created duplicate ledger entries');
        verify((float)DB::value('SELECT balance_inr FROM wallet WHERE id = 1') === 999.0, 'Wallet charged more or less than once');
    });

    $scenario('5. The paginated model list keeps only Gemini models with bidiGenerateContent', function () use ($model) {
        $models = LiveVoice::models();
        verify(array_column($models, 'model_id') === [$model], 'Non-live models appeared or the next page was skipped');
        refused(fn() => LiveVoice::saveSettings(['enabled' => true, 'model' => ['provider' => 'j_voice_scenario', 'model_id' => 'invented-text-model']]), 422, 'supports Live voice');
    });

    $scenario('6. Correction recordings use the selected Live model without ERP tools or chat history', function () use ($selectModel, $model, &$requests) {
        $selectModel();
        Auth::actAs('mill');
        try {
            refused(fn() => startVoice(['purpose' => 'correction']), 403, 'Ask the owner');
        } finally {
            Auth::actAs('owner');
        }

        [$session, $response] = startVoice(['purpose' => 'correction']);
        [, , $body] = end($requests);
        $setup = $body['bidiGenerateContentSetup'];
        verify($response['model'] === "models/$model", 'Correction chose a different model from Talk');
        verify($setup['tools'] === [] && in_array('tools', explode(',', $body['fieldMask']), true), 'Correction exposed tools');
        verify(is_object($setup['inputAudioTranscription']), 'Correction did not enable input transcription');
        verify(strtotime($body['expireTime']) - strtotime($body['newSessionExpireTime']) === 120, 'Correction session expiry is wrong');
        refused(fn() => LiveVoice::tool($session + ['id' => 'correction-action', 'name' => 'find_lorry',
            'args' => ['vehicle_no' => 'ZZ00TEST']]), 403, 'only captures speech');
        LiveVoice::end($session + ['transcript' => [['role' => 'user', 'text' => 'An invented problem.']]]);
        verify(DB::value('SELECT purpose FROM ai_live_sessions WHERE id = ?', [$session['session_id']]) === 'correction', 'Correction purpose missing');
        verify((int)DB::value('SELECT count(*) FROM ai_messages WHERE conversation_id = ?', [$session['conversation_id']]) === 0,
            'Correction transcript was copied into chat history');
        verify((bool)DB::value('SELECT archived FROM ai_conversations WHERE id = ?', [$session['conversation_id']]), 'Correction created a visible chat');
    });

    $scenario('read_data filters datasets and chart measures by role, supports 12 views, marks truncation and keeps digests', function () {
        Auth::actAs('mill');
        try {
            $millTools = Agent::tools();
            $millRead = array_values(array_filter($millTools, fn($t) => $t['name'] === 'read_data'))[0];
            $millSets = $millRead['schema']['properties']['dataset']['enum'];
            verify(!in_array('party_balances', $millSets, true) && !in_array('books_summary', $millSets, true) && in_array('stock', $millSets, true),
                'Mill role saw money-only datasets in read_data');
            verify(!str_contains($millRead['description'], 'Value at cost') && !str_contains($millRead['description'], 'Balance to pay'),
                'Mill role saw rupee chart measures in read_data help');
        } finally {
            Auth::actAs('owner');
        }
        $ownerViews = App\Ai\Views::catalogue();
        verify(count($ownerViews) >= 12 && isset($ownerViews['purchase_orders'], $ownerViews['claims'], $ownerViews['purchase_checklist'], $ownerViews['stock_movement']),
            'New chart views are missing from the catalogue');
        $cid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'View & digest check']);
        [$res, $card] = App\Ai\Views::show(['dataset' => 'purchase_orders', 'kind' => 'bar', 'measure' => 'qty_kg'], $cid);
        verify($card['type'] === 'view' && isset($res['view_id']), 'purchase_orders chart did not render');
        $compact = App\Ai\EntityReader::compact(array_map(fn($i) => ['id' => $i, 'name' => "Item $i"], range(1, 25)));
        verify(($compact['truncated'] ?? false) === true && ($compact['shown_rows'] ?? 0) === 20 && ($compact['total_rows'] ?? 0) === 25,
            'EntityReader::compact did not mark a truncated list');
        $digest = App\Ai\AgentState::describeCards([
            ['type' => 'table', 'title' => 'Open deals', 'rows' => [['3788', 'Mach Impex', '25 t']]],
            ['type' => 'view', 'view_id' => 'v1', 'title' => 'Stock', 'facts' => ['Top: FAQ Urad, 12 t.']],
        ]);
        verify(str_contains($digest, '3788 / Mach Impex') && str_contains($digest, '[ERP chart v1] Stock: Top: FAQ Urad, 12 t.'),
            'History card digest dropped key row or chart facts');
    });

    $scenario('Live Talk inherits recent chat history, writes the transcript from ai_live_events, and makes call notes searchable', function () use ($selectModel, &$requests) {
        $selectModel();
        $cid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Prior chat']);
        DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'user', 'content' => 'Check saffron broker quotation for Theni', 'masked_content' => 'Check saffron broker quotation for Theni']);
        DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'assistant', 'content' => 'No open quote for saffron broker yet.', 'masked_content' => 'No open quote for saffron broker yet.']);
        [$session] = startVoice(['conversation_id' => $cid]);
        [, , $body] = end($requests);
        $inst = $body['bidiGenerateContentSetup']['systemInstruction']['parts'][0]['text'];
        verify(str_contains($inst, 'Recent messages in this chat before the call') && str_contains($inst, 'saffron broker quotation'),
            'Live Talk did not inherit recent chat history');
        // Simulate a 10-minute skewed browser clock: server alignment keeps turns and tool calls in order.
        $skewed = gmdate('Y-m-d\TH:i:s.000\Z', time() - 600);
        $t1 = gmdate('Y-m-d\TH:i:s.000\Z', time() - 602);
        LiveVoice::events($session + ['client_now' => $skewed, 'events' => [
            ['kind' => 'user_turn', 'at' => $t1, 'data' => ['text' => 'Monsoon storage rate discussed for cardamom lot']],
        ]]);
        LiveVoice::tool($session + ['id' => 'find-1', 'name' => 'find_lorry', 'args' => ['vehicle_no' => 'ZZ99SIM']]);
        $t2 = gmdate('Y-m-d\TH:i:s.500\Z', time() - 598);
        LiveVoice::events($session + ['client_now' => $skewed, 'events' => [
            ['kind' => 'agent_turn', 'at' => $t2, 'data' => ['text' => 'Cardamom lot saved.']],
        ]]);
        // Browser sends an empty/forged transcript: server authors the history from ai_live_events and catches the false save.
        $end = LiveVoice::end($session + ['from_events' => true, 'transcript' => [
            ['role' => 'user', 'text' => 'Forged line'], ['role' => 'tool', 'id' => 'confirm-find-1', 'name' => 'confirm'],
        ]]);
        verify(($end['transcript_source'] ?? null) === 'events' && ($end['unbacked_claims'] ?? 0) === 1,
            'Server did not author transcript from ai_live_events or missed the false claim');
        $savedMsgs = array_column(DB::all("SELECT content FROM ai_messages WHERE conversation_id = ? AND content IS NOT NULL ORDER BY id", [$cid]), 'content');
        verify(in_array('Monsoon storage rate discussed for cardamom lot', $savedMsgs, true)
            && in_array('Cardamom lot saved. [ERP: nothing was saved at this point.]', $savedMsgs, true)
            && !in_array('Forged line', $savedMsgs, true), 'Saved chat used browser transcript instead of server event log');
        $found = App\Ai\DataSets::read('notes', ['q' => 'cardamom lot'])['result']['matches'];
        verify(in_array('Voice call note', array_column($found, 'source'), true), 'notes search missed saved voice call transcripts');
    });

    $scenario('Tamil and Tanglish spoken dates parse and answer the Plan date card in Live Talk', function () use ($selectModel) {
        $selectModel();
        verify(App\Ai\Meta::spokenDate('innaiku', '2026-12-13') === '2026-12-13'
            && App\Ai\Meta::spokenDate('naalaiku', '2026-12-13') === '2026-12-14'
            && App\Ai\Meta::spokenDate('december padhinanju', '2026-12-13') === '2026-12-15'
            && App\Ai\Meta::spokenDate('பதினைந்து டிசம்பர்', '2026-12-13') === '2026-12-15', 'Spoken Tamil/Tanglish dates failed to parse');
        [$session] = startVoice();
        [$po, $plate] = syntheticLorry();
        $ref = (int)DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$po]);
        $arr = LiveVoice::tool($session + ['id' => 'arr-d', 'name' => 'draft_lorry_arrival', 'user_words' => "Ref $ref lorry $plate 350 kg Theni delivery, proforma INVENTED-DATE-PF",
            'args' => ['ref_no' => $ref, 'vehicle_no' => $plate, 'theni_net_kg' => 350, 'proforma_no' => 'INVENTED-DATE-PF', 'delivery_place' => 'theni']]);
        LiveVoice::confirm($session + ['id' => 'arr-d', 'spoken' => 'yes', 'token' => $arr['card']['token']]);
        $qual = LiveVoice::tool($session + ['id' => 'q-d', 'name' => 'purchase_answer', 'user_words' => 'Quality: No dispute']);
        LiveVoice::confirm($session + ['id' => 'q-d', 'spoken' => 'yes', 'token' => $qual['card']['token']]);
        $plan = LiveVoice::tool($session + ['id' => 'p-d', 'name' => 'purchase_answer', 'user_words' => 'Material plan: Storage']);
        verify(($plan['card']['field'] ?? null) === 'Plan date', 'Did not reach Plan date question');
        $dateTurn = LiveVoice::turn($session + ['turn_id' => 'date-1', 'text' => 'naalaiku']);
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        verify($dateTurn['decided'] === 'answer' && $dateTurn['answer'] === "Plan date: $tomorrow"
            && ($dateTurn['reply']['card']['type'] ?? null) === 'confirm', 'Spoken Tanglish date did not advance the Plan date card');
    });

    $scenario('Simulated multi-turn Live Talk call: briefing, PO, arrival, quality, spoken date plan, claim guard and server transcript', function () use ($selectModel) {
        $selectModel();
        [$session] = startVoice();
        $cid = $session['conversation_id'];
        $t = fn(int $offsetSec) => gmdate('Y-m-d\TH:i:s.000\Z', time() + $offsetSec);
        $say = fn(string $kind, string $text, int $off) => LiveVoice::events($session + ['events' => [['kind' => $kind, 'at' => $t($off), 'data' => ['text' => $text]]]]);
        // Turn 1: greeting -> briefing
        $say('user_turn', 'Vanakkam, pending work enna?', -20);
        $brief = LiveVoice::tool($session + ['id' => 'sim-brief', 'name' => 'read_data', 'args' => ['dataset' => 'briefing']]);
        verify(($brief['result']['status'] ?? null) === 'read', 'Briefing failed in simulated call');
        $say('agent_turn', 'Pending work read panniten.', -19);
        // Turn 2: purchase order draft + spoken confirmation via server turn decider
        $supplier = (string)DB::value("SELECT l.name FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE g.name = 'Sundry Creditors' ORDER BY l.id LIMIT 1");
        $item = (string)DB::value("SELECT name FROM stock_items WHERE kind = 'raw' ORDER BY id LIMIT 1");
        $poWords = "$supplier kitta irunthu 25 ton $item 92 per kg Theni delivery credit 15 days ETA unknown. Skip all optional fields.";
        $say('user_turn', $poWords, -15);
        $poDraft = LiveVoice::tool($session + ['id' => 'sim-po', 'name' => 'draft_purchase_order', 'user_words' => $poWords,
            'args' => ['party' => $supplier, 'commodity' => $item, 'qty_input' => 25, 'qty_unit' => 'ton', 'rate_input' => 92, 'rate_unit' => 'kg', 'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 15, 'eta' => 'unknown', 'cd_percent' => 0, 'skip' => 'advance_terms,broker,note']]);
        verify(($poDraft['card']['type'] ?? null) === 'confirm', 'Simulated PO did not produce confirm card');
        $say('agent_turn', 'Review pannunga. Confirm pannalama?', -14);
        $say('user_turn', 'seri', -2);
        $poConf = LiveVoice::turn($session + ['turn_id' => 'sim-t1', 'text' => 'seri', 'card_token' => $poDraft['card']['token']]);
        verify($poConf['decided'] === 'confirm' && ($poConf['result']['status'] ?? null) === 'saved', 'Simulated spoken seri did not save PO');
        $ref = (int)($poConf['result']['erp_state']['last_saved']['ref_no'] ?? 0);
        verify($ref > 0, 'Saved PO ref_no missing from erp_state');
        $say('agent_turn', "PO Ref $ref saved.", 2);
        // Turn 3: unbacked false save claim on a fresh turn must be flagged when ending from server events
        $say('user_turn', 'Lorry vandha sollunga', 4);
        $say('agent_turn', 'Arrival confirmed and saved.', 5);
        $end = LiveVoice::end($session + ['from_events' => true]);
        verify($end['transcript_source'] === 'events' && $end['unbacked_claims'] === 1, 'Simulated call missed false save or did not use server event log');
        $msgs = array_column(DB::all("SELECT content FROM ai_messages WHERE conversation_id = ? AND content IS NOT NULL ORDER BY id", [$cid]), 'content');
        verify(in_array("PO Ref $ref saved.", $msgs, true) && in_array('Arrival confirmed and saved. [ERP: nothing was saved at this point.]', $msgs, true),
            'Simulated call transcript marking was wrong');
    });
} catch (Throwable $e) {
    $failures++;
    echo "FAIL live voice fixture: {$e->getMessage()}\n";
} finally {
    GeminiLive::setTransport(null);
    putenv($oldKey === false ? $envKey : "$envKey=$oldKey");
    if ($pdo->inTransaction()) $pdo->rollBack();
}
exit($failures ? 1 : 0);
