<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Rules;
use App\Core\V;

/** Purchase deals (Ref ID), their permanent checklist, revisions and the ledger clearance sheet. */
final class Purchase
{
    public const FIELDS = ['party_ledger_id', 'broker_ledger_id', 'item_id', 'qty_kg', 'rate_input', 'rate_unit', 'delivery_place',
        'spot_location', 'delivery_mode', 'payment_terms', 'credit_days', 'delivery_from', 'delivery_to', 'cd_percent', 'note', 'order_date'];

    /** Validates a draft from a form, a voice note or the agent. Returns the row to store. */
    public static function clean(array $in, bool $partial = false): array
    {
        $req = !$partial;
        $row = [];
        if (!$partial || array_key_exists('party_ledger_id', $in)) $row['party_ledger_id'] = V::int($in, 'party_ledger_id', $req);
        if (array_key_exists('broker_ledger_id', $in)) $row['broker_ledger_id'] = V::int($in, 'broker_ledger_id', false);
        if (!$partial || array_key_exists('item_id', $in)) $row['item_id'] = V::int($in, 'item_id', $req);
        if (!$partial || array_key_exists('qty_kg', $in)) $row['qty_kg'] = V::num($in, 'qty_kg', $req, 1);
        if (!$partial || array_key_exists('rate_input', $in)) {
            $row['rate_input'] = V::num($in, 'rate_input', $req, 0.01);
            $row['rate_unit'] = V::oneOf($in, 'rate_unit', ['kg', 'qtl', 'mt'], 'kg');
            if ($row['rate_input'] !== null) $row['rate_per_kg'] = round(Fmt::ratePerKg($row['rate_input'], $row['rate_unit']), 4);
        }
        foreach (['delivery_place' => ['theni', 'spot'], 'delivery_mode' => ['break_bulk', 'container', 'direct_godown'],
                  'payment_terms' => ['advance', 'against_lr', 'cad', 'credit']] as $k => $opts) {
            if (array_key_exists($k, $in)) $row[$k] = V::oneOf($in, $k, $opts);
        }
        foreach (['spot_location', 'note'] as $k) if (array_key_exists($k, $in)) $row[$k] = V::str($in, $k, false);
        foreach (['delivery_from', 'delivery_to', 'order_date'] as $k) if (array_key_exists($k, $in)) $row[$k] = V::date($in, $k, false);
        if (array_key_exists('credit_days', $in)) $row['credit_days'] = V::int($in, 'credit_days', false);
        if (array_key_exists('cd_percent', $in)) $row['cd_percent'] = V::num($in, 'cd_percent', false, 0) ?? 0;
        elseif (!$partial) $row['cd_percent'] = 0;
        if (array_key_exists('cash_discount_mode', $in)) {
            $row['cash_discount_mode'] = V::oneOf($in, 'cash_discount_mode', ['deal','payment','off'], 'payment');
        }
        return $row;
    }

    /** What is still missing for a draft to become an open deal (the agent asks only for these). */
    public static function missing(array $d): array
    {
        $need = ['party_ledger_id' => 'Party', 'item_id' => 'Commodity', 'qty_kg' => 'Quantity', 'rate_input' => 'Rate',
                 'payment_terms' => 'Payment', 'delivery_place' => 'Delivery terms', 'cd_percent' => 'Cash discount'];
        return array_values(array_filter(array_map(fn($k, $label) => !isset($d[$k]) || $d[$k] === '' ? $label : null, array_keys($need), $need)));
    }

    public static function create(array $in, string $source = 'form', string $via = 'screen'): array
    {
        $row = self::clean($in);
        if (($row['payment_terms'] ?? null) === 'credit') {
            $row['cd_percent'] = 0;
            $row['cash_discount_mode'] = 'off';
        } else {
            $row['cash_discount_mode'] ??= $row['cd_percent'] > 0 ? 'payment' : 'off';
        }
        if ($row['cd_percent'] > 10) throw new HttpError('Enter cash cutting between 0% and 10%.', 422);
        $row['source'] = $source;
        $row['status'] = 'open';
        return DB::tx(function () use ($row, $in, $via) {
            $deal = self::insert($row, $via);
            if (array_key_exists('delivery_plans', $in)) PurchaseDeliverySchedule::addPlans((int)$deal['id'], $in['delivery_plans'], $via);
            return $deal;
        });
    }

