<?php
declare(strict_types=1);

/**
 * Jobs worker. Run every 5 minutes:
 *   Linux cron:  *\/5 * * * * php /srv/amman/backend/scripts/worker.php
 *   Windows:     Task Scheduler, every 5 minutes: php.exe <path>\backend\scripts\worker.php
 * Flags: --now=YYYY-MM-DDTHH:MM to test a time of day.
 */
require __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Jobs\Automations;

$now = null;
foreach ($argv as $a) if (str_starts_with($a, '--now=')) $now = new DateTimeImmutable(substr($a, 6));
Auth::actAs('owner');
$res = Automations::runDue($now);
$res['emails_sent'] = \App\Core\Mailer::flush();
$res['whatsapp_sent'] = \App\Core\WhatsApp::flush();
echo date('c') . ' ' . json_encode($res, JSON_UNESCAPED_UNICODE) . PHP_EOL;
