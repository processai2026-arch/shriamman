<?php
declare(strict_types=1);

// Applies database/migrations/*.sql in name order, each once, each in its own transaction.
// Usage: php scripts/migrate.php [--status]
require __DIR__ . '/../src/bootstrap.php';

use App\Core\DB;

$pdo = DB::pdo();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now())');
$done = array_flip(array_column(DB::all('SELECT name FROM schema_migrations'), 'name'));
$files = glob(dirname(APP_ROOT) . '/database/migrations/*.sql');
sort($files);

if (in_array('--status', $argv, true)) {
    foreach ($files as $f) echo (isset($done[basename($f)]) ? '[x] ' : '[ ] ') . basename($f) . PHP_EOL;
    exit(0);
}

$applied = 0;
foreach ($files as $file) {
    $name = basename($file);
    if (isset($done[$name])) continue;
    $sql = file_get_contents($file);
    $pdo->beginTransaction();
    try {
        $pdo->exec($sql);
        DB::exec('INSERT INTO schema_migrations (name) VALUES (?)', [$name]);
        $pdo->commit();
        echo "applied $name\n";
        $applied++;
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, "FAILED $name: " . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
echo $applied ? "done ($applied)\n" : "nothing to apply\n";
