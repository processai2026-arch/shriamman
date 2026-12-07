<?php
declare(strict_types=1);

/**
 * Development data: the real scenario from the client's documents and the explainer videos
 * (Ref 3777 Chennai - Mach Impex, 4 lorries; Bijainagar - Devraj Dulraj settlement). No Aadhaar, PAN or bank numbers.
 * Usage: php scripts/seed_dev.php   (refuses to run when APP_ENV=production)
 *
 * Dev logins (local test values only):
 *   owner / Amman@2026      accountant / Accounts@2026      mill / Mill@2026      kynetropo / Kyn@2026 (super_admin)
 */
require __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Core\DB;
use App\Domain\Books;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\Stock;

if (env('APP_ENV') === 'production') { fwrite(STDERR, "Refusing to seed a production database\n"); exit(1); }
if (DB::value('SELECT COUNT(*) FROM users') > 0) { echo "Already seeded (users exist). Drop and re-create the database to seed again.\n"; exit(0); }

$users = [['Owner (MD)', 'owner', 'Amman@2026', 'owner'], ['Accountant', 'accountant', 'Accounts@2026', 'accountant'],
          ['Mill manager', 'mill', 'Mill@2026', 'mill'], ['Kynetropo support', 'kynetropo', 'Kyn@2026', 'super_admin']];
foreach ($users as [$name, $login, $pass, $role]) {
    DB::insert('users', ['name' => $name, 'login' => $login, 'password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'role' => $role]);
}
require __DIR__ . '/seed_demo.php';

DB::exec('UPDATE wallet SET balance_inr = 500 WHERE id = 1');
DB::insert('wallet_ledger', ['kind' => 'topup', 'amount_inr' => 500, 'balance_after' => 500, 'note' => 'Dev opening credit']);

