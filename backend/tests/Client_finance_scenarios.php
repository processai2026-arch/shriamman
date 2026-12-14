<?php
declare(strict_types=1);

// Synthetic transactions on a disposable, migrated database. Each example rolls back independently.
require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Agent;
use App\Ai\Briefing;
use App\Ai\DataSets;
use App\Ai\Documents;
use App\Ai\Meta;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Router;
use App\Core\Rules;
use App\Domain\Bank;
use App\Domain\Books;
use App\Domain\LoadEvidence;
use App\Domain\Loads;
use App\Domain\Purchase;
use App\Domain\PurchaseAdjustments;
use App\Domain\PurchaseVerification;
use App\Domain\Settlement;
use App\Domain\SupplierDisputes;
use App\Jobs\Automations;

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function refused(callable $action, int $code): void
{
    try {
        $action();
    } catch (HttpError $e) {
        check($e->status === $code, $e->getMessage());
        return;
    }
    throw new RuntimeException("Expected HTTP $code");
}

function card(string $action, array $values): array
{
    $cid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Synthetic test', 'approval_mode' => 'manual']);
    [$result, $card] = Agent::runTool(Meta::ACTION_TOOL, ['action' => $action] + $values, $cid);
    check(($card['type'] ?? '') === 'confirm' && DB::value('SELECT risk FROM ai_confirm_tokens WHERE token = ?', [$card['token']]) === 'high',
        'Expected an explicit confirmation card. ' . json_encode($result));
    return $card;
}

function statement(int $bank, string $name, float $amount, string $ref = 'TEST88990011'): array
{
    $result = Bank::import($bank, [['date' => '2092-05-08', 'description' => "NEFT $name", 'ref' => $ref, 'debit' => $amount]], null, true);
    return $result + ['line' => DB::one('SELECT * FROM bank_lines WHERE statement_id = ?', [$result['statement_id']])];
}

function evidence(?int $load, string $type, array $fields): int
{
    return DB::insert('documents', ['load_id' => $load, 'doc_type' => $type, 'fields' => $fields, 'confidence' => 0.98,
        'status' => 'read', 'mime' => 'application/pdf', 'file_path' => 'test/invoice.pdf', 'sha256' => bin2hex(random_bytes(32)),
        'uploaded_by' => Auth::id()]);
}

function lorry(string $supplier, int $kg, int $rate = 87): int
{
    $plate = ['vehicle_no' => 'ZZ91AB' . random_int(1000, 9999)];
    $terms = $plate + ['item' => 'FAQ Urad', 'seller' => $supplier, 'bags' => $kg / 50, 'proforma_no' => 'PF-' . $plate['vehicle_no']];
    $invoice = evidence(null, 'tax_invoice', $terms + ['bill_no' => 'INV-' . $plate['vehicle_no'], 'bill_date' => '2092-05-07',
        'kg' => $kg, 'rate_per_kg' => $rate, 'amount' => $kg * $rate, 'is_original' => true]);
    $id = Documents::matchRead($invoice);
    check($id !== null, 'A discounted invoice did not find its order.');
    evidence($id, 'proforma', $terms + ['date' => '2092-05-05', 'qty' => $kg, 'qty_unit' => 'kg', 'rate' => 90,
        'rate_unit' => 'kg', 'amount' => $kg * 90]);
    evidence($id, 'lorry_receipt', $plate + ['lr_no' => "LR-$id", 'date' => '2092-05-06', 'transporter' => 'Test Carrier',
        'from' => 'Chennai', 'to' => 'Theni', 'weight_ton' => $kg / 1000, 'freight' => 0]);
    evidence($id, 'origin_weighbridge', $plate + ['material' => 'Urad', 'net' => $kg, 'gross' => $kg + 10000,
        'tare' => 10000, 'at' => '2092-05-06 08:00']);
    evidence($id, 'theni_weighbridge', $plate + ['net' => $kg, 'at' => '2092-05-06 18:00']);
    evidence($id, 'gps_photo', ['plate' => $plate['vehicle_no'], 'at' => '2092-05-06 18:30', 'lat' => 10, 'lng' => 77, 'place' => 'Theni']);
    LoadEvidence::change($id, ['action' => 'quality_ok']);
    return $id;
}

