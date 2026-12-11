<?php
declare(strict_types=1);

// Run on a migrated disposable database with a synthetic owner login. Every scenario rolls back.
require __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Bank;
use App\Domain\Books;
use App\Domain\Purchase;
use App\Domain\PurchaseBankPosting;
use App\Domain\Settlement;

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function refuse(callable $fn, int $status, string $message): void
{
    try {
        $fn();
    } catch (HttpError $error) {
        verify($error->status === $status && str_contains($error->getMessage(), $message), $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected HTTP $status containing $message.");
}

function fixture(): array
{
    $tag = bin2hex(random_bytes(3));
    $name = "Invented Supplier $tag";
    $supplier = Books::ledgerId($name, 'Sundry Creditors');
    $bank = Books::ledgerId("Invented Reconciliation Bank $tag", 'Bank Accounts');
    $item = DB::insert('stock_items', ['name' => "Invented Raw $tag", 'kind' => 'raw', 'commodity' => 'Fixture',
        'unit_id' => (int)DB::value("SELECT id FROM units WHERE symbol = 'kgs'")]);
    $deal = Purchase::create(['party_ledger_id' => $supplier, 'item_id' => $item, 'qty_kg' => 1000, 'order_date' => '2091-03-01',
        'rate_input' => 50, 'rate_unit' => 'kg', 'delivery_place' => 'theni', 'payment_terms' => 'advance', 'cd_percent' => 0]);
    return ['bank' => $bank, 'name' => $name, 'supplier' => $supplier, 'po' => (int)$deal['id'], 'ref' => (int)$deal['ref_no'], 'tag' => $tag];
}

function voucher(array $f, int $ledger, float $amount, string $narration, string $type = 'Payment', string $date = '2091-04-02', bool $withDeal = false): int
{
    return Books::post(['type' => $type, 'date' => $date, 'party_ledger_id' => $ledger,
        'po_id' => $withDeal ? $f['po'] : null, 'narration' => $narration],
        [[$ledger, $amount], [$f['bank'], -$amount]]);
}

function bankLine(array $f, string $description, float $amount, ?string $reference = null, string $date = '2091-04-02'): int
{
    $row = ['date' => $date, 'description' => $description, $amount < 0 ? 'credit' : 'debit' => abs($amount), 'ref' => $reference];
    $result = Bank::import($f['bank'], [$row], null, true, 'synthetic.csv');
    verify($result['lines'] === 1 && $result['matched'] === 0, 'Browser import must leave the new line open.');
    return (int)DB::value('SELECT id FROM bank_lines WHERE statement_id = ?', [$result['statement_id']]);
}

function resolution(array $review, int $voucher, array $extra = []): array
{
    return $extra + ['action' => 'match', 'voucher_id' => $voucher, 'review_token' => $review['review_token']];
}

function evidence(string $type, array $fields): int
{
    return DB::insert('documents', ['doc_type' => $type, 'file_path' => 'synthetic/test.pdf', 'original_name' => 'synthetic.pdf',
        'mime' => 'application/pdf', 'sha256' => bin2hex(random_bytes(32)), 'status' => 'read', 'fields' => $fields,
        'uploaded_by' => Auth::id()]);
}

$scenarios = [
    'Recognized lines show typed bank vouchers and their counterparty, deal and evidence' => function () {
        $f = fixture();
        $cases = [
            ['Freight', 'Lorry freight', Books::ledgerId('Invented Lorry Freight Payable', 'Current Liabilities'), 700, 'Payment'],
            ['TDS', 'TDS 194Q remittance', Books::ledgerId('Invented TDS Payable', 'Duties & Taxes'), 130, 'Payment'],
            ['Cash discount', 'Cash discount refund', Books::ledgerId('Invented Cash Discount Received', 'Indirect Incomes'), -390, 'Receipt'],
            ['Advance', "Advance {$f['name']} Ref {$f['ref']}", $f['supplier'], 1100, 'Payment'],
            ['Petty expense', 'Hamali', Books::ledgerId('Invented Hamali', 'Direct Expenses'), 60, 'Payment'],
        ];
        foreach ($cases as $i => [$category, $description, $ledger, $amount, $type]) {
            $ref = 'SYNX001234567' . $i;
            $id = voucher($f, $ledger, $amount, "Payment reference $ref", $type, withDeal: $category === 'Advance');
            $doc = null;
            if ($category === 'Advance') {
                DB::update('vouchers', $id, ['payment_kind' => 'advance']);
                $doc = evidence('supplier_payment_voucher', ['reference' => $ref, 'amount' => $amount]);
                DB::insert('purchase_payment_evidence', ['document_id' => $doc, 'voucher_id' => $id], false);
            }
            $line = bankLine($f, $description, $amount, $ref);
            $review = Bank::review($line);
            verify($review['source']['name'] === 'synthetic.csv' && $review['categories'] === [$category], 'Missing source or narration class.');
            verify($review['recommended_voucher_id'] === $id && $review['candidates'][0]['categories'] === [$category], 'Missing typed voucher evidence.');
            if ($doc) verify($review['candidates'][0]['document']['id'] === $doc
                && in_array('The linked supplier payment document contains the statement reference', $review['candidates'][0]['evidence'], true),
                'Missing linked supplier voucher document or reference evidence.');
            $statement = (int)DB::value('SELECT statement_id FROM bank_lines WHERE id = ?', [$line]);
            verify(Bank::autoMatch($statement)['matched'] === 0, 'Legacy rematch must respect the saved review mode.');
            $count = (int)DB::value('SELECT count(*) FROM vouchers');
            $review = Bank::review($line);
            Bank::resolveReview($line, resolution($review, $id));
            $saved = DB::one('SELECT * FROM bank_lines WHERE id = ?', [$line]);
            verify($saved['voucher_id'] === $id && $saved['category'] === $category && $saved['review_ledger_id'] === $ledger, 'Review linkage was not saved.');
            if ($doc) verify($saved['review_po_id'] === $f['po'], 'Existing voucher deal was not retained.');
            verify((int)DB::value('SELECT count(*) FROM vouchers') === $count, 'Reconciling an existing voucher posted again.');
            refuse(fn() => Bank::resolveReview($line, resolution($review, $id)), 409, 'already matched');
        }
    },
    'Alphanumeric references disambiguate same amounts and conflicting refs stay open' => function () {
        $f = fixture();
        $wrong = voucher($f, $f['supplier'], 901, 'Payment reference MOCK001234568');
        $right = voucher($f, $f['supplier'], 901, 'Payment reference MOCK001234567', date: '2091-03-20');
        $line = bankLine($f, "RTGS MOCK001234567 {$f['name']}", 901);
        $review = Bank::review($line);
        verify($review['recommended_voucher_id'] === $right, 'The full UTR should outweigh the nearer same amount.');
        refuse(fn() => Bank::resolveReview($line, resolution($review, $wrong, ['note' => 'Checked'])), 409, 'matching references');
        Bank::resolveReview($line, resolution($review, $right));
    },
    'Same-amount lines without distinguishing evidence require an operator reason' => function () {
        $f = fixture();
        $first = voucher($f, $f['supplier'], 500, 'First transfer');
        voucher($f, $f['supplier'], 500, 'Second transfer');
        $line = bankLine($f, $f['name'], 500);
        $review = Bank::review($line);
        verify($review['recommended_voucher_id'] === null && count($review['candidates']) === 2 && !$review['can_post'], 'An ambiguous line became actionable as a new payment.');
        refuse(fn() => Bank::resolveReview($line, resolution($review, $first)), 422, 'Record why');
        Bank::resolveReview($line, ['action' => 'investigate', 'review_token' => $review['review_token'], 'note' => 'Ask owner for the bank slip.',
            'category' => 'Advance', 'po_id' => $f['po'], 'counterparty_ledger_id' => $f['supplier']]);
        $saved = DB::one('SELECT * FROM bank_lines WHERE id = ?', [$line]);
        verify($saved['voucher_id'] === null && in_array($saved['status'], ['suggested', 'unmatched'], true)
            && $saved['review_po_id'] === $f['po'] && $saved['review_ledger_id'] === $f['supplier'], 'Investigation should keep the line open with existing records.');
        refuse(fn() => Bank::resolveReview($line, resolution($review, $first, ['note' => 'Checked'])), 409, 'changed');
        $review = Bank::review($line);
        Bank::resolveReview($line, resolution($review, $first, ['note' => 'Verified against the owner’s bank slip.']));
    },
    'Deduction journals and reversing vouchers never become bank matches' => function () {
        $f = fixture();
        $tds = Books::ledgerId('Invented TDS Payable', 'Duties & Taxes');
        $journal = Books::post(['type' => 'Journal', 'date' => '2091-04-02', 'po_id' => $f['po'], 'narration' => 'TDS 194Q deduction'],
            [[$f['supplier'], 210], [$tds, -210]]);
        $line = bankLine($f, "TDS 194Q Ref {$f['ref']}", 210);
        $review = Bank::review($line);
        verify(!$review['candidates'] && !$review['can_post'] && $review['accounting_evidence'][0]['id'] === $journal, 'The journal should only appear as supporting evidence.');
        refuse(fn() => Bank::post($line, ['review_token' => $review['review_token'], 'ledger_id' => $tds, 'category' => 'Other']), 409, 'supporting records');
        $mixed = bankLine($f, "Cash discount and advance {$f['name']}", 220);
        $review = Bank::review($mixed);
        verify(!$review['can_post'] && !$review['recommended_voucher_id'], 'Mixed deduction narration must stay in review.');
        $reverse = voucher($f, $f['supplier'], 230, 'Reversing entry', 'Reversing Journal');
        $line = bankLine($f, 'RTGS adjustment', 230);
        $review = Bank::review($line);
        verify(!$review['candidates'] && !$review['can_post'], 'A reversing journal was treated as a bank movement.');
        refuse(fn() => Bank::resolveReview($line, resolution($review, $reverse)), 409, 'available posted voucher');
    },
    'Stale, reused, cancelled and changed document evidence is refused' => function () {
        $f = fixture();
        $id = voucher($f, $f['supplier'], 323, 'Invented transfer');
        $a = bankLine($f, 'First imported debit', 323);
        $b = bankLine($f, 'Different line, same value', 323, date: '2091-04-03');
        $both = Bank::review($b);
        Bank::resolveReview($a, resolution(Bank::review($a), $id));
        refuse(fn() => Bank::resolveReview($b, resolution($both, $id)), 409, 'changed');
        $reused = Bank::review($b);
        verify(!$reused['candidates'] && !$reused['can_post'], 'The linked voucher must send the possible duplicate to investigation.');
        $id = voucher($f, $f['supplier'], 324, 'Invented payment');
        $line = bankLine($f, 'Cancellation case', 324);
        $old = Bank::review($line);
        Books::cancel($id, 'Synthetic cancellation');
        refuse(fn() => Bank::resolveReview($line, resolution($old, $id)), 409, 'changed');
        $id = voucher($f, $f['supplier'], 325, 'Transfer with evidence');
        $doc = evidence('supplier_payment_voucher', ['amount' => 325]);
        DB::insert('purchase_payment_evidence', ['document_id' => $doc, 'voucher_id' => $id], false);
        $line = bankLine($f, 'Supplier document case', 325);
        $old = Bank::review($line);
        DB::update('documents', $doc, ['fields' => ['amount' => 326]]);
        refuse(fn() => Bank::resolveReview($line, resolution($old, $id)), 409, 'changed');
    },
    'Scanned statement provenance is retained and any later source change blocks consent' => function () {
        $f = fixture();
        $rows = [['date' => '2091-04-02', 'description' => 'Evidence test', 'debit' => 310, 'balance' => 970, 'page' => 2]];
        $doc = evidence('bank_statement', ['rows' => $rows]);
        $id = voucher($f, $f['supplier'], 310, 'Posted evidence test');
        $import = Bank::import($f['bank'], $rows, $doc, true);
        $line = (int)DB::value('SELECT id FROM bank_lines WHERE statement_id = ?', [$import['statement_id']]);
        $review = Bank::review($line);
        verify($review['source']['document_id'] === $doc && $review['source']['page'] === 2, 'Statement scan/page not in the review.');
        DB::update('documents', $doc, ['status' => 'redacted']);
        refuse(fn() => Bank::resolveReview($line, resolution($review, $id)), 409, 'original statement source');
    },
    'Matching rechecks both bank and voucher days, month locks, and books start' => function () {
        $f = fixture();
        $id = voucher($f, $f['supplier'], 151, 'Boundary voucher', date: '2091-03-31');
        $line = bankLine($f, 'Boundary bank line', 151);
        $review = Bank::review($line);
        $confirm = fn() => Bank::resolveReview($line, resolution($review, $id));
        DB::insert('bank_reconciliation_locks', ['bank_ledger_id' => $f['bank'], 'lock_date' => '2091-03-01', 'granularity' => 'month'], false);
        refuse($confirm, 409, 'month containing 2091-03-31');
        DB::exec("DELETE FROM bank_reconciliation_locks WHERE bank_ledger_id = ?", [$f['bank']]);
        DB::insert('bank_reconciliation_locks', ['bank_ledger_id' => $f['bank'], 'lock_date' => '2091-04-02', 'granularity' => 'day'], false);
        refuse($confirm, 409, 'day containing 2091-04-02');
        DB::exec("DELETE FROM bank_reconciliation_locks WHERE bank_ledger_id = ?", [$f['bank']]);
        DB::update('company', 1, ['books_from' => '2091-04-01']);
        refuse($confirm, 409, 'books start');
        DB::update('company', 1, ['books_from' => '2091-03-01']);
        $confirm();
    },
    'The operator can confirm an explicit advance once and duplicate imports stay deduplicated' => function () {
        $f = fixture();
        $line = bankLine($f, "Advance {$f['name']} PO {$f['ref']}", 2000, 'MOCK001234569');
        $review = Bank::review($line);
        $s = $review['suggestion'];
        verify($s['po_id'] === $f['po'] && $s['ledger_id'] === $f['supplier'] && $s['payment_kind'] === 'advance', 'The amount and Ref did not resolve the explicit advance.');
        $in = ['ledger_id' => $f['supplier'], 'po_id' => $f['po'], 'payment_kind' => 'advance', 'category' => 'Advance', 'confirm_suggestion' => true];
        refuse(fn() => Bank::post($line, $in), 422, 'review_token');
        $before = (int)DB::value('SELECT count(*) FROM vouchers');
        $posted = Bank::post($line, $in + ['review_token' => $review['review_token']]);
        verify((int)DB::value('SELECT count(*) FROM vouchers') === $before + 1 && (int)DB::value('SELECT po_id FROM vouchers WHERE id = ?', [$posted['voucher_id']]) === $f['po'], 'Expected one posted voucher on the selected deal.');
        $dup = Bank::import($f['bank'], [['date' => '2091-04-03', 'description' => 'Edited narration', 'ref' => 'mock001234569', 'debit' => 2000]], null, true);
        verify($dup['skipped_duplicates'] === 1 && $dup['lines'] === 0, 'Overlapping statement duplicated the transfer.');
    },
    'An unallocated withdrawal stays open until the operator enters a valid ledger' => function () {
        $f = fixture();
        $line = bankLine($f, 'Unloading charges', 80);
        $review = Bank::review($line);
        $in = ['review_token' => $review['review_token'], 'category' => 'Petty expense'];
        refuse(fn() => Bank::post($line, $in), 422, 'ledger_id');
        refuse(fn() => Bank::post($line, $in + ['ledger_id' => $f['supplier']]), 422, 'expense ledger');
        verify(DB::value('SELECT voucher_id FROM bank_lines WHERE id = ?', [$line]) === null, 'An unidentified expense posted.');
        $expense = Books::ledgerId('Invented Unloading Expense', 'Direct Expenses');
        $posted = Bank::post($line, $in + ['ledger_id' => $expense]);
        verify((int)DB::value('SELECT review_ledger_id FROM bank_lines WHERE voucher_id = ?', [$posted['voucher_id']]) === $expense, 'The chosen expense ledger was not saved.');
    },
    'Owner can remit two existing TDS accruals in one statement debit' => function () {
        $f = fixture();
        $tax = Books::ledgerId('TDS Payable (194Q)', 'Duties & Taxes');
        $sources = [];
        foreach ([40, 60] as $amount) {
            $journal = Books::post(['type' => 'Journal', 'date' => '2091-04-01', 'po_id' => $f['po'],
                'narration' => 'Fixture TDS withheld'], [[$f['supplier'], $amount], [$tax, -$amount]]);
            DB::insert('tds_entries', ['section' => '194Q', 'fy' => '2091-92', 'party_ledger_id' => $f['supplier'],
                'voucher_id' => $journal, 'base_amount' => $amount * 1000, 'rate_pct' => .1, 'tds_amount' => $amount]);
            $sources[] = $journal;
        }
        $line = bankLine($f, "TDS 194Q Ref {$f['ref']}", 100, 'MOCK981024569');
        $review = Bank::review($line);
        verify(array_map('intval', array_column($review['purchase_posting']['sources'], 'id')) === $sources,
            'TDS remittance did not find the two booked liabilities.');
        $in = ['review_token' => $review['review_token'], 'confirm_purchase_post' => true, 'category' => 'TDS',
            'note' => 'Checked the synthetic TDS challan reference.'];
        refuse(fn() => Bank::post($line, $in + ['source_voucher_ids' => [$sources[0]]], true), 422, 'do not cover');
        $posted = Bank::post($line, $in + ['source_voucher_ids' => $sources], true);
        verify((float)DB::value('SELECT sum(amount) FROM purchase_bank_allocations WHERE voucher_id = ?', [$posted['voucher_id']]) === 100.0
            && (float)DB::value('SELECT amount FROM voucher_entries WHERE voucher_id = ? AND ledger_id = ?', [$posted['voucher_id'], $tax]) === 100.0,
            'Remittance did not clear the liability exactly once.');
        refuse(fn() => Books::cancel($sources[0], 'Fixture cancellation'), 409, 'linked to a posted bank payment');
    },
    'Guided petty expense links to the order without reducing supplier balance' => function () {
        $f = fixture();
        $expense = Books::ledgerId('Fixture petty expenses', 'Direct Expenses');
        $line = bankLine($f, "Unloading charges Ref {$f['ref']}", 43);
        $review = Bank::review($line);
        $before = Settlement::bookValues(Purchase::get($f['po']))['balance_payable'];
        $posted = Bank::post($line, ['review_token' => $review['review_token'], 'confirm_purchase_post' => true,
            'po_id' => $f['po'], 'category' => 'Petty expense', 'ledger_id' => $expense, 'note' => 'Owner verified the receipt.'], true);
        $costs = PurchaseBankPosting::pettyExpenses($f['po']);
        verify(count($costs) === 1 && (int)$costs[0]['id'] === (int)$posted['voucher_id'] && (float)$costs[0]['amount'] === 43.0,
            'The posted expense was absent from the purchase cost.');
        verify(Settlement::bookValues(Purchase::get($f['po']))['balance_payable'] === $before, 'An expense changed the supplier balance.');
    },
    'Cash cutting requires a real credit for a supplier refund' => function () {
        $f = fixture();
        $withdrawal = bankLine($f, "Cash cutting Ref {$f['ref']}", 57);
        verify(!Bank::review($withdrawal)['purchase_posting'], 'A non-cash deduction became a new withdrawal.');
        $credit = bankLine($f, "Cash cutting refund Ref {$f['ref']}", -57);
        $review = Bank::review($credit);
        $posted = Bank::post($credit, ['review_token' => $review['review_token'], 'confirm_purchase_post' => true,
            'po_id' => $f['po'], 'category' => 'Cash discount', 'note' => 'Synthetic supplier refund verified.'], true);
        verify((float)DB::value('SELECT amount FROM voucher_entries WHERE voucher_id = ? AND ledger_id = ?', [$posted['voucher_id'], $f['bank']]) === 57.0,
            'The confirmed cash cutting refund was not recorded as a bank credit.');
        refuse(fn() => Bank::post($credit, ['confirm_purchase_post' => true], true), 409, 'already matched');
    },
    'Direct callers retain straightforward legacy automatic matching' => function () {
        $f = fixture();
        $id = voucher($f, $f['supplier'], 201, 'Legacy transfer');
        $import = Bank::import($f['bank'], [['date' => '2091-04-02', 'description' => 'Legacy import', 'debit' => 201]]);
        verify($import['matched'] === 1 && (int)DB::value('SELECT voucher_id FROM bank_lines WHERE statement_id = ?', [$import['statement_id']]) === $id,
            'The direct import did not reconcile its single existing voucher.');
    },
];

Auth::actAs('owner');
$pdo = DB::pdo();
$failed = 0;
$pdo->beginTransaction();
try {
    foreach ($scenarios as $description => $scenario) {
        $pdo->exec('SAVEPOINT scenario');
        try {
            $scenario();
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
