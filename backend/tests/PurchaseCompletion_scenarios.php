<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Books;
use App\Domain\Claims;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\PurchaseInsights;
use App\Domain\PurchaseTax;
use App\Domain\PurchasePlanning;
use App\Domain\PurchaseVerification;
use App\Domain\Reports;
use App\Domain\Settlement;

if (env('APP_ENV') === 'production') throw new RuntimeException('Use a disposable test database.');

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function reject(callable $run, int $code): void
{
    try { $run(); }
    catch (HttpError $e) { check($e->status === $code, $e->getMessage()); return; }
    throw new RuntimeException('Expected rejection.');
}

function freshDeal(string $tag, string $terms = 'cad'): array
{
    $party = Books::ledgerId("Supplier for $tag", 'Sundry Creditors');
    $bank = Books::ledgerId("Bank for $tag", 'Bank Accounts');
    $purchase = Books::ledgerId("Purchase for $tag", 'Purchase Accounts');
    $item = DB::insert('stock_items', ['name' => "Item for $tag", 'commodity' => 'urad', 'kind' => 'raw',
        'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'kgs'")]);
    $deal = Purchase::create(['party_ledger_id' => $party, 'item_id' => $item, 'qty_kg' => 2000,
        'rate_input' => 50, 'rate_unit' => 'kg', 'payment_terms' => $terms, 'delivery_place' => 'theni',
        'cd_percent' => 3]);
    return compact('deal', 'party', 'bank', 'purchase', 'item');
}

function bill(array $f, float $amount, string $date, string $ref): int
{
    return Books::post(['type' => 'GST PURCHASE', 'date' => $date, 'party_ledger_id' => $f['party'], 'po_id' => $f['deal']['id'],
        'supplier_inv_no' => $ref, 'supplier_inv_date' => $date], [[$f['purchase'], $amount], [$f['party'], -$amount, 'new', $ref]]);
}

function pay(array $f, float $cash, array $info): int
{
    return Settlement::postTransfer(['type' => 'Payment', 'date' => '2026-12-11', 'party_ledger_id' => $f['party'], 'created_by' => Auth::id()],
        [[$f['party'], $cash], [$f['bank'], -$cash]], $info + ['po_id' => $f['deal']['id'], 'payment_kind' => 'advance']);
}

Auth::actAs('owner');
DB::pdo()->beginTransaction();
try {
    $f = freshDeal('immediate payment');
    $id = (int)$f['deal']['id'];
    bill($f, 100000, '2026-12-10', 'IMMEDIATE-FIXTURE-BILL');
    Settlement::build($id);
    Settlement::approve($id);
    reject(fn() => pay($f, 97000, ['payment_kind' => 'final']), 422);
    $review = Settlement::paymentReview($id, ['amount' => 97000, 'date' => '2026-12-11', 'payment_kind' => 'final',
        'cash_discount_decision' => 'apply']);
    check($review['cash_discount']['basis'] === 100000.0 && $review['cash_discount']['amount'] === 3000.0, '3% immediate payment arithmetic is wrong.');
    $p = pay($f, 97000, ['payment_kind' => 'final', 'cash_discount_decision' => 'apply', 'expected_cash_cutting' => 3000]);
    $totals = Settlement::bookValues(Purchase::get($id));
    check($totals['balance_payable'] === 0.0 && $totals['paid'] === 97000.0 && $totals['cash_discount'] === 3000.0,
        'Cash cutting and the bank outflow were not posted separately.');
    check(!Settlement::get($id)['stale'], 'Posting an immediate payment made its approved chart stale.');
    $journal = (int)DB::value('SELECT discount_voucher_id FROM purchase_payment_discounts WHERE payment_voucher_id = ?', [$p]);
    reject(fn() => Books::cancelStandalone($journal, 'Fixture cancellation'), 409);
    Books::cancelStandalone($p, 'Fixture cancellation');
    check(Settlement::bookValues(Purchase::get($id))['balance_payable'] === 100000.0, 'Cancelling did not reverse payment and cash cutting.');
    echo "PASS 3% on immediate payment, settlement clearance and safe reversal\n";

    $credit = freshDeal('credit payment', 'credit');
    reject(fn() => pay($credit, 970, ['cash_discount_decision' => 'apply']), 422);
    $skip = freshDeal('skip future cash cutting');
    pay($skip, 1500, ['cash_discount_decision' => 'stop']);
    check(Purchase::get((int)$skip['deal']['id'])['cash_discount_mode'] === 'off', 'The skip preference was not saved.');
    $p = pay($skip, 1000, []);
    check(!DB::value('SELECT 1 FROM purchase_payment_discounts WHERE payment_voucher_id = ?', [$p]), 'A skipped discount was booked later.');
    echo "PASS credit receives no cash cutting and the deal remembers an explicit stop\n";

    $eligible = freshDeal('opening TDS history');
    $other = freshDeal('another ledger for same PAN');
    foreach ([$eligible['party'], $other['party']] as $ledger) DB::update('ledgers', $ledger, ['pan' => 'ZZZZZ9999Z']);
    PurchaseTax::saveOpening(['party_ledger_id' => $eligible['party'], 'fiscal_year' => '2026-27',
        'purchase_basis' => 4900000, 'deducted' => 0, 'note' => 'Fixture outside purchase ledger']);
    $one = bill($eligible, 200000, '2026-11-01', 'TDS-DELIVERY-ONE');
    $first = PurchaseTax::postBill($eligible['party'], $one, 200000, '2026-11-01', 'TDS-DELIVERY-ONE');
    check(PurchaseTax::postBill($eligible['party'], $one, 200000, '2026-11-01', 'TDS-DELIVERY-ONE') === $first,
        'Retrying the bill duplicated or changed the recorded TDS.');
    $two = bill($other, 50000, '2026-12-01', 'TDS-DELIVERY-TWO');
    $second = PurchaseTax::postBill($other['party'], $two, 50000, '2026-12-01', 'TDS-DELIVERY-TWO');
    check($first['tds'] === 100.0 && $second['tds'] === 50.0, 'Threshold crossing or shared PAN was computed incorrectly.');
    $byPan = array_column(Reports::tds194q('2026-27')['rows'], null, 'pan')['ZZZZZ9999Z'];
    check($byPan['purchases'] === 5150000.0 && $byPan['tds_deducted'] === 150.0 && $byPan['short'] === 0.0, 'The TDS report doubled a bill or lost the opening amount.');
    check(PurchaseTax::position($other['party'], '2027-04-01')['purchase_total'] === 0.0, 'Opening history crossed to the next financial year.');
    echo "PASS delivery bill TDS with opening history, shared PAN, and financial year reset\n";

    $claim = freshDeal('claim email');
    DB::update('ledgers', $claim['party'], ['email' => 'supplier-test@example.invalid']);
    $load = Loads::create((int)$claim['deal']['id'], ['vehicle_no' => 'TN60ZZ0202', 'theni_net_kg' => 1000], 'agent');
    reject(fn() => Claims::reviewArrival((int)$load['id'], ['outcome' => 'claim', 'reason' => 'mesh_size',
        'note' => 'Fixture sample too small.', 'amount' => 1000, 'send_supplier_email' => true,
        'expected_supplier_email' => 'previous-address@example.invalid']), 409);
    $result = Claims::reviewArrival((int)$load['id'], ['outcome' => 'claim', 'reason' => 'mesh_size', 'note' => 'Fixture sample too small.',
        'amount' => 1000, 'send_supplier_email' => true]);
    check($result['outbox_id'] !== null && DB::value('SELECT status FROM email_outbox WHERE id = ?', [$result['outbox_id']]) === 'queued',
        'The owner-approved supplier report was not queued automatically.');
    reject(fn() => Claims::reviewArrival((int)$load['id'], ['outcome' => 'claim', 'reason' => 'mesh_size',
        'note' => 'Duplicate fixture', 'amount' => 1000, 'send_supplier_email' => true]), 409);
    echo "PASS one approved claim queues one supplier report\n";

    $stock = freshDeal('historical stock');
    $godown = (int)DB::value("SELECT id FROM godowns WHERE name = 'Raw store'");
    $item = $stock['item'];
    $inward = Books::post(['type' => 'Stock Journal', 'date' => '2026-12-10',
        'narration' => 'Fixture stock in'], [], [[$item, $godown, 'raw', 1, 0, 20, 2, 40]]);
    $out = Books::post(['type' => 'Stock Journal', 'date' => '2026-12-08',
        'narration' => 'Fixture backdated out'], [], [[$item, $godown, 'raw', -1, 0, 10, 2, 20]]);
    $facts = ['item_id' => $item, 'godown_id' => $godown, 'state' => 'raw'];
    $trace = PurchaseInsights::stockTrail($out, $facts);
    check((int)$trace['possible_recovery']['id'] === $inward, 'The historical trace found the wrong movement.');
    PurchaseInsights::resolveStock($out, $facts + ['correction_voucher_id' => $inward, 'resolution_note' => 'Verified the later voucher against physical stock.']);
    $report = array_column(PurchaseInsights::negativeStock('2026-12-01', '2026-12-31'), null, 'voucher_id');
    check((int)$report[$out]['resolved_by_voucher'] === $inward, 'The confirmed stock resolution was not retained.');
    echo "PASS historical deficit tracing and confirmed resolution\n";

    $finished = freshDeal('verification clearance', 'credit');
    $dealId = (int)$finished['deal']['id'];
    $lot = Loads::create($dealId, ['vehicle_no' => 'TN60ZZ9191', 'origin_net_kg' => 2000, 'theni_net_kg' => 2000]);
    $invoice = bill($finished, 100000, '2026-12-11', 'VERIFY-FIXTURE');
    DB::update('vouchers', $invoice, ['load_id' => $lot['id']]);
    DB::update('loads', (int)$lot['id'], ['status' => 'posted', 'quality_checked_at' => date('c')]);
    DB::update('purchase_orders', $dealId, ['status' => 'complete']);
    DB::exec("UPDATE po_checklist SET status = 'ok' WHERE po_id = ?", [$dealId]);
    PurchasePlanning::save((int)$lot['id'], ['disposition' => 'production', 'planned_on' => '2026-12-11']);
    check(PurchaseVerification::read($dealId)['verification'] === 'unverified', 'The order verified before payments and planning were closed.');
    pay($finished, 100000, []);
    PurchasePlanning::complete((int)$lot['id']);
    $verified = PurchaseVerification::read($dealId);
    check($verified['verification'] === 'verified' && $verified['tasks'] === [] && $verified['clearance']['balance_payable'] === 0.0,
        'Closed receiving and clearance left a pending verification reminder.');
    echo "PASS fully accounted purchase verifies and stops checklist reminders\n";
} finally {
    DB::pdo()->rollBack();
}