Auth::actAs('owner');
DB::pdo()->beginTransaction();
$failed = 0;
function scenario(string $name, callable $test): void
{
    global $failed;
    DB::exec('SAVEPOINT finance_case');
    try {
        $test();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL $name — {$e->getMessage()} at {$e->getFile()} line {$e->getLine()}\n";
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT finance_case');
        DB::exec('RELEASE SAVEPOINT finance_case');
        Rules::forget();
        Auth::actAs('owner');
    }
}

try {
    foreach (['mill_lat' => 10, 'mill_lng' => 77, 'gps_max_km_from_mill' => 2, 'rate_tolerance_per_kg' => 0] as $key => $value) {
        DB::exec('UPDATE rules SET value = ?::jsonb WHERE key = ?', [$value, $key]);
    }
    $tag = bin2hex(random_bytes(5));
    $name = "Test Impex $tag";
    $party = Books::ledgerId($name, 'Sundry Creditors');
    $bank = Books::ledgerId("Test Bank $tag", 'Bank Accounts');
    $purchase = Books::ledgerId("Test Purchases $tag", 'Purchase Accounts');
    $item = DB::insert('stock_items', ['name' => "Test Urad $tag", 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ',
        'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
    $terms = ['party_ledger_id' => $party, 'item_id' => $item, 'qty_kg' => 120000, 'rate_input' => 90,
        'order_date' => '2092-05-01', 'payment_terms' => 'advance', 'cd_percent' => 0, 'delivery_place' => 'theni'];
    $deal = Purchase::create($terms);
    $po = $deal['id'];
    $ref = $deal['ref_no'];
    Purchase::setChecklist($po, null, null);
    $credit = ['po_id' => $po, 'resold_kg' => 30000, 'resale_rate' => 93, 'target_kg' => 30000, 'reason' => 'Resale benefit'];
    $dispute = ['party_ledger_id' => $party, 'amount_inr' => 25000, 'reason' => 'Agreed quality allowance'];
    $voucher = ['date' => '2092-05-06', 'party_ledger_id' => $party, 'po_id' => $po];
    $bill = fn() => Books::post(['type' => 'GST PURCHASE'] + $voucher, [[$purchase, 2700000], [$party, -2700000]]);
    $payment = fn(float $amount) => Books::post(['type' => 'Payment', 'narration' => 'Payment reference TEST88990011'] + $voucher,
        [[$party, $amount], [$bank, -$amount]]);

    scenario('Resale card computes the credit and the original proforma still reconciles with the reduced invoice', function () use ($credit, $ref, $name, $po, $party) {
        $c = card('record_purchase_adjustment', ['po_id' => "Ref $ref"] + $credit);
        check(!PurchaseAdjustments::listForPo($po) && str_contains(json_encode($c), '90,000'), 'Premature write or missing preview.');
        $a = Agent::execute($c['token'])['record'];
        check((float)$a['profit_credit_inr'] === 90000.0 && (float)$a['adjusted_rate_per_kg'] === 87.0, 'Incorrect resale profit.');
        $id = lorry($name, 30000);
        $load = Loads::crossCheck($id, false);
        check($load['status'] === 'accepted' && !$load['exceptions'] && str_contains(json_encode($load['checks']), 'approved credit'),
            'Unexpected rate dispute. ' . json_encode($load['checks']));
        $posted = Loads::post($id);
        check((float)$posted['bill_amount'] === 2610000.0 && PurchaseVerification::read($po)['adjustments'][0]['status'] === 'applied',
            'Credit was not used with the discounted bill.');
        check(!PurchaseAdjustments::matchingAdjustment($po, 87, 30000) && PurchaseAdjustments::matchingAdjustment($po, 87, 30000, $id),
            'Applied credit was reused or lost.');
        Loads::cancelPosting($id, 'Wrong lorry');
        check((float)PurchaseAdjustments::listForSupplier($party)[0]['remaining_credit_inr'] === 90000.0, 'Credit not restored.');
    });

    scenario('Split credit can only cover the remaining amount and cancellation restores one share', function () use ($credit, $po, $name) {
        PurchaseAdjustments::create($credit, Auth::user());
        $first = lorry($name, 10000);
        Loads::post($first);
        $a = PurchaseAdjustments::listForPo($po)[0];
        check($a['status'] === 'partially_applied' && (float)$a['remaining_credit_inr'] === 60000.0, 'Partial application wrong.');
        check(!PurchaseAdjustments::matchingAdjustment($po, 87, 30000), 'Overspent a tranche.');
        Loads::post(lorry($name, 20000));
        Loads::cancelPosting($first, 'Correct first bill');
        $a = PurchaseAdjustments::listForPo($po)[0];
        check((float)$a['remaining_credit_inr'] === 30000.0 && $a['applied_load_id'] !== $first, 'Reversal lost the second application.');
    });

    scenario('Cancelling credit restores rate checks and another PO cannot use the benefit', function () use ($credit, $po, $name, $terms) {
        refused(fn() => PurchaseAdjustments::create(['resale_rate' => 89] + $credit, Auth::user()), 422);
        $a = Router::call('POST', "/purchase/deals/$po/adjustments", [], $credit)['data'];
        $id = lorry($name, 30000);
        $other = Purchase::create($terms)['id'];
        check(!PurchaseAdjustments::matchingAdjustment($other, 87, 30000) && !PurchaseAdjustments::matchingAdjustment($po, 91, 30000), 'Incorrect credit scope.');
        Router::call('POST', "/purchase/adjustments/{$a['id']}/cancel", [], ['reason' => 'Withdrawn']);
        check(DB::value("SELECT count(*) FROM exceptions WHERE load_id = ? AND status = 'open' AND kind = 'rate_difference'", [$id]) === 1, 'Missing rate check.');
        PurchaseAdjustments::create($credit, Auth::user());
        check(!DB::value("SELECT 1 FROM exceptions WHERE load_id = ? AND status = 'open'", [$id]), 'Stale rate check still open.');
    });

    scenario('A narration without Ref suggests all open orders and prompts the owner just once', function () use ($bank, $name, $terms, $po) {
        Purchase::create(['qty_kg' => 50000] + $terms);
        $import = statement($bank, $name, 3600000);
        $line = $import['line'];
        $pending = array_column(DataSets::needsYouFor()['bank_allocations_pending'], null, 'bank_line_id')[$line['id']];
        check($line['prompted_at'] && !$line['voucher_id'] && count($pending['candidate_pos']) === 2
            && in_array($po, array_column($pending['candidate_pos'], 'po_id'), true), 'Missing candidate orders.');
        check(str_contains($pending['prompt'], '₹36,00,000') && str_contains(json_encode(Briefing::read(null)), "bank line #{$line['id']}"), 'Prompt missing.');
        check(statement($bank, $name, 3600000)['skipped_duplicates'] === 1
            && DB::value("SELECT count(*) FROM notifications WHERE kind = 'bank_allocation_needed' AND role = 'owner' AND body LIKE ?", ["%$name%"]) === 1,
            'Duplicate prompt or import.');
    });

    scenario('Accountant confirms a supplier tranche once, with balanced voucher and reversal', function () use ($bank, $name, $ref, $po) {
        Auth::actAs('accountant');
        $id = statement($bank, $name, 3600000)['line']['id'];
        $c = card('allocate_bank_payment', ['bank_line_id' => $id, 'po_id' => $ref, 'category' => 'supplier_advance',
            'tranche_kg' => 30000, 'allocation_note' => 'First delivery']);
        check(!DB::value('SELECT voucher_id FROM bank_lines WHERE id = ?', [$id]) && str_contains(json_encode($c), '36,00,000'), 'Skipped payment review.');
        $vid = Agent::execute($c['token'])['record']['voucher_id'];
        check(Agent::execute($c['token'])['record']['voucher_id'] === $vid, 'Repeated confirmation duplicated the payment.');
        $row = DB::one('SELECT b.tranche_kg, b.allocation_note, v.tranche_kg AS quantity, v.narration, v.po_id
            FROM vouchers v JOIN bank_lines b ON b.voucher_id = v.id WHERE v.id = ?', [$vid]);
        check((float)$row['tranche_kg'] === 30000.0 && $row['tranche_kg'] === $row['quantity'] && $row['po_id'] === $po
            && $row['allocation_note'] === 'First delivery' && str_contains($row['narration'], '30,000 kg tranche'), 'Tranche context missing.');
        check((float)DB::value('SELECT sum(amount) FROM voucher_entries WHERE voucher_id = ?', [$vid]) === 0.0, 'Unbalanced voucher.');
        Auth::actAs('owner');
        Books::cancel($vid, 'Allocation correction');
        check(!DB::value('SELECT tranche_kg FROM bank_lines WHERE id = ?', [$id]), 'Stale allocation after reversal.');
    });

    scenario('A changed statement debit or excess quantity cannot use the previous approval', function () use ($bank, $name, $ref, $po) {
        $id = statement($bank, $name, 3600000)['line']['id'];
        $c = card('allocate_bank_payment', ['bank_line_id' => $id, 'po_id' => $ref, 'category' => 'supplier_advance']);
        DB::update('bank_lines', $id, ['debit' => 3800000]);
        refused(fn() => Agent::execute($c['token']), 409);
        refused(fn() => Bank::post($id, ['po_id' => $po, 'category' => 'supplier_advance', 'tranche_kg' => 120001,
            'review_token' => Bank::review($id)['review_token']]), 422);
        check(!DB::value('SELECT voucher_id FROM bank_lines WHERE id = ?', [$id]), 'Stale approval posted.');
    });

    scenario('A unique posted transfer reconciles automatically without a second Payment', function () use ($bill, $payment, $bank, $name) {
        $bill();
        $vid = $payment(2700000);
        $n = DB::value('SELECT count(*) FROM vouchers');
        $result = statement($bank, $name, 2700000);
        check($result['matched'] === 1 && $result['line']['voucher_id'] === $vid && $result['tallied']
            && str_contains($result['tallied_message'], '₹0 balance') && $n === DB::value('SELECT count(*) FROM vouchers'), 'Exact voucher not reconciled.');
        check((bool)DB::value("SELECT 1 FROM notifications WHERE role = 'owner' AND kind = 'bank_supplier_tallied' AND body = ?", [$result['tallied_message']]), 'No tally notification.');
    });

    scenario('Equal voucher candidates require a review even with the same supplier', function () use ($payment, $bank, $name) {
        $payment(24000);
        $payment(24000);
        $result = statement($bank, $name, 24000);
        check(!$result['matched'] && empty($result['tallied']) && !Bank::review($result['line']['id'])['can_post'], 'Ambiguous transfer accepted.');
    });

    scenario('Final payment against an approved settlement announces the cleared Ref', function () use ($bill, $bank, $name, $ref, $po) {
        $bill();
        Settlement::build($po);
        Settlement::approve($po);
        $id = statement($bank, $name, 2700000)['line']['id'];
        $c = card('allocate_bank_payment', ['bank_line_id' => $id, 'po_id' => $ref, 'category' => 'supplier_final']);
        $posted = Agent::execute($c['token']);
        check($posted['record']['tallied'] && str_contains($posted['text'], "Ref $ref is now tallied"), 'No final payment notification.');
    });

    scenario('Supplier summary combines overpayment and agreement while unagreed claims stay separate', function () use ($bill, $payment, $dispute, $party, $po, $name) {
        $bill();
        $payment(2720000);
        DB::insert('exceptions', ['po_id' => $po, 'kind' => 'quality', 'amount' => 3000, 'detail' => []]);
        SupplierDisputes::create($dispute, Auth::user());
        $p = Router::call('GET', "/purchase/suppliers/$party/position")['data'];
        check($p['total_invoiced'] == 2700000 && $p['total_paid'] == 2720000 && $p['ledger_balance'] == -20000
            && $p['balance_side'] === 'receivable' && $p['net_receivable'] == 45000 && $p['open_load_claims'] == 3000
            && !$p['tallied'] && $p['po_breakdown'][0]['po_id'] === $po, 'Incorrect supplier position.');
        $row = DataSets::read('party_balances', ['name' => $name])['result']['rows'][0];
        check(str_contains($row['position_summary'], '₹45,000') && $row['agreed_disputes'] == 25000
            && DataSets::read('supplier_position', ['id' => $party])['result']['record']['net_receivable'] == 45000, 'Incomplete voice lookup.');
    });

    scenario('Debit notes, cash cutting, opening balances and cancelled payments affect the correct totals', function () use ($bill, $payment, $party, $voucher, $purchase) {
        DB::update('ledgers', $party, ['opening_balance' => -2000]);
        $bill();
        $vid = $payment(5000);
        Books::cancel($vid, 'Cancelled');
        Books::post(['type' => 'Debit Note'] + $voucher, [[$party, 12000], [$purchase, -12000]]);
        Books::post(['type' => 'Journal'] + $voucher, [[$party, 15000], [Books::ledgerId('Cash Cutting Received', 'Indirect Incomes'), -15000]]);
        $p = Settlement::supplierPosition($party);
        check($p['balance_side'] === 'payable' && $p['total_debit_notes'] == 12000 && $p['total_cash_discount'] == 15000
            && !$p['total_paid'] && $p['net_payable'] == 2675000, 'Opening or posted movements counted incorrectly.');
    });

    scenario('Agreed disputes and settlements use owner cards and reject stale balances', function () use ($party, $name) {
        $c = card('record_supplier_dispute', ['party_ledger_id' => $name, 'amount_inr' => 25000]);
        check(!SupplierDisputes::list($party), 'Saved before approval.');
        $id = Agent::execute($c['token'])['record']['id'];
        $read = DataSets::read('supplier_disputes', ['party_ledger_id' => $party, 'status' => 'pending']);
        check($read['result']['rows'][0]['id'] === $id && str_contains(json_encode(Briefing::read(null)), "Dispute #$id"), 'Missing agreed amount.');
        $old = card('settle_supplier_dispute', ['dispute_id' => $id]);
        $part = SupplierDisputes::settle($id, ['amount_inr' => 10000], Auth::user());
        check($part['status'] === 'partially_settled' && Settlement::supplierPosition($party)['net_receivable'] == 15000, 'Partial receipt missing.');
        refused(fn() => Agent::execute($old['token']), 409);
        $c = card('settle_supplier_dispute', ['dispute_id' => $id, 'method' => 'next_bill_offset']);
        check(Agent::execute($c['token'])['record']['status'] === 'settled' && Settlement::supplierPosition($party)['tallied'], 'Offset not applied.');
        refused(fn() => SupplierDisputes::settle($id, [], Auth::user()), 409);
    });

    scenario('Reversing a linked Receipt reopens its instalment and cancellation removes it from follow-ups', function () use ($party, $bank, $dispute) {
        $id = SupplierDisputes::create($dispute, Auth::user())['id'];
        $vid = Books::post(['type' => 'Receipt', 'date' => '2092-05-08', 'party_ledger_id' => $party], [[$bank, 25000], [$party, -25000]]);
        SupplierDisputes::settle($id, ['settlement_voucher_id' => $vid], Auth::user());
        Books::cancel($vid, 'Correct receipt');
        check(SupplierDisputes::list($party, 'pending')[0]['pending_inr'] == 25000, 'Reversed receipt did not reopen.');
        Router::call('POST', "/purchase/disputes/$id/cancel", [], ['reason' => 'Withdrawn']);
        check(!SupplierDisputes::list($party, 'pending') && Settlement::supplierPosition($party)['tallied'], 'Cancelled recovery still pending.');
    });

    scenario('One combined reminder every 24 hours, through partial resolution, stops at settlement', function () use ($party, $name, $dispute) {
        DB::update('ledgers', $party, ['opening_balance' => 20000]);
        $one = SupplierDisputes::create(['amount_inr' => 10000] + $dispute, Auth::user());
        $two = SupplierDisputes::create(['amount_inr' => 15000] + $dispute, Auth::user());
        $start = new DateTimeImmutable('2092-05-08 09:00:00');
        $reminded = fn(string $when) => in_array($party, Automations::supplierReceivableFollowUps($start->modify($when))['suppliers'], true);
        check($reminded('+0 hours') && !$reminded('+23 hours'), 'Incorrect first reminder interval.');
        $messages = DB::all("SELECT body FROM notifications WHERE role = 'owner' AND kind = 'supplier_receivable_followup' AND body LIKE ?", ["%$name%"]);
        check(count($messages) === 1 && str_contains($messages[0]['body'], "₹45,000 receivable from $name (₹20,000 balance + ₹25,000 dispute)"),
            'Incorrect reminder breakdown.');
        SupplierDisputes::settle($one['id'], [], Auth::user());
        check($reminded('+24 hours'), 'Follow-up missing.');
        SupplierDisputes::settle($two['id'], [], Auth::user());
        check(!$reminded('+25 hours') && $reminded('+48 hours'), 'Ledger-only reminder missing or repeated.');
        DB::update('ledgers', $party, ['opening_balance' => 0]);
        check(!$reminded('+72 hours'), 'Settled supplier was reminded.');
    });

    scenario('Safety holdback is advisory and linked agreements reduce advance availability', function () use ($bill, $po, $party, $dispute) {
        $bill();
        $limit = Settlement::openFor($party)[0]['advance_available'];
        DB::exec("UPDATE rules SET value = '1' WHERE key = 'advance_safety_holdback_pct'");
        Rules::forget();
        $preview = Settlement::breakdown($po);
        check(str_contains(json_encode($preview), '27,000') && Settlement::openFor($party)[0]['advance_available'] === $limit, 'Holdback changed the cap.');
        SupplierDisputes::create(['po_id' => $po] + $dispute, Auth::user());
        check(Settlement::openFor($party)[0]['advance_available'] == $limit - 25000, 'Linked dispute omitted from payment review.');
    });

    scenario('Accounts can read, only managers and owners can write, and mill staff see no supplier money', function () use ($credit, $dispute, $po, $party, $name, $bank) {
        DB::insert('users', ['login' => 'case-manager', 'name' => 'Synthetic Manager', 'role' => 'manager', 'password_hash' => 'unused']);
        Auth::actAs('case-manager');
        $d = Router::call('POST', '/purchase/disputes', [], $dispute)['data'];
        Router::call('POST', "/purchase/deals/$po/adjustments", [], $credit);
        refused(fn() => card('settle_supplier_dispute', ['dispute_id' => $d['id']]), 403);
        Auth::actAs('accountant');
        check((bool)Router::call('GET', '/purchase/suppliers/positions')['data'], 'Accounts cannot read positions.');
        refused(fn() => Router::call('POST', '/purchase/disputes', [], $dispute), 403);
        refused(fn() => Router::call('POST', "/purchase/deals/$po/adjustments", [], $credit), 403);
        statement($bank, $name, 3600000);
        Auth::actAs('mill');
        refused(fn() => DataSets::read('supplier_position', ['id' => $party]), 403);
        refused(fn() => DataSets::read('supplier_disputes', []), 403);
        refused(fn() => Router::call('GET', '/purchase/suppliers/positions'), 403);
        refused(fn() => Settlement::supplierPosition($party), 403);
        $needs = DataSets::needsYouFor();
        check(!isset(Purchase::get($po)['adjustments']) && !isset($needs['bank_allocations_pending']) && !isset($needs['supplier_disputes'])
            && !str_contains(json_encode(Briefing::read(null)), '36,00,000'), 'Restricted finance data leaked.');
    });
} finally {
    DB::pdo()->rollBack();
}
exit($failed ? 1 : 0);
