<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\DB;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\HttpError;
use App\Core\Notify;
use App\Core\Rules;
use App\Core\V;

final class PurchaseTax
{
    public static function position(int $supplier, string $date, bool $lock = false, ?int $excludeVoucher = null): array
    {
        $pan = DB::value("SELECT NULLIF(upper(trim(pan)), '') FROM ledgers WHERE id = ?", [$supplier]);
        $key = $pan ?: "NO-PAN:$supplier";
        $fy = Books::fy($date);
        $start = substr($fy, 0, 4) . '-04-01';
        $end = ((int)substr($fy, 0, 4) + 1) . '-03-31';
        if ($lock) {
            DB::value("SELECT pg_advisory_xact_lock(hashtext('purchase_tds'), hashtext(?))", [$key]);
        }
        $purchases = (float)DB::value("SELECT COALESCE(SUM(-e.amount), 0) FROM vouchers v
            JOIN voucher_types t ON t.id = v.voucher_type_id
            JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = v.party_ledger_id
            JOIN ledgers l ON l.id = v.party_ledger_id
            WHERE t.base_type = 'Purchase' AND v.status = 'active' AND v.voucher_date BETWEEN ? AND ?
            AND NOT EXISTS (SELECT 1 FROM purchase_tds_events x WHERE x.source_voucher_id = v.id)
            AND v.id IS DISTINCT FROM ?::bigint
            AND (v.party_ledger_id = ? OR NULLIF(upper(trim(l.pan)), '') = ?)", [$start, $end, $excludeVoucher, $supplier, $pan ?: null]);
        $events = (float)DB::value("SELECT COALESCE(SUM(t.purchase_basis),0) FROM purchase_tds_events t
            JOIN vouchers v ON v.id = t.source_voucher_id AND v.status = 'active'
            WHERE t.supplier_key = ? AND t.fiscal_year = ?", [$key, $fy]);
        $opening = DB::one('SELECT purchase_basis, deducted FROM purchase_tds_openings WHERE supplier_key = ? AND fiscal_year = ?', [$key, $fy]);
        $openAdjustments = DB::all("SELECT id, cancelled_source_voucher_id, affected_source_voucher_id, po_id,
                previous_tax_due, recalculated_tax_due, excess_tds, status, note, created_at
            FROM purchase_tds_adjustments
            WHERE supplier_key = ? AND fiscal_year = ? AND status = 'open'
            ORDER BY id", [$key, $fy]);
        return ['financial_year' => $fy, 'pan' => $pan, 'supplier_key' => $key,
            'purchase_total' => round($purchases + $events + (float)($opening['purchase_basis'] ?? 0), 2),
            'threshold' => Rules::num('tds_194q_threshold', 5000000), 'rate' => Rules::num('tds_194q_rate', 0.1),
            'applicable' => Rules::get('purchase_tds_applicable', true) === true,
            'open_adjustments' => $openAdjustments];
    }

    /** The invoice is already in the books when applying the incremental taxable amount. */
    public static function forPostedBill(int $supplier, float $amount, string $date): ?array
    {
        $position = self::position($supplier, $date, true);
        if (!$position['applicable']) return null;
        $total = $position['purchase_total'];
        $threshold = $position['threshold'];
        $base = max(0, $total - $threshold) - max(0, $total - $amount - $threshold);
        $tds = round($base * $position['rate'] / 100, 0);
        return $tds > 0 ? $position + ['base' => $base, 'tds' => $tds] : null;
    }

    private static function calculate(array $position, float $basis): array
    {
        $total = $position['purchase_total'];
        $threshold = $position['threshold'];
        $above = round(max(0, $total + $basis - $threshold) - max(0, $total - $threshold), 2);
        $tax = $position['applicable'] ? round($above * $position['rate'] / 100, 0) : 0.0;
        return $position + ['purchase_basis' => $basis, 'base' => $above, 'tds' => $tax];
    }

    public static function postBill(int $party, int $voucher, float $gross, string $date, ?string $billNo): ?array
    {
        $source = DB::one('SELECT po_id, load_id FROM vouchers WHERE id = ?', [$voucher]);
        if (!$source || !$source['po_id']) return null;
        $po = (int)$source['po_id'];
        $position = self::position($party, $date, true, $voucher);
        $saved = DB::one('SELECT x.journal_id, e.base_amount, x.tax_due FROM purchase_tds_events x
            LEFT JOIN tds_entries e ON e.voucher_id = x.journal_id WHERE x.source_voucher_id = ?', [$voucher]);
        if ($saved) {
            return $saved['journal_id'] ? ['journal_id' => (int)$saved['journal_id'],
                'base' => (float)$saved['base_amount'], 'tds' => (float)$saved['tax_due']] : null;
        }
        $invoice = $source['load_id'] ? (LoadEvidence::verifiedBillFields((int)$source['load_id']) ?? []) : [];
        $separateTax = isset($invoice['tax_amount']) && is_numeric($invoice['tax_amount'])
            ? max(0, min($gross, (float)$invoice['tax_amount'])) : 0;
        $basis = round($gross - $separateTax, 2);
        $tax = self::calculate($position, $basis) + ['gross' => $gross];
        $journal = $tax['tds'] > 0
            ? self::journal($voucher, $po, $party, $date, $tax, $billNo, $source['load_id'] ? (int)$source['load_id'] : null)
            : null;
        DB::insert('purchase_tds_events', ['source_voucher_id' => $voucher, 'po_id' => $po, 'supplier_key' => $tax['supplier_key'],
            'fiscal_year' => $tax['financial_year'], 'event_date' => $date, 'gross' => $tax['gross'],
            'purchase_basis' => $tax['purchase_basis'], 'tax_due' => $tax['tds'], 'journal_id' => $journal], false);
        return $journal ? ['journal_id' => $journal, 'base' => $tax['base'], 'tds' => $tax['tds']] : null;
    }

    private static function journal(int $voucher, int $po, int $supplier, string $date, array $tax, ?string $bill, ?int $load): int
    {
        $tdsLedger = Books::ledgerId('TDS Payable (194Q)', 'Duties & Taxes');
        $narration = $bill ? "TDS 194Q {$tax['rate']}% For Bill Number $bill" : "TDS on purchase delivery bill · voucher $voucher";
        $amount = $tax['tds'];
        $id = Books::post(['type' => 'Journal', 'date' => $date, 'party_ledger_id' => $supplier, 'po_id' => $po,
            'load_id' => $load, 'narration' => $narration], [[$supplier, $amount, $bill ? 'agst' : null, $bill], [$tdsLedger, -$amount]], [], 'auto');
        DB::insert('tds_entries', ['section' => '194Q', 'fy' => $tax['financial_year'], 'party_ledger_id' => $supplier, 'pan' => $tax['pan'],
            'voucher_id' => $id, 'source_voucher_id' => $voucher, 'base_amount' => $tax['base'], 'rate_pct' => $tax['rate'], 'tds_amount' => $amount]);
        return $id;
    }

    public static function saveOpening(array $in): array
    {
        if (!Auth::is('owner')) throw new HttpError('Only the owner can confirm opening TDS history.', 403);
        $party = V::int($in, 'party_ledger_id');
        $fy = V::str($in, 'fiscal_year', true, 7);
        if (!preg_match('/^(20\d{2})-(\d{2})$/D', $fy, $years) || (((int)$years[1] + 1) % 100) !== (int)$years[2]) {
            throw new HttpError('Enter a financial year such as 2026-27.', 422);
        }
        $ledger = DB::value("SELECT 1 FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE l.id = ? AND g.name = 'Sundry Creditors'", [$party]);
        if (!$ledger) throw new HttpError('Choose a supplier ledger.', 422);
        $purchases = Settlement::money($in, 'purchase_basis');
        $deducted = Settlement::money($in, 'deducted');
        $note = V::str($in, 'note', true, 500);
        return DB::tx(function () use ($party, $fy, $years, $purchases, $deducted, $note) {
            $position = self::position($party, $years[1] . '-04-01', true);
            $keys = [$position['supplier_key'], $fy];
            $before = DB::one('SELECT * FROM purchase_tds_openings WHERE supplier_key = ? AND fiscal_year = ?', $keys);
            $after = DB::one('INSERT INTO purchase_tds_openings (supplier_key, fiscal_year, party_ledger_id,
                purchase_basis, deducted, note, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (supplier_key, fiscal_year) DO UPDATE SET purchase_basis = EXCLUDED.purchase_basis, deducted = EXCLUDED.deducted,
                note = EXCLUDED.note, updated_by = EXCLUDED.updated_by, updated_at = now() RETURNING *',
                [...$keys, $party, $purchases, $deducted, $note, Auth::id()]);
            Audit::log('opening purchase TDS', 'ledger', $party, $before, $after);
            $after['adjustments'] = self::reconcileFy($position['supplier_key'], $position['pan'], $party, $fy, null, "Opening TDS basis updated: $note");
            return $after;
        });
    }

    /** Re-check surviving FY 194Q deductions after a purchase voucher is cancelled and log any excess deduction notices. */
    public static function onCancelPurchase(int $cancelledVoucherId, string $reason = ''): array
    {
        $v = DB::one("SELECT v.id, v.party_ledger_id, v.voucher_date, t.base_type
            FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id WHERE v.id = ?", [$cancelledVoucherId]);
        if (!$v || $v['base_type'] !== 'Purchase' || !$v['party_ledger_id']) return [];
        $supplier = (int)$v['party_ledger_id'];
        $pan = DB::value("SELECT NULLIF(upper(trim(pan)), '') FROM ledgers WHERE id = ?", [$supplier]);
        $key = $pan ?: "NO-PAN:$supplier";
        $fy = Books::fy($v['voucher_date']);
        $context = sprintf('Cancelling purchase voucher #%d reduced cumulative FY %s 194Q basis%s',
            $cancelledVoucherId, $fy, $reason !== '' ? " ($reason)" : '');
        return self::reconcileFy($key, $pan ?: null, $supplier, $fy, $cancelledVoucherId, $context);
    }

    /** Recompute cumulative FY 194Q deductions for surviving bills and flag any excess TDS for resolution. */
    private static function reconcileFy(string $key, ?string $pan, int $supplier, string $fy, ?int $cancelledVoucherId, string $context): array
    {
        $start = substr($fy, 0, 4) . '-04-01';
        $end = ((int)substr($fy, 0, 4) + 1) . '-03-31';
        DB::value("SELECT pg_advisory_xact_lock(hashtext('purchase_tds'), hashtext(?))", [$key]);

        $opening = (float)(DB::value('SELECT purchase_basis FROM purchase_tds_openings WHERE supplier_key = ? AND fiscal_year = ?', [$key, $fy]) ?? 0);
        $nonEventPurchases = (float)DB::value("SELECT COALESCE(SUM(-e.amount), 0) FROM vouchers v
            JOIN voucher_types t ON t.id = v.voucher_type_id
            JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = v.party_ledger_id
            JOIN ledgers l ON l.id = v.party_ledger_id
            WHERE t.base_type = 'Purchase' AND v.status = 'active' AND v.voucher_date BETWEEN ? AND ?
              AND NOT EXISTS (SELECT 1 FROM purchase_tds_events x WHERE x.source_voucher_id = v.id)
              AND (v.party_ledger_id = ? OR NULLIF(upper(trim(l.pan)), '') = ?)",
            [$start, $end, $supplier, $pan ?: null]);
        $events = DB::all("SELECT x.*, v.voucher_no FROM purchase_tds_events x
            JOIN vouchers v ON v.id = x.source_voucher_id AND v.status = 'active'
            WHERE x.supplier_key = ? AND x.fiscal_year = ?
            ORDER BY x.event_date, x.source_voucher_id FOR UPDATE OF x", [$key, $fy]);
        if (!$events) return [];

        $threshold = Rules::num('tds_194q_threshold', 5000000);
        $rate = Rules::num('tds_194q_rate', 0.1);
        $applicable = Rules::get('purchase_tds_applicable', true) === true;
        $running = round($opening + $nonEventPurchases, 2);
        $created = [];
        foreach ($events as $ev) {
            $basis = (float)$ev['purchase_basis'];
            $above = round(max(0, $running + $basis - $threshold) - max(0, $running - $threshold), 2);
            $recalculated = $applicable ? round($above * $rate / 100, 0) : 0.0;
            $running = round($running + $basis, 2);
            $previous = (float)$ev['tax_due'];
            $excess = round($previous - $recalculated, 2);
            if ($excess <= 0) continue;
            $affectedId = (int)$ev['source_voucher_id'];
            if ($cancelledVoucherId !== null && DB::value('SELECT 1 FROM purchase_tds_adjustments WHERE cancelled_source_voucher_id = ? AND affected_source_voucher_id = ?',
                [$cancelledVoucherId, $affectedId])) continue;
            DB::exec("UPDATE purchase_tds_adjustments SET status = 'superseded' WHERE affected_source_voucher_id = ? AND status = 'open'", [$affectedId]);
            $note = sprintf(
                '%s; bill %s (%d) TDS recalculated from ₹%.2f to ₹%.2f (excess ₹%.2f).',
                $context, $ev['voucher_no'], $affectedId, $previous, $recalculated, $excess
            );
            $adjId = DB::insert('purchase_tds_adjustments', [
                'cancelled_source_voucher_id' => $cancelledVoucherId, 'affected_source_voucher_id' => $affectedId,
                'po_id' => (int)$ev['po_id'], 'supplier_key' => $key, 'fiscal_year' => $fy,
                'previous_tax_due' => $previous, 'recalculated_tax_due' => $recalculated, 'excess_tds' => $excess,
                'status' => 'open', 'note' => $note, 'created_by' => Auth::id(),
            ]);
            Audit::log('tds_adjustment_notice', 'purchase_tds_adjustment', $adjId, null, [
                'cancelled_source_voucher_id' => $cancelledVoucherId, 'affected_source_voucher_id' => $affectedId, 'excess_tds' => $excess,
            ]);
            Notify::send('tds_adjustment', 'Review 194Q TDS after purchase change', $note, 'warn', "/purchase/deals/{$ev['po_id']}");
            $created[] = DB::one('SELECT * FROM purchase_tds_adjustments WHERE id = ?', [$adjId]);
        }
        return $created;
    }

    /** Resolve an open 194Q excess-TDS notice by posting a reversing Journal or waiving it with a reason. */
    public static function resolveAdjustment(int $id, array $in): array
    {
        if (!Auth::is('owner')) throw new HttpError('Only the owner can resolve 194Q TDS adjustment notices.', 403);
        $action = V::oneOf($in, 'action', ['adjust', 'waive']);
        $note = V::str($in, 'note', $action === 'waive', 500) ?? '';
        $date = V::date($in, 'date', false) ?? date('Y-m-d');
        return DB::tx(function () use ($id, $action, $note, $date) {
            $adj = DB::one('SELECT * FROM purchase_tds_adjustments WHERE id = ? FOR UPDATE', [$id])
                ?? throw new HttpError('TDS adjustment notice not found.', 404);
            if ($adj['status'] !== 'open') {
                throw new HttpError('This TDS adjustment notice is already resolved.', 409);
            }
            if ($action === 'waive') {
                DB::update('purchase_tds_adjustments', $id, [
                    'status' => 'waived', 'resolved_by' => Auth::id(), 'resolved_at' => date('c'), 'resolution_note' => $note,
                ]);
                Audit::log('tds_adjustment_waive', 'purchase_tds_adjustment', $id, $adj, ['status' => 'waived', 'note' => $note], 'screen', $note);
                return DB::one('SELECT * FROM purchase_tds_adjustments WHERE id = ?', [$id]);
            }
            $source = DB::one('SELECT id, party_ledger_id, po_id, load_id, supplier_inv_no, voucher_no FROM vouchers WHERE id = ? FOR UPDATE',
                [$adj['affected_source_voucher_id']]) ?? throw new HttpError('Affected purchase voucher not found.', 404);
            $excess = round((float)$adj['excess_tds'], 2);
            if ($excess <= 0) throw new HttpError('Excess TDS must be positive to post an adjustment.', 422);
            $supplier = (int)$source['party_ledger_id'];
            $tdsLedger = Books::ledgerId('TDS Payable (194Q)', 'Duties & Taxes');
            $bill = $source['supplier_inv_no'] ?: null;
            $narration = sprintf('194Q TDS excess reversal for bill %s%s', $bill ?: $source['voucher_no'], $note !== '' ? " — $note" : '');
            $vid = Books::post([
                'type' => 'Journal', 'date' => $date, 'party_ledger_id' => $supplier,
                'po_id' => (int)$adj['po_id'], 'load_id' => $source['load_id'] ? (int)$source['load_id'] : null,
                'narration' => $narration,
            ], [[$tdsLedger, $excess], [$supplier, -$excess, $bill ? 'agst' : null, $bill]], [], 'screen');
            $pan = DB::value("SELECT NULLIF(upper(trim(pan)), '') FROM ledgers WHERE id = ?", [$supplier]);
            $rate = Rules::num('tds_194q_rate', 0.1);
            $baseAdj = $rate > 0 ? round(-$excess * 100 / $rate, 2) : 0.0;
            DB::insert('tds_entries', [
                'section' => '194Q', 'fy' => $adj['fiscal_year'], 'party_ledger_id' => $supplier, 'pan' => $pan ?: null,
                'voucher_id' => $vid, 'source_voucher_id' => (int)$adj['affected_source_voucher_id'],
                'base_amount' => $baseAdj, 'rate_pct' => $rate, 'tds_amount' => -$excess,
            ]);
            DB::exec('UPDATE purchase_tds_events SET tax_due = ? WHERE source_voucher_id = ?',
                [(float)$adj['recalculated_tax_due'], (int)$adj['affected_source_voucher_id']]);
            DB::update('purchase_tds_adjustments', $id, [
                'status' => 'adjusted', 'adjustment_voucher_id' => $vid,
                'resolved_by' => Auth::id(), 'resolved_at' => date('c'), 'resolution_note' => $note !== '' ? $note : null,
            ]);
            Purchase::recomputeStatus((int)$adj['po_id'], false);
            Audit::log('tds_adjustment_post', 'purchase_tds_adjustment', $id, $adj,
                ['status' => 'adjusted', 'adjustment_voucher_id' => $vid, 'excess_tds' => $excess], 'screen', $note ?: null);
            return DB::one('SELECT * FROM purchase_tds_adjustments WHERE id = ?', [$id]);
        });
    }

    public static function adjustments(?string $fiscalYear = null, ?string $status = 'open'): array
    {
        return DB::all("SELECT a.*, v.voucher_no AS affected_voucher_no, p.ref_no
            FROM purchase_tds_adjustments a JOIN vouchers v ON v.id = a.affected_source_voucher_id
            JOIN purchase_orders p ON p.id = a.po_id
            WHERE (?::text IS NULL OR a.fiscal_year = ?::text) AND (?::text IS NULL OR a.status = ?::text)
            ORDER BY a.id DESC LIMIT 200", [$fiscalYear, $fiscalYear, $status, $status]);
    }

    public static function opening(string $year): array
    {
        return DB::all('SELECT o.party_ledger_id, l.name AS party, o.purchase_basis, o.deducted, o.note
            FROM purchase_tds_openings o JOIN ledgers l ON l.id = o.party_ledger_id WHERE o.fiscal_year = ? ORDER BY l.name', [$year]);
    }
}
