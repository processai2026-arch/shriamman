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
        $row['source'] = $source;
        $row['status'] = 'open';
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
        $po = DB::one('SELECT * FROM purchase_orders WHERE id = ?', [$id]) ?? throw new HttpError('Deal not found', 404);
        if (in_array($po['status'], ['settled', 'cancelled'], true)) throw new HttpError('This deal is ' . $po['status'] . ' and cannot change', 409);
        $row = self::clean($in, true);
        return DB::tx(function () use ($id, $po, $row, $reason, $via) {
            foreach ($row as $k => $v) {
                if ((string)$po[$k] === (string)$v) { unset($row[$k]); continue; }
                DB::insert('po_revisions', ['po_id' => $id, 'field' => $k, 'old_value' => $po[$k], 'new_value' => $v, 'reason' => $reason, 'by_user' => Auth::id()]);
            }
            if ($row) {
                $row['last_activity_at'] = date('c');
                DB::update('purchase_orders', $id, $row);
                self::buildChecklist($id);
                Audit::log('update', 'purchase_order', $id, $po, $row, $via, $reason);
            }
            return self::get($id);
        });
    }

    public static function buildChecklist(int $poId): void
    {
        $po = DB::one('SELECT p.*, b.name AS broker FROM purchase_orders p LEFT JOIN ledgers b ON b.id = p.broker_ledger_id WHERE p.id = ?', [$poId]);
        $rate = number_format((float)$po['rate_per_kg'], 2);
        $values = [
            'delivery_place' => $po['delivery_place'] === 'spot' ? 'Spot' . ($po['spot_location'] ? ' - ' . $po['spot_location'] : '') . ' - freight is our cost' : 'Theni delivery - freight is supplier\'s',
            'cash_discount' => (float)$po['cd_percent'] > 0 ? $po['cd_percent'] . '% on this deal' : 'none on this deal',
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
                      ON CONFLICT (po_id, key) DO UPDATE SET value = EXCLUDED.value, label = EXCLUDED.label',
                [$poId, $t['key'], $t['label'], $values[$t['key']] ?? null]);
        }
    }

    public static function get(int $id): array
    {
        $po = DB::one("SELECT p.*, l.name AS party, b.name AS broker, i.name AS item, pg.loads, pg.billed_kg, pg.received_kg, pg.short_kg, pg.billed_amount
                         FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id LEFT JOIN ledgers b ON b.id = p.broker_ledger_id
                         JOIN stock_items i ON i.id = p.item_id JOIN po_progress pg ON pg.po_id = p.id WHERE p.id = ?", [$id])
            ?? throw new HttpError('Deal not found', 404);
        $po['value'] = round((float)$po['qty_kg'] * (float)$po['rate_per_kg'], 2);
        $po['checklist'] = DB::all('SELECT c.key, c.label, c.value, c.status FROM po_checklist c JOIN checklist_templates t ON t.key = c.key WHERE po_id = ? ORDER BY t.sort', [$id]);
        $po['loads_list'] = DB::all('SELECT id, load_no, vehicle_no, bill_no, bill_date, bags, origin_net_kg, theni_net_kg, shortage_kg, bill_rate_per_kg, bill_amount, freight_amount, status
                                       FROM loads WHERE po_id = ? ORDER BY load_no', [$id]);
        $po['revisions'] = DB::all('SELECT field, old_value, new_value, reason, at FROM po_revisions WHERE po_id = ? ORDER BY at DESC LIMIT 20', [$id]);
        return $po;
    }

    /** The owner's letter-pad calculation, done automatically: bill value, TDS, payments, balance. */
    public static function clearance(int $id): array
    {
        $po = self::get($id);
        $party = (int)$po['party_ledger_id'];
        $billed = (float)$po['billed_amount'];
        $tds = (float)DB::value('SELECT COALESCE(SUM(tds_amount),0) FROM tds_entries t JOIN vouchers v ON v.id = t.voucher_id WHERE v.po_id = ? AND v.status = \'active\'', [$id]);
        $payments = DB::all("SELECT v.voucher_date AS date, v.voucher_no, v.narration, e.amount FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                               JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = ?
                              WHERE v.po_id = ? AND t.base_type = 'Payment' AND v.status = 'active' ORDER BY v.voucher_date, v.id", [$party, $id]);
        $paid = array_sum(array_map(fn($p) => (float)$p['amount'], $payments));
        $freight = (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM freight_bookings WHERE po_id = ? AND status = 'active' AND paid_by = 'mill_for_supplier'", [$id]);
        $recovered = (float)DB::value("SELECT COALESCE(SUM(e.amount),0) FROM exceptions e JOIN vouchers v ON v.id = e.voucher_id WHERE e.po_id = ? AND v.status = 'active'", [$id]);
        $balance = round($billed - $tds - $paid - $freight - $recovered, 2);
        $ledger = (float)DB::value('SELECT balance FROM ledger_balances WHERE ledger_id = ?', [$party]);
        return [
            'po' => ['id' => $id, 'ref_no' => $po['ref_no'], 'party' => $po['party'], 'rate_per_kg' => (float)$po['rate_per_kg'], 'billed_kg' => (float)$po['billed_kg']],
            'billed' => $billed, 'tds' => $tds, 'payments' => $payments, 'paid' => $paid, 'freight_recovered' => $freight, 'debit_notes' => $recovered,
            'balance_payable' => $balance, 'ledger_balance' => -$ledger, 'matches_ledger' => abs(-$ledger - $balance) < 1,
            'loads' => $po['loads_list'], 'short_kg' => (float)$po['short_kg'],
            'short_value' => round((float)$po['short_kg'] * (float)$po['rate_per_kg'], 2),
        ];
    }
}
