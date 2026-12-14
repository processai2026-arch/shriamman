<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\V;
use App\Core\Rules;

/** A deal's settlement proposal and its connection to the posted books. */
final class Settlement
{
    private const FACTS = ['bill', 'tds', 'advance_adjust', 'payment', 'receipt', 'payment_discount'];
    private const TRANSFERS = ['advance_adjust', 'payment', 'receipt', 'payment_discount'];

    public static function get(int $poId): ?array
    {
        $chart = self::current($poId);
        if (!$chart) return null;
        $chart['lines'] = self::lines((int)$chart['id']);
        $approved = $chart['status'] === 'approved';
        $live = $approved ? self::sources(self::deal($poId)) : [];
        // The approval keeps its original lines. Subsequent payments still reduce the current balance.
        if ($approved) {
            $transfers = array_filter($live, fn($l) => in_array($l['kind'], self::TRANSFERS, true));
            $chart['lines'] = array_merge(array_filter($chart['lines'], fn($l) => !in_array($l['kind'], self::TRANSFERS, true)),
                array_map(fn($l) => $l + ['id' => 'voucher-' . $l['voucher_id'], 'editable' => false, 'waiver_note' => null], $transfers));
        }
        $chart['totals'] = self::totals($chart['lines']);
        $openDisputes = self::unresolvedDisputes($poId);
        $chart['open_disputes'] = $openDisputes;
        $chart['stale'] = $approved && !self::isCurrent($chart, $live, $poId);
        return $chart;
    }

    public static function build(int $poId): array
    {
        return DB::tx(function () use ($poId) {
            $po = self::deal($poId, true);
            self::assertOpen($po);
            $chart = self::current($poId);
            if ($chart && $chart['status'] === 'approved') return self::get($poId);
            $chartId = $chart ? (int)$chart['id'] : DB::insert('deduction_charts', ['po_id' => $poId, 'party_ledger_id' => $po['party_ledger_id']]);
            self::refresh($po, $chartId);
            Audit::log($chart ? 'refresh' : 'create', 'purchase_order', $poId, null, ['settlement_id' => $chartId]);
            return self::get($poId);
        });
    }

    public static function editLine(int $poId, int $lineId, array $in): array
    {
        self::owner();
        return DB::tx(function () use ($poId, $lineId, $in) {
            self::deal($poId, true);
            $chart = self::draft($poId);
            $line = DB::one('SELECT * FROM deduction_lines WHERE id = ? AND chart_id = ?', [$lineId, $chart['id']])
                ?? throw new HttpError('Refresh the settlement to see its current lines.', 404);
            if (in_array($line['kind'], self::FACTS, true)) throw new HttpError('This amount comes from a posted voucher.', 422);
            $decision = $in['decision'] ?? null;
            if (!in_array($decision, ['apply', 'waive'], true)) throw new HttpError('Choose Apply or Waive.', 422);
            $applied = $decision === 'apply';
            $note = $applied ? null : V::str($in, 'note', false);
            if (!$applied && !$note) throw new HttpError('Enter a note explaining why you are waiving this line.', 422);
            $amount = self::money($in, 'amount', false);
            $source = (float)$line['source_amount'];
            $edited = $amount !== null && $amount !== $source ? $amount : null;
            $patch = ['applied' => $applied, 'waiver_note' => $note, 'edited_amount' => $edited, 'amount' => $edited ?? $source];
            DB::update('deduction_lines', $lineId, $patch);
            Audit::log('settlement_line', 'purchase_order', $poId, $line, $patch + ['id' => $lineId], 'screen', $note);
            return self::get($poId);
        });
    }

    public static function approve(int $poId): array
    {
        self::owner();
        return DB::tx(function () use ($poId) {
            $po = self::deal($poId, true);
            self::assertOpen($po);
            $chart = self::draft($poId);
            $id = (int)$chart['id'];
            // Require a fresh review if a bill, claim or other deduction changed after the draft was shown.
            if (self::basis(self::sources($po)) !== self::basis(self::lines($id))) {
                throw new HttpError('The bills or deductions changed. Refresh the settlement and review it again.', 409);
            }
            self::refresh($po, $id);
            $lines = self::lines($id);
            if (self::totals($lines)['billed'] <= 0) throw new HttpError('Post a purchase bill before approving the settlement.', 422);
            foreach ($lines as $line) {
                if (in_array($line['kind'], self::FACTS, true)) continue;
                $vid = self::bookLine($po, $line);
                if ($vid) DB::update('deduction_lines', (int)$line['id'], ['voucher_id' => $vid, 'approval_voucher_id' => $vid]);
            }
            DB::update('deduction_charts', $id, ['status' => 'approved', 'approved_by' => Auth::id(),
                'approved_at' => date('c'), 'approval_basis' => self::approvalFingerprint($poId, self::sources($po))]);
            Audit::log('settlement_approved', 'purchase_order', $poId, $chart, ['settlement_id' => $id, 'status' => 'approved']);
            Purchase::recomputeStatus($poId, false);
            return self::get($poId);
        });
    }

