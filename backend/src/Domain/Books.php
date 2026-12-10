<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\DB;
use App\Core\HttpError;
use App\Core\Audit;

/** Posting into the books: vouchers with balanced entries and stock moves. Callers wrap in DB::tx(). */
final class Books
{
    public static function voucherTypeId(string $name): int
    {
        $id = DB::value('SELECT id FROM voucher_types WHERE name = ?', [$name]);
        if (!$id) throw new HttpError("Voucher type $name is missing", 500);
        return (int)$id;
    }

    public static function ledgerId(string $name, string $group): int
    {
        $id = DB::value('SELECT id FROM ledgers WHERE name = ?', [$name]);
        if ($id) return (int)$id;
        $gid = DB::value('SELECT id FROM ledger_groups WHERE name = ?', [$group]);
        if (!$gid) throw new HttpError("Ledger group $group is missing", 500);
        return DB::insert('ledgers', ['name' => $name, 'group_id' => $gid]);
    }

    public static function nextNo(int $typeId): string
    {
        $row = DB::one('UPDATE voucher_types SET next_no = next_no + 1 WHERE id = ? RETURNING next_no - 1 AS no, prefix', [$typeId]);
        return ($row['prefix'] ?? '') . $row['no'];
    }

    /**
     * @param array $v  voucher fields (type name in 'type')
     * @param array $entries  [ledger_id, amount(+Dr/-Cr), bill_ref_kind?, bill_ref_no?]
     * @param array $moves  [item_id, godown_id, state, direction, bags, kg, rate_per_kg, value, load_id?]
     */
    public static function post(array $v, array $entries, array $moves = [], string $via = 'screen'): int
    {
        $total = round(array_sum(array_map(fn($e) => (float)$e[1], $entries)), 2);
        if (abs($total) > 0.004) throw new HttpError('Voucher debit and credit do not match (off by ' . $total . ')', 422);
        $typeId = self::voucherTypeId($v['type']);
        $id = DB::insert('vouchers', [
            'voucher_type_id' => $typeId,
            'voucher_no' => $v['voucher_no'] ?? self::nextNo($typeId),
            'voucher_date' => $v['date'],
            'party_ledger_id' => $v['party_ledger_id'] ?? null,
            'po_id' => $v['po_id'] ?? null,
            'load_id' => $v['load_id'] ?? null,
            'supplier_inv_no' => $v['supplier_inv_no'] ?? null,
            'supplier_inv_date' => $v['supplier_inv_date'] ?? null,
            'narration' => $v['narration'] ?? null,
            'via' => $via,
            'created_by' => $v['created_by'] ?? null,
        ]);
        foreach (array_values($entries) as $i => $e) {
            if (round((float)$e[1], 2) == 0.0) continue;
            DB::insert('voucher_entries', ['voucher_id' => $id, 'ledger_id' => $e[0], 'amount' => round((float)$e[1], 2),
                'bill_ref_kind' => $e[2] ?? null, 'bill_ref_no' => $e[3] ?? null, 'sort' => $i]);
        }
        foreach ($moves as $m) {
            DB::insert('stock_moves', ['voucher_id' => $id, 'item_id' => $m[0], 'godown_id' => $m[1], 'state' => $m[2],
                'direction' => $m[3], 'bags' => $m[4], 'kg' => $m[5], 'rate_per_kg' => $m[6] ?? null,
                'value' => round((float)($m[7] ?? 0), 2), 'load_id' => $m[8] ?? ($m[2] === 'raw' ? ($v['load_id'] ?? null) : null)]);
        }
        Audit::log('post', 'voucher', $id, null, ['type' => $v['type'], 'entries' => $entries, 'moves' => $moves], $via);
        return $id;
    }

    /** Cancel: stock comes back exactly (moves deleted → balances reversed by trigger), entries kept for history. */
    public static function cancel(int $voucherId, string $reason): void
    {
        $count = DB::one("SELECT * FROM stock_counts WHERE status = 'approved' AND (stock_voucher_id = ? OR journal_voucher_id = ?) FOR UPDATE",
            [$voucherId, $voucherId]);
        if ($count) {
            self::reverse((int)$count['stock_voucher_id'], $reason);
            if ($count['journal_voucher_id']) self::reverse((int)$count['journal_voucher_id'], $reason);
            DB::update('stock_counts', (int)$count['id'], ['status' => 'cancelled']);
            Audit::log('cancel', 'stock_count', (int)$count['id'], $count, ['status' => 'cancelled'], 'screen', $reason);
            return;
        }
        self::reverse($voucherId, $reason);
    }

    private static function reverse(int $voucherId, string $reason): void
    {
        $v = DB::one('SELECT * FROM vouchers WHERE id = ? FOR UPDATE', [$voucherId]);
        if (!$v || $v['status'] !== 'active') throw new HttpError('Voucher not found or already cancelled', 404);
        $moves = DB::all('SELECT * FROM stock_moves WHERE voucher_id = ?', [$voucherId]);
        DB::exec('DELETE FROM stock_moves WHERE voucher_id = ?', [$voucherId]);
        DB::exec("UPDATE vouchers SET status = 'cancelled' WHERE id = ?", [$voucherId]);
        DB::exec("UPDATE freight_bookings SET status = 'cancelled' WHERE voucher_id = ?", [$voucherId]);
        Audit::log('cancel', 'voucher', $voucherId, ['voucher' => $v, 'moves' => $moves], null, 'screen', $reason);
    }

    public static function fy(string $date): string
    {
        $t = strtotime($date);
        $y = (int)date('Y', $t);
        $start = (int)date('n', $t) >= 4 ? $y : $y - 1;
        return sprintf('%d-%02d', $start, ($start + 1) % 100);
    }
}
