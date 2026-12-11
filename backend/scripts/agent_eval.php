<?php
declare(strict_types=1);

// Scores the configured chat model on real sentences (tests/eval/agent_utterances.json).
//   php scripts/agent_eval.php            every case against the agent_chat route (needs an AI key; the cases are synthetic)
//   php scripts/agent_eval.php --check    only check that the cases still fit the metadata, with no AI call
//   php scripts/agent_eval.php --case=ID  one case
// Model calls run inside a transaction that is rolled back, so the eval leaves no logs or wallet charges.
require __DIR__ . '/../src/bootstrap.php';

use App\Ai\AgentEval;
use App\Core\Auth;
use App\Core\DB;

$opts = getopt('', ['check', 'case:', 'login:']);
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
    $report = AgentEval::run($set, $opts['case'] ?? null);
} finally {
    $pdo->rollBack();
}
foreach ($report['results'] as $r) {
    echo ($r['pass'] ? 'PASS' : 'FAIL') . " {$r['id']} [{$r['lang']}] {$r['model']} → {$r['got']}" . ($r['pass'] ? '' : " · {$r['why']}") . "\n";
}
$total = count($report['results']);
printf("\n%d of %d passed (%d%%).\n", $report['passed'], $total, $total ? intdiv(100 * $report['passed'], $total) : 0);
exit($report['failed'] ? 1 : 0);
