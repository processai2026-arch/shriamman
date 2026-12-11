<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Bank;
use App\Domain\Books;
use App\Domain\Claims;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\Settlement;
use App\Jobs\Automations;

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function amountIs(mixed $actual, float $expected, string $label): void
{
    check(is_numeric($actual) && abs((float)$actual - $expected) < 0.005, "$label expected $expected, got " . var_export($actual, true));
}

function refused(callable $action, int $status, string $message): void
{
    try {
        $action();
    } catch (HttpError $e) {
        check($e->status === $status && str_contains($e->getMessage(), $message), 'Unexpected refusal: ' . $e->getMessage());
        return;
    }
    throw new RuntimeException("Expected refusal mentioning $message");
}

/** Seed an invented supplier, deal, posted lorry and the exact purchase voucher that belongs to it. */
function dealFixture(): array
{
    $tag = bin2hex(random_bytes(5));
    $party = Books::ledgerId("B test supplier $tag", 'Sundry Creditors');
    $bank = Books::ledgerId("B test bank $tag", 'Bank Accounts');
    $purchase = Books::ledgerId("Purchase - B test pulse $tag", 'Purchase Accounts');
    $item = DB::insert('stock_items', ['name' => "B test pulse $tag", 'kind' => 'raw', 'commodity' => "B test pulse $tag",
        'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'kgs'")]);
    $po = (int)Purchase::create(['party_ledger_id' => $party, 'item_id' => $item, 'qty_kg' => 30750, 'rate_input' => 100,
        'rate_unit' => 'kg', 'delivery_place' => 'theni', 'payment_terms' => 'cad', 'cd_percent' => 3, 'cash_discount_mode' => 'deal'])['id'];
    $lorry = 'ZZ00ZZ0001';
    $bill = "TEST-$tag";
    $date = date('Y-m-d');
    $load = DB::insert('loads', ['po_id' => $po, 'load_no' => 1, 'vehicle_no' => $lorry, 'bill_no' => $bill,
        'bill_date' => $date, 'status' => 'posted', 'bags' => 615, 'origin_net_kg' => 30750, 'theni_net_kg' => 30676.2,
        'bill_rate_per_kg' => 100, 'bill_amount' => 3075000]);
    $purchaseVoucher = Books::post(['type' => 'GST PURCHASE', 'date' => $date, 'party_ledger_id' => $party, 'po_id' => $po, 'load_id' => $load,
        'supplier_inv_no' => $bill, 'supplier_inv_date' => $date], [[$purchase, 3075000], [$party, -3075000, 'new', $bill]]);
    return compact('party', 'bank', 'purchase', 'po', 'load', 'lorry', 'bill', 'date', 'purchaseVoucher');
}

function shortage(array $f): int
{
    return DB::insert('exceptions', ['po_id' => $f['po'], 'load_id' => $f['load'], 'kind' => 'weight_shortage',
        'amount' => 7380, 'detail' => ['short_kg' => 73.8, 'rate' => 100]]);
}

function tds(array $f, float $amount): void
{
    $ledger = Books::ledgerId('TDS Payable (194Q)', 'Duties & Taxes');
    $voucher = Books::post(['type' => 'Journal', 'date' => $f['date'], 'party_ledger_id' => $f['party'], 'po_id' => $f['po'], 'load_id' => $f['load']],
        [[$f['party'], $amount], [$ledger, -$amount]]);
    DB::insert('tds_entries', ['section' => '194Q', 'fy' => Books::fy($f['date']), 'party_ledger_id' => $f['party'], 'voucher_id' => $voucher,
        'base_amount' => $amount * 1000, 'rate_pct' => 0.1, 'tds_amount' => $amount]);
}

function payment(array $f, float $amount, array $body): int
{
    return Settlement::postTransfer(['type' => 'Payment', 'date' => $f['date'], 'party_ledger_id' => $f['party'], 'created_by' => Auth::id()],
        [[$f['party'], $amount], [$f['bank'], -$amount]], $body);
}

function line(array $chart, string $kind): array
{
    foreach ($chart['lines'] as $line) if ($line['kind'] === $kind) return $line;
    throw new RuntimeException("Settlement line $kind is missing");
}

$scenarios = [
    '1. Posted bills, cash discount, shortage, TDS and payments' => function () {
        $f = dealFixture();
        $claim = shortage($f);
        DB::update('exceptions', $claim, ['status' => 'yes']); // A decided recovery pending its Debit Note.
        Loads::create($f['po'], ['vehicle_no' => 'ZZ00ZZ0002', 'bill_amount' => 100000]);
        tds($f, 500);
        $advance = payment($f, 10000, ['po_id' => $f['po'], 'payment_kind' => 'advance']);
        $chart = Settlement::build($f['po']);
        amountIs($chart['totals']['billed'], 3075000, 'Posted bill value');
        amountIs(line($chart, 'cash_discount')['amount'], 92250, 'Cash discount');
        check(str_contains(line($chart, 'cash_discount')['basis'], '3 % of ₹30,75,000'), 'Cash discount basis omitted');
        amountIs(line($chart, 'weight_shortage')['amount'], 7380, 'Weight shortage');
        check((int)line($chart, 'weight_shortage')['source_ref']['exception_id'] === $claim, 'Shortage source missing');
        check((int)line($chart, 'advance_adjust')['source_ref']['voucher_id'] === $advance, 'Advance source missing');
        amountIs($chart['totals']['tds'], 500, 'TDS');
        amountIs($chart['totals']['paid'], 10000, 'Paid');
        amountIs($chart['totals']['balance_to_pay'], 3075000 - 92250 - 7380 - 500 - 10000, 'Balance');
        check(Purchase::clearance($f['po'])['cash_discount_status'] === 'pending', 'Unapproved discount shown as booked');
    },
    '2. Waive, approve, lock and reverse the settlement' => function () {
        $f = dealFixture();
        $claim = shortage($f);
        DB::update('exceptions', $claim, ['status' => 'yes']);
        $draft = Settlement::build($f['po']);
        $cd = (int)line($draft, 'cash_discount')['id'];
        refused(fn() => Settlement::editLine($f['po'], $cd, ['decision' => 'waive']), 422, 'note');
        $waived = Settlement::editLine($f['po'], $cd, ['decision' => 'waive', 'note' => 'Test waiver after discussion']);
        amountIs($waived['totals']['balance_to_pay'] - $draft['totals']['balance_to_pay'], 92250, 'Waived difference');
        $approved = Settlement::approve($f['po']);
        $debitNote = (int)line($approved, 'weight_shortage')['voucher_id'];
        check($debitNote > 0, 'Approval did not book the outstanding Debit Note');
        check($approved['status'] === 'approved' && !$approved['stale'] && line($approved, 'cash_discount')['voucher_id'] === null,
            'Waived discount booked a Journal or approval is stale');
        refused(fn() => Settlement::editLine($f['po'], $cd, ['decision' => 'apply']), 409, 'cancel the existing approval');
        check(Settlement::build($f['po'])['id'] === $approved['id'], 'Build replaced an approved chart');
        Settlement::cancel($f['po'], 'Test correction');
        check(DB::value('SELECT status FROM vouchers WHERE id = ?', [$debitNote]) === 'cancelled', 'Approval cancellation left the Debit Note active');
        check(DB::value('SELECT voucher_id FROM exceptions WHERE id = ?', [$claim]) === null, 'Approval cancellation left the claim linked');
        $draft = Settlement::build($f['po']);
        $approved = Settlement::approve($f['po']);
        $journal = (int)line($approved, 'cash_discount')['voucher_id'];
        check(DB::value('SELECT t.base_type FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id WHERE v.id = ?', [$journal]) === 'Journal',
            'Applied cash discount was not booked as a Journal');
        amountIs(DB::value('SELECT amount FROM voucher_entries WHERE voucher_id = ? AND ledger_id = ?', [$journal, $f['party']]), 92250, 'Journal debit');
        amountIs(Purchase::clearance($f['po'])['cash_discount'], 92250, 'Clearance discount');
        Settlement::cancel($f['po'], 'Test reversal of discount');
        check(DB::value('SELECT status FROM vouchers WHERE id = ?', [$journal]) === 'cancelled', 'Approval cancellation left the Journal active');
    },
    '3. Final payment requires approval and an owner reason when over balance' => function () {
        $f = dealFixture();
        $body = ['po_id' => $f['po'], 'payment_kind' => 'final'];
        refused(fn() => payment($f, 500, $body), 409, 'approve the settlement');
        Settlement::build($f['po']);
        Settlement::approve($f['po']);
        $balance = Purchase::clearance($f['po'])['balance_payable'];
        refused(fn() => payment($f, $balance + 10, $body), 422, 'exceeds the balance');
        try {
            Auth::actAs('accountant');
            refused(fn() => payment($f, $balance + 10, $body + ['override_reason' => 'Test excess']), 422, 'exceeds the balance');
        } finally {
            Auth::actAs('owner');
        }
        $voucher = payment($f, $balance + 10, $body + ['override_reason' => 'Test excess']);
        check(DB::value('SELECT payment_kind FROM vouchers WHERE id = ?', [$voucher]) === 'final', 'Final payment not recorded');
        check(DB::value("SELECT note FROM audit_log WHERE entity = 'voucher' AND entity_id = ? AND action = 'final_payment_override'", [$voucher])
            === 'Test excess', 'Override reason missing from audit');
        amountIs(Purchase::clearance($f['po'])['balance_payable'], -10, 'Balance after owner override');
    },
    '4. Payment must link a deal or be marked On account' => function () {
        $f = dealFixture();
        DB::update('purchase_orders', $f['po'], ['status' => 'complete']);
        check((int)Settlement::openFor($f['party'])[0]['id'] === $f['po'], 'Completed unsettled deal missing from picker');
        refused(fn() => payment($f, 200, []), 422, 'Pick the deal');
        payment($f, 300, ['payment_kind' => 'on_account']);
        amountIs(Purchase::clearance($f['po'])['paid'], 0, 'On-account payment excluded from deal');
        payment($f, 5000, ['po_id' => $f['po']]);
        amountIs(Purchase::clearance($f['po'])['paid'], 5000, 'Linked payment included');
        Settlement::postTransfer(['type' => 'Receipt', 'date' => $f['date'], 'party_ledger_id' => $f['party']],
            [[$f['bank'], 100], [$f['party'], -100]], ['po_id' => $f['po']]);
        amountIs(Purchase::clearance($f['po'])['paid'], 4900, 'Linked supplier refund');
    },
    '5. Bank line posts against the selected deal' => function () {
        $f = dealFixture();
        $statement = DB::insert('bank_statements', ['bank_ledger_id' => $f['bank']]);
        $line = DB::insert('bank_lines', ['statement_id' => $statement, 'line_date' => $f['date'],
            'description' => 'Invented bank transfer against purchase deal', 'debit' => 750]);
        refused(fn() => Bank::post($line, ['ledger_id' => $f['party']]), 422, 'Pick the deal');
        $posted = Bank::post($line, ['ledger_id' => $f['party'], 'po_id' => $f['po'], 'payment_kind' => 'advance']);
        check((int)DB::value('SELECT po_id FROM vouchers WHERE id = ?', [$posted['voucher_id']]) === $f['po'], 'Bank voucher missing deal link');
        amountIs(Purchase::clearance($f['po'])['paid'], 750, 'Bank payment included');
        refused(fn() => Bank::post($line, ['ledger_id' => $f['party'], 'po_id' => $f['po']]), 409, 'already matched');
    },
    '6. Defer a claim, notify once when due and decide it later' => function () {
        $f = dealFixture();
        $id = shortage($f);
        $date = '2001-01-15';
        $ex = Claims::defer($id, $date, 'Test request for the weighbridge copy');
        check($ex['status'] === 'deferred' && $ex['follow_up_on'] === $date, 'Follow-up date or status missing');
        $link = "/needs-you?claim=$id";
        $count = fn() => (int)DB::value("SELECT COUNT(*) FROM notifications WHERE kind = 'claim_follow_ups' AND role = 'owner' AND link = ?", [$link]);
        Automations::claimFollowUps(new DateTimeImmutable('2001-01-14 08:00:00'));
        check($count() === 0, 'Reminder came before the follow-up date');
        $when = new DateTimeImmutable("$date 08:00:00");
        Automations::claimFollowUps($when);
        Automations::claimFollowUps($when->modify('+15 minutes'));
        check($count() === 1, 'Expected exactly one reminder for the claim');
        $decided = Loads::decide($id, 'yes', null, 'Test supplier confirmed');
        check($decided['status'] === 'yes' && $decided['follow_up_on'] === null && $decided['voucher_id'], 'Deferred claim could not be decided and booked');
        check(array_column(Claims::history($id)['events'], 'action') === ['defer', 'decide', 'recovery_booked'], 'Missing claim events');
    },
    '7. Reopen a booked claim and cancel its Debit Note' => function () {
        $f = dealFixture();
        $id = shortage($f);
        $decision = Loads::decide($id, 'yes', null, 'Test owner approved');
        $voucher = (int)$decision['voucher_id'];
        check($voucher > 0, 'Decision did not book a Debit Note');
        $draft = Settlement::build($f['po']);
        $line = line($draft, 'weight_shortage');
        Settlement::editLine($f['po'], (int)$line['id'], ['decision' => 'apply', 'amount' => 7000]);
        $approved = Settlement::approve($f['po']);
        $adjustment = (int)line($approved, 'weight_shortage')['approval_voucher_id'];
        check($adjustment > 0 && $adjustment !== $voucher, 'Booked claim adjustment missing');
        amountIs(Purchase::clearance($f['po'])['debit_notes'], 7000, 'Adjusted claim in clearance');
        $ex = Claims::reopen($id, 'Test supplier requested another weighing');
        check($ex['status'] === 'open' && !$ex['voucher_id'] && (int)$ex['reopened_count'] === 1, 'Claim did not reopen');
        check(DB::value('SELECT status FROM vouchers WHERE id = ?', [$voucher]) === 'cancelled', 'Debit Note still active');
        check(DB::value('SELECT status FROM vouchers WHERE id = ?', [$adjustment]) === 'cancelled', 'Claim adjustment still active');
        check(Settlement::get($f['po'])['stale'], 'Reopened claim did not invalidate final payment approval');
        check(array_column(Claims::history($id)['events'], 'action') === ['decide', 'recovery_booked', 'settlement_adjusted', 'reopen'], 'Missing reopen history');
        $new = Loads::decide($id, 'alter', ['amount' => 3000], 'Test corrected amount');
        check((int)$new['voucher_id'] > 0 && (int)$new['voucher_id'] !== $voucher, 'Re-deciding reused a cancelled Debit Note');
    },
    '8. Raise a quality claim, draft a letter and book its Debit Note' => function () {
        $f = dealFixture();
        DB::insert('quality_checks', ['load_id' => $f['load'], 'check_date' => $f['date'], 'moisture_pct' => 15.25, 'mesh6_g' => 280]);
        $claim = Claims::raiseQuality($f['load'], ['reason' => 'moisture', 'note' => 'Test sample was above the agreed moisture.',
            'basis' => 'weight', 'kg' => 50, 'rate' => 25]);
        $id = (int)$claim['id'];
        check($claim['kind'] === 'quality' && $claim['status'] === 'open', 'Quality claim not raised');
        $draft = Claims::draftLetter($id);
        foreach ([$f['lorry'], $f['bill'], '₹1,250.00', 'Moisture: 15.25%'] as $fragment) {
            check(str_contains($draft['text'], $fragment), "Letter missing $fragment");
        }
        $draft = Claims::draftLetter($id, $draft['text'] . "\nTest mill contact");
        refused(fn() => Claims::sendLetter($id, $draft['id']), 422, 'no email address');
        check(Claims::draftLetter($id)['id'] === $draft['id'], 'The printable draft was lost');
        Claims::reply($id, 'Test supplier confirmed reading the report.');
        $decided = Loads::decide($id, 'yes', null, 'Test approved recovery');
        $voucher = (int)$decided['voucher_id'];
        check($voucher > 0 && DB::value('SELECT t.base_type FROM voucher_types t JOIN vouchers v ON v.voucher_type_id = t.id WHERE v.id = ?', [$voucher]) === 'Debit Note',
            'No Debit Note booked for the quality claim');
        DB::update('ledgers', $f['party'], ['email' => 'quality-test@example.invalid']);
        $mail = Claims::sendLetter($id, $draft['id']);
        $html = DB::value('SELECT html FROM email_outbox WHERE id = ?', [$mail['id']]);
        check((bool)preg_match('/claim-debit-notes\/' . $voucher . '\?token=([a-f0-9]{64})/', (string)$html, $match),
            'Email did not contain the Debit Note PDF link');
        check(str_starts_with(Claims::debitNotePdf($voucher, $match[1]), '%PDF-1.4'), 'Debit Note link did not serve a PDF');
        refused(fn() => Claims::debitNotePdf($f['purchaseVoucher'], $match[1]), 404, 'invalid or has expired');
        check(array_column(Claims::history($id)['events'], 'action') === ['raised', 'letter_drafted', 'letter_drafted', 'supplier_reply', 'decide', 'recovery_booked', 'letter_sent'],
            'Quality claim history incomplete');
    },
];

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
$failed = 0;
try {
    foreach ($scenarios as $name => $run) {
        $pdo->exec('SAVEPOINT scenario');
        try {
            $run();
            $pdo->exec('SET CONSTRAINTS voucher_balanced IMMEDIATE');
            echo "PASS $name\n";
        } catch (Throwable $e) {
            $failed++;
            echo "FAIL $name - {$e->getMessage()}\n";
        } finally {
            $pdo->exec('ROLLBACK TO SAVEPOINT scenario');
            $pdo->exec('RELEASE SAVEPOINT scenario');
        }
    }
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
exit($failed ? 1 : 0);
