<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

final class StockCounts
{
    private const OWNER_APPROVAL_NOTE = 'Counted and approved by the owner';

    public static function book(int $godownId, bool $lock = false): array
    {
        if (!DB::value('SELECT id FROM godowns WHERE id = ? AND is_active', [$godownId])) {
            throw new HttpError('Choose an active godown.', 422);
        }
        // WIP is held by running milling batches. The count measures stock in the godown.
        $rows = DB::all("SELECT i.id AS item_id, i.name AS item, i.brand, i.pack_kg, b.state,
                                b.bags AS book_bags, b.kg AS book_kg,
                                CASE WHEN b.kg > 0 THEN b.value / b.kg ELSE 0 END AS rate,
                                b.value AS book_value
                           FROM stock_balances b JOIN stock_items i ON i.id = b.item_id
                          WHERE b.godown_id = ? AND b.state = CASE WHEN i.kind = 'raw' THEN 'raw' ELSE 'finished' END
                          ORDER BY b.item_id" . ($lock ? ' FOR UPDATE OF b' : ''), [$godownId]);
        if ($lock) return $rows;
        $rows = array_values(array_filter($rows, fn($r) => (float)$r['book_bags'] > 0 || (float)$r['book_kg'] > 0));
        if (!Auth::seesMoney()) {
            foreach ($rows as &$r) unset($r['rate'], $r['book_value']);
        }
        return $rows;
    }

    public static function list(): array
    {
        return DB::all('SELECT c.id, c.count_date, g.name AS godown, c.status, u.name AS counted_by_name
                          FROM stock_counts c JOIN godowns g ON g.id = c.godown_id JOIN users u ON u.id = c.counted_by
                         ORDER BY c.count_date DESC, c.id DESC');
    }

    public static function detail(int $id): array
    {
        $c = DB::one('SELECT c.*, g.name AS godown, u.name AS counted_by_name, a.name AS approved_by_name,
                             sv.voucher_no AS stock_voucher_no, jv.voucher_no AS journal_voucher_no
                        FROM stock_counts c JOIN godowns g ON g.id = c.godown_id JOIN users u ON u.id = c.counted_by
                        LEFT JOIN users a ON a.id = c.approved_by LEFT JOIN vouchers sv ON sv.id = c.stock_voucher_id
                        LEFT JOIN vouchers jv ON jv.id = c.journal_voucher_id WHERE c.id = ?', [$id])
            ?? throw new HttpError('Stock count not found.', 404);
        $c['lines'] = DB::all('SELECT l.*, i.name AS item, i.brand, i.pack_kg FROM stock_count_lines l JOIN stock_items i ON i.id = l.item_id
                                WHERE l.count_id = ? ORDER BY i.name, i.id', [$id]);
        if (!Auth::seesMoney()) unset($c['journal_voucher_id'], $c['journal_voucher_no']);
        return $c;
    }

    public static function create(array $in): array
    {
        $godown = V::int($in, 'godown_id');
        $day = V::date($in, 'count_date', false) ?? date('Y-m-d');
        if ($day > date('Y-m-d')) throw new HttpError('Choose today or an earlier count date.', 422);
        $lines = $in['lines'] ?? [];
        if (!is_array($lines) || !$lines) throw new HttpError('Enter a counted quantity for each item in the godown.', 422);
        return DB::tx(function () use ($godown, $day, $in, $lines) {
            $book = array_column(self::book($godown, true), null, 'item_id');
            $count = [];
            foreach ($lines as $line) {
                if (!is_array($line)) throw new HttpError('Check the items in the count.', 422);
                $item = V::int($line, 'item_id');
                if (!isset($book[$item]) || isset($count[$item])) throw new HttpError('Select each item in this godown once.', 422);
                $r = $book[$item];
                if (isset($line['book_bags'], $line['book_kg']) &&
                    ((float)$line['book_bags'] !== (float)$r['book_bags'] || (float)$line['book_kg'] !== (float)$r['book_kg'])) {
                    throw new HttpError('Book stock changed while you entered the count. Reload the godown before saving.', 409);
                }
                $pack = (float)$r['pack_kg'];
                $bags = $pack > 0 ? self::quantity($line, 'counted_bags', 'bags') : 0;
                $kg = $pack > 0 ? round($bags * $pack, 3) : self::quantity($line, 'counted_kg', 'kg');
                if ($kg > 9999999999999.999) throw new HttpError('The counted weight is too large. Check the quantity and bag size.', 422);
                $count[$item] = ['item_id' => $item, 'counted_bags' => $bags, 'counted_kg' => $kg,
                    'book_bags' => $r['book_bags'], 'book_kg' => $r['book_kg'], 'note' => V::str($line, 'note', false)];
            }
            foreach ($book as $r) {
                if (!isset($count[$r['item_id']]) && ((float)$r['book_bags'] > 0 || (float)$r['book_kg'] > 0)) {
                    throw new HttpError('Book stock changed. Reload the godown and count each item with stock.', 409);
                }
            }
            $id = DB::insert('stock_counts', ['godown_id' => $godown, 'count_date' => $day, 'counted_by' => Auth::id(), 'note' => V::str($in, 'note', false)]);
            foreach ($count as $r) DB::insert('stock_count_lines', ['count_id' => $id, ...$r], false);
            Audit::log('create', 'stock_count', $id, null, ['godown_id' => $godown, 'count_date' => $day, 'lines' => array_values($count)]);
            return self::detail($id);
        });
    }

    private static function quantity(array $in, string $key, string $label): float
    {
        $value = $in[$key] ?? null;
        if (!is_numeric($value) || (float)$value < 0 || !is_finite((float)$value) ||
            (float)$value > 99999999999.999 || abs((float)$value - round((float)$value, 3)) > 0.0000001) {
            throw new HttpError("Enter a counted quantity in {$label} with up to three decimal places.", 422);
        }
        return round((float)$value, 3);
    }

    public static function approve(int $id, array $in = []): array
    {
        if (!Auth::is('owner')) throw new HttpError('Ask the owner to approve this stock count.', 403);
        return DB::tx(function () use ($id, $in) {
            $c = self::lockCount($id);
            if ($c['status'] !== 'draft') throw new HttpError('Only a draft stock count can be approved.', 409);
            $approver = Auth::id();
            $approvalNote = null;
            if ((int)$c['counted_by'] === $approver) {
                if (($in['note'] ?? null) !== self::OWNER_APPROVAL_NOTE) {
                    throw new HttpError('Confirm “Counted and approved by the owner” to approve this stock count.', 422);
                }
                $approvalNote = self::OWNER_APPROVAL_NOTE;
            }
            $godown = (int)$c['godown_id'];
            $book = array_column(self::book($godown, true), null, 'item_id');
            $moves = [];
            $net = 0.0;
            foreach (DB::all('SELECT * FROM stock_count_lines WHERE count_id = ? ORDER BY item_id', [$id]) as $line) {
                $item = (int)$line['item_id'];
                $r = $book[$item] ?? null;
                if (!$r || (float)$r['book_bags'] !== (float)$line['book_bags'] || (float)$r['book_kg'] !== (float)$line['book_kg']) {
                    throw new HttpError('Stock changed since the count was saved. Record a new count before approving.', 409);
                }
                foreach ([-1, 1] as $direction) {
                    $bags = max(0, $direction * (float)$line['diff_bags']);
                    $kg = max(0, $direction * (float)$line['diff_kg']);
                    if ($bags == 0 && $kg == 0) continue;
                    $rate = (float)$r['rate'];
                    if ($kg > 0 && (float)$r['book_kg'] == 0) {
                        $rate = (float)DB::value('SELECT SUM(value) / NULLIF(SUM(kg), 0) FROM stock_balances WHERE item_id = ? AND state = ?', [$item, $r['state']]);
                    }
                    $value = round($kg * $rate, 2);
                    $moves[] = [$item, $godown, $r['state'], $direction, $bags, $kg, $rate, $value];
                    $net += $direction * $value;
                }
            }
            $voucher = ['date' => $c['count_date'], 'narration' => "Stock count {$id}", 'created_by' => $approver];
            $stockId = Books::post(['type' => 'Physical Stock', ...$voucher], [], $moves);
            $journalId = null;
            $net = round($net, 2);
            if ($net != 0.0) {
                $inventory = Books::ledgerId('Stock on Hand', 'Stock-in-Hand');
                $variance = Books::ledgerId('Stock Shortage / Excess', 'Indirect Expenses');
                $journalId = Books::post(['type' => 'Journal', ...$voucher], [[$inventory, $net], [$variance, -$net]]);
            }
            $approval = ['status' => 'approved', 'approved_by' => $approver, 'approval_note' => $approvalNote,
                'stock_voucher_id' => $stockId, 'journal_voucher_id' => $journalId];
            DB::update('stock_counts', $id, $approval);
            Audit::log('approve', 'stock_count', $id, $c, $approval + ['value_difference' => $net], note: $approvalNote);
            return self::detail($id);
        });
    }

    public static function cancel(int $id): array
    {
        return DB::tx(function () use ($id) {
            $c = self::lockCount($id);
            if (!Auth::is('owner') && ($c['status'] !== 'draft' || (int)$c['counted_by'] !== Auth::id())) {
                throw new HttpError('Ask the owner to cancel this count.', 403);
            }
            if ($c['status'] === 'approved') {
                Books::cancel((int)$c['stock_voucher_id'], 'Stock count cancelled.');
            } elseif ($c['status'] === 'draft') {
                DB::update('stock_counts', $id, ['status' => 'cancelled']);
                Audit::log('cancel', 'stock_count', $id, $c, ['status' => 'cancelled']);
            } else {
                throw new HttpError('This count is already cancelled.', 409);
            }
            return self::detail($id);
        });
    }

    private static function lockCount(int $id): array
    {
        return DB::one('SELECT * FROM stock_counts WHERE id = ? FOR UPDATE', [$id]) ?? throw new HttpError('Stock count not found.', 404);
    }
}
