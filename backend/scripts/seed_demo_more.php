<?php
declare(strict_types=1);

/**
 * Part two of the demo data (run from seed_demo.php, which defines $ledger, $item, $bank, $faq, $nadu, $dal ... ).
 * Adds the rest of a normal month: two more deals (one open with an arriving lorry, one draft), an old settled deal,
 * two more milling batches (one done, one running), a repack, sales invoices across Tamil Nadu, Karnataka and Kerala,
 * buyer receipts, mill expenses, a bank statement to reconcile, the automatic notifications and three sample agent chats.
 */

use App\Core\Auth;
use App\Core\DB;
use App\Domain\Bank;
use App\Domain\Books;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\Sales;
use App\Domain\Stock;
use App\Jobs\Automations;

$id = fn(string $name) => (int)DB::value('SELECT id FROM ledgers WHERE name = ?', [$name]);
$noor = $id('Chennai - Noor Trading Inc');
$vn = $id('Vne - VN Traders');
$sidesh = $id('Sidesh');
$cash = $id('Cash');
$dena = $id('Aranthangi - Dena Dhall Mill');
$mary = $id('Alangudi - Mary Dhall Mills');
$okt = $id('Bangalore - OK Traders');
$deccan = $id('Bangalore - Deccan Trading Co');
$ayisha = $id('Pappinisseri - Ayisha Arikkada');
DB::exec("UPDATE ledgers SET state_name = 'Karnataka', gstin = '29AAKFO1234C1Z5' WHERE id = ?", [$okt]);
DB::exec("UPDATE ledgers SET state_name = 'Karnataka' WHERE id = ?", [$deccan]);
DB::exec("UPDATE ledgers SET state_name = 'Kerala' WHERE id = ?", [$ayisha]);
DB::exec("UPDATE ledgers SET gstin = '33AAGFD7788K1Z2', phone = '9842012345' WHERE id = ?", [$dena]);
DB::exec("UPDATE ledgers SET phone = '9443011122' WHERE id = ?", [$mary]);
DB::exec("UPDATE ledgers SET gstin = '33AAHFN5521Q1Z9', phone = '9840055511' WHERE id = ?", [$noor]);
$at = fn(string $table, int $rowId, array $cols) => DB::update($table, $rowId, $cols);

