<?php
declare(strict_types=1);

/**
 * Development data: the real scenario from the client's documents and the explainer videos
 * (Ref 3777 Chennai - Mach Impex, 4 lorries; Bijainagar - Devraj Dulraj settlement). No Aadhaar, PAN or bank numbers.
 * Usage: php scripts/seed_dev.php   (refuses to run when APP_ENV=production)
 *
 * Dev logins: owner, accountant, mill and kynetropo (super_admin). No password is kept in this public file: set
 * SEED_PASSWORD for one password on every dev login, or the script makes a random one per login and prints it once.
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

$users = [['Owner (MD)', 'owner', 'owner'], ['Accountant', 'accountant', 'accountant'],
          ['Mill manager', 'mill', 'mill'], ['Quality controller', 'qc', 'qc'],
          ['Kynetropo support', 'kynetropo', 'super_admin']];
$shared = getenv('SEED_PASSWORD') ?: null;
if ($shared !== null && strlen($shared) < 10) { fwrite(STDERR, "SEED_PASSWORD must be at least 10 characters\n"); exit(1); }
foreach ($users as [$name, $login, $role]) {
    $pass = $shared ?? rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Kx'), '=');
    if ($shared === null) echo "Dev login $login: $pass\n";
    DB::insert('users', ['name' => $name, 'login' => $login, 'password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'role' => $role]);
}
require __DIR__ . '/seed_demo.php';

DB::exec('UPDATE wallet SET balance_inr = 500 WHERE id = 1');
DB::insert('wallet_ledger', ['kind' => 'topup', 'amount_inr' => 500, 'balance_after' => 500, 'note' => 'Dev opening credit']);

