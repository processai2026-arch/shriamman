<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Bank;
use App\Domain\Books;
use App\Domain\OwnerReports;
use App\Domain\Purchase;
use App\Domain\Reports;
use App\Domain\Sales;
use App\Domain\Settlement;
use App\Domain\TallyIO;
use App\Jobs\Automations;

function check(bool $condition, string $reason): void
{
    if (!$condition) throw new RuntimeException($reason);
}

function refusal(callable $run, int $status, string $reason): HttpError
{
    try {
        $run();
    } catch (HttpError $error) {
        check($error->status === $status && str_contains($error->getMessage(), $reason), 'Unexpected refusal: ' . $error->getMessage());
        return $error;
    }
    throw new RuntimeException("Expected a refusal mentioning $reason");
}

function item(string $name, string $kind): int
{
    return DB::insert('stock_items', ['name' => $name, 'kind' => $kind, 'commodity' => $name, 'pack_kg' => 10,
        'unit_id' => DB::value("SELECT id FROM units WHERE name = 'Bag'")]);
}

$tag = bin2hex(random_bytes(5));
$scenarios = [
    'Scanned rows use the statement importer and show running balance errors' => function () use ($tag) {
        $bank = Books::ledgerId("D Bank $tag", 'Bank Accounts');
        $rows = Bank::ocrRows(['pages' => [
            ['page' => 2, 'rows' => [['date' => '2090-04-02', 'description' => 'Invented deposit', 'ref' => '000078', 'credit' => '50', 'balance' => '800']]],
            ['page' => 1, 'rows' => [
                ['description' => 'Opening Balance', 'balance' => '1000'],
                ['date' => '01/04/2090', 'description' => 'Invented transfer', 'ref' => '000077', 'debit' => '225', 'balance' => '775'],
            ]],
        ]]);
        check($rows[0]['page'] === 1 && isset(Bank::checkRows($rows)['issues'][2]), 'Expected the second page balance error');
        $scan = DB::insert('documents', ['doc_type' => 'bank_statement', 'file_path' => 'invented/test-scan.pdf',
            'original_name' => 'invented-test-scan.pdf', 'mime' => 'application/pdf', 'sha256' => hash('sha256', "D$tag"), 'status' => 'read',
            'fields' => ['rows' => $rows], 'uploaded_by' => Auth::id()]);
        refusal(fn() => Bank::import($bank, $rows, $scan), 422, 'highlighted');
        $rows[2]['balance'] = '825';
        check(Bank::checkRows($rows) === ['issues' => [], 'transactions' => 2], 'Expected two checked transactions');
        $import = Bank::import($bank, $rows, $scan);
        check($import['lines'] === 2 && (int)DB::value('SELECT document_id FROM bank_statements WHERE id = ?', [$import['statement_id']]) === $scan,
            'The scan transactions should import and link to the statement document');
        $spreadsheet = Bank::import($bank, [
            ['Date' => '01/04/2090', 'Narration' => 'Invented transfer', 'Ref' => '000077', 'Withdrawal' => '225', 'Balance' => '775'],
            ['Date' => '02/04/2090', 'Narration' => 'Invented deposit', 'Ref' => '000078', 'Deposit' => '50', 'Balance' => '825'],
        ]);
        check($spreadsheet['lines'] === 0 && $spreadsheet['skipped_duplicates'] === 2, 'The same spreadsheet transactions should be skipped');
    },
    'A matching debit suggests the supplier and deal and can be confirmed' => function () use ($tag) {
        $name = "Invented Supplier $tag";
        $party = Books::ledgerId($name, 'Sundry Creditors');
        $bank = Books::ledgerId("D Transfer Bank $tag", 'Bank Accounts');
        $purchases = Books::ledgerId("D Purchases $tag", 'Purchase Accounts');
        $raw = item("D Raw $tag", 'raw');
        $deal = Purchase::create(['party_ledger_id' => $party, 'item_id' => $raw, 'qty_kg' => 20,
            'rate_input' => 50, 'rate_unit' => 'kg', 'delivery_place' => 'theni', 'payment_terms' => 'cad', 'cd_percent' => 0]);
        $po = (int)$deal['id'];
        $godown = (int)DB::value("SELECT id FROM godowns WHERE name = 'Raw store'");
        Books::post(['type' => 'GST PURCHASE', 'date' => '2090-04-01', 'po_id' => $po, 'party_ledger_id' => $party],
            [[$purchases, 1000], [$party, -1000, 'new', "D-$tag"]], [[$raw, $godown, 'raw', 1, 2, 20, 50, 1000]]);
        $rates = array_column(OwnerReports::monthlyReview('2090-04')['buying_rates'], 'rates', 'item');
        check($rates["D Raw $tag"] === [30 => 50.0, 60 => 50.0, 90 => 50.0], 'Expected the posted rate in all three buying windows');
        check((float)Settlement::openFor($party)[0]['balance'] === 1000.0, 'Fixture should have a pending deal balance');
        $result = Bank::import($bank, [['date' => '2090-04-02', 'description' => "RTGS $name", 'ref' => 'EXMP000012345678', 'debit' => 1000]]);
        $line = DB::one('SELECT id, suggestion, voucher_id FROM bank_lines WHERE statement_id = ?', [$result['statement_id']]);
        $suggestion = json_decode($line['suggestion'], true, flags: JSON_THROW_ON_ERROR);
        check($line['voucher_id'] === null && $suggestion['ledger_id'] === $party && $suggestion['po_id'] === $po, 'Expected the matching supplier and deal without automatic posting');
        $posted = Bank::post((int)$line['id'], $suggestion + ['confirm_suggestion' => true]);
        check((int)DB::value('SELECT po_id FROM vouchers WHERE id = ?', [$posted['voucher_id']]) === $po, 'The confirmed voucher should carry the deal');
    },
    'Opening bill mismatch is refused and valid openings can be allocated against a payment' => function () use ($tag) {
        $name = "Invented Opening Supplier $tag";
        $party = Books::ledgerId($name, 'Sundry Creditors');
        DB::update('ledgers', $party, ['opening_balance' => -1200]);
        $books = new DateTimeImmutable(DB::value('SELECT books_from FROM company WHERE id = 1'));
        $row = ['Party' => $name, 'Bill No' => 'OPEN-001', 'Bill Date' => $books->modify('-5 days')->format('Y-m-d'),
            'Due Date' => $books->modify('+25 days')->format('Y-m-d'), 'Amount' => 1000, 'Dr/Cr' => 'Cr'];
        $preview = TallyIO::importOpeningBills([$row], false);
        check((float)$preview['differences'][0]['difference'] === -200.0, 'Expected a credit difference of 200');
        $error = refusal(fn() => TallyIO::importOpeningBills([$row], true), 422, '200.00');
        check((float)$error->extra['extra']['differences'][0]['difference'] === -200.0, 'The refusal should include the difference');
        check(!DB::value('SELECT 1 FROM opening_bills WHERE ledger_id = ?', [$party]), 'The refused import should leave no opening bill');
        check(TallyIO::importOpeningBills([$row], true, true, $preview['difference_token'])['applied'],
            'The owner should be able to approve the exact previewed difference');
        $parties = array_column(Reports::outstandings('payables')['parties'], null, 'ledger_id');
        check((float)$parties[$party]['on_account'] === 200.0, 'An approved remainder should stay On Account');
        $row['Amount'] = 1200;
        check(TallyIO::importOpeningBills([$row], true)['applied'], 'The balanced opening should import');
        $bank = Books::ledgerId("D Opening Bill Bank $tag", 'Bank Accounts');
        Books::post(['type' => 'Payment', 'date' => $books->format('Y-m-d'), 'party_ledger_id' => $party],
            [[$party, 250, 'agst', 'OPEN-001'], [$bank, -250]]);
        $parties = array_column(Reports::outstandings('payables')['parties'], null, 'ledger_id');
        check((float)$parties[$party]['balance'] === 950.0 && (float)$parties[$party]['bills'][0]['pending'] === 950.0,
            'The bill and ledger balance should both fall by the payment without double-posting the opening');
    },
    'Opening stock posts a single journal and cannot be replaced after a sale' => function () use ($tag) {
        $name = "D Opening Dal $tag";
        $item = item($name, 'finished');
        $party = Books::ledgerId("D Stock Customer $tag", 'Sundry Debtors');
        $row = ['Item' => $name, 'Godown' => 'FG store', 'Bags' => 10, 'Kg' => 100, 'Value' => 5000];
        $opening = TallyIO::importOpeningStock([$row], true);
        $voucher = DB::one('SELECT v.voucher_date, t.name, t.base_type FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id WHERE v.id = ?', [$opening['voucher_id']]);
        check($voucher['name'] === 'Opening Stock' && $voucher['base_type'] === 'Stock Journal'
            && $voucher['voucher_date'] === DB::value('SELECT books_from FROM company WHERE id = 1'), 'Expected one Stock Journal dated at the books start');
        $replaced = TallyIO::importOpeningStock([$row], true);
        check((int)DB::value("SELECT COUNT(*) FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id WHERE t.name = 'Opening Stock' AND v.status = 'active'") === 1
            && $replaced['voucher_id'] !== $opening['voucher_id'], 'Replacing before a movement should leave one active journal');
        $sale = Sales::create(['party_ledger_id' => $party, 'date' => '2090-04-03',
            'lines' => [['item_id' => $item, 'kg' => 10, 'rate_per_kg' => 80]]]);
        $review = OwnerReports::monthlyReview('2090-04');
        $margins = array_column($review['margins'], null, 'item');
        check((float)$margins[$name]['margin'] === 300.0 && (float)$margins[$name]['percent'] === 37.5,
            'Expected the review margin to use the sale value and posted stock cost');
        refusal(fn() => TallyIO::importOpeningStock([$row], true), 409, 'Stock has moved');
        Books::cancel((int)$sale['voucher_id'], 'Invented scenario');
        refusal(fn() => TallyIO::importOpeningStock([$row], true), 409, 'Stock has moved');
    },
    'Changes export carries the original voucher GUID, type and number on cancellation' => function () use ($tag) {
        $cash = Books::ledgerId("D Export Cash $tag", 'Cash-in-Hand');
        $income = Books::ledgerId("D Export Income $tag", 'Sales Accounts');
        $date = '2090-08-09';
        $voucher = Books::post(['type' => 'Journal', 'date' => $date], [[$cash, 100], [$income, -100]]);
        $guid = "amman-voucher-$voucher";
        $full = new SimpleXMLElement(TallyIO::vouchersXml($date, $date));
        $create = $full->xpath("//VOUCHER[@REMOTEID='$guid']")[0] ?? null;
        check($create && (string)$create['ACTION'] === 'Create' && (string)$create->GUID === $guid, 'Expected original GUID and Create action');
        Books::cancel($voucher, 'Invented export scenario');
        $changes = new SimpleXMLElement(TallyIO::vouchersXml($date, $date, 'changes'));
        $cancel = $changes->xpath("//VOUCHER[@REMOTEID='$guid']")[0] ?? null;
        check($cancel && (string)$cancel['ACTION'] === 'Cancel' && (string)$cancel->GUID === $guid
            && (string)$cancel->VOUCHERNUMBER === (string)$create->VOUCHERNUMBER
            && (string)$cancel->VOUCHERTYPENAME === (string)$create->VOUCHERTYPENAME, 'Expected cancellation for the original voucher identity');
        $next = new SimpleXMLElement(TallyIO::vouchersXml($date, $date, 'changes'));
        check(!$next->xpath("//VOUCHER[@REMOTEID='$guid']"), 'The same cancellation should not be exported twice');
        $type = array_column(TallyIO::reconciliation($date, $date), null, 'voucher_type')['Journal'];
        check((int)$type['cancelled'] > 0, 'Expected the cancellation in the voucher reconciliation');
    },
    'Month-end and customer follow-up notifications run once per period' => function () use ($tag) {
        $supplier = Books::ledgerId("D Debit Supplier $tag", 'Sundry Creditors');
        DB::update('ledgers', $supplier, ['opening_balance' => 750]);
        $customer = Books::ledgerId("D Overdue Customer $tag", 'Sundry Debtors');
        $income = Books::ledgerId("D Follow-up Sales $tag", 'Sales Accounts');
        DB::update('ledgers', $customer, ['credit_days' => 10]);
        Books::post(['type' => 'GST SALES', 'date' => '2090-03-15', 'party_ledger_id' => $customer],
            [[$customer, 500, 'new', "D-OLDEST-$tag"], [$income, -500]]);
        Books::post(['type' => 'GST SALES', 'date' => '2090-03-16', 'party_ledger_id' => $customer],
            [[$customer, 300, 'new', "D-SECOND-$tag"], [$income, -300]]);
        Books::post(['type' => 'GST SALES', 'date' => '2090-03-30', 'party_ledger_id' => $customer],
            [[$customer, 100, 'new', "D-NEW-$tag"], [$income, -100]]);
        $now = new DateTimeImmutable('2090-04-01 08:00');
        $rows = array_column(OwnerReports::ledgerCheck('2090-03-31'), null, 'id');
        check((float)$rows[$supplier]['balance'] === 750.0, 'Expected the supplier debit balance in the month-end review');
        $rows = array_column(OwnerReports::customerFollowUps('2090-04-01'), null, 'ledger_id');
        check($rows[$customer]['amount'] === 800.0 && $rows[$customer]['days_overdue'] === 7
            && $rows[$customer]['bills'][0]['bill'] === "D-OLDEST-$tag", 'Expected both overdue bills with the oldest first');
        check(isset(Automations::monthEndLedgerCheck($now)['ledgers']) && Automations::monthEndLedgerCheck($now) === null, 'Month-end job should run once');
        $notices = fn(string $kind, string $link) => DB::all('SELECT body FROM notifications WHERE kind = ? AND link = ? ORDER BY id', [$kind, $link]);
        check(count($notices('month_end_ledger_check', "/ledgers/$supplier")) === 1, 'Expected one linked supplier alert');
        Automations::customerFollowUps($now);
        check(Automations::customerFollowUps($now) === null, 'Follow-up job should run once a day');
        Automations::customerFollowUps($now->modify('+1 day'));
        Automations::customerFollowUps($now->modify('+2 days'));
        $customerNotices = fn() => $notices('customer_follow_ups', "/sales/customers/$customer?tab=bills");
        check(count($customerNotices()) === 1 && str_contains($customerNotices()[0]['body'], "D-OLDEST-$tag"), 'Expected one owner reminder draft in three days');
        Automations::customerFollowUps($now->modify('+3 days'));
        check(count($customerNotices()) === 2, 'Expected the next reminder when three days have elapsed');
        $review = OwnerReports::monthlyReview('2090-03');
        check((float)$review['totals']['sales']['current']['amount'] >= 900.0 && $review['months']['last_year'] === '2089-03',
            'The monthly review should include the posted sales and last-year period');
        check(isset(Automations::monthlyReview($now)['month']) && Automations::monthlyReview($now) === null, 'Monthly review job should run once');
    },
];

$failed = 0;
Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
try {
    DB::exec("UPDATE rules SET value = '3'::jsonb WHERE key = 'customer_followup_every_days'");
    foreach ($scenarios as $description => $run) {
        $pdo->exec('SAVEPOINT scenario');
        try {
            $run();
            echo "PASS $description\n";
        } catch (Throwable $error) {
            $failed++;
            echo "FAIL $description: {$error->getMessage()}\n";
        } finally {
            $pdo->exec('ROLLBACK TO SAVEPOINT scenario');
            $pdo->exec('RELEASE SAVEPOINT scenario');
        }
    }
} finally {
    $pdo->rollBack();
}
exit($failed ? 1 : 0);