    public static function createCapturedDraft(array $in, int $documentId, int $rowNo, string $source): array
    {
        $row = self::clean(self::captureTerms($in));
        if (empty($row['order_date'])) unset($row['order_date']);
        $row['delivery_place'] ??= null;
        $row['payment_terms'] ??= null;
        $row['cd_percent'] = $in['cd_percent'] ?? null;
        if ($row['cd_percent'] === '') $row['cd_percent'] = null;
        return self::insert($row + ['status' => 'draft', 'source' => $source, 'capture_document_id' => $documentId,
            'capture_row_no' => $rowNo, 'voice_document_id' => $source === 'voice' ? $documentId : null], 'screen');
    }

    private static function captureTerms(array $in): array
    {
        foreach (['delivery_place', 'payment_terms'] as $term) {
            if (($in[$term] ?? null) === '') $in[$term] = null;
        }
        return $in;
    }

    private static function insert(array $row, string $via): array
    {
        $row['created_by'] = Auth::id();
        return DB::tx(function () use ($row, $via) {
            $id = DB::insert('purchase_orders', $row);
            self::buildChecklist($id);
            Audit::log('create', 'purchase_order', $id, null, $row, $via);
            return self::get($id);
        });
    }

    /** Rate / qty / dates stay changeable until settled; every change is kept (FR-1.2). */
    public static function update(int $id, array $in, ?string $reason, string $via = 'screen'): array
    {
        return DB::tx(function () use ($id, $in, $reason, $via) {
            $po = DB::one('SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE', [$id]) ?? throw new HttpError('Deal not found', 404);
            if (in_array($po['status'], ['settled', 'cancelled'], true)) throw new HttpError('This deal is ' . $po['status'] . ' and cannot change', 409);
            $draft = $po['status'] === 'draft' && $po['capture_document_id'];
            $row = self::clean($draft ? self::captureTerms($in) : $in, true);
            if (!$draft) unset($row['cash_discount_mode']);
            $hasPosted = (bool)DB::value("SELECT 1 FROM vouchers WHERE po_id = ? AND status = 'active' LIMIT 1", [$id])
                || (bool)DB::value("SELECT 1 FROM loads WHERE po_id = ? AND status = 'posted' LIMIT 1", [$id])
                || (bool)DB::value("SELECT 1 FROM stock_moves m JOIN loads l ON l.id = m.load_id JOIN vouchers v ON v.id = m.voucher_id
                    WHERE l.po_id = ? AND v.status = 'active' LIMIT 1", [$id]);
            if ($hasPosted && ((array_key_exists('party_ledger_id', $row) && (int)$row['party_ledger_id'] !== (int)$po['party_ledger_id'])
                || (array_key_exists('item_id', $row) && (int)$row['item_id'] !== (int)$po['item_id']))) {
                throw new HttpError('Cannot change the supplier or commodity after vouchers or stock have been posted on this deal. Cancel the active postings first.', 409);
            }
            if (array_key_exists('order_date', $row) && $row['order_date'] === null) throw new HttpError('Enter the deal date.', 422);
            $terms = $row + $po;
            if ((int)$terms['party_ledger_id'] !== (int)$po['party_ledger_id']
                && DB::value("SELECT 1 FROM supplier_disputes WHERE po_id = ? AND status <> 'cancelled' LIMIT 1", [$id])) {
                throw new HttpError('Review the supplier disputes linked to this order before changing its supplier.', 409);
            }
            if (((int)$terms['party_ledger_id'] !== (int)$po['party_ledger_id'] || (float)$terms['rate_per_kg'] !== (float)$po['rate_per_kg'])
                && DB::value("SELECT 1 FROM po_rate_adjustments WHERE po_id = ? AND status IN ('active','partially_applied') LIMIT 1", [$id])) {
                throw new HttpError('Cancel the unused credit adjustment before changing the supplier or agreed rate.', 409);
            }
            if ($terms['delivery_from'] && $terms['delivery_to'] && $terms['delivery_to'] < $terms['delivery_from']) {
                throw new HttpError('Choose a delivery end date on or after the start date.', 422);
            }
            if ($draft && array_key_exists('cd_percent', $in) && in_array($in['cd_percent'], ['', null], true)) $row['cd_percent'] = null;
            if (isset($row['cd_percent']) && $row['cd_percent'] > 10) throw new HttpError('Enter a cash discount between 0% and 10%.', 422);
            if (!$draft && $po['cash_discount_mode'] !== 'deal' && isset($row['cd_percent']) && $row['cd_percent'] !== (float)$po['cd_percent']) {
                // A newly agreed rate takes effect on the next payment, as on a new deal; otherwise a deal made without cash cutting stays off.
                $row['cash_discount_mode'] = $row['cd_percent'] > 0 && $terms['payment_terms'] !== 'credit' ? 'payment' : 'off';
            }
            foreach ($row as $k => $v) {
                if ((string)$po[$k] === (string)$v) { unset($row[$k]); continue; }
                DB::insert('po_revisions', ['po_id' => $id, 'field' => $k, 'old_value' => $po[$k], 'new_value' => $v, 'reason' => $reason, 'by_user' => Auth::id()]);
            }
            if ($row) {
                if (isset($row['qty_kg']) && (float)$row['qty_kg'] > (float)$po['qty_kg'] && !empty($po['short_closed_at'])) {
                    $row += ['short_closed_at' => null, 'short_closed_by' => null, 'short_close_reason' => null];
                }
                $row['last_activity_at'] = date('c');
                DB::update('purchase_orders', $id, $row);
                self::buildChecklist($id);
                self::recomputeStatus($id, true);
                Audit::log('update', 'purchase_order', $id, $po, $row, $via, $reason);
            }
            if (array_key_exists('delivery_plans', $in)) PurchaseDeliverySchedule::addPlans($id, $in['delivery_plans'], $via);
            return self::get($id);
        });
    }

    /** Explicitly close a partially delivered deal when remaining quantity will not arrive. */
    public static function shortClose(int $id, string $reason, string $via = 'screen'): array
    {
        if (!Auth::is('owner')) throw new HttpError('Only the owner can short-close a purchase deal.', 403);
        $reason = V::str(['reason' => $reason], 'reason', true, 1000);
        return DB::tx(function () use ($id, $reason, $via) {
            $po = DB::one('SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE', [$id]) ?? throw new HttpError('Deal not found', 404);
            if (!in_array($po['status'], ['open', 'complete'], true)) {
                throw new HttpError('Only an open deal can be short-closed.', 409);
            }
            $p = DB::one('SELECT qty_kg, billed_kg, pending_loads FROM po_progress WHERE po_id = ?', [$id]);
            if ((int)($p['pending_loads'] ?? 0) > 0) {
                throw new HttpError('Post or reject all pending lorries before short-closing this deal.', 409);
            }
            $patch = ['short_closed_at' => date('c'), 'short_closed_by' => Auth::id(), 'short_close_reason' => $reason, 'last_activity_at' => date('c')];
            DB::update('purchase_orders', $id, $patch);
            DB::insert('po_revisions', ['po_id' => $id, 'field' => 'status', 'old_value' => $po['status'],
                'new_value' => 'complete (short-closed)', 'reason' => $reason, 'by_user' => Auth::id()]);
            self::recomputeStatus($id, true);
            Audit::log('short_close', 'purchase_order', $id, ['status' => $po['status']], $patch, $via, $reason);
            return self::get($id);
        });
    }

    /** Safely cancel an untouched draft/open purchase order (owner-only; never deletes posted books or lorries). */
    public static function cancelDraft(int $id, string $reason, string $via = 'screen'): array
    {
        if (!Auth::is('owner')) throw new HttpError('Only the owner can cancel a draft purchase order.', 403);
        $reason = V::str(['reason' => $reason], 'reason', true, 500);
        return DB::tx(function () use ($id, $reason, $via) {
            $before = DB::one('SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE', [$id]) ?? throw new HttpError('Deal not found', 404);
            if (!in_array($before['status'], ['draft', 'open'], true)) {
                throw new HttpError('Only draft or open purchase orders with no activity can be cancelled.', 409);
            }
            if (DB::value("SELECT 1 FROM loads WHERE po_id = ? AND status <> 'rejected' LIMIT 1", [$id])) {
                throw new HttpError('This purchase order already has lorries recorded and cannot be deleted. Short-close it instead.', 409);
            }
            if (DB::value("SELECT 1 FROM vouchers WHERE po_id = ? AND status = 'active' LIMIT 1", [$id])) {
                throw new HttpError('This purchase order already has posted vouchers and cannot be deleted. Cancel the vouchers first.', 409);
            }
            if (DB::value('SELECT 1 FROM bank_lines WHERE review_po_id = ? LIMIT 1', [$id])) {
                throw new HttpError('This purchase order is linked to a bank statement review and cannot be deleted.', 409);
            }
            if (DB::value("SELECT 1 FROM po_rate_adjustments WHERE po_id = ? AND status <> 'cancelled' LIMIT 1", [$id])
                || DB::value("SELECT 1 FROM supplier_disputes WHERE po_id = ? AND status <> 'cancelled' LIMIT 1", [$id])
                || DB::value("SELECT 1 FROM exceptions WHERE po_id = ? AND status NOT IN ('no','cleared') LIMIT 1", [$id])) {
                throw new HttpError('This purchase order has active adjustments, disputes or claims and cannot be cancelled.', 409);
            }
            $note = trim(($before['note'] ? $before['note'] . "\n" : '') . "Cancelled: $reason");
            DB::update('purchase_orders', $id, ['status' => 'cancelled', 'note' => $note, 'last_activity_at' => date('c')]);
            DB::insert('po_revisions', ['po_id' => $id, 'field' => 'status', 'old_value' => $before['status'],
                'new_value' => 'cancelled', 'reason' => $reason, 'by_user' => Auth::id()]);
            Audit::log('cancel_draft', 'purchase_order', $id, ['status' => $before['status']], ['status' => 'cancelled', 'reason' => $reason], $via, $reason);
            return self::get($id);
        });
    }

    /** Recompute open / complete / settled lifecycle state from quantities, arrivals, disputes, and financial balance. */
    public static function recomputeStatus(int $id, bool $deliveryRecompute = true): string
    {
        $po = DB::one('SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE', [$id]) ?? throw new HttpError('Deal not found', 404);
        if (in_array($po['status'], ['draft', 'cancelled'], true)) return $po['status'];
        $p = DB::one('SELECT qty_kg, billed_kg, pending_loads FROM po_progress WHERE po_id = ?', [$id]);
        $pendingLoads = (int)($p['pending_loads'] ?? 0);
        $deliveryComplete = $pendingLoads === 0
            && (round((float)($p['billed_kg'] ?? 0), 3) >= round((float)$p['qty_kg'], 3) || !empty($po['short_closed_at']));

        $status = $po['status'];
        if ($deliveryRecompute) {
            if (!$deliveryComplete && in_array($status, ['complete', 'settled'], true)) {
                DB::update('purchase_orders', $id, ['status' => 'open', 'settled_at' => null]);
                Audit::log('reopen', 'purchase_order', $id, ['status' => $status], ['status' => 'open']);
                return 'open';
            }
            if ($deliveryComplete && $status === 'open') {
                DB::update('purchase_orders', $id, ['status' => 'complete']);
                Audit::log('complete', 'purchase_order', $id, ['status' => 'open'], ['status' => 'complete']);
                $po['status'] = $status = 'complete';
            }
        }

        if (in_array($status, ['complete', 'settled'], true)) {
            $values = Settlement::bookValues($po);
            $openClaim = (bool)DB::value("SELECT 1 FROM exceptions e LEFT JOIN loads l ON l.id = e.load_id
                WHERE COALESCE(e.po_id, l.po_id) = ? AND e.status IN ('open','deferred')
                UNION ALL SELECT 1 FROM supplier_disputes WHERE po_id = ? AND status IN ('agreed_pending_receipt','partially_settled')
                LIMIT 1", [$id, $id]);
            $cdExpected = (float)($values['cash_discount_expected'] ?? 0);
            $cdClear = $cdExpected <= 0 || $values['cash_discount_status'] !== 'pending'
                || (bool)DB::value("SELECT 1 FROM deduction_charts WHERE po_id = ? AND status = 'approved' LIMIT 1", [$id]);
            $financiallySettled = $pendingLoads === 0 && (float)$values['billed'] > 0
                && abs((float)$values['balance_payable']) < 0.01 && (float)$values['freight_pending'] <= 0
                && !$openClaim && $cdClear;
            if ($status === 'complete' && $financiallySettled) {
                DB::update('purchase_orders', $id, ['status' => 'settled', 'settled_at' => $po['settled_at'] ?: date('c')]);
                Audit::log('settle', 'purchase_order', $id, ['status' => 'complete'], ['status' => 'settled']);
                return 'settled';
            }
            if ($status === 'settled' && !$financiallySettled) {
                $target = (!$deliveryRecompute || $deliveryComplete) ? 'complete' : 'open';
                DB::update('purchase_orders', $id, ['status' => $target, 'settled_at' => null]);
                Audit::log('reopen_settled', 'purchase_order', $id, ['status' => 'settled'], ['status' => $target]);
                return $target;
            }
        }
        return $status;
    }

    public static function buildChecklist(int $poId): void
    {
        $po = DB::one('SELECT p.*, b.name AS broker FROM purchase_orders p LEFT JOIN ledgers b ON b.id = p.broker_ledger_id WHERE p.id = ?', [$poId]);
        $rate = number_format((float)$po['rate_per_kg'], 2);
        $values = [
            'delivery_place' => match ($po['delivery_place']) {
                'spot' => 'Spot' . ($po['spot_location'] ? ' - ' . $po['spot_location'] : '') . ' - freight is our cost',
                'theni' => 'Theni delivery - freight is supplier\'s', default => null,
            },
            'cash_discount' => $po['cd_percent'] === null ? null : match (true) {
                $po['cash_discount_mode'] === 'off' => 'No cash cutting on this deal',
                $po['cash_discount_mode'] === 'payment' => $po['cd_percent'] . '% on confirmed immediate payments',
                default => (float)$po['cd_percent'] > 0 ? $po['cd_percent'] . '% on this deal' : 'none on this deal',
            },
            'weight_shortage' => 'Theni slip vs bill, every load',
            'quality' => 'ask on arrival',
            'advance' => 'round-figure advances tracked',
            'lorry_freight' => 'book once per lorry receipt',
            'tds' => Rules::num('tds_194q_rate', 0.1) . '% - turnover above ' . Fmt::inr(Rules::num('tds_194q_threshold', 5000000)),
            'rate' => "every bill vs ₹$rate",
            'broker' => $po['broker'] ? $po['broker'] . ' on every bill' : 'no broker',
            'lorry_documents' => 'RC + 194C declaration',
            'gps_photo' => 'required',
            'final_bill' => 'weight & bags',
        ];
        foreach (DB::all('SELECT key, label FROM checklist_templates WHERE is_active ORDER BY sort') as $t) {
            DB::exec('INSERT INTO po_checklist (po_id, key, label, value) VALUES (?,?,?,?)
                      ON CONFLICT (po_id, key) DO UPDATE SET value = EXCLUDED.value, label = EXCLUDED.label,
                      status = CASE WHEN po_checklist.value IS DISTINCT FROM EXCLUDED.value THEN \'pending\' ELSE po_checklist.status END',
                [$poId, $t['key'], $t['label'], $values[$t['key']] ?? null]);
        }
    }

    public static function setChecklist(int $id, ?string $key, ?string $status): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Only the owner, manager or accountant can confirm deal terms', 403);
        if ($key !== null && !in_array($status, ['ok', 'issue', 'na'], true)) {
            throw new HttpError('Choose OK, Issue or Not needed', 422);
        }
        return DB::tx(function () use ($id, $key, $status) {
            $po = DB::one('SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE', [$id]) ?? throw new HttpError('Deal not found', 404);
            $capturedDraft = $po['status'] === 'draft' && $po['capture_document_id'];
            if ($capturedDraft && ($key === null || $status !== 'issue') && self::missing($po)) {
                throw new HttpError('Fill in the missing terms before confirming the checklist. ' . implode(', ', self::missing($po)) . '.', 422);
            }
            if ($key === null) {
                $changed = DB::all("UPDATE po_checklist SET status = 'ok' WHERE po_id = ? AND status = 'pending' RETURNING key", [$id]);
                if ($changed) Audit::log('confirm terms', 'purchase_order', $id, ['status' => 'pending'], ['status' => 'ok', 'lines' => array_column($changed, 'key')]);
            } else {
                $line = DB::one('SELECT key, status FROM po_checklist WHERE po_id = ? AND key = ?', [$id, $key])
                    ?? throw new HttpError('Checklist line not found', 404);
                if ($line['status'] !== $status) {
                    DB::exec('UPDATE po_checklist SET status = ? WHERE po_id = ? AND key = ?', [$status, $id, $key]);
                    Audit::log('checklist', 'purchase_order', $id, $line, ['key' => $key, 'status' => $status]);
                }
            }
            if ($capturedDraft && !self::checklistBlocks($id, true)) {
                $mode = $po['payment_terms'] !== 'credit' && (float)$po['cd_percent'] > 0 ? 'payment' : 'off';
                DB::update('purchase_orders', $id, ['status' => 'open', 'cash_discount_mode' => $mode, 'last_activity_at' => date('c')]);
                DB::exec("UPDATE po_checklist SET value = ? WHERE po_id = ? AND key = 'cash_discount'",
                    [$mode === 'off' ? 'No cash cutting on this deal' : $po['cd_percent'] . '% on confirmed immediate payments', $id]);
                Audit::log('open draft', 'purchase_order', $id, ['status' => 'draft'], ['status' => 'open']);
            }
            return self::get($id);
        });
    }

    public static function checklistBlocks(int $id, bool $termsOnly = false): array
    {
        $blocks = array_column(DB::all("SELECT c.label FROM po_checklist c JOIN checklist_templates t ON t.key = c.key
            WHERE c.po_id = ? AND c.status IN ('pending', 'issue') ORDER BY t.sort", [$id]), 'label');
        if (!$termsOnly && !$blocks && DB::value("SELECT 1 FROM purchase_orders WHERE id = ? AND status = 'draft' AND capture_document_id IS NOT NULL", [$id])) {
            $blocks[] = 'Purchase deal checklist';
        }
        return $blocks;
    }

    public static function isMoneyField(string $key): bool
    {
        return (bool)preg_match('/amount|rate|freight|value|price|cost|deduction|batta|(^|_)advance($|_)|^cd_percent$|^posting_error$|^approval_note$|^seller_gstin$|^round_off$/i', $key);
    }

    /** Remove commercial figures, including nested document fields. */
    public static function withoutMoney(array $row): array
    {
        foreach ($row as $key => $value) {
            if (is_string($key) && (self::isMoneyField($key) || in_array($key, ['transcript', 'deal'], true))) {
                unset($row[$key]);
            } elseif (is_array($value)) {
                $row[$key] = self::withoutMoney($value);
            }
        }
        return $row;
    }

    public static function get(int $id): array
    {
        $po = DB::one("SELECT p.*, l.name AS party, b.name AS broker, i.name AS item, pg.loads, pg.billed_kg, pg.received_kg, pg.short_kg, pg.billed_amount,
                         pg.pending_loads, pg.pending_kg, pg.pending_amount
                         FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id LEFT JOIN ledgers b ON b.id = p.broker_ledger_id
                         JOIN stock_items i ON i.id = p.item_id JOIN po_progress pg ON pg.po_id = p.id WHERE p.id = ?", [$id])
            ?? throw new HttpError('Deal not found', 404);
        $po['value'] = round((float)$po['qty_kg'] * (float)$po['rate_per_kg'], 2);
        $po['checklist'] = DB::all('SELECT c.key, c.label, c.value, c.status FROM po_checklist c JOIN checklist_templates t ON t.key = c.key WHERE po_id = ? ORDER BY t.sort', [$id]);
        $po['loads_list'] = DB::all('SELECT id, load_no, vehicle_no, bill_no, bill_date, bags, origin_net_kg, theni_net_kg, shortage_kg, bill_rate_per_kg, bill_amount, freight_amount, status
                                       FROM loads WHERE po_id = ? ORDER BY load_no', [$id]);
        $po['revisions'] = DB::all('SELECT field, old_value, new_value, reason, at FROM po_revisions WHERE po_id = ? ORDER BY at DESC LIMIT 20', [$id]);
        if (Auth::is('manager')) $po['adjustments'] = PurchaseAdjustments::listForPo($id);
        if (Auth::seesMoney()) return $po;
        unset($po['note']);
        $po['revisions'] = array_values(array_filter($po['revisions'], fn($r) => $r['field'] !== 'note' && !self::isMoneyField($r['field'])));
        foreach ($po['revisions'] as &$revision) unset($revision['reason']);
        $po['checklist'] = array_values(array_filter($po['checklist'], fn($c) => !self::isMoneyField($c['key']) && !in_array($c['key'], ['tds', 'cash_discount'], true)));
        return self::withoutMoney($po);
    }

    /** The owner's letter-pad calculation, done automatically: bill value, TDS, payments, balance. */
    public static function clearance(int $id): array
    {
        if (!Auth::seesMoney()) throw new HttpError('You do not have access to the clearance sheet', 403);
        $po = self::get($id);
        $party = (int)$po['party_ledger_id'];
        $values = Settlement::bookValues($po);
        $weights = DB::one("SELECT COALESCE(SUM(l.origin_net_kg),0) AS billed_kg, COALESCE(SUM(GREATEST(l.shortage_kg,0)),0) AS short_kg
                      FROM loads l WHERE l.po_id = ? AND l.status = 'posted' AND EXISTS (
                          SELECT 1 FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                          WHERE v.load_id = l.id AND v.status = 'active' AND t.base_type = 'Purchase'
                      )", [$id]);
        $payments = DB::all("SELECT v.voucher_date AS date, v.voucher_no, v.narration, v.payment_kind, t.base_type, SUM(e.amount) AS amount
                               FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                               JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = ?
                              WHERE v.po_id = ? AND t.base_type IN ('Payment','Receipt') AND v.status = 'active'
                              GROUP BY v.id, t.base_type
                             HAVING (t.base_type = 'Payment' AND SUM(e.amount) > 0) OR (t.base_type = 'Receipt' AND SUM(e.amount) < 0)
                              ORDER BY v.voucher_date, v.id", [$party, $id]);
        $ledger = (float)DB::value('SELECT balance FROM ledger_balances WHERE ledger_id = ?', [$party]);
        return [
            'po' => ['id' => $id, 'ref_no' => $po['ref_no'], 'party' => $po['party'], 'rate_per_kg' => (float)$po['rate_per_kg'], 'billed_kg' => (float)$weights['billed_kg']],
            'payments' => $payments, 'ledger_balance' => -$ledger, 'matches_ledger' => abs(-$ledger - $values['balance_payable']) < 1,
            'loads' => array_values(array_filter($po['loads_list'], fn($l) => $l['status'] === 'posted')),
            'pending_loads' => (int)$po['pending_loads'], 'pending_kg' => (float)$po['pending_kg'], 'pending_amount' => (float)$po['pending_amount'],
            'short_kg' => (float)$weights['short_kg'],
            'short_value' => round((float)$weights['short_kg'] * (float)$po['rate_per_kg'], 2),
        ] + $values;
    }
}
