<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Ai\PurchaseRules;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Bank;
use App\Domain\Books;
use App\Domain\Claims;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\PurchaseChecklist;
use App\Domain\PurchaseInsights;
use App\Domain\PurchasePayment;
use App\Domain\PurchasePlanning;
use App\Domain\PurchaseTax;
use App\Domain\Settlement;

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function mustRefuse(callable $fn, int $status): void
{
    try { $fn(); }
    catch (HttpError $error) { verify($error->status === $status, $error->getMessage()); return; }
    throw new RuntimeException("Expected HTTP $status.");
}

Auth::actAs('owner');
DB::pdo()->beginTransaction();
try {
    $supplier = Books::ledgerId('Test mill workflow supplier', 'Sundry Creditors');
    $bank = Books::ledgerId('Test mill workflow bank', 'Bank Accounts');
    $expense = Books::ledgerId('Test workflow purchases', 'Purchase Accounts');
    DB::update('ledgers', $supplier, ['email' => 'fixture@example.invalid']);
    $item = (int)DB::value("SELECT id FROM stock_items WHERE kind = 'raw' ORDER BY id LIMIT 1");
    $po = Purchase::create(['party_ledger_id' => $supplier, 'item_id' => $item, 'qty_kg' => 120000,
        'rate_input' => 50, 'rate_unit' => 'kg', 'cd_percent' => 3, 'cash_discount_mode' => 'deal', 'delivery_place' => 'theni',
        'payment_terms' => 'advance', 'delivery_from' => '2026-12-08', 'delivery_to' => '2026-12-10']);
    $poId = (int)$po['id'];
    $load = Loads::create($poId, ['vehicle_no' => 'TN60ZZ9009', 'theni_net_kg' => 29500]);
    $loadId = (int)$load['id'];
    $task = fn(string $kind) => array_values(array_filter(PurchaseChecklist::read('2026-12-11')['tasks'],
        fn($t) => $t['ref_no'] === (int)$po['ref_no'] && $t['kind'] === $kind));
    verify($task('arrival')[0]['due'], 'Past delivery window was not raised.');
    verify((bool)$task('quality'), 'Arrival did not ask about quality.');
    Claims::reviewArrival($loadId, ['outcome' => 'no_dispute']);
    verify(!$task('quality'), 'The checklist repeated an answered quality question.');
    PurchasePlanning::save($loadId, ['disposition' => 'production', 'planned_on' => '2026-12-11']);
    verify($task('planning')[0]['due'], 'Material plan was not due on its date.');
    PurchasePlanning::complete($loadId);
    verify(!$task('planning'), 'Completed material plan remained due.');
    echo "PASS intake date, quality check and material planning reminders\n";

    $review = Claims::reviewArrival($loadId, ['outcome' => 'claim', 'reason' => 'mesh_size', 'note' => 'Fixture received through the unloading sample.']);
    verify((bool)$task('claim'), 'Negotiation claim was missing from checklist.');
    $id = (int)$review['claim_id'];
    $draft = Claims::letterForApproval($id)['draft'];
    verify(str_contains($draft['text'], 'To be agreed'), 'A claim without an estimate showed an invented amount.');
    Claims::defer($id, '2026-12-18', 'Waiting for the supplier.');
    verify(!$task('claim')[0]['due'], 'Deferred claim should only remind on or after its follow-up.');
    $mail = Claims::sendLetter($id, (int)$draft['id']);
    verify((bool)$mail['id'], 'Supplier report did not enter the local outbox.');
    mustRefuse(fn() => Claims::sendLetter($id, (int)$draft['id']), 409);
    echo "PASS open quality negotiation, saved report and one approved email in the outbox\n";

    $bill = fn(float $amount, string $date, string $ref) => Books::post(['type' => 'GST PURCHASE', 'date' => $date,
        'party_ledger_id' => $supplier, 'po_id' => $poId, 'supplier_inv_no' => $ref, 'supplier_inv_date' => $date],
        [[$expense, $amount], [$supplier, -$amount, 'new', $ref]]);
    $bill(4800000, '2026-11-01', 'WF-BILL-A');
    $bill(500000, '2026-12-01', 'WF-BILL-B');
    $tax = PurchaseTax::forPostedBill($supplier, 500000, '2026-12-01');
    verify($tax['base'] === 300000.0 && $tax['tds'] === 300.0, 'TDS calculation at FY threshold was wrong.');
    verify(PurchaseTax::position($supplier, '2027-04-01')['purchase_total'] === 0.0, 'Supplier TDS total did not reset for the next FY.');
    verify(Settlement::bookValues($po)['cash_discount_expected'] === 159000.0, 'Cash discount was not 3% of the billed amount.');
    echo "PASS yearly TDS threshold, new financial year and cash discount calculation\n";

    $pay = ['po_id' => $poId, 'party_ledger_id' => $supplier, 'bank_ledger_id' => $bank, 'amount' => 150000,
        'voucher_date' => '2026-12-11', 'payment_reference' => 'WF-TRANSFER-001', 'payment_kind' => 'advance'];
    verify(count(PurchasePayment::options(['vendor' => 'Test mill workflow supplier', 'amount' => 150000])) === 1, 'Vendor plus value could not find the matching purchase.');
    verify(PurchasePayment::post($pay)['id'] > 0, 'Approved advance did not post.');
    mustRefuse(fn() => PurchasePayment::post($pay), 409);
    mustRefuse(fn() => PurchasePayment::post(array_replace($pay, ['amount' => 6000000, 'payment_reference' => 'WF-EXTRA'])), 422);
    verify(Settlement::bookValues($po)['balance_payable'] === 5150000.0, 'Advance changed the wrong booked balance.');
    echo "PASS supplier matching, approval recording, overpayment reason and duplicate payment protection\n";

    $rows = [['Date' => '11/12/2026', 'Narration' => 'Lorry freight', 'Debit' => '1500'],
        ['Date' => '12/12/2026', 'Narration' => 'TDS 194Q', 'Debit' => '450'],
        ['Date' => '13/12/2026', 'Narration' => 'Cash discount', 'Credit' => '500']];
    $bankCheck = Bank::checkRows($rows, false);
    verify(!$bankCheck['issues'] && $bankCheck['categories'] === ['Freight', 'TDS', 'Cash discount'], 'Bank review did not classify the evidence.');
    verify(Bank::classify('freight and TDS') === null, 'Mixed-purpose bank line was classified with certainty.');
    echo "PASS bank preview and ambiguous narration review\n";

    $rule = PurchaseRules::save(['stage' => 'payment', 'category' => 'question', 'instruction' => 'Ask whether this is an advance.']);
    verify(count(PurchaseRules::forStage('payment')) === 1 && !PurchaseRules::forStage('arrival'), 'Rule leaked into the wrong stage.');
    PurchaseRules::save(array_replace($rule, ['enabled' => false]), (int)$rule['id']);
    verify(!PurchaseRules::forStage('payment'), 'Disabled rule was still returned.');
    Auth::actAs('mill');
    mustRefuse(fn() => PurchaseRules::save($rule), 403);
    Auth::actAs('owner');
    verify(PurchaseInsights::summary('2027-01')['month'] === '2027-01', 'Seasonal report did not load.');
    echo "PASS stage rules, permissions and report query\n";
} finally {
    DB::pdo()->rollBack();
}
