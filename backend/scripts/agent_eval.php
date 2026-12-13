<?php
declare(strict_types=1);

// Scores the configured chat model on real sentences (tests/eval/agent_utterances.json).
//   php scripts/agent_eval.php            every case against the agent_chat route (needs an AI key; the cases are synthetic)
//   php scripts/agent_eval.php --check    only check that the cases still fit the metadata, with no AI call
//   php scripts/agent_eval.php --case=ID  one case
//   php scripts/agent_eval.php --model=gemini-3.8-flash --repeat=5   pinned to one model (no fallback), each case 5 times: a rate, not one pass
// Model calls run inside a transaction that is rolled back, so the eval leaves no logs or wallet charges.
require __DIR__ . '/../src/bootstrap.php';

use App\Ai\AgentEval;
use App\Core\Auth;
use App\Core\DB;

$opts = getopt('', ['check', 'case:', 'login:', 'model:', 'repeat:']);
$set = AgentEval::load();
if ($problems = AgentEval::validate($set)) {
    fwrite(STDERR, "Eval cases do not fit the metadata:\n - " . implode("\n - ", $problems) . "\n");
    exit(1);
}
if (isset($opts['check'])) {
    echo 'Eval cases OK: ' . count($set['cases']) . " cases.\n";
    exit(0);
}
Auth::actAs($opts['login'] ?? 'owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
try {
    $report = AgentEval::run($set, $opts['case'] ?? null, $opts['model'] ?? null, max(1, (int)($opts['repeat'] ?? 1)));
} finally {
    $pdo->rollBack();
}
foreach ($report['results'] as $r) {
    echo ($r['pass'] ? 'PASS' : 'FAIL') . " {$r['id']} #{$r['run']} [{$r['lang']}] {$r['model']}" . ($r['fallback'] ? ' (fallback)' : '') . " → {$r['got']}"
        . ($r['pass'] ? '' : " · {$r['why']}") . "\n";
}
$total = count($report['results']);
if (isset($opts['case']) && $total === 0) {
    fwrite(STDERR, "No eval case matched --case={$opts['case']}\n");
    exit(2);
}
printf("\n%d of %d passed (%d%%).\n", $report['passed'], $total, $total ? intdiv(100 * $report['passed'], $total) : 0);
// The rate per language, and per case when repeated: a case that passes 3 of 5 is unreliable, not passing.
$by = fn(string $key) => array_reduce($report['results'], function ($acc, $r) use ($key) {
    $acc[$r[$key]] ??= [0, 0];
    $acc[$r[$key]][0] += $r['pass'] ? 1 : 0;
    $acc[$r[$key]][1]++;
    return $acc;
}, []);
foreach ($by('lang') as $lang => [$ok, $n]) printf("  %-9s %d of %d (%d%%)\n", $lang, $ok, $n, intdiv(100 * $ok, $n));
if (max(1, (int)($opts['repeat'] ?? 1)) > 1) foreach ($by('id') as $id => [$ok, $n]) if ($ok > 0 && $ok < $n) echo "  unreliable: $id passed $ok of $n\n";
$fallbacks = count(array_filter($report['results'], fn($r) => $r['fallback']));
if ($fallbacks) echo "  $fallbacks answers came from a fallback model: pin one with --model for a fair rate.\n";
exit($report['failed'] ? 1 : 0);
