<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

final class SalesOrders
{
    private const ORDER_SELECT = 'SELECT o.*, l.name AS customer, u.name AS taken_by_name
        FROM sales_orders o JOIN ledgers l ON l.id = o.customer_ledger_id JOIN users u ON u.id = o.taken_by';

    public static function customers(): array
    {
        $money = Auth::seesMoney() ? ', b.balance, l.credit_limit' : '';
        return DB::all("WITH overdue AS (
            SELECT e.ledger_id
              FROM voucher_entries e JOIN vouchers v ON v.id = e.voucher_id AND v.status = 'active'
              JOIN ledgers customer ON customer.id = e.ledger_id
             WHERE e.bill_ref_no IS NOT NULL
             GROUP BY e.ledger_id, e.bill_ref_no
            HAVING SUM(e.amount) > 0
               AND MIN(COALESCE(v.due_date, v.voucher_date + COALESCE(customer.credit_days, 0)))
                   FILTER (WHERE e.bill_ref_kind = 'new') < CURRENT_DATE
        )
        SELECT l.id, l.name, l.place, l.party_name, l.phone, l.gstin, l.credit_days,
               CASE WHEN l.credit_limit IS NOT NULL THEN b.balance > l.credit_limit END AS over_credit_limit,
               EXISTS (SELECT 1 FROM overdue d WHERE d.ledger_id = l.id) AS overdue $money
          FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id JOIN ledger_balances b ON b.ledger_id = l.id
         WHERE l.is_active AND g.name = 'Sundry Debtors' ORDER BY l.name");
    }

    public static function setCreditTerms(int $id, array $in): array
    {
        return DB::tx(function () use ($id, $in) {
            $before = self::customer($id, true);
            $after = [
                'credit_days' => array_key_exists('credit_days', $in)
                    ? self::number($in['credit_days'], 'credit days', 0, 0, 36500, false) : $before['credit_days'],
                'credit_limit' => array_key_exists('credit_limit', $in)
                    ? self::number($in['credit_limit'], 'credit limit', 2, 0, 99999999999999.99, false) : $before['credit_limit'],
            ];
            DB::update('ledgers', $id, $after);
            Audit::log('update credit terms', 'ledger', $id, $before, $after);
            return $after;
        });
    }

