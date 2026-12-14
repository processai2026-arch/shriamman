<?php
declare(strict_types=1);

/**
 * What happened in recent Live Talk calls, from ai_live_events: turns, tool calls, confirmations, refusals,
 * interruptions, reconnects and errors, every "saved" the agent said with nothing saved (claim_unbacked), and every
 * confirmed card whose quantity, rate or weight was not in the user's words (heard versus recorded). Read-only.
 * Usage: php scripts/live_report.php [days=7]   or   php scripts/live_report.php <session uuid>
 *        php scripts/live_report.php 7 --cases   draft eval cases from real calls: each user turn and the tool call it
 *        led to, text already masked, as JSON for tests/eval/agent_utterances.json. Review every one before adding it.
 */
require __DIR__ . '/../src/bootstrap.php';

use App\Core\DB;

$arg = $argv[1] ?? '7';
if (in_array('--cases', $argv, true)) {
    $events = DB::all("SELECT e.session_id, e.kind, e.data FROM ai_live_events e JOIN ai_live_sessions s ON s.id = e.session_id
        WHERE s.started_at > now() - make_interval(days => ?) AND e.kind IN ('user_turn', 'tool_call')
        ORDER BY e.session_id, COALESCE(e.seq, (e.data->>'client_seq')::bigint, e.id), e.id", [max(1, (int)$arg)]);
    $cases = [];
    $said = null;
    foreach ($events as $e) {
        $d = json_decode($e['data'], true) ?: [];
        if ($e['kind'] === 'user_turn') { $said = ['text' => (string)($d['text'] ?? ''), 'session' => $e['session_id']]; continue; }
        if ($said === null || $said['session'] !== $e['session_id'] || trim($said['text']) === '' || ($d['name'] ?? '') === 'purchase_answer') continue;
        $lang = preg_match('/\p{Tamil}/u', $said['text']) ? 'ta' : (preg_match('/\b(enna|evlo|irukku|pannunga|vandh|kudu|illa|sollunga|vaang)/i', $said['text']) ? 'tanglish' : 'en');
        $cases[] = ['id' => 'live-' . substr(md5($said['text']), 0, 8), 'lang' => $lang, 'state' => 'none', 'say' => $said['text'],
            'expect' => ['tool' => $d['name']], 'needs_review' => true, 'from' => 'Live call ' . substr($said['session'], 0, 8) . ', verify state and expected tool manually'];
        $said = null;
    }
    echo json_encode(array_values(array_column($cases, null, 'id')), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}
$uuid = preg_match('/^[0-9a-f-]{36}$/', $arg) ? $arg : null;
$sessions = $uuid
    ? DB::all('SELECT s.id, s.started_at, s.ended_at, s.user_role, s.conversation_id FROM ai_live_sessions s WHERE s.id = ?', [$uuid])
    : DB::all("SELECT s.id, s.started_at, s.ended_at, s.user_role, s.conversation_id FROM ai_live_sessions s
        WHERE s.purpose = 'talk' AND s.started_at > now() - make_interval(days => ?) ORDER BY s.started_at", [max(1, (int)$arg)]);
$totals = [];
foreach ($sessions as $s) {
    $events = DB::all('SELECT kind, data, at FROM ai_live_events WHERE session_id = ? ORDER BY id', [$s['id']]);
    $counts = array_count_values(array_column($events, 'kind'));
    foreach ($counts as $k => $n) $totals[$k] = ($totals[$k] ?? 0) + $n;
    $minutes = $s['ended_at'] ? round((strtotime($s['ended_at']) - strtotime($s['started_at'])) / 60, 1) : 'open';
    echo "\n== {$s['started_at']} · {$s['user_role']} · chat {$s['conversation_id']} · $minutes min · session {$s['id']}\n";
    if (!$events) { echo "   (no events recorded: a call from before the event log)\n"; continue; }
    ksort($counts);
    echo '   ' . implode(', ', array_map(fn($k, $n) => "$k $n", array_keys($counts), $counts)) . "\n";
    foreach ($events as $e) {
        $d = json_decode($e['data'], true) ?: [];
        $line = match ($e['kind']) {
            'claim_unbacked' => "SAID WITHOUT A SAVE ({$d['kind']}): " . implode(' ', $d['claims'] ?? []),
            'refusal' => 'Refused: ' . ($d['message'] ?? ''),
            'error' => 'Error: ' . ($d['message'] ?? ('connection closed ' . ($d['close_code'] ?? '?') . ' ' . ($d['reason'] ?? ''))),
            'confirm' => !empty($d['unheard']) ? "Confirmed with figures not heard ({$d['action']}): " . implode(', ', $d['unheard']) : null,
            default => null,
        };
        if ($line !== null) echo '   ' . substr($e['at'], 11, 8) . " $line\n";
    }
}
$confirms = (int)($totals['confirm'] ?? 0);
$unheard = $uuid ? null : (int)DB::value("SELECT count(*) FROM ai_live_events e JOIN ai_live_sessions s ON s.id = e.session_id
    WHERE e.kind = 'confirm' AND jsonb_array_length(COALESCE(e.data->'unheard', '[]')) > 0 AND s.started_at > now() - make_interval(days => ?)", [max(1, (int)$arg)]);
echo "\n== " . count($sessions) . " calls. Confirmations $confirms; said saved without a save " . (int)($totals['claim_unbacked'] ?? 0)
    . '; refusals ' . (int)($totals['refusal'] ?? 0) . '; interruptions ' . (int)($totals['interrupted'] ?? 0)
    . '; turns ended by the 3 s fallback ' . (int)($totals['turn_fallback'] ?? 0)
    . ($unheard !== null ? "; confirmed with figures not heard $unheard" : '') . ".\n";
