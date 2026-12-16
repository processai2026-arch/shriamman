<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;
use App\Domain\Ledgers;
use App\Domain\SalesOrders;

/** Search operational records by name or reference using the same role boundaries as their screens. */
final class RecordFinder
{
    private const TYPES = [
        'suppliers' => ['Suppliers', '/purchase/suppliers', ['manager', 'accountant', 'mill', 'store']],
        'brokers' => ['Brokers', '/purchase/suppliers', ['manager', 'accountant']],
        'customers' => ['Customers', '/sales/customers', ['sales', 'manager', 'accountant']],
        'stock_items' => ['Stock items', '/inventory/items', ['manager', 'accountant', 'mill', 'store']],
        'godowns' => ['Godowns', '/inventory/godowns', ['manager', 'accountant', 'mill', 'store']],
        'purchase_orders' => ['Purchase orders', '/purchase/deals', ['manager', 'accountant', 'mill', 'store']],
        'lorries' => ['Lorries', '/purchase/lorries', ['manager', 'accountant', 'mill', 'store', 'qc']],
        'sales_orders' => ['Sales orders', '/sales/orders', ['sales', 'store', 'manager', 'accountant']],
        'vouchers' => ['Vouchers', '/vouchers', ['manager', 'accountant']],
        'milling_batches' => ['Milling batches', '/milling', ['manager', 'accountant', 'mill', 'store']],
        'documents' => ['Purchase documents', '/purchase/lorries', ['manager', 'accountant', 'mill', 'store', 'qc']],
    ];

    public static function tool(): array
    {
        return ['name' => 'find_records',
            'description' => 'Find active suppliers, customers, brokers, stock items and godowns, or find purchase orders by Ref, supplier or item, and lorries, sales orders, vouchers, milling batches and linked purchase documents by reference. A supplier can exist without orders, payments or a balance. Use business reports separately for totals.',
            'schema' => ['type' => 'object', 'properties' => [
                'kind' => ['type' => 'string', 'enum' => array_keys(self::TYPES)],
                'query' => ['type' => 'string', 'description' => 'Business name, document or order reference, item name, or vehicle registration. Omit for a short list.'],
            ], 'required' => ['kind']]];
    }

    public static function search(array $input): array
    {
        $kind = V::oneOf($input, 'kind', array_keys(self::TYPES)) ?? throw new HttpError('Choose the kind of ERP record to find.', 422);
        $query = V::str($input, 'query', false, 120);
        [$title, $path, $roles] = self::TYPES[$kind];
        if (!Auth::is(...$roles)) throw new HttpError('Your role does not have access to these ERP records.', 403);

        $rows = match ($kind) {
            'suppliers', 'brokers', 'customers' => self::parties($kind, $query),
            'sales_orders' => SalesOrders::findForAgent($query),
            'documents' => self::documents($query),
            'purchase_orders' => self::purchaseOrders($query),
            default => self::records($kind, $query),
        };
        $records = array_map(function ($row) use ($kind, $path) {
            $id = (int)$row['id'];
            $link = $row['link'] ?? ($kind === 'godowns' || ($kind === 'customers' && !Auth::seesMoney()) ? $path : "$path/$id");
            return ['id' => $id, 'name' => $row['name'], 'detail' => $row['detail'], 'link' => $link];
        }, array_slice($rows, 0, 20));
        return [
            'result' => ['kind' => $kind, 'records' => $records, 'more_matches' => count($rows) > 20],
            'card' => ['type' => 'table', 'title' => $title, 'link' => $path, 'columns' => ['Record', 'Details'],
                'rows' => array_map(fn($row) => [$row['name'], $row['detail']], $records),
                'row_links' => array_column($records, 'link')],
        ];
    }