    private static function customer(int $id, bool $lock = false): array
    {
        return DB::one("SELECT l.id, l.credit_days, l.credit_limit FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
            WHERE l.id = ? AND l.is_active AND g.name = 'Sundry Debtors'" . ($lock ? ' FOR UPDATE OF l' : ''), [$id])
            ?? throw new HttpError('Choose an active customer', 422);
    }

    public static function stock(): array
    {
        return DB::all("SELECT i.id, i.name, i.pack_kg, COALESCE(b.bags, 0) AS bags, COALESCE(b.kg, 0) AS kg
            FROM stock_items i LEFT JOIN stock_balances b ON b.item_id = i.id AND b.state = 'finished'
              AND b.godown_id = (SELECT id FROM godowns WHERE name = 'FG store')
            WHERE i.is_active AND i.kind IN ('finished', 'byproduct', 'trading') ORDER BY i.name");
    }

    public static function list(): array
    {
        [$where, $params] = self::visibility();
        return DB::all(self::ORDER_SELECT . " WHERE $where ORDER BY o.order_date DESC, o.id DESC", $params);
    }

    public static function findForAgent(?string $query): array
    {
        [$where, $params] = self::visibility();
        return DB::all("SELECT o.id, 'Order ' || o.order_no || ' · ' || l.name AS name, o.status AS detail
            FROM sales_orders o JOIN ledgers l ON l.id = o.customer_ledger_id
            WHERE $where AND strpos(lower(concat_ws(' ', 'Order', o.order_no, l.name)), lower(?)) > 0
            ORDER BY o.order_date DESC, o.id DESC LIMIT 21", [...$params, $query ?? '']);
    }

    private static function visibility(): array
    {
        return match (Auth::user()['role']) {
            'sales' => ['o.taken_by = ?', [Auth::id()]],
            'store' => ["o.status IN ('confirmed', 'part_dispatched', 'dispatched')", []],
            default => ['TRUE', []],
        };
    }

    private static function visibleOrder(int $id): array
    {
        [$where, $params] = self::visibility();
        return DB::one(self::ORDER_SELECT . " WHERE o.id = ? AND $where", [$id, ...$params])
            ?? throw new HttpError('Sales order not found. Open it from the Orders list.', 404);
    }

    public static function detail(int $id): array
    {
        $order = self::visibleOrder($id);
        $lines = self::lines($id);
        if (Auth::user()['role'] === 'store') {
            foreach ($lines as &$line) unset($line['rate_per_kg']);
            unset($line);
        }
        $order['lines'] = $lines;
        $order['dispatches'] = self::dispatches($id);
        $invoiceId = Auth::seesMoney() ? ', v.id' : '';
        $order['invoices'] = DB::all("SELECT v.voucher_no, v.voucher_date, v.status, v.dispatch_id $invoiceId
            FROM vouchers v JOIN dispatches d ON d.id = v.dispatch_id WHERE d.order_id = ? ORDER BY v.id DESC", [$id]);
        return $order;
    }

    public static function activity(int $id): array
    {
        self::visibleOrder($id);
        return DB::all("SELECT a.id, a.at, a.via, a.action, a.note, u.name AS user_name
            FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
            WHERE (a.entity = 'sales_order' AND a.entity_id = ?)
               OR (a.entity = 'dispatch' AND a.entity_id IN (SELECT id FROM dispatches WHERE order_id = ?))
            ORDER BY a.id DESC LIMIT 100", [$id, $id]);
    }

    private static function nextOrderNo(string $fy): int
    {
        return (int)DB::value('INSERT INTO sales_order_numbers (financial_year, last_no) VALUES (?, 1)
            ON CONFLICT (financial_year) DO UPDATE SET last_no = sales_order_numbers.last_no + 1 RETURNING last_no', [$fy]);
    }

    public static function save(?int $id, array $in): array
    {
        if (!Auth::is('sales', 'manager', 'accountant')) throw new HttpError('Ask Sales to enter this order.', 403);
        return DB::tx(function () use ($id, $in) {
            $before = $id === null ? null : self::lockOrder($id);
            if ($before && (int)$before['taken_by'] !== Auth::id()) throw new HttpError('Only the person who took this order can edit it.', 403);
            if ($before && $before['status'] !== 'draft') throw new HttpError('Only draft orders can be edited.', 409);
            $orderDate = V::date(['order date' => $in['order_date'] ?? null], 'order date', false) ?? date('Y-m-d');
            $deliveryDate = V::date(['delivery date' => $in['delivery_date'] ?? null], 'delivery date', false);
            if ($deliveryDate !== null && $deliveryDate < $orderDate) throw new HttpError('Choose a delivery date on or after the order date.', 422);
            $customer = (int)self::number($in['customer_ledger_id'] ?? null, 'customer', 0, 1, PHP_INT_MAX);
            self::customer($customer);
            $rows = self::orderLines($in['lines'] ?? null);
            $fy = Books::fy($orderDate);
            $order = [
                'financial_year' => $fy, 'order_no' => $fy === ($before['financial_year'] ?? null) ? $before['order_no'] : self::nextOrderNo($fy),
                'order_date' => $orderDate, 'customer_ledger_id' => $customer, 'delivery_date' => $deliveryDate,
                'delivery_place' => V::str(['delivery place' => $in['delivery_place'] ?? null], 'delivery place', false, 200),
                'note' => V::str($in, 'note', false, 1000),
            ];
            if ($id === null) {
                $id = DB::insert('sales_orders', $order + ['taken_by' => Auth::id()]);
            } else {
                $before['lines'] = self::lines($id);
                DB::update('sales_orders', $id, $order);
                DB::exec('DELETE FROM sales_order_lines WHERE order_id = ?', [$id]);
            }
            foreach ($rows as $line) DB::insert('sales_order_lines', $line + ['order_id' => $id]);
            Audit::log($before ? 'edit draft' : 'create draft', 'sales_order', $id, $before, $order + ['lines' => $rows]);
            return ['id' => $id];
        });
    }

    private static function orderLines(mixed $lines): array
    {
        if (!is_array($lines) || !array_is_list($lines) || !$lines || count($lines) > 200) {
            throw new HttpError('Add between 1 and 200 items to the order.', 422);
        }
        $rows = [];
        foreach ($lines as $line) {
            if (!is_array($line)) throw new HttpError('Choose an item for each order line.', 422);
            $itemId = (int)self::number($line['item_id'] ?? null, 'item', 0, 1, PHP_INT_MAX);
            $item = DB::one("SELECT name, pack_kg FROM stock_items WHERE id = ? AND is_active
                AND kind IN ('finished', 'byproduct', 'trading')", [$itemId])
                ?? throw new HttpError('Choose an active item that can be sold.', 422);
            $pack = (float)$item['pack_kg'];
            $bags = self::number($line['bags'] ?? null, 'bags', 3, 0, 999999999.999, false) ?? 0;
            $kg = self::number($line['kg'] ?? null, 'kg', 3, 0, 99999999999.999, false) ?? 0;
            if ($pack > 0 && !$kg) $kg = round($bags * $pack, 3);
            if ($pack > 0 && !$bags) $bags = round($kg / $pack, 3);
            if ($kg <= 0 || $kg > 99999999999.999 || $bags > 999999999.999 || ($pack > 0 ? $bags <= 0 : $bags > 0)) {
                throw new HttpError("Check the quantity for {$item['name']}. Enter bags for a packed item or kg for a loose item.", 422);
            }
            $rate = self::number($line['rate_per_kg'] ?? null, 'rate per kg', 4, 0.0001, 99999999.9999);
            if ($rate === null || round($kg * $rate, 2) <= 0) {
                throw new HttpError("Enter a rate greater than zero for {$item['name']}.", 422);
            }
            $rows[] = ['item_id' => $itemId, 'bags' => $bags, 'kg' => $kg,
                'rate_per_kg' => $rate,
                'note' => V::str($line, 'note', false, 500)];
        }
        return $rows;
    }

    private static function number(mixed $value, string $label, int $scale, float $min, float $max, bool $required = true): ?float
    {
        $n = V::num([$label => $value], $label, $required, $min);
        if ($n !== null && (!is_finite($n) || $n > $max || abs($n - round($n, $scale)) > 0.0000001)) {
            throw new HttpError("Check the $label and enter a valid number.", 422);
        }
        return $n === null ? null : round($n, $scale);
    }

    private static function lockOrder(int $id): array
    {
        return DB::one('SELECT * FROM sales_orders WHERE id = ? FOR UPDATE', [$id])
            ?? throw new HttpError('Sales order not found. Open it from the Orders list.', 404);
    }

    public static function confirm(int $id): array
    {
        if (!Auth::is('manager')) throw new HttpError('Ask the manager or owner to confirm the order.', 403);
        return DB::tx(function () use ($id) {
            $order = self::lockOrder($id);
            if ($order['status'] !== 'draft') throw new HttpError('Only draft orders can be confirmed.', 409);
            self::customer((int)$order['customer_ledger_id']);
            DB::update('sales_orders', $id, ['status' => 'confirmed']);
            Audit::log('confirm order', 'sales_order', $id, ['status' => $order['status']], ['status' => 'confirmed']);
            return ['id' => $id, 'status' => 'confirmed'];
        });
    }

    public static function cancelOrder(int $id): array
    {
        if (!Auth::is('manager')) throw new HttpError('Ask the manager or owner to cancel the order.', 403);
        return DB::tx(function () use ($id) {
            $order = self::lockOrder($id);
            if ($order['status'] === 'cancelled') throw new HttpError('This order is already cancelled.', 409);
            if (!in_array($order['status'], ['draft', 'confirmed'], true)) {
                throw new HttpError('Cancel any loaded dispatches before cancelling this order.', 409);
            }
            DB::update('sales_orders', $id, ['status' => 'cancelled']);
            Audit::log('cancel order', 'sales_order', $id, ['status' => $order['status']], ['status' => 'cancelled']);
            return ['id' => $id, 'status' => 'cancelled'];
        });
    }

    private static function lines(int $id): array
    {
        return DB::all("SELECT l.*, i.name AS item, COALESCE(sent.bags, 0) AS loaded_bags, COALESCE(sent.kg, 0) AS loaded_kg
            FROM sales_order_lines l JOIN stock_items i ON i.id = l.item_id
            LEFT JOIN LATERAL (
                SELECT SUM(dl.bags) AS bags, SUM(dl.kg) AS kg FROM dispatch_lines dl JOIN dispatches d ON d.id = dl.dispatch_id
                WHERE dl.order_line_id = l.id AND d.status <> 'cancelled'
            ) sent ON true WHERE l.order_id = ? ORDER BY l.id", [$id]);
    }

    public static function dispatches(?int $orderId = null): array
    {
        $phone = Auth::is('store', 'manager', 'accountant') ? ', d.driver_phone' : '';
        $params = $orderId === null ? [] : [$orderId];
        $where = $orderId === null ? '' : 'WHERE d.order_id = ?';
        $rows = DB::all("SELECT d.id, d.order_id, d.dispatch_date, d.vehicle_no, d.bag_count_source, d.status, u.name AS loaded_by,
                   o.financial_year, o.order_no, l.name AS customer, items.bags, items.kg $phone
            FROM dispatches d JOIN sales_orders o ON o.id = d.order_id JOIN ledgers l ON l.id = o.customer_ledger_id
            JOIN users u ON u.id = d.loaded_by
            JOIN LATERAL (SELECT SUM(bags) AS bags, SUM(kg) AS kg FROM dispatch_lines WHERE dispatch_id = d.id) items ON true
            $where ORDER BY d.dispatch_date DESC, d.id DESC", $params);
        if ($orderId !== null) {
            $items = DB::all('SELECT dl.dispatch_id, dl.id, dl.bags, dl.kg, i.name AS item
                FROM dispatch_lines dl JOIN dispatches d ON d.id = dl.dispatch_id
                JOIN sales_order_lines l ON l.id = dl.order_line_id JOIN stock_items i ON i.id = l.item_id
                WHERE d.order_id = ? ORDER BY dl.id', [$orderId]);
            $byDispatch = [];
            foreach ($items as $item) $byDispatch[$item['dispatch_id']][] = $item;
            foreach ($rows as &$row) $row['lines'] = $byDispatch[$row['id']] ?? [];
            unset($row);
        }
        return $rows;
    }

    public static function load(int $orderId, array $in): array
    {
        if (!Auth::is('store')) throw new HttpError('Ask the store to record the load.', 403);
        return DB::tx(function () use ($orderId, $in) {
            $order = self::lockOrder($orderId);
            if (!in_array($order['status'], ['confirmed', 'part_dispatched'], true)) {
                throw new HttpError('Choose a confirmed order with items left to load.', 409);
            }
            $date = V::date(['dispatch date' => $in['dispatch_date'] ?? null], 'dispatch date', false) ?? date('Y-m-d');
            if ($date < $order['order_date']) throw new HttpError('Choose a dispatch date on or after the order date.', 422);
            $vehicle = V::vehicle(V::str(['lorry number' => $in['vehicle_no'] ?? null], 'lorry number', true, 20));
            $phone = V::str(['driver phone' => $in['driver_phone'] ?? null], 'driver phone', false, 30);
            $source = $in['bag_count_source'] ?? 'manual';
            if (!in_array($source, ['manual', 'cctv'], true)) throw new HttpError('Choose Manual or CCTV for the bag count.', 422);
            $lines = self::loadedLines($orderId, $in['lines'] ?? null);
            $fg = (int)DB::value("SELECT id FROM godowns WHERE name = 'FG store'");
            if (!$fg) throw new HttpError('Ask the owner to set up the FG store before loading.', 409);
            $moves = self::stockMoves($fg, $lines);
            $vid = Books::post(['type' => 'DC', 'date' => $date, 'created_by' => Auth::id(),
                'party_ledger_id' => $order['customer_ledger_id'], 'narration' => "Dispatch for order {$order['financial_year']}/{$order['order_no']}"], [], $moves);
            DB::update('vouchers', $vid, ['vehicle_no' => $vehicle]);
            $id = DB::insert('dispatches', ['order_id' => $orderId, 'dispatch_date' => $date, 'vehicle_no' => $vehicle,
                'driver_phone' => $phone, 'bag_count_source' => $source, 'loaded_by' => Auth::id(), 'stock_voucher_id' => $vid]);
            foreach ($lines as $line) {
                DB::insert('dispatch_lines', ['dispatch_id' => $id, 'order_line_id' => $line['order_line_id'],
                    'bags' => $line['bags'], 'kg' => $line['kg']]);
            }
            $status = self::updateStatus($order);
            Audit::log('record dispatch', 'dispatch', $id, null, ['order_id' => $orderId, 'stock_voucher_id' => $vid,
                'lines' => $lines, 'vehicle_no' => $vehicle, 'driver_phone' => $phone, 'bag_count_source' => $source]);
            return ['id' => $id, 'order_id' => $orderId, 'order_status' => $status];
        });
    }

    private static function loadedLines(int $orderId, mixed $requested): array
    {
        if (!is_array($requested) || !array_is_list($requested) || !$requested || count($requested) > 200) {
            throw new HttpError('Enter the quantity loaded for at least one order line.', 422);
        }
        $ordered = array_column(self::lines($orderId), null, 'id');
        $rows = [];
        foreach ($requested as $line) {
            if (!is_array($line)) throw new HttpError('Choose the order line for each loaded item.', 422);
            $lineId = (int)self::number($line['order_line_id'] ?? null, 'order line', 0, 1, PHP_INT_MAX);
            $item = $ordered[$lineId] ?? null;
            if (!$item || isset($rows[$lineId])) throw new HttpError('Choose each line from this order only once.', 422);
            $bags = 0;
            $remainingKg = round((float)$item['kg'] - (float)$item['loaded_kg'], 3);
            if ((float)$item['bags'] > 0) {
                $remainingBags = round((float)$item['bags'] - (float)$item['loaded_bags'], 3);
                $bags = self::number($line['bags'] ?? null, 'bags loaded', 3, 0.001, 999999999.999);
                if ($bags > $remainingBags) throw new HttpError("Only $remainingBags bags of {$item['item']} are left on this order line.", 422);
                $kg = $bags === $remainingBags ? $remainingKg : round(
                    (float)$item['kg'] * ((float)$item['loaded_bags'] + $bags) / (float)$item['bags'] - (float)$item['loaded_kg'], 3);
                // A partial load must leave weight for the remaining bags.
                if ($kg <= 0 || ($bags < $remainingBags && $kg >= $remainingKg)) {
                    throw new HttpError("Enter a larger quantity or load the remaining bags of {$item['item']} together.", 422);
                }
            } else {
                $kg = self::number($line['kg'] ?? null, 'kg loaded', 3, 0.001, 99999999999.999);
                if ($kg > $remainingKg) throw new HttpError("Only $remainingKg kg of {$item['item']} are left on this order line.", 422);
            }
            $rows[$lineId] = ['order_line_id' => $lineId, 'item_id' => (int)$item['item_id'], 'item' => $item['item'], 'bags' => $bags, 'kg' => $kg];
        }
        return array_values($rows);
    }

    private static function stockMoves(int $fg, array $lines): array
    {
        $items = [];
        foreach ($lines as $line) {
            $id = $line['item_id'];
            $items[$id] ??= ['name' => $line['item'], 'bags' => 0, 'kg' => 0];
            $items[$id]['bags'] += $line['bags'];
            $items[$id]['kg'] += $line['kg'];
        }
        ksort($items, SORT_NUMERIC);
        $moves = [];
        foreach ($items as $id => $line) {
            $book = DB::one("SELECT bags, kg, value FROM stock_balances
                WHERE item_id = ? AND godown_id = ? AND state = 'finished' FOR UPDATE", [$id, $fg]);
            $bags = round($line['bags'], 3);
            $kg = round($line['kg'], 3);
            if (!$book || $bags > (float)$book['bags'] || $kg > (float)$book['kg']) {
                throw new HttpError("Not enough {$line['name']} in FG store. Reduce the quantity loaded.", 422);
            }
            $rate = (float)$book['value'] / (float)$book['kg'];
            $moves[] = [$id, $fg, 'finished', -1, $bags, $kg, round($rate, 4), round($rate * $kg, 2)];
        }
        return $moves;
    }

    private static function updateStatus(array $order): string
    {
        $lines = self::lines((int)$order['id']);
        $sent = array_sum(array_column($lines, 'loaded_kg'));
        $remaining = round(array_sum(array_column($lines, 'kg')) - $sent, 3);
        $status = $sent <= 0 ? 'confirmed' : ($remaining > 0 ? 'part_dispatched' : 'dispatched');
        if ($status !== $order['status']) {
            DB::update('sales_orders', (int)$order['id'], ['status' => $status]);
            Audit::log(str_replace('_', ' ', $status), 'sales_order', (int)$order['id'], ['status' => $order['status']], ['status' => $status]);
        }
        return $status;
    }

    private static function lockDispatch(int $id): array
    {
        $orderId = (int)DB::value('SELECT order_id FROM dispatches WHERE id = ?', [$id]);
        if (!$orderId) throw new HttpError('Dispatch not found. Choose one from the Dispatch list.', 404);
        $order = self::lockOrder($orderId);
        return [DB::one('SELECT * FROM dispatches WHERE id = ? FOR UPDATE', [$id]), $order];
    }

    public static function cancelDispatch(int $id): array
    {
        if (!Auth::is('store')) throw new HttpError('Ask the store to cancel the dispatch.', 403);
        return DB::tx(function () use ($id) {
            [$dispatch, $order] = self::lockDispatch($id);
            if ($dispatch['status'] !== 'loaded') throw new HttpError('Only loaded dispatches can be cancelled. Ask the owner to cancel any active invoice first.', 409);
            Books::cancel((int)$dispatch['stock_voucher_id'], 'Dispatch cancelled.');
            DB::update('dispatches', $id, ['status' => 'cancelled']);
            Audit::log('cancel dispatch', 'dispatch', $id, $dispatch, ['status' => 'cancelled']);
            return ['id' => $id, 'order_status' => self::updateStatus($order)];
        });
    }

    public static function invoiceDraft(int $id): array
    {
        $dispatch = DB::one('SELECT d.*, o.customer_ledger_id, o.order_no, o.financial_year, l.name AS customer
            FROM dispatches d JOIN sales_orders o ON o.id = d.order_id JOIN ledgers l ON l.id = o.customer_ledger_id WHERE d.id = ?', [$id])
            ?? throw new HttpError('Dispatch not found. Choose one from the Dispatch list.', 404);
        return self::invoiceInput($dispatch);
    }

    private static function invoiceInput(array $dispatch): array
    {
        if ($dispatch['status'] !== 'loaded') throw new HttpError('Choose a loaded dispatch that is ready to invoice.', 409);
        return [
            'dispatch_id' => (int)$dispatch['id'], 'order_id' => (int)$dispatch['order_id'],
            'order_no' => $dispatch['order_no'], 'financial_year' => $dispatch['financial_year'],
            'customer' => $dispatch['customer'] ?? null, 'party_ledger_id' => (int)$dispatch['customer_ledger_id'],
            'dispatch_date' => $dispatch['dispatch_date'], 'vehicle_no' => $dispatch['vehicle_no'],
            'lines' => DB::all('SELECT l.item_id, i.name AS item, dl.bags, dl.kg, l.rate_per_kg
                FROM dispatch_lines dl JOIN sales_order_lines l ON l.id = dl.order_line_id JOIN stock_items i ON i.id = l.item_id
                WHERE dl.dispatch_id = ? ORDER BY dl.id', [$dispatch['id']]),
        ];
    }

    public static function invoice(int $id, callable $post): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Ask Accounts to invoice the dispatch.', 403);
        return DB::tx(function () use ($id, $post) {
            [$dispatch, $order] = self::lockDispatch($id);
            $input = self::invoiceInput($dispatch + $order);
            $invoice = $post($input);
            DB::update('dispatches', $id, ['status' => 'invoiced']);
            self::updateStatus($order);
            Audit::log('invoice dispatch', 'dispatch', $id, ['status' => $dispatch['status']], ['status' => 'invoiced', 'voucher_id' => $invoice['voucher_id']]);
            return $invoice;
        });
    }

    public static function cancelInvoice(int $id, int $voucherId, string $reason): void
    {
        [$dispatch] = self::lockDispatch($id);
        Books::cancel($voucherId, $reason);
        DB::update('dispatches', $id, ['status' => 'loaded']);
        Audit::log('cancel dispatch invoice', 'dispatch', $id, ['status' => $dispatch['status'], 'voucher_id' => $voucherId], ['status' => 'loaded']);
    }

    public static function visits(): array
    {
        $own = Auth::user()['role'] === 'sales';
        return DB::all('SELECT v.*, l.name AS customer, u.name AS visitor FROM customer_visits v
            JOIN ledgers l ON l.id = v.customer_ledger_id JOIN users u ON u.id = v.visited_by'
            . ($own ? ' WHERE v.visited_by = ?' : '') . ' ORDER BY v.visit_date DESC, v.id DESC', $own ? [Auth::id()] : []);
    }

    public static function recordVisit(array $in): array
    {
        return DB::tx(function () use ($in) {
            $customer = (int)self::number($in['customer_ledger_id'] ?? null, 'customer', 0, 1, PHP_INT_MAX);
            self::customer($customer);
            $date = V::date(['visit date' => $in['visit_date'] ?? null], 'visit date', false) ?? date('Y-m-d');
            $next = V::date(['next visit' => $in['next_visit'] ?? null], 'next visit', false);
            if ($next !== null && $next < $date) throw new HttpError('Choose a next visit on or after the visit date.', 422);
            $lat = self::number($in['latitude'] ?? null, 'latitude', 6, -90, 90, false);
            $lng = self::number($in['longitude'] ?? null, 'longitude', 6, -180, 180, false);
            if (($lat === null) !== ($lng === null)) throw new HttpError('Capture both GPS coordinates or save without a location.', 422);
            $visit = ['visit_date' => $date, 'customer_ledger_id' => $customer, 'visited_by' => Auth::id(),
                'note' => V::str($in, 'note', true, 2000), 'next_visit' => $next, 'latitude' => $lat, 'longitude' => $lng];
            $id = DB::insert('customer_visits', $visit);
            Audit::log('record visit', 'customer_visit', $id, null, ['customer_ledger_id' => $customer, 'visit_date' => $date, 'next_visit' => $next]);
            return ['id' => $id];
        });
    }
}
