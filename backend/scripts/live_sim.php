#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Multi-turn simulated-user Live Talk harness.
 * Runs a full realistic spoken workflow (briefing -> PO -> heard check -> spoken "seri" confirm ->
 * arrival -> quality -> spoken Tanglish date plan -> false-claim guard -> server-authored transcript)
 * inside a rolled-back database transaction, so it leaves no test records or wallet charges behind.
 *
 * Usage: php backend/scripts/live_sim.php
 */
require __DIR__ . '/../src/bootstrap.php';

use App\Ai\LiveVoice;
use App\Ai\Meta;
use App\Ai\Providers\GeminiLive;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Rules;

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();

$pass = 0;
$fail = 0;
$step = static function (string $label, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) {
        $pass++;
        echo "PASS  $label\n";
    } else {
        $fail++;
        echo "FAIL  $label" . ($detail ? ": $detail" : '') . "\n";
    }
};

GeminiLive::setTransport(static fn(string $method, string $url, array $headers, ?array $body): array => $method === 'POST'
    ? ['name' => 'auth_tokens/live-sim-' . bin2hex(random_bytes(4))]
    : ['models' => [['name' => 'models/gemini-4-live', 'displayName' => 'Gemini 4 Live', 'inputTokenLimit' => 131072, 'supportedGenerationMethods' => ['bidiGenerateContent']]]]);

