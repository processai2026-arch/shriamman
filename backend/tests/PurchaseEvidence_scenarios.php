<?php
declare(strict_types=1);

// Run only on a disposable database with the application migrations applied.
require __DIR__ . '/../src/bootstrap.php';

use App\Ai\Agent;
use App\Ai\Documents;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Books;
use App\Domain\Claims;
use App\Domain\LoadEvidence;
use App\Domain\Loads;
use App\Domain\Purchase;

function verify(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function refuses(callable $run, int $status, string $text): void
{
    try {
        $run();
    } catch (HttpError $e) {
        verify($e->status === $status && stripos($e->getMessage(), $text) !== false, $e->getMessage());
        return;
    }
    throw new RuntimeException("Expected refusal mentioning $text");
}

function document(int $load, string $type, array $fields, ?float $confidence = 0.97, string $status = 'read'): int
{
    return DB::insert('documents', ['load_id' => $load, 'doc_type' => $type, 'fields' => $fields, 'confidence' => $confidence,
        'status' => $status, 'mime' => 'application/pdf', 'file_path' => 'test/evidence.pdf', 'sha256' => bin2hex(random_bytes(32)),
        'uploaded_by' => Auth::id()]);
}

function itemStatus(array $load, string $kind): string
{
    return array_column($load['evidence']['items'], 'status', 'kind')[$kind] ?? '';
}

function noPosting(int $id): void
{
    verify(!DB::value('SELECT 1 FROM vouchers WHERE load_id = ?', [$id]), 'A voucher was booked before verification.');
    verify(!DB::value('SELECT 1 FROM stock_moves WHERE load_id = ?', [$id]), 'Stock was booked before verification.');
}

$failures = 0;
function scenario(string $name, callable $run): void
{
    global $failures;
    DB::exec('SAVEPOINT purchase_evidence_case');
    try {
        $run();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        ++$failures;
        echo "FAIL $name — {$e->getMessage()}\n";
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT purchase_evidence_case');
        DB::exec('RELEASE SAVEPOINT purchase_evidence_case');
        Auth::actAs('owner');
    }
}

Auth::actAs('owner');
$pdo = DB::pdo();
$pdo->beginTransaction();
try {
    foreach (['auto_accept_when_all_match' => true, 'proforma_kg_tolerance_kg' => 2, 'rate_tolerance_per_kg' => 0,
        'weight_shortage_tolerance_kg' => 50, 'weight_shortage_tolerance_pct' => 0.5, 'ocr_min_confidence' => 0.7,
        'mill_lat' => 10, 'mill_lng' => 77, 'gps_max_km_from_mill' => 2] as $key => $value) {
        DB::exec('UPDATE rules SET value = ?::jsonb WHERE key = ?', [json_encode($value, JSON_THROW_ON_ERROR), $key]);
    }
    $token = bin2hex(random_bytes(5));
    $seller = "Synthetic Supplier $token";
    $party = Books::ledgerId($seller, 'Sundry Creditors');
    $item = DB::insert('stock_items', ['name' => "Synthetic FAQ Urad $token", 'kind' => 'raw', 'commodity' => 'Urad', 'grade' => 'FAQ',
        'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'")]);
    $make = function (bool $freight = false, bool $tracked = true, ?string $actual = null, ?string $default = null) use ($seller, $party, $item): array {
        $po = (int)Purchase::create(['party_ledger_id' => $party, 'item_id' => $item, 'qty_kg' => 100000,
            'rate_input' => 90, 'order_date' => '2026-11-01', 'delivery_place' => $default ?? ($freight ? 'spot' : 'theni')])['id'];
        Purchase::setChecklist($po, null, null);
        do { $plate = 'ZZ99QE' . random_int(1000, 9999); } while (DB::value('SELECT 1 FROM vehicles WHERE regn_no = ?', [$plate]));
        $load = Loads::create($po, ['vehicle_no' => $plate, 'arrival_delivery_place' => $actual], $actual === null ? 'screen' : 'agent');
        $id = (int)$load['id'];
        if ($tracked) LoadEvidence::change($id, ['action' => 'start']);
        $truck = ['vehicle_no' => $plate];
        $docs = [
            'proforma' => $truck + ['proforma_no' => "PF-$id", 'date' => '2026-11-04', 'seller' => $seller, 'item' => 'FAQ Orid',
                'bags' => 400, 'qty' => 200, 'qty_unit' => 'qtl', 'rate' => 9000, 'rate_unit' => 'qtl', 'amount' => 1800000],
            'lorry_receipt' => $truck + ['lr_no' => "LR-$id", 'date' => '2026-11-05', 'transporter' => 'Synthetic Transport',
                'from' => 'Chennai', 'to' => 'Theni', 'weight_ton' => 20, 'freight' => $freight ? 5000 : 0],
            'origin_weighbridge' => $truck + ['material' => 'Black Gram', 'net' => 20000, 'gross' => 30000, 'tare' => 10000, 'at' => '2026-11-05 08:00'],
            'theni_weighbridge' => $truck + ['net' => 20000, 'at' => '2026-11-05 18:00'],
            'gps_photo' => ['plate' => $plate, 'at' => '2026-11-05 18:30', 'lat' => 10, 'lng' => 77, 'place' => 'Theni'],
            'tax_invoice' => $truck + ['bill_no' => "INV-$id", 'bill_date' => '2026-11-06', 'seller' => $seller, 'item' => 'Black Matpe FAQ',
                'bags' => 400, 'kg' => 20000, 'rate_per_kg' => 90, 'amount' => 1800000, 'is_original' => true, 'proforma_no' => "PF-$id"],
        ];
        if ($freight) {
            $docs['mill_voucher'] = $truck + ['date' => '2026-11-05', 'payee' => 'Synthetic Transport', 'purpose' => 'Lorry freight',
                'amount' => 5000, 'lr_no' => "LR-$id"];
            $docs['declaration_194c'] = ['declarant' => 'Synthetic Owner', 'transporter' => 'Synthetic Transport', 'signed_on' => '2026-04-01',
                'fy' => '2026-27', 'vehicles' => [$plate]];
            $docs['rc'] = $truck + ['owner_name' => 'Synthetic Owner', 'regn_date' => '2024-01-01'];
        }
        return [$id, $docs, $po];
    };
    $add = static function (int $id, array $docs): void {
        foreach ($docs as $type => $fields) document($id, $type, $fields);
    };
    $quality = static fn(int $id) => LoadEvidence::change($id, ['action' => 'quality_ok']);

    scenario('Batched evidence stays draft until the original invoice and quality are recorded', function () use ($make, $add, $quality) {
        [$id, $docs] = $make(true);
        $add($id, array_intersect_key($docs, array_flip(['proforma', 'lorry_receipt', 'origin_weighbridge'])));
        $first = Loads::crossCheck($id);
        verify($first['evidence']['stage'] === 'draft' && $first['evidence']['counts']['received'] === 3, 'First batch was not persisted.');
        verify(itemStatus(Loads::get($id), 'tax_invoice') === 'missing', 'Missing final invoice vanished on reload.');
        refuses(fn() => Loads::post($id), 409, 'Original final tax invoice');
        refuses(fn() => Loads::approve($id, 'Early approval'), 409, 'waiting for review');
        $add($id, array_diff_key($docs, array_flip(['proforma','lorry_receipt','origin_weighbridge','tax_invoice'])));
        document($id, 'bill_of_supply', $docs['tax_invoice']);
        document($id, 'tax_invoice', array_replace($docs['tax_invoice'], ['is_original' => false]));
        $read = Loads::crossCheck($id);
        verify(itemStatus($read, 'tax_invoice') === 'review' && $read['bill_no'] === null, 'A copy or Bill of Supply was used as the final tax invoice.');
        noPosting($id);
        document($id, 'tax_invoice', $docs['tax_invoice']);
        verify(Loads::crossCheck($id)['evidence']['stage'] === 'draft', 'Quality was assumed from documents alone.');
        verify($quality($id)['evidence']['stage'] === 'verified', 'Complete evidence did not verify.');
        noPosting($id);
        $posted = Loads::crossCheck($id);
        verify($posted['evidence']['stage'] === 'posted' && (bool)$posted['purchase_voucher_id'], 'Complete evidence did not auto-post.');
        verify((int)DB::value("SELECT count(*) FROM freight_bookings WHERE load_id = ? AND status = 'active'", [$id]) === 1, 'Freight was not booked once.');
        refuses(fn() => Loads::post($id), 409, 'already posted');
    });

    scenario('Documents still outstanding are named in the reminder and when the arrival steps move on', function () use ($make, $add) {
        [$id, $docs] = $make(true);
        $add($id, array_intersect_key($docs, array_flip(['proforma', 'lorry_receipt', 'origin_weighbridge'])));
        $load = Loads::crossCheck($id);
        $pending = LoadEvidence::pending($id);
        verify(in_array('Original final tax invoice', $pending['missing'], true) && in_array('Theni weighbridge', $pending['missing'], true)
            && !in_array('Proforma', $pending['missing'], true), 'Pending documents are not named correctly: ' . json_encode($pending));
        $task = array_values(array_filter(App\Domain\PurchaseChecklist::read()['tasks'],
            fn($t) => $t['kind'] === 'evidence' && str_contains($t['link'], "/purchase/lorries/$id")))[0] ?? null;
        verify($task && str_contains($task['detail'], $load['vehicle_no']) && str_contains($task['detail'], 'not uploaded: ')
            && str_contains($task['detail'], 'Original final tax invoice'), 'The checklist reminder does not name the missing documents: ' . json_encode($task));
        $cid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Pending documents check', 'approval_mode' => 'manual']);
        $said = App\Ai\PurchaseConversation::advanceArrivalQuestions($cid, 'save_purchase_plan', ['load_id' => $id], ['text' => 'Material plan saved.']);
        verify(str_contains($said['text'], "Still needed for lorry {$load['vehicle_no']}") && str_contains($said['text'], 'Theni weighbridge')
            && str_contains($said['text'], 'morning alert') && isset($said['documents_pending']['missing']),
            'Moving on did not say which documents are still needed: ' . $said['text']);
    });

    scenario('Real supplier papers: a Bill of Supply is the final bill, the freight voucher can be waived, and a declaration finds its lorry', function () use ($make, $add, $quality) {
        [$id, $docs] = $make(true);
        $declaration = $docs['declaration_194c'];
        // The RC writes the owner the other way round ("A MANIKANDAN" against "MANIKANDAN.A" on the declaration).
        $docs['rc']['owner_name'] = 'OWNER. SYNTHETIC';
        $add($id, array_diff_key($docs, array_flip(['tax_invoice', 'mill_voucher', 'declaration_194c'])));
        // The 194C declaration lists the transporter's lorries; read without a lorry, it attaches to the one being checked.
        $loose = DB::insert('documents', ['load_id' => null, 'doc_type' => 'declaration_194c', 'fields' => $declaration, 'confidence' => 0.97,
            'status' => 'read', 'mime' => 'application/pdf', 'file_path' => 'test/declaration.pdf', 'sha256' => bin2hex(random_bytes(32)), 'uploaded_by' => Auth::id()]);
        verify(App\Ai\Documents::matchRead($loose) === $id, 'The declaration did not find the lorry it lists.');
        // Urad is nil-GST: the Bill of Supply fills the final invoice slot. A printed bill does not say "Original", so the
        // owner confirms that on the lorry page.
        $bill = document($id, 'bill_of_supply', array_diff_key($docs['tax_invoice'], ['is_original' => true]));
        verify(itemStatus(Loads::crossCheck($id), 'tax_invoice') === 'review', 'An unmarked Bill of Supply was taken as the original without a check.');
        LoadEvidence::change($id, ['action' => 'review', 'kind' => 'tax_invoice', 'document_id' => $bill, 'fields' => $docs['tax_invoice']]);
        $read = Loads::crossCheck($id);
        verify(itemStatus($read, 'tax_invoice') === 'verified' && itemStatus($read, 'declaration_194c') === 'verified' && itemStatus($read, 'rc') === 'verified',
            'The confirmed Bill of Supply, the declaration or the RC owner (names in another order) was not accepted: '
            . json_encode(array_column($read['evidence']['items'], 'status', 'kind')));
        verify(itemStatus($read, 'mill_voucher') === 'missing', 'The freight voucher was not required for this lorry.');
        LoadEvidence::change($id, ['action' => 'waive', 'kind' => 'mill_voucher', 'reason' => 'Freight paid to the driver in cash; no voucher written.']);
        // An unconfirmed deal term blocks posting; the agent confirms the terms on the owner's word.
        $poId = (int)DB::value('SELECT po_id FROM loads WHERE id = ?', [$id]);
        DB::exec("UPDATE po_checklist SET status = 'pending' WHERE po_id = ? AND key = (SELECT key FROM po_checklist WHERE po_id = ? ORDER BY key LIMIT 1)", [$poId, $poId]);
        verify(App\Domain\Purchase::checklistBlocks($poId) !== [], 'The fixture has no deal term to confirm.');
        $cid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Deal terms check', 'approval_mode' => 'manual']);
        [, $terms] = Agent::runTool('draft_erp_action', ['action' => 'confirm_deal_terms', 'order_ref' => (string)DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$poId])], $cid);
        verify(!empty($terms['token']), 'The agent did not prepare the deal terms card.');
        Agent::execute($terms['token']);
        verify(App\Domain\Purchase::checklistBlocks($poId) === [], 'The agent did not confirm the deal terms.');
        $quality($id);
        $posted = Loads::crossCheck($id);
        verify(itemStatus($posted, 'mill_voucher') === 'waived' && $posted['evidence']['stage'] === 'posted' && $posted['bill_no'] === $docs['tax_invoice']['bill_no'],
            'The lorry did not post on the Bill of Supply with the freight voucher waived: ' . json_encode($posted['posting_blocks'] ?? null));
    });

    scenario('Once every document is verified and the lorry posts, the agent asks about the supplier payment', function () use ($make, $add, $quality) {
        [$id, $docs] = $make(true);
        $add($id, $docs);
        $quality($id);
        $load = Loads::crossCheck($id);
        verify($load['evidence']['stage'] === 'posted', 'The complete lorry did not post.');
        $chat = fn() => DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Payment follow-up check', 'approval_mode' => 'manual']);
        $attached = fn(int $cid) => App\Ai\PurchaseConversation::advanceArrivalQuestions($cid, 'assign_load_documents', ['load_id' => $id],
            ['text' => 'Documents attached and the lorry checklist updated.', 'card' => ['type' => 'lorry', 'load' => Agent::lorryCard($load)]]);

        $cid = $chat();
        $asked = $attached($cid);
        $card = $asked['follow_up']['card'] ?? [];
        verify(($card['field'] ?? null) === 'Payment' && $card['choices'] === ['Record payment', 'Later'] && str_contains($asked['text'], $load['vehicle_no'])
            && str_contains($card['text'], "Ref {$load['ref_no']}") && str_contains($card['text'], 'Balance to pay'),
            'Posting did not ask about the payment: ' . json_encode($asked['follow_up'] ?? null));
        $later = App\Ai\PurchaseConversation::input($cid, 'Payment: Later');
        [$said, $notice] = Agent::runTool($later[0], $later[1], $cid);
        verify(str_contains($said['text'], 'stays on the purchase checklist') && $notice['type'] === 'notice'
            && (App\Ai\PurchaseConversation::followUp($cid)['step'] ?? null) !== 'payment', '"Later" did not close the payment question.');
        verify(($attached($cid)['follow_up']['card']['field'] ?? null) !== 'Payment', 'The payment question came back after "Later".');

        $cid = $chat();
        $attached($cid);
        $record = App\Ai\PurchaseConversation::input($cid, 'Payment: Record payment');
        verify($record[0] === 'draft_purchase_payment' && $record[1]['ref_no'] === (int)$load['ref_no'] && $record[1]['vendor'] !== '',
            '"Record payment" did not open the payment draft for this order: ' . json_encode($record));
        $cid = $chat();
        $attached($cid);
        $reply = json_encode(Agent::message($cid, 'Payment: Record payment'), JSON_UNESCAPED_UNICODE);
        verify(str_contains($reply, "Ref {$load['ref_no']}") && stripos($reply, 'amount') !== false && (App\Ai\PurchaseConversation::followUp($cid)['step'] ?? null) !== 'payment',
            'Tapping "Record payment" did not ask for the payment details: ' . mb_substr($reply, 0, 400));
        // The owner sees how the balance is made up (bills less TDS, freight, claims, cash cutting, payments) before paying.
        $breakdown = App\Domain\Settlement::breakdown((int)$load['po_id']);
        verify($breakdown['lines'][0][0] === 'Bills booked' && end($breakdown['lines'])[0] === 'Balance to pay'
            && str_contains($reply, 'Bills booked') && str_contains($reply, 'Balance to pay') && str_contains($card['text'], 'Bills booked'),
            'The payment step does not show how the balance is made up: ' . mb_substr($reply, 0, 400));
    });

    scenario('Freight follows the physical lorry’s confirmed terms in both directions', function () use ($make, $add, $quality, $party) {
        foreach (['spot' => 'theni', 'theni' => 'spot'] as $default => $actual) {
            [$id, $docs, $po] = $make(true, true, $actual, $default);
            $legacy = Loads::create($po, ['vehicle_no' => 'ZZ99ZZ9999']);
            verify($legacy['arrival_delivery_place'] === null && $legacy['delivery_place'] === $default, 'A legacy lorry lost the order default.');
            $add($id, $docs);
            $quality($id);
            verify(Loads::crossCheck($id)['status'] === 'posted', 'Complete freight evidence did not post.');
            $booking = DB::one("SELECT voucher_id, paid_by FROM freight_bookings WHERE load_id = ? AND status = 'active'", [$id]);
            $payer = $actual === 'theni' ? 'mill_for_supplier' : 'mill_cost';
            verify($booking['paid_by'] === $payer && Purchase::get($po)['delivery_place'] === $default, 'The freight booking used the wrong lorry terms.');
            $debit = $actual === 'theni' ? $party : Books::ledgerId('Lorry Freight Inward', 'Direct Expenses');
            verify((float)DB::value('SELECT amount FROM voucher_entries WHERE voucher_id = ? AND ledger_id = ?', [$booking['voucher_id'], $debit]) === 5000.0,
                'Freight did not debit the supplier or the mill according to the confirmed terms.');
            refuses(fn() => Loads::recordArrival(['po_id' => $po, 'vehicle_no' => $docs['proforma']['vehicle_no'],
                'proforma_no' => $docs['proforma']['proforma_no'], 'theni_net_kg' => 20000, 'arrival_delivery_place' => $default]), 409, 'closed');
            Loads::crossCheck($id);
            verify((int)DB::value('SELECT count(*) FROM freight_bookings WHERE load_id = ?', [$id]) === 1, 'A posted retry duplicated freight.');
        }
    });

    scenario('Printed freight weight in tonnes, quintals or kg matches its own measurement basis', function () use ($make, $add, $quality) {
        $weights = [[20, 'tonne', 'origin_net'], [310, 'qtl', 'receiving_gross'], [10000, 'kg', 'origin_tare']];
        foreach ($weights as [$weight, $unit, $basis]) {
            [$id, $docs] = $make(true);
            $docs['theni_weighbridge'] += ['gross' => 31000, 'tare' => 11000];
            $docs['mill_voucher'] += ['reported_weight' => $weight, 'weight_unit' => $unit, 'weight_basis' => $basis];
            $add($id, $docs);
            $reviewed = $quality($id);
            verify(itemStatus($reviewed, 'mill_voucher') === 'verified' && $reviewed['can_post'], "Matched $basis freight weight did not verify.");
        }
    });

    scenario('A different voucher origin net weight flags both the weighbridge and LR differences', function () use ($make, $add, $quality) {
        [$id, $docs] = $make(true);
        $docs['mill_voucher'] += ['reported_weight' => 198, 'weight_unit' => 'qtl', 'weight_basis' => 'origin_net'];
        $add($id, $docs);
        $quality($id);
        $result = Loads::crossCheck($id);
        $voucher = array_column($result['evidence']['items'], null, 'kind')['mill_voucher'];
        verify($voucher['status'] === 'mismatch' && str_contains(implode(' ', $voucher['issues']), 'origin net weighbridge')
            && str_contains(implode(' ', $voucher['issues']), 'LR weight') && $result['can_approve'], 'The reported freight weight mismatch escaped owner review.');
        noPosting($id);
    });

    scenario('An unclear freight weight must be reviewed and a voucher without a printed weight remains valid', function () use ($make, $add, $quality) {
        [$id, $docs] = $make(true);
        $voucher = $docs['mill_voucher'];
        unset($docs['mill_voucher']);
        $add($id, $docs);
        foreach ([['reported_weight' => 20000, 'weight_unit' => 'unknown', 'weight_basis' => 'origin_net'],
            ['reported_weight' => 20, 'weight_unit' => 'tonne', 'weight_basis' => 'unknown']] as $uncertain) {
            $document = document($id, 'mill_voucher', $voucher + $uncertain);
            $result = $quality($id);
            verify(itemStatus($result, 'mill_voucher') === 'review' && !$result['can_post'] && !$result['can_approve'],
                'An unclear unit or basis passed verification.');
        }
        $review = ['action' => 'review', 'kind' => 'mill_voucher', 'document_id' => $document];
        refuses(fn() => LoadEvidence::change($id, $review + ['fields' => $voucher]), 422, 'no printed weight');
        $verified = LoadEvidence::change($id, $review + ['fields' => $voucher + ['reported_weight' => 200, 'weight_unit' => 'qtl', 'weight_basis' => 'origin_net']]);
        verify(itemStatus($verified, 'mill_voucher') === 'verified', 'A corrected human reading did not resolve the uncertainty.');
        $falseRead = document($id, 'mill_voucher', $voucher + ['reported_weight' => 'unknown']);
        $verified = LoadEvidence::change($id, array_replace($review, ['document_id' => $falseRead, 'fields' => $voucher + ['weight_basis' => 'not_printed']]));
        verify(itemStatus($verified, 'mill_voucher') === 'verified' && $verified['can_post'], 'A human-confirmed voucher with no printed weight was blocked.');
    });

    scenario('Proforma assignment enrolls an active arrival and keeps an older posted lorry intact', function () use ($make, $add, $quality) {
        [$id, $docs, $po] = $make(false, false);
        $doc = document($id, 'proforma', $docs['proforma']);
        DB::update('documents', $doc, ['load_id' => null, 'match_status' => 'unmatched']);
        Documents::assign($doc, $po, $id);
        verify(Loads::get($id)['evidence']['counts']['received'] === 1, 'Proforma did not start the checklist.');
        // H10: New screen lorries with Bill of Supply no longer bypass full evidence tracking.
        [$screenLoad, $screenDocs] = $make(false, false);
        $screenDocs['bill_of_supply'] = $screenDocs['tax_invoice'];
        unset($screenDocs['tax_invoice']);
        $add($screenLoad, $screenDocs);
        $checkedScreen = Loads::crossCheck($screenLoad);
        verify($checkedScreen['evidence'] !== null && $checkedScreen['status'] !== 'posted' && !$checkedScreen['can_post'], 'A new screen lorry with Bill of Supply bypassed evidence tracking.');
        noPosting($screenLoad);
        verify($quality($screenLoad)['can_post'] && Loads::crossCheck($screenLoad)['status'] === 'posted', 'Verified Bill of Supply and quality check did not post.');
        // Truly historical pre-tracking rows (opening import / pre-024 rows) retain legacy handling until closed.
        [$legacy, $legacyDocs] = $make(false, false);
        DB::update('loads', $legacy, ['evidence_started_at' => null]);
        $legacyDocs['bill_of_supply'] = $legacyDocs['tax_invoice'];
        unset($legacyDocs['tax_invoice']);
        $add($legacy, $legacyDocs);
        verify(Loads::crossCheck($legacy)['status'] === 'posted', 'Historical pre-tracking Bill of Supply workflow regressed.');
        verify(Loads::get($legacy)['evidence'] === null, 'The posted historical row was enrolled after the fact.');
        refuses(fn() => LoadEvidence::change($legacy, ['action' => 'start']), 409, 'closed');
    });

    scenario('Approving Live Talk evidence leaves a fully checked lorry ready for separate posting', function () use ($make, $add, $quality) {
        [$id, $docs] = $make();
        $add($id, array_diff_key($docs, ['tax_invoice' => true]));
        $quality($id);
        $cid = DB::insert('ai_conversations', ['user_id' => Auth::id(), 'title' => 'Synthetic Live evidence', 'approval_mode' => 'auto']);
        $invoice = document($id, 'tax_invoice', $docs['tax_invoice']);
        DB::update('documents', $invoice, ['load_id' => null, 'match_status' => 'unmatched', 'live_conversation_id' => $cid]);
        DB::insert('ai_messages', ['conversation_id' => $cid, 'role' => 'user', 'attachments' => DB::arr([$invoice])]);
        [, $card] = Agent::runTool('draft_attach_lorry_documents', ['load_id' => $id, 'document_ids' => [$invoice]], $cid, 'voice');
        Agent::execute($card['token']);
        verify(Loads::get($id)['can_post'], 'Linked evidence did not make the lorry ready to post.');
        noPosting($id);
    });

    scenario('Repeated voice confirmation resumes the same draft', function () use ($make) {
        [$id, $docs, $po] = $make(false, false);
        $input = ['po_id' => $po, 'vehicle_no' => $docs['proforma']['vehicle_no'], 'proforma_no' => $docs['proforma']['proforma_no'],
            'theni_net_kg' => 20000.0];
        $arrival = Loads::recordArrival($input);
        verify((int)$arrival['id'] === $id && $arrival['evidence']['stage'] === 'draft', 'Voice confirmation did not resume the arrival.');
        $repeat = Loads::recordArrival($input);
        verify((int)$repeat['id'] === $id && (int)DB::value('SELECT count(*) FROM loads WHERE po_id = ?', [$po]) === 1, 'Voice retry created a second lorry.');
        noPosting($id);
    });

    scenario('Unreadable or unscored evidence needs review even with hand-entered lorry totals', function () use ($make, $add, $quality) {
        [$id, $docs] = $make();
        $add($id, array_diff_key($docs, ['tax_invoice' => true, 'gps_photo' => true]));
        $invoice = document($id, 'tax_invoice', $docs['tax_invoice'], null);
        document($id, 'gps_photo', ['plate' => $docs['gps_photo']['plate'], 'at' => 'blurred'], 0.35);
        $quality($id);
        $load = Loads::update($id, ['bill_no' => $docs['tax_invoice']['bill_no'], 'bill_amount' => 1800000, 'bill_rate_per_kg' => 90]);
        verify(itemStatus($load, 'tax_invoice') === 'review' && itemStatus($load, 'gps_photo') === 'review', 'Unscored or partial OCR passed.');
        refuses(fn() => Loads::post($id), 409, 'Original final tax invoice');
        refuses(fn() => LoadEvidence::change($id, ['action' => 'review', 'kind' => 'tax_invoice', 'document_id' => $invoice,
            'fields' => array_replace($docs['tax_invoice'], ['is_original' => false])]), 422, 'original invoice');
        $reviewed = LoadEvidence::change($id, ['action' => 'review', 'kind' => 'tax_invoice', 'document_id' => $invoice, 'fields' => $docs['tax_invoice']]);
        verify(itemStatus($reviewed, 'tax_invoice') === 'verified', 'Recorded human verification did not resolve the OCR issue.');
        verify((int)DB::value("SELECT reviewed_by FROM load_evidence WHERE load_id = ? AND kind = 'tax_invoice'", [$id]) === Auth::id(), 'Reviewer was not persisted.');
        refuses(fn() => LoadEvidence::change($id, ['action' => 'waive', 'kind' => 'gps_photo', 'reason' => 'Blurred']), 409, 'missing');
        noPosting($id);
    });

    scenario('Only the owner can waive missing non-statutory evidence and reminders stop', function () use ($make, $add, $quality) {
        [$id, $docs] = $make();
        $add($id, array_diff_key($docs, ['gps_photo' => true, 'tax_invoice' => true]));
        Loads::crossCheck($id);
        $waiver = ['action' => 'waive', 'kind' => 'gps_photo', 'reason' => 'Unloading camera unavailable'];
        Auth::actAs('mill');
        refuses(fn() => LoadEvidence::change($id, $waiver), 403, 'owner');
        Auth::actAs('owner');
        refuses(fn() => LoadEvidence::change($id, array_replace($waiver, ['kind' => 'tax_invoice'])), 409, 'waivable');
        $load = LoadEvidence::change($id, $waiver);
        verify(itemStatus($load, 'gps_photo') === 'waived' && $load['evidence']['counts']['waived'] === 1, 'The waiver was not recorded.');
        verify(!str_contains(implode(' ', $load['posting_blocks']), 'GPS'), 'A waived item still blocks posting.');
        verify(DB::value("SELECT waiver_reason FROM load_evidence WHERE load_id = ? AND kind = 'gps_photo'", [$id]) === $waiver['reason'], 'Waiver reason missing.');
        document($id, 'tax_invoice', $docs['tax_invoice']);
        verify($quality($id)['can_post'], 'A waiver unexpectedly prevented acceptance.');
        document($id, 'gps_photo', array_replace($docs['gps_photo'], ['lat' => 12]));
        $recheck = Loads::crossCheck($id);
        verify(itemStatus($recheck, 'gps_photo') === 'mismatch' && $recheck['evidence']['counts']['waived'] === 0, 'The waiver concealed contrary evidence.');
        noPosting($id);
    });

    scenario('Rate, freight, declaration and weight differences preserve supplier-negotiation claims', function () use ($make, $add, $quality) {
        [$id, $docs] = $make(true);
        $wrong = $docs;
        $wrong['tax_invoice'] = array_replace($docs['tax_invoice'], ['rate_per_kg' => 91, 'amount' => 1820000]);
        $wrong['theni_weighbridge']['net'] = 19750;
        $wrong['mill_voucher']['amount'] = 5400;
        $wrong['declaration_194c']['signed_on'] = '2025-05-01';
        $add($id, $wrong);
        $load = $quality($id);
        verify(itemStatus($load, 'tax_invoice') === 'mismatch' && itemStatus($load, 'mill_voucher') === 'mismatch', 'Financial differences were missed.');
        verify(itemStatus($load, 'declaration_194c') === 'review', 'A wrongly dated declaration qualified.');
        $claims = array_column($load['exceptions'], null, 'kind');
        verify(isset($claims['rate_difference'], $claims['weight_shortage'], $claims['other']), 'Expected financial claims were not raised.');
        Claims::defer((int)$claims['weight_shortage']['id'], '2026-11-20', 'Waiting for supplier response');
        // C4: Once corrected evidence removes discrepancies completely, earlier open/deferred claims are superseded with history preserved;
        // if a changed discrepancy remains, it stays active for owner decision.
        $stillWrong = array_replace($docs['tax_invoice'], ['rate_per_kg' => 92, 'amount' => 1840000]);
        document($id, 'tax_invoice', $stillWrong);
        $changedRecheck = Loads::crossCheck($id);
        $changedClaims = array_column($changedRecheck['exceptions'], null, 'kind');
        verify($changedClaims['weight_shortage']['status'] === 'deferred' && $changedClaims['rate_difference']['status'] === 'open', 'Active discrepancies did not remain open.');
        refuses(fn() => Loads::post($id), 409, 'decide these exceptions');
        foreach (['tax_invoice','theni_weighbridge','mill_voucher','declaration_194c'] as $kind) document($id, $kind, $docs[$kind]);
        $rechecked = Loads::crossCheck($id);
        $superseded = DB::all("SELECT kind, status, decision_note FROM exceptions WHERE load_id = ? AND kind IN ('weight_shortage','rate_difference','other')", [$id]);
        verify(count($superseded) === 3 && !array_filter($superseded, fn($r) => $r['status'] !== 'cleared'), 'Disappeared claims were not superseded.');
        verify((bool)DB::value("SELECT 1 FROM exception_events e JOIN exceptions x ON x.id = e.exception_id WHERE x.load_id = ? AND e.action = 'supersede'", [$id]), 'Audit trail missing supersede event.');
        verify((float)$rechecked['bill_rate_per_kg'] === 90.0 && (float)$rechecked['bill_amount'] === 1800000.0, 'Replacement invoice did not update derived figures.');
        verify($rechecked['status'] === 'posted', 'Clean replacement documents did not allow posting.');
    });

    scenario('Document mismatch still requires owner approval and quality disputes stay open', function () use ($make, $add) {
        [$id, $docs] = $make();
        $docs['proforma']['item'] = 'Moong';
        $docs['origin_weighbridge']['vehicle_no'] = 'ZZ99XD1234';
        $add($id, $docs);
        $claim = Claims::raiseQuality($id, ['reason' => 'damaged', 'basis' => 'amount', 'amount' => 300, 'note' => 'Synthetic damaged bags']);
        $result = Loads::crossCheck($id);
        verify(itemStatus($result, 'proforma') === 'mismatch' && itemStatus($result, 'origin_weighbridge') === 'mismatch', 'Commodity or plate difference missed.');
        verify(!$result['can_approve'], 'Owner approval hid an unresolved quality claim.');
        refuses(fn() => Loads::approve($id, 'Review'), 409, 'Quality');
        Loads::decide((int)$claim['id'], 'no', null, 'Supplier discussion completed');
        refuses(fn() => Loads::post($id), 409, 'owner');
        Auth::actAs('mill');
        refuses(fn() => Loads::approve($id, 'Review'), 403, 'owner');
        Auth::actAs('owner');
        verify(Loads::approve($id, 'Confirmed corrections with the supplier')['status'] === 'posted', 'Owner approval did not pass after the decision.');
    });

    scenario('Posting rechecks evidence after an accepted arrival changes', function () use ($make, $add, $quality) {
        [$id, $docs] = $make();
        $add($id, $docs);
        verify($quality($id)['can_post'], 'Complete evidence was not accepted.');
        document($id, 'tax_invoice', $docs['tax_invoice'] + ['_field_confidence' => ['rate_per_kg' => 0.2]]);
        refuses(fn() => Loads::post($id), 409, 'Original final tax invoice');
        noPosting($id);
    });
} finally {
    $pdo->rollBack();
}
exit($failures > 0 ? 1 : 0);
