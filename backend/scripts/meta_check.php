<?php
declare(strict_types=1);

// Checks the Kynetropo Agent metadata after an edit (src/Ai/Metadata/*.json): php scripts/meta_check.php
// It needs no database. backend/tests/Agent_scenarios.php runs the same check with the database tests.
require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Agent;
use App\Ai\Meta;

$problems = Meta::check();
if ($problems) {
    fwrite(STDERR, "Agent metadata has problems:\n - " . implode("\n - ", $problems) . "\n");
    exit(1);
}
$tools = Agent::tools();
printf("Agent metadata OK (version %s): %d tools, %d readable datasets, %d KB of tool schema.\n",
    Meta::version(), count($tools), count(Meta::datasets()), intdiv(strlen(json_encode($tools)), 1024));