try {
    DB::exec("UPDATE rules SET value = 'true' WHERE key = 'live_voice_enabled'");
    Rules::forget();
    $provider = DB::value("SELECT id FROM ai_providers WHERE key = 'gemini' LIMIT 1");
    if (!$provider) throw new RuntimeException('No gemini provider seeded.');
    $modelId = (int)DB::value("INSERT INTO ai_models (provider_id, model_id, label, context_tokens, audio, tools, is_free_tier, is_active)
        VALUES (?, 'gemini-4-live', 'Gemini 4 Live', 131072, true, true, true, true)
        ON CONFLICT (provider_id, model_id) DO UPDATE SET audio = true, tools = true, is_active = true RETURNING id", [$provider]);
    DB::exec("UPDATE ai_routes SET model_ids = ? WHERE task = 'voice_live'", [DB::arr([$modelId])]);
    $encKey = App\Core\Fmt::crypt(json_encode(['live-sim-fake-key']));
    DB::exec('UPDATE ai_providers SET api_keys_enc = ?, is_active = true WHERE id = ?', [$encKey, $provider]);
    DB::exec('UPDATE wallet SET balance_inr = GREATEST(balance_inr, 500), low_alert_inr = 0 WHERE id = 1');

    $sid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
    $started = LiveVoice::start(['session_id' => $sid]);
    $session = ['session_id' => $sid, 'conversation_id' => $started['conversation_id']];
    $step('Start Live Talk session', !empty($started['token']) && ($started['listening'] ?? null) === 'auto');

    $t = static fn(int $off) => gmdate('Y-m-d\TH:i:s.000\Z', time() + $off);
    $say = static fn(string $kind, string $text, int $off) => LiveVoice::events($session + ['events' => [['kind' => $kind, 'at' => $t($off), 'data' => ['text' => $text]]]]);

    // 1. Greeting briefing
    $say('user_turn', 'Vanakkam, pending work enna?', -30);
    $brief = LiveVoice::tool($session + ['id' => 'sim-1', 'name' => 'read_data', 'args' => ['dataset' => 'briefing']]);
    $step('Greeting reads briefing', ($brief['result']['status'] ?? null) === 'read');
    $say('agent_turn', 'Pending work paathuten.', -29);

    // 2. PO creation + spoken "seri" confirmation via server turn decider
    $supplier = (string)(DB::value("SELECT l.name FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE g.name = 'Sundry Creditors' ORDER BY l.id LIMIT 1")
        ?: throw new RuntimeException('No supplier ledger found.'));
    $item = (string)(DB::value("SELECT name FROM stock_items WHERE kind = 'raw' ORDER BY id LIMIT 1")
        ?: throw new RuntimeException('No raw stock item found.'));
    $utterance = "$supplier 25 ton $item 92 per kg Theni delivery credit 15 days ETA unknown. Skip all optional fields.";
    $say('user_turn', $utterance, -25);
    $po = LiveVoice::tool($session + ['id' => 'sim-2', 'name' => 'draft_purchase_order', 'user_words' => $utterance,
        'args' => ['party' => $supplier, 'commodity' => $item, 'qty_input' => 25, 'qty_unit' => 'ton', 'rate_input' => 92, 'rate_unit' => 'kg',
            'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 15, 'eta' => 'unknown', 'cd_percent' => 0, 'skip' => 'advance_terms,broker,note']]);
    $step('PO draft returns confirm card', ($po['card']['type'] ?? null) === 'confirm' && ($po['result']['status'] ?? null) === 'awaiting_confirmation');
    $say('agent_turn', 'Details screen la irukku, confirm pannalama?', -24);

    $say('user_turn', 'seri', -2);
    $poConfirm = LiveVoice::turn($session + ['turn_id' => 'sim-t2', 'text' => 'seri', 'card_token' => $po['card']['token']]);
    $ref = (int)($poConfirm['result']['erp_state']['last_saved']['ref_no'] ?? 0);
    $step('Spoken "seri" confirms PO through server decider', $poConfirm['decided'] === 'confirm' && $ref > 0, "ref=$ref");
    $say('agent_turn', "PO Ref $ref saved.", 2);

    // 3. Lorry arrival (H9: unheard proforma rejected first, then spoken proforma accepted) -> quality -> Tanglish date plan
    $plate = 'TN30SIM9999';
    $say('user_turn', "Ref $ref lorry $plate 24800 kg Theni", 4);
    $unheardArr = LiveVoice::tool($session + ['id' => 'sim-3-unheard', 'name' => 'draft_lorry_arrival',
        'user_words' => "Ref $ref lorry $plate 24800 kg Theni delivery",
        'args' => ['ref_no' => $ref, 'vehicle_no' => $plate, 'theni_net_kg' => 24800, 'proforma_no' => 'INVENTED-UNHEARD-PF', 'delivery_place' => 'theni']]);
    $step('Unheard invented proforma is NOT silently accepted into a confirm card',
        ($unheardArr['card']['type'] ?? null) !== 'confirm'
        && in_array('Proforma invoice number', $unheardArr['result']['not_heard'] ?? [], true));

    $pf = 'SIM-PF-999';
    $say('user_turn', "Proforma $pf, Ref $ref lorry $plate 24800 kg Theni delivery", 5);
    $arr = LiveVoice::tool($session + ['id' => 'sim-3', 'name' => 'draft_lorry_arrival',
        'user_words' => "Proforma $pf, Ref $ref lorry $plate 24800 kg Theni delivery",
        'args' => ['ref_no' => $ref, 'vehicle_no' => $plate, 'theni_net_kg' => 24800, 'proforma_no' => $pf, 'delivery_place' => 'theni']]);
    $arrConf = LiveVoice::turn($session + ['turn_id' => 'sim-t3', 'text' => 'yes please', 'card_token' => $arr['card']['token']]);
    $step('Arrival saved and offers quality follow-up', ($arrConf['result']['status'] ?? null) === 'saved' && isset($arrConf['result']['follow_up']));

    $q = LiveVoice::tool($session + ['id' => 'sim-4', 'name' => 'purchase_answer', 'user_words' => 'Quality: No dispute']);
    $qConf = LiveVoice::turn($session + ['turn_id' => 'sim-t4', 'text' => 'ok', 'card_token' => $q['card']['token']]);
    $step('Quality no-dispute confirmed', ($qConf['result']['status'] ?? null) === 'saved');

    $p = LiveVoice::tool($session + ['id' => 'sim-5', 'name' => 'purchase_answer', 'user_words' => 'Material plan: Storage']);
    $dateTurn = LiveVoice::turn($session + ['turn_id' => 'sim-t5', 'text' => 'naalaiku']);
    $step('Spoken Tanglish "naalaiku" answers Plan date card', $dateTurn['decided'] === 'answer' && str_ends_with((string)($dateTurn['answer'] ?? ''), Meta::spokenDate('naalaiku')));

    // 4. False save claim detection + server-authored transcript from ai_live_events
    $say('user_turn', 'Payment pottacha?', 6);
    $say('agent_turn', 'Payment confirmed and saved.', 8);
    $end = LiveVoice::end($session + ['from_events' => true]);
    $step('Server authors transcript from ai_live_events & catches unbacked save', ($end['transcript_source'] ?? null) === 'events' && ($end['unbacked_claims'] ?? 0) === 1);

    echo "\nLive simulation: $pass passed, $fail failed (rolled back cleanly).\n";
} finally {
    GeminiLive::setTransport(null);
    if ($pdo->inTransaction()) $pdo->rollBack();
}
exit($fail ? 1 : 0);
