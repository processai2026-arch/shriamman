<?php
declare(strict_types=1);

/**
 * Create a login on a live install. The password is generated here and written only to a file readable by root,
 * never printed, so it does not end up in terminals, logs or chat. Share it with the person, then delete the file;
 * they change it after the first sign-in.
 *
 *   php scripts/create_user.php <login> "<Full name>" <role> <password-file>
 *   roles: owner, manager, accountant, mill, store
 */
require __DIR__ . '/../src/bootstrap.php';

use App\Core\DB;

[, $login, $name, $role, $file] = array_pad($argv, 5, null);
if (!$login || !$name || !$role || !$file) { fwrite(STDERR, "Usage: php scripts/create_user.php <login> \"<name>\" <role> <password-file>\n"); exit(2); }
if (!in_array($role, ['owner', 'manager', 'accountant', 'mill', 'store', 'sales'], true)) { fwrite(STDERR, "Unknown role $role\n"); exit(2); }
if (!preg_match('/^[a-z0-9._-]{3,40}$/i', $login)) { fwrite(STDERR, "Login: 3-40 letters, digits, dot, dash or underscore\n"); exit(2); }
if (DB::value('SELECT 1 FROM users WHERE lower(login) = lower(?)', [$login])) { fwrite(STDERR, "Login $login already exists\n"); exit(1); }
if (file_exists($file)) { fwrite(STDERR, "$file already exists; choose a new file\n"); exit(1); }

// 16 characters from an alphabet without look-alikes (0/O, 1/l/I)
$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789@#%+';
$pass = '';
for ($i = 0; $i < 16; $i++) $pass .= $alphabet[random_int(0, strlen($alphabet) - 1)];

$old = umask(0077);
file_put_contents($file, "Shri Amman Dhall Mill ERP\nLogin: $login\nPassword: $pass\nChange it after the first sign-in, then delete this file.\n");
umask($old);
chmod($file, 0600);
DB::insert('users', ['name' => $name, 'login' => $login, 'password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'role' => $role]);
echo "Created $login ($role). Password saved in $file (readable by its owner only).\n";
