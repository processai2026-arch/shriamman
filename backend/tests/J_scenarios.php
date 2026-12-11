<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Agent;
use App\Ai\LiveVoice;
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
    GeminiLive::setTransport(function (string $method, string $url, array $headers, ?array $payload) use (&$requests, $key, $model, $token): array {
        verify(in_array('x-goog-api-key: ' . $key, $headers, true), 'Google request lacks the API key header');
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
        verify($mask === ['model', 'generationConfig.responseModalities', 'inputAudioTranscription', 'outputAudioTranscription', 'systemInstruction', 'tools'], 'Session constraints are not all locked');
        verify($response === ['token' => $token, 'model' => "models/$model", 'conversation_id' => $cid, 'ws_url' => GeminiLive::WS_URL], 'Unexpected token response fields');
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
        $draft = ['id' => 'draft-1', 'name' => 'draft_purchase_order', 'args' => $args, 'user_words' => 'Skip all optional fields.'];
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
            'user_words' => 'PAN ZZZZZ9000Z, email supplier@example.test, phone 6000000000, skip opening balance.', 'args' => [
            'name' => $party, 'place' => 'Fixture Town', 'gst_status' => 'unregistered',
            'pan' => 'ZZZZZ9000Z', 'email' => 'supplier@example.test', 'phone' => '6000000000', 'skip' => 'opening_balance',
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
        $saved = $confirm('v2', 'Confirm vendor.');
        verify($saved === $confirm('v2', 'confirm vendor'), 'Repeated confirmation returned a different result');
        $ledger = DB::one('SELECT id, pan, email, phone FROM ledgers WHERE name = ?', [$ledgerName]);
        verify($ledger && $ledger['pan'] === 'ZZZZZ9000Z' && $ledger['phone'] === '6000000000'
            && $ledger['email'] === 'supplier@example.test', 'Vendor details did not persist');
        $duplicate = LiveVoice::tool($session + ['id' => 'v3'] + $vendor);
        verify($duplicate['voice_confirmation'] === null && str_contains($duplicate['card']['text'], 'existing supplier ledger'), 'Duplicate supplier could be approved.');
        $itemName = "Invented Talk Urad $party";
        DB::insert('stock_items', ['name' => $itemName, 'kind' => 'raw', 'commodity' => 'urad',
            'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
        $order = ['name' => 'draft_purchase_order', 'user_words' => 'Skip all optional fields.',
            'args' => ['party' => $ledgerName, 'commodity' => $itemName,
            'qty_kg' => 1000, 'rate_input' => 1500, 'payment_terms' => 'credit', 'delivery_place' => 'theni',
            'credit_days' => 10, 'eta' => 'unknown', 'cd_percent' => 0, 'skip' => 'advance_terms,broker,note']];
        $incomplete = LiveVoice::tool($session + ['id' => 'incomplete'] + $order);
        verify($incomplete['voice_confirmation'] === null, 'Draft could be approved without an explicit rate unit');
        refused(fn() => $confirm('incomplete', 'confirm purchase order'), 422, 'confirmation phrase');
        $order['args']['rate_unit'] = 'kg';
        $complete = LiveVoice::tool($session + ['id' => 'complete'] + $order);
        verify($complete['voice_confirmation'] === 'confirm purchase order', 'Complete order has no spoken approval');
        $approved = $confirm('complete', 'Yes.');
        verify($approved['card']['type'] === 'checklist' && $approved == $confirm('complete', 'confirm purchase order'), 'Order approval did not return its checklist');
        $rows = DB::all('SELECT rate_unit, rate_per_kg FROM purchase_orders WHERE party_ledger_id = ?', [$ledger['id']]);
        verify(count($rows) === 1 && $rows[0]['rate_unit'] === 'kg' && (float)$rows[0]['rate_per_kg'] === 1500.0, 'Purchase was duplicated or the agreed rate unit changed');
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
} catch (Throwable $e) {
    $failures++;
    echo "FAIL live voice fixture: {$e->getMessage()}\n";
} finally {
    GeminiLive::setTransport(null);
    putenv($oldKey === false ? $envKey : "$envKey=$oldKey");
    if ($pdo->inTransaction()) $pdo->rollBack();
}
exit($failures ? 1 : 0);