    public static function cancel(int $poId, string $reason): void
    {
        self::owner();
        $reason = V::str(['reason' => $reason], 'reason');
        DB::tx(function () use ($poId, $reason) {
            self::deal($poId, true);
            $chart = self::current($poId);
            if (!$chart || $chart['status'] !== 'approved') throw new HttpError('There is no approved settlement to cancel.', 409);
            foreach (self::lines((int)$chart['id']) as $line) {
                $vid = $line['approval_voucher_id'];
                if (!$vid) continue;
                if (DB::value('SELECT status FROM vouchers WHERE id = ? FOR UPDATE', [$vid]) === 'active') Books::cancel((int)$vid, $reason);
                if (isset($line['source_ref']['exception_id'])) {
                    $exceptionId = (int)$line['source_ref']['exception_id'];
                    $before = DB::one('SELECT * FROM exceptions WHERE id = ? AND voucher_id = ? FOR UPDATE', [$exceptionId, $vid]);
                    if ($before) {
                        DB::update('exceptions', $exceptionId, ['voucher_id' => null]);
                        Claims::event($exceptionId, 'recovery_cancelled', $reason, $before, array_replace($before, ['voucher_id' => null]));
                    }
                }
            }
            DB::update('deduction_charts', (int)$chart['id'], ['status' => 'cancelled']);
            Purchase::recomputeStatus($poId, false);
            Audit::log('settlement_cancelled', 'purchase_order', $poId, $chart, ['status' => 'cancelled'], 'screen', $reason);
        });
    }

    public static function supplierPosition(int $ledgerId): array
    {
        return self::listSupplierPositions([$ledgerId])[0] ?? throw new HttpError('Supplier ledger not found.', 404);
    }