// ── An old deal, fully settled: Bijainagar - Devraj Dulraj, Ref 3741, 10 t Nadu @ ₹121 ───────────────────────────
DB::exec("SELECT setval('purchase_ref_seq', 3740)");
$old = Purchase::create(['party_ledger_id' => $devraj, 'broker_ledger_id' => $sidesh, 'item_id' => $nadu, 'qty_kg' => 10000, 'rate_input' => 121, 'rate_unit' => 'kg',
    'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 15, 'cd_percent' => 0, 'order_date' => '2026-10-28'], 'form');
Purchase::setChecklist((int)$old['id'], null, null);
$l = Loads::create((int)$old['id'], ['vehicle_no' => 'TN60AA1650'], 'import');
$at('loads', (int)$l['id'], ['bill_no' => '1102', 'bill_date' => '2026-10-30', 'bags' => 200, 'origin_net_kg' => 10000, 'theni_net_kg' => 9990,
    'origin_at' => '2026-10-30 07:30', 'theni_at' => '2026-11-01 11:15', 'bill_rate_per_kg' => 121, 'bill_amount' => 1210000]);
Loads::crossCheck((int)$l['id']);
foreach (DB::all("SELECT id FROM exceptions WHERE load_id = ? AND status = 'open'", [$l['id']]) as $e) {
    Loads::decide((int)$e['id'], 'no', null, 'Opening records reviewed by the owner');
}
Loads::approve((int)$l['id'], 'Opening purchase checked by the owner', 'import');
DB::tx(fn() => Books::post(['type' => 'Payment', 'date' => '2026-11-12', 'party_ledger_id' => $devraj, 'po_id' => $old['id'], 'narration' => 'RTGS ICICR42026111200411820'],
    [[$devraj, 1210000, 'agst', '1102'], [$bank, -1210000]]));
DB::exec("UPDATE purchase_orders SET status = 'settled', order_date = '2026-10-28' WHERE id = ?", [$old['id']]);

// ── Ref 3778: Chennai - Noor Trading Inc, 60 t FAQ @ ₹91.20, Theni delivery, against LR, broker SMI ─────────────────
DB::exec("SELECT setval('purchase_ref_seq', 3777)");
$po3 = Purchase::create(['party_ledger_id' => $noor, 'broker_ledger_id' => $smi, 'item_id' => $faq, 'qty_kg' => 60000, 'rate_input' => 9120, 'rate_unit' => 'qtl',
    'delivery_place' => 'theni', 'payment_terms' => 'against_lr', 'cd_percent' => 1, 'order_date' => '2026-12-01',
    'note' => 'Two lorries this week, two next week. Broker SMI to send LR copies on WhatsApp.'], 'form');
DB::exec("UPDATE purchase_orders SET order_date = '2026-12-01' WHERE id = ?", [$po3['id']]);
Purchase::setChecklist((int)$po3['id'], null, null);
$l = Loads::create((int)$po3['id'], ['vehicle_no' => 'TN58AX4410'], 'import');
$at('loads', (int)$l['id'], ['bill_no' => 'NT/884', 'bill_date' => '2026-12-02', 'bags' => 600, 'origin_net_kg' => 30010, 'theni_net_kg' => 29980,
    'origin_at' => '2026-12-02 08:40', 'theni_at' => '2026-12-03 06:55', 'bill_rate_per_kg' => 91.20, 'bill_amount' => round(30010 * 91.20, 2), 'lr_no' => '512']);
Loads::crossCheck((int)$l['id']);
foreach (DB::all("SELECT id FROM exceptions WHERE load_id = ? AND status = 'open'", [$l['id']]) as $e) {
    Loads::decide((int)$e['id'], 'no', null, 'Checked by owner on the call');
}
Loads::approve((int)$l['id'], 'Opening purchase checked by the owner', 'import');
DB::tx(fn() => Books::post(['type' => 'Payment', 'date' => '2026-12-03', 'party_ledger_id' => $noor, 'po_id' => $po3['id'], 'narration' => 'RTGS against LR 512'],
    [[$noor, 2700000, 'agst', 'NT/884'], [$bank, -2700000]]));
// The second lorry is on the road: nothing read yet.
Loads::create((int)$po3['id'], ['vehicle_no' => 'TN58BE2271'], 'import');

// ── Ref 3779: Vne - VN Traders, 40 t Nadu @ ₹118.50, still a draft (rate not confirmed) ─────────────────────────────
$po4 = Purchase::create(['party_ledger_id' => $vn, 'item_id' => $nadu, 'qty_kg' => 40000, 'rate_input' => 118.50, 'rate_unit' => 'kg',
    'delivery_place' => 'spot', 'spot_location' => 'Villupuram', 'payment_terms' => 'advance', 'cd_percent' => 0, 'order_date' => '2026-12-05',
    'note' => 'Rate to confirm after sample. Draft from a voice note.'], 'voice');
DB::exec("UPDATE purchase_orders SET status = 'draft', order_date = '2026-12-05' WHERE id = ?", [$po4['id']]);
DB::exec("SELECT setval('purchase_ref_seq', (SELECT MAX(ref_no) FROM purchase_orders))");

// ── Milling: a finished Nadu batch and a FAQ batch on the machines now ─────────────────────────────────────────────
$b2 = Stock::startMilling(['input_item_id' => $nadu, 'input_kg' => 20000, 'expected_dal_pct' => 76], 'import');
Stock::finishMilling((int)$b2['id'], ['dal' => 15400, 'split' => 2500, 'husk' => 1200, 'kurunai' => 500, 'dust' => 250, 'loss' => 150], 'import');
DB::exec("UPDATE milling_batches SET started_at = '2026-12-02 06:00+05:30', ended_at = '2026-12-03 18:30+05:30' WHERE id = ?", [$b2['id']]);
$b3 = Stock::startMilling(['input_item_id' => $faq, 'input_kg' => 25000, 'expected_dal_pct' => 77], 'screen');
DB::exec("UPDATE milling_batches SET started_at = now() - interval '9 hours', expected_end = now() + interval '15 hours' WHERE id = ?", [$b3['id']]);
DB::exec("UPDATE exceptions SET status = 'yes', decision_note = 'Accepted' WHERE kind = 'yield' AND status = 'open'");

// 100 bags of plain dal packed as Dolphin for the Bangalore buyers.
Stock::repack($dal, 100, $dolphin50, 'screen');

// ── Sales across the week ─────────────────────────────────────────────────────────────────────────────────────────────
$inv = [];
foreach ([
    [$dena, '2026-12-01', 'TN55K7766', [[$dal, 200, 118.00]]],
    [$mary, '2026-12-02', 'TN55AL2010', [[$dal, 100, 119.00], [$split, 20, 96.00]]],
    [$okt, '2026-12-03', 'KA01AF5521', [[$dolphin50, 60, 121.50]]],
    [$deccan, '2026-12-04', 'KA05MN3307', [[$dal, 80, 120.00], [$husk, 30, 22.00]]],
    [$ayisha, '2026-12-05', 'KL13Z4400', [[$split, 40, 95.00], [$kurunai, 10, 48.00]]],
    [$dena, '2026-12-06', 'TN55K7766', [[$dal, 120, 118.50]]],
] as [$party, $date, $lorry, $lines]) {
    $inv[] = Sales::create(['party_ledger_id' => $party, 'date' => $date, 'vehicle_no' => $lorry,
        'lines' => array_map(fn($x) => ['item_id' => $x[0], 'bags' => $x[1], 'rate_per_kg' => $x[2]], $lines)], 'import');
}
// Buyers paying: Dena in full for the first bill, Mary part of hers.
Sales::receipt(['party_ledger_id' => $dena, 'bank_ledger_id' => $bank, 'amount' => (float)$inv[0]['total'], 'date' => '2026-12-04', 'agst_ref' => (string)$inv[0]['invoice_no'], 'narration' => 'NEFT DENA DHALL MILL']);
Sales::receipt(['party_ledger_id' => $mary, 'bank_ledger_id' => $bank, 'amount' => 400000, 'date' => '2026-12-05', 'agst_ref' => (string)$inv[1]['invoice_no'], 'narration' => 'RTGS MARY DHALL MILLS part']);

// ── Mill expenses ────────────────────────────────────────────────────────────────────────────────────────────────────
foreach ([
    ['Electricity Charges', 'Indirect Expenses', $bank, 86420, '2026-12-01', 'TNEB HT service Nov'],
    ['Wages - mill labour', 'Direct Expenses', $cash, 142000, '2026-12-06', 'Weekly wages, 38 workers'],
    ['Diesel & generator', 'Direct Expenses', $cash, 18600, '2026-12-03', 'Diesel 200 L for generator'],
    ['Loading & unloading', 'Direct Expenses', $cash, 9800, '2026-12-03', 'Unloading TN58AX4410, 600 bags'],
    ['Packing materials', 'Direct Expenses', $bank, 54000, '2026-12-02', 'Printed Dolphin bags 1,000 nos'],
] as [$name, $grp, $from, $amt, $date, $note]) {
    $exp = Books::ledgerId($name, $grp);
    DB::tx(fn() => Books::post(['type' => 'Payment', 'date' => $date, 'narration' => $note], [[$exp, $amt], [$from, -$amt]]));
}
DB::exec('UPDATE ledgers SET opening_balance = 250000 WHERE id = ?', [$cash]);
DB::exec("UPDATE ledgers SET opening_balance = -250000 + opening_balance WHERE name = 'Proprietor Capital'");

// ── The bank statement for the week: most lines already in the books, a few to post ───────────────────────────────────
try {
    Bank::import($bank, [
        ['date' => '2026-12-01', 'description' => 'TNEB HT BILL PAYMENT', 'ref' => 'TNEB1201', 'debit' => 86420, 'credit' => ''],
        ['date' => '2026-12-02', 'description' => 'NEFT DR SRI VINAYAGA PRINTERS', 'ref' => 'N33612', 'debit' => 54000, 'credit' => ''],
        ['date' => '2026-12-03', 'description' => 'RTGS DR NOOR TRADING INC', 'ref' => 'ICICR42026120300918', 'debit' => 2700000, 'credit' => ''],
        ['date' => '2026-12-04', 'description' => 'NEFT CR DENA DHALL MILL', 'ref' => 'SBIN0042', 'debit' => '', 'credit' => (float)$inv[0]['total']],
        ['date' => '2026-12-05', 'description' => 'RTGS CR MARY DHALL MILLS', 'ref' => 'IOBA0991', 'debit' => '', 'credit' => 400000],
        ['date' => '2026-12-06', 'description' => 'NEFT CR OK TRADERS BANGALORE', 'ref' => 'HDFC77120', 'debit' => '', 'credit' => 250000],
        ['date' => '2026-12-06', 'description' => 'SMS ALERT CHARGES', 'ref' => 'CHG1206', 'debit' => 59, 'credit' => ''],
        ['date' => '2026-12-06', 'description' => 'IMPS DR KARUR LORRY OWNER FREIGHT', 'ref' => 'IMPS5521', 'debit' => 57000, 'credit' => ''],
    ]);
} catch (\Throwable $e) { echo "Bank statement skipped: {$e->getMessage()}\n"; }

// ── Notifications from the automatic checks ───────────────────────────────────────────────────────────────────────────
try {
    Automations::poWatch();
    Automations::morning(new \DateTimeImmutable('now'));
    Automations::evening(new \DateTimeImmutable('2026-12-03 20:00'));
} catch (\Throwable $e) { echo "Notifications skipped: {$e->getMessage()}\n"; }
DB::insert('notifications', ['role' => 'owner', 'kind' => 'needs_you', 'title' => 'Lorry TN30BS3659 needs you', 'severity' => 'warn',
    'body' => 'GPS photo shows a different lorry number and 95 kg short at Theni.', 'link' => '/needs-you']);
DB::insert('notifications', ['role' => 'owner', 'kind' => 'info', 'title' => 'TN58BE2271 is on the road', 'severity' => 'info',
    'body' => 'Second lorry for Ref 3778 (Noor Trading) left Chennai. Forward its papers when they come.', 'link' => '/purchase/lorries']);

// ── Three sample chats with Kynetropo Agent (for the owner) ────────────────────────────────────────────────────────────
$owner = (int)DB::value("SELECT id FROM users WHERE login = 'owner'");
foreach ([
    ['Ref 3777 clearance', [
        ['user', 'Ref 3777 clearance kanakku sollu'],
        ['assistant', "Ref 3777, Chennai - Mach Impex, 120 t FAQ urad at ₹90.50:\n\n- Billed so far: 3 lorries, 90,240 kg\n- Advances paid: ₹1,04,00,000 in 4 RTGS\n- TDS 194Q: deducted on the full bill (party is past ₹50 L this year)\n- Lorry 4 (TN30BS3659) is waiting on you: GPS photo shows TN33BP9938 and it is 95 kg short\n\nOnce you decide lorry 4, I will post it and show the final balance payable."],
    ]],
    ['Stock today', [
        ['user', 'Stock evlo irukku?'],
        ['assistant', "Raw urad: about 1,10 t (FAQ and Nadu) in the Raw store. One FAQ batch of 25 t is on the machines now.\n\nFinished: plain dal, Dolphin 50 kg, split, husk, kurunai and dust are in the FG store. Dolphin 50 kg is close to its reorder level of 100 bags."],
    ]],
    ['Draft purchase VN Traders', [
        ['user', 'VN Traders 40 ton Nadu urad 118.50 spot Villupuram advance'],
        ['assistant', "I drafted Ref 3779 for Vne - VN Traders: 40 t Nadu urad at ₹118.50 / kg, spot Villupuram, advance.\n\nIt stays a draft until you confirm the rate after the sample. Nothing is booked yet."],
    ]],
] as $i => [$title, $turns]) {
    $cid = DB::insert('ai_conversations', ['user_id' => $owner, 'title' => $title, 'approval_mode' => 'manual']);
    foreach ($turns as [$role, $text]) DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => $role, 'content' => $text]);
    DB::exec("UPDATE ai_conversations SET updated_at = now() - make_interval(hours => ?) WHERE id = ?", [($i + 1) * 5, $cid]);
}