    /** The header search: every record kind the user may open, a few of each, with the same role rules. */
    public static function everywhere(string $query): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) return [];
        $groups = [];
        foreach (self::TYPES as $kind => [$title, , $roles]) {
            if ($kind === 'documents' || !Auth::is(...$roles)) continue;
            $found = self::search(['kind' => $kind, 'query' => $query]);
            $records = array_slice($found['result']['records'], 0, 6);
            if ($records) $groups[] = ['kind' => $kind, 'title' => $title, 'records' => $records];
        }
        return $groups;
    }

    private static function documents(?string $query): array
    {
        $money = Auth::seesMoney();
        $commercialTypes = DB::arr(Documents::COMMERCIAL_TYPES);
        $commercialCats = DB::arr(Documents::COMMERCIAL_CATEGORIES);
        return DB::all("SELECT d.id, replace(d.doc_type, '_', ' ') || ' #' || d.id AS name,
                concat_ws(' · ', 'Ref ' || p.ref_no, l.vehicle_no, d.status) AS detail,
                CASE WHEN l.id IS NOT NULL THEN '/purchase/lorries/' || l.id ELSE '/purchase/deals/' || p.id || '?tab=documents' END AS link
            FROM documents d LEFT JOIN loads l ON l.id = d.load_id
            JOIN purchase_orders p ON p.id = COALESCE(l.po_id, d.po_id)
            WHERE d.evidence_superseded_at IS NULL AND d.status <> 'redacted'
              AND d.doc_type NOT IN ('bank_statement','bank_page','voice_note')
              AND (?::boolean OR (
                  NOT (d.doc_type = ANY(?::text[]))
                  AND (d.upload_category IS NULL OR NOT (d.upload_category = ANY(?::text[])))
              ))
              AND strpos(lower(concat_ws(' ', replace(d.doc_type, '_', ' '), 'Ref', p.ref_no, l.vehicle_no, l.bill_no, l.proforma_no)), lower(?)) > 0
            ORDER BY d.id DESC LIMIT 21", [$money ? 'true' : 'false', $commercialTypes, $commercialCats, $query ?? '']);
    }

    private static function parties(string $kind, ?string $query): array
    {
        $party = match ($kind) { 'suppliers' => 'supplier', 'brokers' => 'broker', 'customers' => 'customer' };
        $rows = Ledgers::findParties($party, $query);
        // Nothing by name: parties whose names sound alike, marked so the agent asks "did you mean" instead of assuming.
        if (!$rows && $query !== null && trim($query) !== '') {
            return array_map(fn($row) => $row + ['detail' => ($row['place'] ?? '') . ' · did you mean this?', 'did_you_mean' => true], Ledgers::candidates($party, $query));
        }
        return array_map(fn($row) => $row + ['detail' => $row['place']], $rows);
    }

    private static function purchaseOrders(?string $query): array
    {
        $rows = array_map(fn($po) => ['id' => $po['id'], 'name' => $po['label'],
            'detail' => $po['status'] . ($po['fuzzy'] ? ' · did you mean this?' : '')],
            PurchaseOrderResolver::find(['query' => $query ?? ''], [...PurchaseOrderResolver::UNSETTLED, 'settled'], 21));
        // Part of a Ref typed in the header search, or the Ref of a cancelled order.
        return $rows || !preg_match('/\d/', $query ?? '') ? $rows : self::records('purchase_orders', $query);
    }

    private static function records(string $kind, ?string $query): array
    {
        // These SELECTs expose only the identifiers and labels needed to open the record.
        $sql = match ($kind) {
            'stock_items' => "SELECT id, name, concat_ws(' · ', kind, grade) AS detail, concat_ws(' ', name, commodity, grade) AS search
                FROM stock_items WHERE is_active",
            'godowns' => 'SELECT id, name, NULL::text AS detail, name AS search FROM godowns WHERE is_active',
            'purchase_orders' => "SELECT p.id, 'Ref ' || p.ref_no || ' · ' || l.name AS name, p.status AS detail,
                concat_ws(' ', p.ref_no, l.name, l.party_name, i.name) AS search
                FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id JOIN stock_items i ON i.id = p.item_id",
            'lorries' => "SELECT l.id, l.vehicle_no AS name, 'Ref ' || p.ref_no || ' · ' || l.status AS detail,
                concat_ws(' ', l.vehicle_no, l.proforma_no, l.bill_no, p.ref_no, s.name) AS search
                FROM loads l JOIN purchase_orders p ON p.id = l.po_id JOIN ledgers s ON s.id = p.party_ledger_id",
            'vouchers' => "SELECT v.id, t.name || ' ' || v.voucher_no AS name, v.voucher_date || ' · ' || v.status AS detail,
                concat_ws(' ', v.voucher_no, v.supplier_inv_no, l.name, t.name) AS search
                FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id LEFT JOIN ledgers l ON l.id = v.party_ledger_id",
            'milling_batches' => "SELECT b.id, b.batch_no AS name, b.status || ' · ' || i.name AS detail, concat_ws(' ', b.batch_no, i.name) AS search
                FROM milling_batches b JOIN stock_items i ON i.id = b.input_item_id",
        };
        $query = preg_replace('/^(?:ref|po|voucher|batch)\s*#?\s*(?=\d)/i', '', $query ?? '');
        if ($kind === 'lorries' && preg_match('/^[A-Z]{2}[ -]?\d{1,2}[ -]?[A-Z]{0,3}[ -]?\d{1,4}$/iD', $query)) {
            $query = preg_replace('/[^a-z0-9]/i', '', $query);
        }
        return DB::all("SELECT id, name, detail FROM ($sql) records WHERE strpos(lower(search), lower(?)) > 0 ORDER BY id DESC LIMIT 21",
            [$query]);
    }
}