    /** Tally debits are positive. Reverse the sign once here so positive means payable.
     * Include opening balances and on-account entries. An unagreed claim is information only.
     */
    public static function listSupplierPositions(?array $ledgerIds = null): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Ask accounts to review supplier balances.', 403);
        if ($ledgerIds === []) return [];
        $filter = $ledgerIds === null ? '' : 'AND l.id = ANY(?::bigint[])';
        $rows = DB::all("WITH suppliers AS (
                SELECT l.id, l.name, l.opening_balance FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                WHERE g.name = 'Sundry Creditors' $filter
            ), movements AS (
                SELECT e.ledger_id, v.po_id, -sum(e.amount) AS balance,
                    -sum(e.amount) FILTER (WHERE t.base_type = 'Purchase') AS invoiced,
                    sum(e.amount) FILTER (WHERE t.base_type IN ('Payment','Receipt')) AS paid,
                    sum(e.amount) FILTER (WHERE t.base_type IN ('Debit Note','Credit Note')) AS debit_notes,
                    sum(e.amount) FILTER (WHERE t.base_type = 'Journal' AND EXISTS (
                        SELECT 1 FROM voucher_entries x JOIN ledgers c ON c.id = x.ledger_id
                        WHERE x.voucher_id = v.id AND c.name IN ('Cash Discount Received','Cash Cutting Received')
                    )) AS discount
                FROM suppliers s JOIN voucher_entries e ON e.ledger_id = s.id
                JOIN vouchers v ON v.id = e.voucher_id AND v.status = 'active'
                JOIN voucher_types t ON t.id = v.voucher_type_id GROUP BY e.ledger_id, v.po_id
            ), totals AS (
                SELECT ledger_id, sum(balance) AS balance, sum(invoiced) AS invoiced, sum(paid) AS paid,
                    sum(debit_notes) AS debit_notes, sum(discount) AS discount FROM movements GROUP BY ledger_id
            ), orders AS (
                SELECT p.party_ledger_id, jsonb_agg(jsonb_build_object('po_id', p.id, 'ref_no', p.ref_no,
                    'status', p.status, 'qty_kg', p.qty_kg, 'invoiced', coalesce(m.invoiced,0),
                    'paid', coalesce(m.paid,0), 'balance_payable', coalesce(m.balance,0)) ORDER BY p.id) AS details
                FROM suppliers s JOIN purchase_orders p ON p.party_ledger_id = s.id
                LEFT JOIN movements m ON m.po_id = p.id AND m.ledger_id = s.id
                WHERE p.status IN ('open','complete') GROUP BY p.party_ledger_id
            ), claims AS (
                SELECT p.party_ledger_id, count(*) AS n, sum(greatest(0, e.amount)) AS amount
                FROM exceptions e LEFT JOIN loads x ON x.id = e.load_id
                JOIN purchase_orders p ON p.id = coalesce(e.po_id,x.po_id)
                WHERE e.status IN ('open','deferred') AND NOT EXISTS (
                    SELECT 1 FROM supplier_disputes d WHERE d.exception_id = e.id AND d.status <> 'cancelled')
                GROUP BY p.party_ledger_id
            ), disputes AS (
                SELECT party_ledger_id, sum(amount_inr - settled_amount_inr) AS pending FROM supplier_disputes
                WHERE status IN ('agreed_pending_receipt','partially_settled') GROUP BY party_ledger_id
            ), tax AS (
                SELECT t.party_ledger_id, sum(t.tds_amount) AS tds FROM tds_entries t
                JOIN vouchers v ON v.id = t.voucher_id AND v.status = 'active' GROUP BY t.party_ledger_id
            )
            SELECT s.id AS party_ledger_id, s.name AS supplier, m.invoiced AS total_invoiced, tax.tds AS total_tds,
                m.debit_notes AS total_debit_notes, m.discount AS total_cash_discount, m.paid AS total_paid,
                coalesce(m.balance,0) - s.opening_balance AS ledger_balance, d.pending AS agreed_disputes_pending,
                c.amount AS open_load_claims, coalesce(c.n,0) AS open_claim_count, o.details AS po_breakdown
            FROM suppliers s LEFT JOIN totals m ON m.ledger_id = s.id LEFT JOIN tax ON tax.party_ledger_id = s.id
            LEFT JOIN orders o ON o.party_ledger_id = s.id LEFT JOIN claims c ON c.party_ledger_id = s.id
            LEFT JOIN disputes d ON d.party_ledger_id = s.id ORDER BY s.name, s.id",
            $ledgerIds === null ? [] : [DB::arr($ledgerIds)]);
        foreach ($rows as &$r) {
            foreach (['total_invoiced','total_tds','total_debit_notes','total_cash_discount','total_paid',
                'ledger_balance','agreed_disputes_pending','open_load_claims'] as $key) $r[$key] = (float)$r[$key];
            $r['po_breakdown'] = json_decode($r['po_breakdown'] ?? '[]', true);
            $balance = $r['ledger_balance'];
            $agreed = $r['agreed_disputes_pending'];
            $net = round($balance - $agreed, 2);
            $r['balance_side'] = $balance > 0 ? 'payable' : ($balance < 0 ? 'receivable' : 'settled');
            $r['net_payable'] = max(0.0, $net);
            $r['net_receivable'] = max(0.0, -$net);
            $r['tallied'] = abs($balance) < 1 && !$agreed && !$r['open_claim_count'];
            $summary = 'Paid ' . Fmt::rupees($r['total_paid']) . ' vs invoiced ' . Fmt::rupees($r['total_invoiced'])
                . '. Ledger ' . Fmt::rupees(abs($balance)) . ' ' . $r['balance_side'];
            if ($agreed) {
                $summary .= ($balance > 0 ? ' less ' : ' + ') . Fmt::rupees($agreed) . ' agreed dispute = ' . Fmt::rupees(abs($net))
                    . ($net < 0 ? ' total receivable from ' : ($net > 0 ? ' total payable to ' : ' net with ')) . $r['supplier'];
            }
            if ($r['open_claim_count']) $summary .= '. Open claims excluded from the total (' . $r['open_claim_count']
                . ' claims, ' . Fmt::rupees($r['open_load_claims']) . ' priced)';
            $r['summary'] = $summary . '.';
        }
        return $rows;
    }

    public static function openFor(int $ledgerId): array
    {
        $deals = DB::all("SELECT p.*, i.name AS item FROM purchase_orders p JOIN stock_items i ON i.id = p.item_id
                           WHERE p.party_ledger_id = ? AND p.status IN ('open','complete') ORDER BY p.order_date DESC, p.id DESC", [$ledgerId]);
        return array_map(function ($po) {
            $sources = self::sources($po);
            $values = self::bookValues($po, $sources);
            $chart = self::current((int)$po['id']);
            $openDisputes = self::unresolvedDisputes((int)$po['id']);
            return ['id' => $po['id'], 'ref_no' => $po['ref_no'], 'date' => $po['order_date'], 'item' => $po['item'],
                'status' => $po['status'], 'qty_kg' => $po['qty_kg'], 'balance' => $values['balance_payable'],
                'cash_discount_mode' => $po['cash_discount_mode'],
                'cash_cutting_rate' => $po['payment_terms'] === 'credit' ? 0.0 : (float)$po['cd_percent'],
                'advance_available' => self::advanceAvailable($po, $values),
                'open_disputes' => count($openDisputes),
                'settlement_approved' => $chart && $chart['status'] === 'approved' && self::isCurrent($chart, $sources, (int)$po['id'])];
        }, $deals);
    }

    /** Shared entry point for direct and bank payments. The deal lock covers balance check and posting. */
    public static function postTransfer(array $voucher, array $entries, array $in, array $moves = []): int
    {
        return DB::tx(function () use ($voucher, $entries, $in, $moves) {
            $poId = V::int($in, 'po_id', false);
            $kind = $in['payment_kind'] ?? ($poId ? 'advance' : null);
            if ($kind !== null && !in_array($kind, ['advance', 'final', 'on_account'], true)) {
                throw new HttpError('Choose Advance, Final payment or On account.', 422);
            }
            if (($poId && $kind === 'on_account') || (!$poId && in_array($kind, ['advance', 'final'], true))) {
                throw new HttpError('Pick the deal this payment is for, or mark it On account.', 422);
            }
            $payment = $voucher['type'] === 'Payment';
            if (!$payment && $kind === 'final') throw new HttpError('Final payment is only available on Payment vouchers.', 422);
            $net = [];
            foreach ($entries as [$ledger, $amount]) $net[$ledger] = ($net[$ledger] ?? 0) + round($amount, 2);
            $override = null;
            $discount = null;
            if ($poId) {
                $po = self::deal($poId, true);
                self::assertOpen($po);
                $party = (int)$po['party_ledger_id'];
                $amount = round(($net[$party] ?? 0) * ($payment ? 1 : -1), 2);
                if ($amount <= 0 || (isset($in['party_ledger_id']) && (int)$in['party_ledger_id'] !== $party)
                    || (isset($in['ledger_id']) && (int)$in['ledger_id'] !== $party)) {
                    throw new HttpError('Choose a deal for the supplier on this voucher.', 422);
                }
                foreach (self::supplierLedgers($net, $payment) as $supplier) {
                    if ((int)$supplier !== $party) throw new HttpError('Enter a separate voucher for each supplier when linking a deal.', 422);
                }
                $voucher['party_ledger_id'] = $party;
                $values = self::bookValues($po);
                if ($payment) {
                    $discount = PurchaseDiscounts::preview($po, $values, $amount, $in);
                    if ($discount['ask']) throw new HttpError('Confirm whether this immediate payment gets cash cutting.', 422);
                    $expected = self::money($in, 'expected_cash_cutting', false);
                    if ($expected !== null && $expected !== $discount['amount']) {
                        throw new HttpError('The cash cutting changed after review. Confirm the payment again.', 409);
                    }
                    if ($discount['amount'] > 0 && round($discount['basis'] - $amount - $discount['amount'], 2) > 0) {
                        throw new HttpError('The cash cutting basis exceeds the agreed amount being paid immediately.', 422);
                    }
                }
                $disputeOverride = null;
                if (!$payment && $amount > max(0.0, (float)$values['paid']) && (float)$values['balance_payable'] >= 0) {
                    throw new HttpError('Supplier refund exceeds the payments recorded on this deal.', 422);
                }
                if ($kind === 'final') {
                    $chart = self::current($poId);
                    if (!$chart || $chart['status'] !== 'approved') throw new HttpError('Ask the owner to approve the settlement before posting a final payment.', 409);
                    $live = self::sources($po);
                    if (!self::isCurrent($chart, $live, $poId)) throw new HttpError('The books or disputes changed after approval. Ask the owner to cancel the approval and approve a fresh settlement.', 409);
                    $openDisputes = self::unresolvedDisputes($poId);
                    if ($openDisputes) {
                        $disputeReason = V::str($in, 'dispute_override_reason', false) ?? V::str($in, 'override_reason', false);
                        if (!Auth::is('owner') || !$disputeReason) {
                            throw new HttpError('Unresolved disputes exist on this deal. Resolve them first, or ask the owner to enter an override reason to release final payment despite open disputes.', 409);
                        }
                        $disputeOverride = ['reason' => $disputeReason, 'disputes' => $openDisputes];
                    }
                    $balance = max(0, $values['balance_payable']);
                } elseif ($payment && $kind === 'advance') {
                    $openDisputes = self::unresolvedDisputes($poId);
                    if (($po['status'] ?? null) === 'complete' && $openDisputes) {
                        $unpriced = (bool)array_filter($openDisputes, fn($d) => $d['amount'] === null);
                        $held = round(array_sum(array_map(fn($d) => max(0.0, (float)($d['amount'] ?? 0)), $openDisputes)), 2);
                        $safeCap = $unpriced ? 0.0 : max(0.0, round((float)$values['balance_payable'] - $held, 2));
                        if (round($amount + ($discount['amount'] ?? 0), 2) > $safeCap) {
                            $disputeReason = V::str($in, 'dispute_override_reason', false) ?? V::str($in, 'override_reason', false);
                            if (!Auth::is('owner') || !$disputeReason) {
                                throw new HttpError('Unresolved disputes exist on this completed deal. Resolve them first, pay only the undisputed balance, or ask the owner to enter an override reason.', 409);
                            }
                            $disputeOverride = ['reason' => $disputeReason, 'disputes' => $openDisputes];
                        }
                    }
                    $balance = self::advanceAvailable($po, $values, $openDisputes);
                }
                $applied = round($amount + ($discount['amount'] ?? 0), 2);
                if (isset($balance) && $applied > $balance) {
                    $reason = V::str($in, 'override_reason', false);
                    if (!Auth::is('owner') || !$reason) {
                        $limit = $kind === 'final' ? 'balance to pay'
                            : ($po['status'] === 'complete' ? 'net balance payable on this completed deal' : 'net prepayment exposure of the order');
                        throw new HttpError("This payment exceeds the $limit. Reduce the amount or ask the owner to enter an override reason.", 422);
                    }
                    $override = ['reason' => $reason, 'amount' => $applied, 'balance_to_pay' => $balance, 'kind' => $kind];
                }
            } elseif ($payment && $kind !== 'on_account') {
                foreach (self::supplierLedgers($net, true) as $supplier) {
                    if (DB::value("SELECT 1 FROM purchase_orders WHERE party_ledger_id = ? AND status IN ('open','complete') LIMIT 1", [$supplier])) {
                        throw new HttpError('Pick the deal this payment is for, or mark it On account.', 422);
                    }
                }
            }
            $via = in_array($voucher['via'] ?? null, ['screen', 'agent', 'voice', 'auto', 'import'], true) ? (string)$voucher['via'] : 'screen';
            $final = array_replace($voucher, ['po_id' => $poId, 'payment_kind' => $kind ?? 'on_account', 'via' => $via]);
            // Freight ledgers on a payment go through the same once-per-lorry guard as lorry posting.
            $vid = $moves ? Books::post($final, $entries, $moves, $via) : Books::postManual($final, $entries, (array)($in['freight'] ?? []), $via);
            if ($discount !== null) {
                $bill = null;
                foreach ($entries as $entry) if ((int)$entry[0] === $party && ($entry[2] ?? null) === 'agst') $bill = $entry[3] ?? null;
                PurchaseDiscounts::record($vid, $po, $voucher['date'], $discount, $bill);
            }
            if ($poId) {
                DB::exec('UPDATE purchase_orders SET last_activity_at = now() WHERE id = ?', [$poId]);
                Purchase::recomputeStatus($poId, false);
            }
            if (!empty($disputeOverride)) {
                Audit::log('final_payment_open_dispute_override', 'voucher', $vid,
                    ['po_id' => $poId, 'open_disputes' => $disputeOverride['disputes']],
                    ['amount' => round($amount + ($discount['amount'] ?? 0), 2)], $via, $disputeOverride['reason']);
            }
            if ($override) Audit::log($override['kind'] . '_payment_override', 'voucher', $vid, ['po_id' => $poId, 'balance_to_pay' => $override['balance_to_pay']],
                ['amount' => $override['amount']], $via, $override['reason']);
            return $vid;
        });
    }

    public static function paymentReview(int $poId, array $in): array
    {
        $po = self::deal($poId);
        self::assertOpen($po);
        $paid = self::money($in, 'amount');
        $day = V::date($in, 'date', false) ?? date('Y-m-d');
        $kind = V::oneOf($in, 'payment_kind', ['advance','final']);
        $values = self::bookValues($po);
        $cd = PurchaseDiscounts::preview($po, $values, $paid, $in);
        $tax = PurchaseTax::position((int)$po['party_ledger_id'], $day);
        unset($tax['pan'], $tax['supplier_key']);
        $openDisputes = self::unresolvedDisputes($poId);
        return ['cash_discount' => $cd, 'purchase_tds' => $tax, 'cash_discount_mode' => $po['cash_discount_mode'],
            'po_status' => $po['status'], 'open_disputes' => $openDisputes,
            'balance' => $values['balance_payable'], 'available' => $kind === 'final'
                ? max(0, $values['balance_payable']) : self::advanceAvailable($po, $values, $openDisputes)];
    }

    /**
     * C6 / H17: On completed deals, cap advances at undisputed net balance_payable (holding open disputes).
     * On partially delivered open deals, allow net balance_payable + undelivered order exposure minus open disputes.
     */
    private static function advanceAvailable(array $po, array $values, ?array $openDisputes = null): float
    {
        $disputes = $openDisputes ?? self::unresolvedDisputes((int)$po['id']);
        $disputeHold = round(array_sum(array_map(fn($d) => max(0.0, (float)($d['amount'] ?? 0)), $disputes)), 2);
        $hasUnpriced = (bool)array_filter($disputes, fn($d) => $d['amount'] === null);
        if (($po['status'] ?? null) === 'complete') {
            if ($hasUnpriced) return 0.0;
            return max(0.0, round((float)$values['balance_payable'] - $disputeHold, 2));
        }
        $poValue = round((float)$po['qty_kg'] * (float)$po['rate_per_kg'], 2);
        $billedKg = (float)DB::value('SELECT COALESCE(billed_kg, 0) FROM po_progress WHERE po_id = ?', [$po['id']]);
        $deliveredBasis = $billedKg > 0
            ? round($billedKg * (float)$po['rate_per_kg'], 2)
            : min($poValue, round((float)$values['billed'], 2));
        $undeliveredExposure = max(0.0, round($poValue - $deliveredBasis, 2));
        return max(0.0, round((float)$values['balance_payable'] + $undeliveredExposure - $disputeHold, 2));
    }

    /**
     * How the balance to pay is made up (bills less TDS, freight recovered, claim Debit Notes, cash cutting and payments)
     * and what is still open (freight to recover, open claims, expected cash cutting). Shown before a supplier payment.
     */
    public static function breakdown(int $poId): array
    {
        $po = Purchase::get($poId);
        $v = self::bookValues($po);
        $lines = [['Bills booked', Fmt::inr((float)$v['billed'], 2)]];
        foreach (['tds' => 'Less TDS', 'freight_recovered' => 'Less freight recovered', 'debit_notes' => 'Less claims recovered (Debit Notes)',
            'cash_discount' => 'Less cash cutting', 'paid' => 'Less paid so far'] as $key => $label) {
            if ((float)$v[$key] > 0) $lines[] = [$label, '- ' . Fmt::inr((float)$v[$key], 2)];
        }
        $lines[] = ['Balance to pay', Fmt::inr((float)$v['balance_payable'], 2)];
        $open = [];
        if ((float)$v['freight_pending'] > 0) $open[] = ['Freight still to recover', Fmt::inr((float)$v['freight_pending'], 2)];
        $claims = DB::one("SELECT count(*) AS n, COALESCE(SUM(e.amount), 0) AS total FROM exceptions e LEFT JOIN loads l ON l.id = e.load_id
            WHERE COALESCE(e.po_id, l.po_id) = ? AND e.status IN ('open', 'deferred')", [$poId]);
        if ((int)$claims['n'] > 0) $open[] = ['Claims still open', $claims['n'] . ' · ' . Fmt::inr((float)$claims['total'], 2)];
        if ((float)$v['cash_discount_expected'] > 0 && !in_array($v['cash_discount_status'], ['booked', 'waived'], true)) {
            $open[] = ['Cash cutting expected', Fmt::inr((float)$v['cash_discount_expected'], 2)];
        }
        $holdback = min(100, max(0, Rules::num('advance_safety_holdback_pct', 0)));
        if ($holdback > 0) {
            $basis = $v['balance_payable'] > 0 ? $v['balance_payable'] : self::advanceAvailable($po, $v);
            $lines[] = ["Suggested advance holdback ($holdback%, optional)", Fmt::rupees(round($basis * $holdback / 100, 2))];
        }
        return ['lines' => $lines, 'open' => $open, 'balance' => (float)$v['balance_payable']];
    }

    public static function bookValues(array $po, ?array $sources = null): array
    {
        $sources ??= self::sources($po);
        $totals = self::totals($sources);
        $recovered = 0.0;
        $freight = 0.0;
        $freightPending = 0.0;
        $discount = 0.0;
        $discountStatus = 'pending';
        $bookedClaims = [];
        foreach ($sources as $line) {
            if (isset($line['source_ref']['exception_id'])) {
                $recovered += $line['booked'];
                if ($line['voucher_id']) $bookedClaims[$line['voucher_id']] = true;
            }
            if ($line['kind'] === 'lorry_freight') {
                $freight += $line['booked'];
                $freightPending += max(0, $line['source_amount'] - $line['booked']);
            }
            if ($line['kind'] === 'payment_discount') {
                $discount += $line['booked'];
                $discountStatus = 'booked';
            }
        }
        $chart = self::current((int)$po['id']);
        if ($chart && $chart['status'] === 'approved') {
            $current = self::isCurrent($chart, $sources, (int)$po['id']);
            if ($current && !$discount && $po['cash_discount_mode'] === 'deal') $discountStatus = 'waived';
            foreach (self::lines((int)$chart['id']) as $line) {
                if ($current && $line['kind'] === 'lorry_freight' && !$line['applied']) {
                    $freightPending -= max(0, (float)$line['source_amount'] - (float)($line['booked'] ?? 0));
                }
                if (!$line['approval_voucher_id']) continue;
                $amount = self::voucherAmount((int)$line['approval_voucher_id'], (int)$po['party_ledger_id']);
                if ($amount === null) continue;
                if ($line['kind'] === 'cash_discount') {
                    $discount += $amount;
                    $discountStatus = 'booked';
                } elseif ($line['kind'] === 'lorry_freight') {
                    $freight += $amount;
                    $freightPending -= $amount;
                } elseif (!isset($bookedClaims[$line['approval_voucher_id']])) {
                    $recovered += $amount;
                }
            }
        }
        return ['billed' => $totals['billed'], 'tds' => $totals['tds'], 'paid' => $totals['paid'],
            'freight_recovered' => round($freight, 2), 'debit_notes' => round($recovered, 2), 'cash_discount' => $discount,
            'freight_pending' => round(max(0, $freightPending), 2),
            'cash_discount_expected' => $po['cash_discount_mode'] !== 'off' && $po['payment_terms'] !== 'credit'
                ? round($totals['billed'] * (float)$po['cd_percent'] / 100, 2) : 0.0,
            'cash_discount_status' => $discountStatus,
            'balance_payable' => round($totals['billed'] - $totals['tds'] - $totals['paid'] - $freight - $recovered - $discount, 2)];
    }

    private static function sources(array $po): array
    {
        $id = (int)$po['id'];
        $party = (int)$po['party_ledger_id'];
        $out = [];
        $billed = 0.0;
        $rows = DB::all("SELECT v.id, v.voucher_no, v.voucher_date, v.supplier_inv_no, v.payment_kind, t.base_type, SUM(e.amount) AS net
            FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = ?
            WHERE v.po_id = ? AND v.status = 'active' AND t.base_type IN ('Purchase','Payment','Receipt')
            GROUP BY v.id, t.base_type ORDER BY v.id", [$party, $id]);
        foreach ($rows as $v) {
            $vid = (int)$v['id'];
            $kind = match ($v['base_type']) {
                'Purchase' => 'bill', 'Receipt' => 'receipt',
                default => $v['payment_kind'] === 'advance' ? 'advance_adjust' : 'payment',
            };
            $amount = (float)$v['net'] * ($kind === 'bill' || $kind === 'receipt' ? -1 : 1);
            if ($amount <= 0) continue;
            if ($kind === 'bill') $billed += $amount;
            $label = match ($kind) {
                'bill' => 'Purchase bill', 'advance_adjust' => 'Advance paid', 'receipt' => 'Supplier refund', default => 'Payment',
            };
            $out[] = self::source($kind, $label, ($v['supplier_inv_no'] ?: $v['voucher_no']) . ' · ' . $v['voucher_date'], $amount, ['voucher_id' => $vid], $vid);
        }
        $percent = (float)$po['cd_percent'];
        if ($po['cash_discount_mode'] === 'deal' && $po['payment_terms'] !== 'credit' && $percent > 0 && $billed > 0) $out[] = self::source('cash_discount', 'Cash cutting',
            "$percent % of " . Fmt::inr($billed, $billed === floor($billed) ? 0 : 2), round($billed * $percent / 100, 2), ['po_id' => $id]);
        foreach (DB::all("SELECT d.amount, d.discount_voucher_id, p.voucher_no FROM purchase_payment_discounts d
            JOIN vouchers p ON p.id = d.payment_voucher_id AND p.status = 'active'
            JOIN vouchers j ON j.id = d.discount_voucher_id AND j.status = 'active' WHERE p.po_id = ? ORDER BY p.id", [$id]) as $d) {
            $out[] = self::source('payment_discount', 'Cash cutting on immediate payment', 'Payment ' . $d['voucher_no'],
                (float)$d['amount'], ['voucher_id' => (int)$d['discount_voucher_id']], (int)$d['discount_voucher_id'], (float)$d['amount']);
        }
        foreach (DB::all("SELECT e.*, ld.vehicle_no, ld.bill_no, ld.shortage_kg,
                (SELECT SUM(ve.amount) FROM vouchers v JOIN voucher_entries ve ON ve.voucher_id = v.id AND ve.ledger_id = ?
                  WHERE v.id = e.voucher_id AND v.status = 'active') AS booked
            FROM exceptions e LEFT JOIN loads ld ON ld.id = e.load_id
            WHERE COALESCE(e.po_id, ld.po_id) = ? AND e.status IN ('yes','alter')
              AND e.kind IN ('weight_shortage','rate_difference','quality') AND e.amount >= 0 ORDER BY e.id", [$party, $id]) as $ex) {
            $label = match ($ex['kind']) { 'weight_shortage' => 'Weight shortage', 'rate_difference' => 'Rate difference', default => 'Quality claim' };
            $detail = json_decode((string)$ex['detail'], true) ?: [];
            $basis = match ($ex['kind']) {
                'weight_shortage' => isset($detail['short_kg'], $detail['rate']) ? $detail['short_kg'] . ' kg × ' . Fmt::inr((float)$detail['rate'], 2) . ' / kg' : null,
                'rate_difference' => isset($detail['diff_per_kg']) ? Fmt::inr((float)$detail['diff_per_kg'], 2) . ' / kg rate difference' : null,
                default => $detail['basis'] ?? null,
            };
            $basis = implode(' · ', array_filter([$basis, $ex['vehicle_no'], $ex['bill_no'] ? 'Bill ' . $ex['bill_no'] : null])) ?: 'Agreed supplier recovery';
            $vid = $ex['booked'] === null ? null : (int)$ex['voucher_id'];
            $out[] = self::source($ex['kind'], $label, $basis, (float)$ex['amount'], ['exception_id' => (int)$ex['id']], $vid, (float)$ex['booked']);
        }
        foreach (DB::all("SELECT f.*, v.id AS active_voucher, (SELECT SUM(e.amount) FROM voucher_entries e WHERE e.voucher_id = v.id AND e.ledger_id = ?) AS booked
             FROM freight_bookings f LEFT JOIN vouchers v ON v.id = f.voucher_id AND v.status = 'active'
             WHERE f.po_id = ? AND f.status = 'active' AND f.paid_by = 'mill_for_supplier' ORDER BY f.id", [$party, $id]) as $f) {
            $vid = $f['active_voucher'] ? (int)$f['active_voucher'] : null;
            $out[] = self::source('lorry_freight', 'Freight to recover', $f['vehicle_no'] . ($f['lr_no'] ? ' · LR ' . $f['lr_no'] : ''),
                (float)$f['amount'], ['freight_id' => (int)$f['id'], 'voucher_id' => $vid], $vid, (float)$f['booked']);
        }
        foreach (DB::all("SELECT t.id, t.section, t.tds_amount, v.id AS voucher_id, v.voucher_no
             FROM tds_entries t JOIN vouchers v ON v.id = t.voucher_id AND v.status = 'active'
             WHERE v.po_id = ? AND t.party_ledger_id = ? ORDER BY t.id", [$id, $party]) as $t) {
            $vid = (int)$t['voucher_id'];
            $out[] = self::source('tds', 'TDS ' . $t['section'], 'Voucher ' . $t['voucher_no'], (float)$t['tds_amount'], ['tds_id' => (int)$t['id'], 'voucher_id' => $vid], $vid);
        }
        return $out;
    }

    private static function source(string $kind, string $label, string $basis, float $amount, array $ref, ?int $voucher = null, float $booked = 0): array
    {
        return ['kind' => $kind, 'label' => $label, 'basis' => $basis, 'amount' => $amount, 'source_amount' => $amount,
            'applied' => true, 'source_ref' => $ref, 'voucher_id' => $voucher, 'booked' => $booked];
    }

    private static function bookLine(array $po, array $line): ?int
    {
        $party = (int)$po['party_ledger_id'];
        $target = $line['applied'] ? (float)$line['amount'] : 0.0;
        $booked = $line['voucher_id'] ? (self::voucherAmount((int)$line['voucher_id'], $party) ?? 0.0) : 0.0;
        $delta = round($target - $booked, 2);
        if (!$delta) return null;
        $exceptionId = $line['source_ref']['exception_id'] ?? null;
        if ($exceptionId && $booked === 0.0) {
            $vid = Loads::bookRecovery((int)$exceptionId, 'screen', $target);
            if (!$vid) throw new HttpError('Post the lorry bill before applying its claim, or waive the line.', 409);
            return $vid;
        }
        $type = $delta > 0 ? 'Debit Note' : 'Credit Note';
        if ($line['kind'] === 'cash_discount') {
            $type = 'Journal';
            $offset = Books::ledgerId('Cash Discount Received', 'Indirect Incomes');
        } elseif ($line['kind'] === 'lorry_freight') {
            $offset = Books::ledgerId('Lorry Freight Inward', 'Direct Expenses');
        } else {
            $offset = Books::ledgerId('Purchase - ' . DB::value('SELECT commodity FROM stock_items WHERE id = ?', [$po['item_id']]), 'Purchase Accounts');
        }
        $bill = $exceptionId ? DB::one('SELECT l.id, l.bill_no FROM exceptions e JOIN loads l ON l.id = e.load_id WHERE e.id = ?', [$exceptionId]) : null;
        $freightLoadId = !empty($line['source_ref']['freight_id'])
            ? DB::value('SELECT load_id FROM freight_bookings WHERE id = ?', [(int)$line['source_ref']['freight_id']])
            : null;
        $vid = Books::post(['type' => $type, 'date' => date('Y-m-d'), 'party_ledger_id' => $party, 'po_id' => $po['id'],
            'load_id' => $bill['id'] ?? ($freightLoadId ? (int)$freightLoadId : null), 'supplier_inv_no' => $bill['bill_no'] ?? null, 'created_by' => Auth::id(),
            'narration' => "Ref {$po['ref_no']} - {$line['label']} - {$line['basis']}"],
            [[$party, $delta, $bill && $bill['bill_no'] ? 'agst' : null, $bill['bill_no'] ?? null], [$offset, -$delta]]);
        if ($exceptionId) Claims::event((int)$exceptionId, 'settlement_adjusted', $line['waiver_note'], null, ['voucher_id' => $vid, 'amount' => $delta]);
        return $vid;
    }

    private static function voucherAmount(int $voucherId, int $party): ?float
    {
        $value = DB::value("SELECT SUM(e.amount) FROM vouchers v JOIN voucher_entries e ON e.voucher_id = v.id
                             WHERE v.id = ? AND v.status = 'active' AND e.ledger_id = ?", [$voucherId, $party]);
        return $value === null ? null : (float)$value;
    }

    private static function refresh(array $po, int $chartId): void
    {
        DB::update('deduction_charts', $chartId, ['party_ledger_id' => $po['party_ledger_id']]);
        $existing = [];
        foreach (self::lines($chartId) as $line) $existing[self::key($line)] = $line;
        foreach (self::sources($po) as $line) {
            $key = self::key($line);
            unset($line['booked']);
            if (isset($existing[$key])) {
                $old = $existing[$key];
                $line['amount'] = $old['edited_amount'] ?? $line['amount'];
                unset($line['applied']);
                DB::update('deduction_lines', (int)$old['id'], $line);
                unset($existing[$key]);
            } else {
                DB::insert('deduction_lines', ['chart_id' => $chartId] + $line);
            }
        }
        foreach ($existing as $line) DB::exec('DELETE FROM deduction_lines WHERE id = ?', [$line['id']]);
    }

    private static function basis(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (in_array($line['kind'], self::TRANSFERS, true)) continue;
            $out[self::key($line)] = [(string)$line['basis'], number_format((float)$line['source_amount'], 2, '.', ''), (int)$line['voucher_id']];
        }
        ksort($out);
        return $out;
    }

    private static function key(array $line): string
    {
        $ref = $line['source_ref'] ?? [];
        $id = $ref['exception_id'] ?? $ref['freight_id'] ?? $ref['tds_id'] ?? $ref['voucher_id'] ?? $ref['po_id'] ?? 0;
        return $line['kind'] . ':' . $id;
    }

    private static function unresolvedDisputes(int $poId): array
    {
        return DB::all("SELECT e.id, e.kind, e.status, e.amount, e.reopened_count, e.follow_up_on,
                e.detail->>'reason_label' AS reason_label
            FROM exceptions e LEFT JOIN loads l ON l.id = e.load_id
            WHERE COALESCE(e.po_id, l.po_id) = ? AND e.status IN ('open', 'deferred')
              AND NOT EXISTS (SELECT 1 FROM supplier_disputes d WHERE d.exception_id = e.id
                  AND d.status IN ('agreed_pending_receipt','partially_settled'))
            UNION ALL SELECT id, 'supplier_dispute', status, amount_inr - settled_amount_inr, 0, NULL, reason
            FROM supplier_disputes WHERE po_id = ? AND status IN ('agreed_pending_receipt','partially_settled')
            ORDER BY 1, 2", [$poId, $poId]);
    }

    private static function disputeBasis(int $poId): array
    {
        return array_map(fn($d) => [
            'id' => (int)$d['id'],
            'kind' => (string)$d['kind'],
            'status' => (string)$d['status'],
            'amount' => $d['amount'] === null ? null : number_format((float)$d['amount'], 2, '.', ''),
            'reopened_count' => (int)$d['reopened_count'],
            'follow_up_on' => $d['follow_up_on'],
        ], self::unresolvedDisputes($poId));
    }

    private static function approvalFingerprint(int $poId, array $sources): array
    {
        return ['sources' => self::basis($sources), 'disputes' => self::disputeBasis($poId)];
    }

    private static function isCurrent(array $chart, array $sources, int $poId): bool
    {
        $stored = json_decode((string)$chart['approval_basis'], true);
        $expected = self::approvalFingerprint($poId, $sources);
        if (is_array($stored) && array_key_exists('disputes', $stored)) {
            if ($stored != $expected) return false;
        } elseif ($stored != $expected['sources'] || $expected['disputes']) {
            return false;
        }
        return !DB::value("SELECT 1 FROM deduction_lines l JOIN vouchers v ON v.id = l.approval_voucher_id
                            WHERE l.chart_id = ? AND v.status <> 'active' LIMIT 1", [$chart['id']]);
    }

    private static function totals(array $lines): array
    {
        $out = ['billed' => 0, 'deductions' => 0, 'tds' => 0, 'paid' => 0];
        foreach ($lines as $line) {
            if (!$line['applied']) continue;
            $bucket = match ($line['kind']) {
                'bill' => 'billed', 'tds' => 'tds', 'advance_adjust', 'payment', 'receipt' => 'paid', default => 'deductions',
            };
            $out[$bucket] += (float)$line['amount'] * ($line['kind'] === 'receipt' ? -1 : 1);
        }
        $out = array_map(fn($v) => round($v, 2), $out);
        $out['balance_to_pay'] = round($out['billed'] - $out['deductions'] - $out['tds'] - $out['paid'], 2);
        return $out;
    }

    private static function lines(int $chartId): array
    {
        $lines = DB::all('SELECT * FROM deduction_lines WHERE chart_id = ? ORDER BY id', [$chartId]);
        foreach ($lines as &$line) {
            $line['source_ref'] = json_decode((string)$line['source_ref'], true);
            $line['editable'] = !in_array($line['kind'], self::FACTS, true);
        }
        return $lines;
    }

    private static function supplierLedgers(array $net, bool $payment): array
    {
        $ids = array_keys(array_filter($net, fn($v) => $payment ? $v > 0 : $v < 0));
        if (!$ids) return [];
        return array_column(DB::all("SELECT l.id FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                                     WHERE g.name = 'Sundry Creditors' AND l.id = ANY(?::bigint[])", [DB::arr($ids)]), 'id');
    }

    private static function current(int $id): ?array
    {
        return DB::one("SELECT * FROM deduction_charts WHERE po_id = ? AND status IN ('draft','approved')", [$id]);
    }

    private static function draft(int $id): array
    {
        $chart = self::current($id);
        if (!$chart || $chart['status'] !== 'draft') throw new HttpError('Build a draft or cancel the existing approval before making changes.', 409);
        return $chart;
    }

    private static function deal(int $id, bool $lock = false): array
    {
        return DB::one('SELECT * FROM purchase_orders WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id])
            ?? throw new HttpError('Deal not found', 404);
    }

    private static function assertOpen(array $po): void
    {
        if (!in_array($po['status'], ['open', 'complete'], true)) throw new HttpError('Choose an open or completed deal that is awaiting settlement.', 409);
    }

    private static function owner(): void
    {
        if (!Auth::is('owner')) throw new HttpError('Ask the owner to make this settlement change.', 403);
    }

    public static function money(array $in, string $key, bool $required = true): ?float
    {
        $amount = V::num($in, $key, $required, 0);
        if ($amount === null) return null;
        if (!is_finite($amount) || round($amount, 2) >= 100000000000000) throw new HttpError('Enter an amount within the voucher limit.', 422);
        return round($amount, 2);
    }
}
