<?php
declare(strict_types=1);

/**
 * Demo data for every screen: the real Ref 3777 / Devraj Dulraj story from the client's papers plus more deals,
 * lorries, milling batches, sales invoices, receipts, expenses, a bank statement, notifications and sample agent chats.
 * No Aadhaar, PAN or bank numbers. Needs the users to exist (the owner login is used as the author).
 *
 *   php scripts/seed_demo.php            on a dev database (seed_dev.php runs it after creating the dev logins)
 *   php scripts/seed_demo.php --demo     on the live server, only while the books are still empty
 */
require_once __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Core\DB;
use App\Domain\Bank;
use App\Domain\Books;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\Sales;
use App\Domain\Stock;

if (!function_exists('seedLots')) {
    /** Demo milling picks lorry lots oldest first, the way the Milling screen does. */
    function seedLots(int $item, float $kg): array
    {
        $lots = [];
        foreach (\App\Core\DB::all('SELECT load_id, kg_left FROM raw_lots WHERE item_id = ? AND kg_left > 0 ORDER BY received_date, load_id', [$item]) as $lot) {
            if ($kg <= 0) break;
            $take = min($kg, (float)$lot['kg_left']);
            $lots[] = ['load_id' => (int)$lot['load_id'], 'kg' => $take];
            $kg -= $take;
        }
        if ($kg > 0.001) throw new RuntimeException("Demo seed: not enough lorry stock for item $item ($kg kg short)");
        return $lots;
    }
}

if (PHP_SAPI !== 'cli') exit(1);
if (env('APP_ENV') === 'production' && !in_array('--demo', $argv ?? [], true)) { fwrite(STDERR, "Live database: pass --demo to load demo data
"); exit(1); }
if (DB::value("SELECT 1 FROM ledgers WHERE name = 'Chennai - Mach Impex'")) { echo "Demo data is already loaded.
"; return; }
if (!DB::value("SELECT 1 FROM users WHERE login = 'owner'")) { fwrite(STDERR, "Create the owner login first
"); exit(1); }

Auth::actAs('owner');
DB::exec("UPDATE company SET address = 'Door No.336/1, Ward No.12, Unjampatti, Sukkuvadanpatti, Theni - 625531', gstin = '33AGIPS9108F1ZB', fssai = '12422022000056' WHERE id = 1");

$group = fn(string $g) => (int)DB::value('SELECT id FROM ledger_groups WHERE name = ?', [$g]);
$ledger = function (string $name, string $g, array $extra = []) use ($group): int {
    [$place, $party] = str_contains($name, ' - ') ? array_map('trim', explode(' - ', $name, 2)) : [null, $name];
    return DB::insert('ledgers', ['name' => $name, 'group_id' => $group($g), 'place' => $place, 'party_name' => $party] + $extra);
};
$mach = $ledger('Chennai - Mach Impex', 'Sundry Creditors', ['gstin' => '33ABUFM4359D1Z1', 'bill_wise' => true]);
$devraj = $ledger('Bijainagar - Devraj Dulraj', 'Sundry Creditors', ['bill_wise' => true]);
$ledger('Chennai - Noor Trading Inc', 'Sundry Creditors');
$ledger('Vne - VN Traders', 'Sundry Creditors');
$smi = $ledger('SMI', 'Sundry Creditors', ['is_broker' => true]);
$ledger('Sidesh', 'Sundry Creditors', ['is_broker' => true]);
$bank = $ledger('Theni - ICICI Bank', 'Bank Accounts');
$ledger('Cash', 'Cash-in-Hand');
foreach (['Aranthangi - Dena Dhall Mill', 'Alangudi - Mary Dhall Mills', 'Bangalore - OK Traders', 'Bangalore - Deccan Trading Co', 'Pappinisseri - Ayisha Arikkada'] as $c) {
    $ledger($c, 'Sundry Debtors', ['credit_days' => 30, 'bill_wise' => true]);
}

$bag = (int)DB::value("SELECT id FROM units WHERE symbol = 'Bag'"); $kgs = (int)DB::value("SELECT id FROM units WHERE symbol = 'kgs'");
$sg = fn(string $n) => (int)DB::value('SELECT id FROM stock_groups WHERE name = ?', [$n]);
$item = fn(string $name, string $kind, string $group, ?float $pack, array $x = []) => DB::insert('stock_items', [
    'name' => $name, 'kind' => $kind, 'stock_group_id' => $sg($group), 'commodity' => 'urad', 'pack_kg' => $pack, 'unit_id' => $bag, 'alt_unit_id' => $kgs, 'hsn' => '07133110'] + $x);
$faq = $item('50kgs Faq Orid', 'raw', 'Raw pulses', 50, ['grade' => 'FAQ']);
$nadu = $item('50kgs Nadu Orid', 'raw', 'Raw pulses', 50, ['grade' => 'Nadu']);
$dolphin50 = $item('50kgs Orid Dhall Dolphin', 'finished', 'Dhall', 50, ['brand' => 'Dolphin', 'reorder_bags' => 100]);
$item('30kgs Orid Dhall Dolphin', 'finished', 'Dhall', 30, ['brand' => 'Dolphin', 'reorder_bags' => 50]);
$item('50kgs Orid Dhall Camel', 'finished', 'Dhall', 50, ['brand' => 'Camel']);
$dal = $item('50kgs Orid Dhall White Bag', 'finished', 'Dhall', 50, ['brand' => 'White Bag']);
$split = $item('50kgs Orid Dhall Split', 'byproduct', 'Dhall Split', 50);
$husk = $item('50kgs Orid Husk', 'byproduct', 'By-products', 50);
$kurunai = $item('50kgs Orid Kurunai', 'byproduct', 'By-products', 50);
$dust = $item('50kgs Orid Dust', 'byproduct', 'By-products', 50);
foreach (['dal' => $dal, 'split' => $split, 'husk' => $husk, 'kurunai' => $kurunai, 'dust' => $dust] as $k => $id) {
    DB::exec('UPDATE yield_standards SET item_id = ? WHERE output_kind = ?', [$id, $k]);
}

$sakthi = DB::insert('transporters', ['name' => 'Sakthi Transport', 'owner_name' => 'Lorry owner (Karur)']);
DB::insert('tds_declarations_194c', ['transporter_id' => $sakthi, 'fy' => '2026-27', 'declarant' => 'Lorry owner (Karur)', 'pan' => 'XXXXX0000X',
    'vehicles' => DB::arr(['TN72BD8861', 'TN34U6457', 'TN30BS3659']), 'signed_on' => '2026-04-15']);

// Earlier purchases from Mach Impex this year take them past ₹50 L, so 194Q applies to Ref 3777 in full (as in their Tally).
DB::tx(function () use ($mach, $bank) {
    $p = Books::ledgerId('Purchase - urad', 'Purchase Accounts');
    Books::post(['type' => 'GST PURCHASE', 'date' => '2026-10-20', 'party_ledger_id' => $mach, 'supplier_inv_no' => 'MI/1210/2026-27', 'narration' => 'Earlier purchase (opening)'],
        [[$p, 6000000], [$mach, -6000000, 'new', 'MI/1210/2026-27']]);
    // That bill crossed ₹50 L for the PAN, so 194Q was deducted on the ₹10 L above it (0.1 % = ₹1,000).
    $tdsL = Books::ledgerId('TDS Payable (194Q)', 'Duties & Taxes');
    $j = Books::post(['type' => 'Journal', 'date' => '2026-10-20', 'party_ledger_id' => $mach, 'narration' => 'TDS 194Q 0.1% For Bill Number MI/1210/2026-27'],
        [[$mach, 1000, 'agst', 'MI/1210/2026-27'], [$tdsL, -1000]], [], 'auto');
    DB::insert('tds_entries', ['section' => '194Q', 'fy' => '2026-27', 'party_ledger_id' => $mach, 'pan' => null, 'voucher_id' => $j,
        'base_amount' => 1000000, 'rate_pct' => 0.1, 'tds_amount' => 1000]);
    Books::post(['type' => 'Payment', 'date' => '2026-10-22', 'party_ledger_id' => $mach, 'narration' => 'RTGS'],
        [[$mach, 5999000, 'agst', 'MI/1210/2026-27'], [$bank, -5999000]]);
    // Dal from that lot was milled and sold before this demo starts (opening history, no stock lines).
    $dena = (int)DB::value("SELECT id FROM ledgers WHERE name = 'Aranthangi - Dena Dhall Mill'");
    $sales = Books::ledgerId('Sales - urad dal', 'Sales Accounts');
    Books::post(['type' => 'GST SALES', 'date' => '2026-11-10', 'party_ledger_id' => $dena, 'narration' => 'Earlier sales (opening)'],
        [[$dena, 6840000, 'new', 'OP-1'], [$sales, -6840000]]);
    Books::post(['type' => 'Receipt', 'date' => '2026-11-15', 'party_ledger_id' => $dena, 'narration' => 'RTGS'],
        [[$bank, 6840000], [$dena, -6840000, 'agst', 'OP-1']]);
});
// Opening position: owner's capital in the bank at the start of the year (keeps the bank out of overdraft in the demo).
$capital = $ledger('Proprietor Capital', 'Capital Account');
DB::exec('UPDATE ledgers SET opening_balance = 20000000 WHERE id = ?', [$bank]);
DB::exec('UPDATE ledgers SET opening_balance = -20000000 WHERE id = ?', [$capital]);

// ── Ref 3777: Chennai - Mach Impex, 120 t FAQ urad @ ₹90.50, spot Chennai camp, advance, broker SMI ─────────────
DB::exec("SELECT setval('purchase_ref_seq', 3776)");
$po = Purchase::create(['party_ledger_id' => $mach, 'broker_ledger_id' => $smi, 'item_id' => $faq, 'qty_kg' => 120000, 'rate_input' => 90.50, 'rate_unit' => 'kg',
    'delivery_place' => 'spot', 'spot_location' => 'Chennai camp', 'payment_terms' => 'advance', 'cd_percent' => 0, 'order_date' => '2026-11-25',
    'note' => 'Voice note 25 Nov: 120 ton FAQ urad, ₹90.50, 88 ready, advance, broker SMI'], 'voice');
DB::exec("UPDATE purchase_orders SET order_date = '2026-11-25' WHERE id = ?", [$po['id']]);
Purchase::setChecklist((int)$po['id'], null, null);
// rate renegotiated by bills: every bill says 90.60 (the agent will ask to confirm or claim)
$loads = [
    ['TN72BD8861', '1487', '2026-11-28', 600, 30050, 29975, '2026-11-28 09:10', '2026-11-29 08:05', '418'],
    ['TN34U6457', '1486', '2026-11-28', 604, 30270, 30180, '2026-11-28 11:20', '2026-11-29 10:40', '421'],
    ['TN34V8121', '1632', '2026-11-29', 600, 29920, 29895, '2026-11-29 10:05', '2026-11-30 06:20', '423'],
];
foreach ($loads as [$v, $bill, $date, $bags, $origin, $theni, $oat, $tat, $lr]) {
    $l = Loads::create((int)$po['id'], ['vehicle_no' => $v], 'import');
    DB::update('loads', (int)$l['id'], ['bill_no' => $bill, 'bill_date' => $date, 'bags' => $bags, 'origin_net_kg' => $origin, 'theni_net_kg' => $theni,
        'origin_at' => $oat, 'theni_at' => $tat, 'bill_rate_per_kg' => 90.60, 'bill_amount' => round($origin * 90.60, 2), 'freight_amount' => 57000, 'lr_no' => $lr]);
    Loads::crossCheck((int)$l['id']);
    foreach (DB::all("SELECT id FROM exceptions WHERE load_id = ? AND status = 'open'", [$l['id']]) as $e) {
        Loads::decide((int)$e['id'], 'no', null, 'Opening records reviewed by the owner');
    }
    Loads::approve((int)$l['id'], 'Opening purchase and freight checked by the owner', 'import');
}
// Load 4 - TN30BS3659 - arrives with its documents (read by the agent in the demo)
$l4 = Loads::create((int)$po['id'], ['vehicle_no' => 'TN30BS3659'], 'import');
DB::exec("UPDATE loads SET lr_no = '425', freight_amount = 57000 WHERE id = ?", [$l4['id']]);
$fixtures = [
    ['bill_of_supply', ['bill_no' => 'MI/1502/2026-27', 'bill_date' => '2026-11-28', 'seller' => 'Mach Impex', 'seller_gstin' => '33ABUFM4359D1Z1', 'vehicle_no' => 'TN30BS3659', 'item' => 'ORID', 'hsn' => '07133110', 'bags' => 600, 'kg' => 30050, 'rate_per_kg' => 90.60, 'amount' => 2722530]],
    ['proforma', ['proforma_no' => '1633', 'date' => '2026-11-28', 'vehicle_no' => 'TN30BS3659', 'item' => 'Urad', 'bags' => 600, 'qty' => 300, 'qty_unit' => 'qtl', 'rate' => 9060, 'rate_unit' => 'qtl', 'amount' => 2718000, 'handwritten_kg' => 30050, 'handwritten_amount' => 2722530]],
    ['origin_weighbridge', ['vehicle_no' => 'TN30BS3659', 'material' => 'BLACK MATPE - FAQ', 'gross' => 41470, 'tare' => 11420, 'net' => 30050, 'at' => '2026-11-28 14:47', 'bags' => 600, 'bridge' => 'Hari & Co, Chennai']],
    ['lorry_receipt', ['lr_no' => '425', 'date' => '2026-11-28', 'vehicle_no' => 'TN30BS3659', 'transporter' => 'Sakthi Transport', 'from' => 'Chennai', 'to' => 'Theni', 'weight_ton' => 30, 'freight' => 57000, 'advance' => 0]],
    ['declaration_194c', ['declarant' => 'Lorry owner (Karur)', 'pan' => 'XXXXX0000X', 'fy' => '2026-27', 'vehicles' => ['TN72BD8861', 'TN34U6457', 'TN30BS3659']]],
    ['rc', ['vehicle_no' => 'TN30BS3659', 'owner_name' => 'Lorry owner (Karur)', 'regn_date' => '2019-03-01']],
    ['theni_weighbridge', ['vehicle_no' => 'TN30BS3659', 'gross' => 41280, 'tare' => 11325, 'net' => 29955, 'at' => '2026-11-30 07:18', 'bridge' => 'Fores Bridges, Theni']],
    ['gps_photo', ['plate' => 'TN33BP9938', 'place' => 'Unjampatti, Tamil Nadu', 'lat' => 10.040092, 'lng' => 77.482726, 'at' => '2026-11-28 15:45']],
];
foreach ($fixtures as $i => [$type, $fields]) {
    DB::insert('documents', ['load_id' => $l4['id'], 'po_id' => $po['id'], 'doc_type' => $type, 'file_path' => 'fixtures/none', 'original_name' => "$type.jpg",
        'mime' => 'image/jpeg', 'sha256' => hash('sha256', "seed-$type"), 'source' => 'share', 'status' => 'read', 'fields' => $fields, 'confidence' => 0.95]);
}
Loads::crossCheck((int)$l4['id']);

foreach ([['2026-11-27', 5400000, 'RTGS 0468352316 11'], ['2026-11-27', 2700000, 'RTGS 0468365367 51'], ['2026-11-28', 2100000, 'RTGS 0468505498 71'], ['2026-11-28', 200000, 'RTGS 0468516443 81']] as [$d, $amt, $n]) {
    DB::tx(fn() => Books::post(['type' => 'Payment', 'date' => $d, 'party_ledger_id' => $mach, 'po_id' => $po['id'], 'narration' => $n],
        [[$mach, $amt, 'advance', 'Ref 3777'], [$bank, -$amt]]));
}

// ── Bijainagar - Devraj Dulraj: Nadu urad 500 bags @ ₹123, Theni delivery, CD 3 %, broker Sidesh ───────────────
DB::exec("SELECT setval('purchase_ref_seq', 3759)");
$po2 = Purchase::create(['party_ledger_id' => $devraj, 'broker_ledger_id' => (int)DB::value("SELECT id FROM ledgers WHERE name = 'Sidesh'"), 'item_id' => $nadu,
    'qty_kg' => 25000, 'rate_input' => 123, 'rate_unit' => 'kg', 'delivery_place' => 'theni', 'payment_terms' => 'credit', 'credit_days' => 21, 'cd_percent' => 3,
    'order_date' => '2026-11-10'], 'form');
Purchase::setChecklist((int)$po2['id'], null, null);
$l = Loads::create((int)$po2['id'], ['vehicle_no' => 'TN60AA1650'], 'import');
DB::update('loads', (int)$l['id'], ['bill_no' => '1160', 'bill_date' => '2026-11-12', 'bags' => 500, 'origin_net_kg' => 25000, 'theni_net_kg' => 24940,
    'origin_at' => '2026-11-12 08:00', 'theni_at' => '2026-11-14 16:00', 'bill_rate_per_kg' => 123, 'bill_amount' => 3075000]);
Loads::crossCheck((int)$l['id']);
foreach (DB::all("SELECT id FROM exceptions WHERE load_id = ? AND status = 'open'", [$l['id']]) as $e) {
    Loads::decide((int)$e['id'], 'no', null, 'Opening records reviewed by the owner');
}
Loads::approve((int)$l['id'], 'Opening purchase checked by the owner', 'import');
DB::exec("UPDATE exceptions SET status = 'open', decided_by = NULL, decided_at = NULL WHERE load_id = ? AND kind = 'weight_shortage'", [$l['id']]);
DB::tx(fn() => Books::post(['type' => 'Payment', 'date' => '2026-11-13', 'party_ledger_id' => $devraj, 'po_id' => $po2['id'], 'voucher_no' => '3620', 'narration' => 'Rtgs'],
    [[$devraj, 152500, 'agst', '1160'], [$bank, -152500]]));
DB::tx(fn() => Books::post(['type' => 'Payment', 'date' => '2026-11-20', 'party_ledger_id' => $devraj, 'po_id' => $po2['id'], 'narration' => 'RTGS ICICR42026112000579960'],
    [[$devraj, 2500000, 'agst', '1160'], [$bank, -2500000]]));
DB::insert('exceptions', ['po_id' => $po2['id'], 'load_id' => $l['id'], 'kind' => 'quality', 'detail' => ['note' => 'Size small (red ink on settlement sheet)']]);

// A finished milling batch (video s1: 29,955 kg in -> 23,365 kg dal, 78.0 %)
$b = Stock::startMilling(['lots' => seedLots($faq, 29955)], 'import');
Stock::finishMilling((int)$b['id'], ['dal' => 23365, 'split' => 3595, 'husk' => 1800, 'kurunai' => 750, 'dust' => 300, 'loss' => 145], 'import');
DB::exec("UPDATE exceptions SET status = 'yes', decision_note = 'Accepted: new baseline' WHERE kind = 'yield'");

// Old deals left open with no activity (24 h watch)
DB::exec("UPDATE purchase_orders SET last_activity_at = now() - interval '30 hours' WHERE id = ?", [$po2['id']]);


// ── More of the mill's month, so every screen has something on it ─────────────────────────────────────────────
require __DIR__ . '/seed_demo_more.php';

// New deals continue after the highest Ref used.
DB::exec("SELECT setval('purchase_ref_seq', (SELECT MAX(ref_no) FROM purchase_orders))");

echo "Seeded. Ref 3777 clearance:\n";
$c = Purchase::clearance((int)$po['id']);
printf("  billed %s  tds %s  paid %s  balance %s  (load 4 still waiting: %s)\n", $c['billed'], $c['tds'], $c['paid'], $c['balance_payable'],
    DB::value('SELECT status FROM loads WHERE id = ?', [$l4['id']]));
echo "Devraj Dulraj ledger: " . DB::value('SELECT balance FROM ledger_balances WHERE ledger_id = ?', [$devraj]) . "\n";
