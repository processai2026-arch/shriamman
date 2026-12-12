<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;
use App\Core\HttpError;
use App\Core\V;

/**
 * The screens of the ERP (the same list and access rules as the sidebar), so the agent can move the user to a
 * screen or to a record it found, in Chat and in Live Talk. Opening a screen changes nothing in the books.
 */
final class Screens
{
    /** key => [label, path, access]: access is null (every role but field sales), 'money', 'owner' or a role list. */
    private const LIST = [
        'dashboard' => ['Dashboard', '/', 'all'],
        'needs_you' => ['Needs you', '/needs-you', 'money'],
        'purchase_deals' => ['Purchase deals', '/purchase/deals', null],
        'purchase_checklist' => ['Purchase checklist', '/purchase/checklist', 'money'],
        'lorries' => ['Lorries & documents', '/purchase/lorries', null],
        'purchase_bills' => ['Purchase bills', '/purchase/bills', 'money'],
        'supplier_payments' => ['Supplier payments', '/purchase/payments', 'money'],
        'suppliers' => ['Suppliers', '/purchase/suppliers', null],
        'stock_summary' => ['Stock summary', '/stock', null],
        'stock_movement' => ['Stock movement', '/inventory/movement', 'money'],
        'items' => ['Items', '/inventory/items', null],
        'godowns' => ['Godowns', '/inventory/godowns', null],
        'stock_count' => ['Stock count', '/inventory/stock-count', null],
        'milling' => ['Milling batches', '/milling', null],
        'repack' => ['Repack', '/production/repack', null],
        'yield_standards' => ['Yield standards', '/production/yield', null],
        'sales_orders' => ['Sales orders', '/sales/orders', ['store', 'sales', 'manager', 'accountant']],
        'dispatch' => ['Dispatch', '/sales/dispatch', ['store', 'manager', 'accountant']],
        'sales_invoices' => ['Sales invoices', '/sales', 'money'],
        'new_sales_invoice' => ['New sales invoice', '/sales/new', 'money'],
        'dues' => ['Dues', '/sales/dues', 'money'],
        'receipts' => ['Receipts', '/sales/receipts', 'money'],
        'customers' => ['Customers', '/sales/customers', ['sales', 'manager', 'accountant']],
        'visits' => ['Customer visits', '/sales/visits', ['sales', 'manager', 'accountant']],
        'day_book' => ['Day Book', '/vouchers', 'money'],
        'expenses' => ['Expenses', '/accounts/expenses', 'money'],
        'ledgers' => ['Ledgers', '/ledgers', 'money'],
        'bank' => ['Bank reconciliation', '/bank', 'money'],
        'reports' => ['All reports', '/reports', null],
        'gst_returns' => ['GST returns', '/reports/gstr1', 'money'],
        'trial_balance' => ['Trial balance', '/reports/trial-balance', 'money'],
        'outstandings' => ['Outstandings', '/reports/receivables', 'money'],
        'settings' => ['All settings', '/settings', 'money'],
        'ai_settings' => ['AI assistant settings', '/settings/ai', 'owner'],
        'checks_limits' => ['Checks & limits', '/settings/rules', 'money'],
        'purchase_rules' => ['Agent purchase rules', '/settings/purchase-rules', 'owner'],
        'automations' => ['Automations', '/settings/automations', 'owner'],
        'email_settings' => ['Email settings', '/settings/email', 'owner'],
        'whatsapp_settings' => ['WhatsApp settings', '/settings/whatsapp', 'owner'],
        'import_export' => ['Import / Export', '/settings/import-export', 'money'],
        'audit_log' => ['Audit log', '/settings/audit', 'owner'],
    ];

    private static function allowed(string|array|null $access): bool
    {
        $owner = Auth::is();
        $role = (string)Auth::user()['role'];
        return match (true) {
            $access === 'all' => true,
            $access === 'money' => Auth::seesMoney(),
            $access === 'owner' => $owner,
            is_array($access) => $owner || in_array($role, $access, true),
            default => $role !== 'sales',
        };
    }

    public static function tool(): array
    {
        return ['name' => 'open_screen',
            'description' => 'Move the user\'s ERP window to a screen, or to a record page returned as a link by find_records or read_data. '
                . 'Use it when the user asks to open, show or go to a screen or record ("open purchase checklist", "Ref 3760 kaattu", '
                . '"day book po"), and when showing the record helps them follow along. It only changes what is on screen; it never saves.',
            'schema' => ['type' => 'object', 'properties' => [
                'screen' => ['type' => 'string', 'enum' => array_keys(self::LIST), 'description' => 'A screen by name. Omit when link is given.'],
                'link' => ['type' => 'string', 'description' => 'A record link exactly as a tool result gave it, for example /purchase/deals/12.'],
            ]]];
    }

    /** [result for the model, card for the browser]. The browser moves to the card's path. */
    public static function open(array $in): array
    {
        $key = V::str($in, 'screen', false, 40);
        $link = V::str($in, 'link', false, 200);
        if ($key !== null && $key !== '') {
            [$label, $path, $access] = self::LIST[$key] ?? throw new HttpError('There is no screen by that name. Name one from the list.', 422);
        } elseif ($link !== null && $link !== '') {
            if (!preg_match('~^/[a-z0-9/\-]*(\?[a-z0-9_=&\-]*)?$~', $link)) throw new HttpError('Use a record link exactly as a tool result gave it.', 422);
            $base = self::screenFor(parse_url($link, PHP_URL_PATH) ?: '/') ?? throw new HttpError('That link is not an ERP screen.', 422);
            [$label, , $access] = self::LIST[$base];
            $path = $link;
        } else {
            throw new HttpError('Say which screen or record to open.', 422);
        }
        if (!self::allowed($access)) throw new HttpError("Your role cannot open $label.", 403);
        return [['opened' => $label, 'path' => $path, 'note' => 'The screen is now open in front of the user.'],
            ['type' => 'open_screen', 'path' => $path, 'label' => $label]];
    }

    /** The screen whose name is exactly these words ("purchase checklist", "day book"), for the built-in test replies. */
    public static function named(string $words): ?string
    {
        $words = trim(mb_strtolower($words));
        foreach (self::LIST as $key => [$label]) {
            if ($words === mb_strtolower($label) || $words === str_replace('_', ' ', $key)) return $key;
        }
        return null;
    }

    /** The screen a path belongs to: the longest screen path it starts with. */
    private static function screenFor(string $path): ?string
    {
        $best = null;
        $len = -1;
        foreach (self::LIST as $key => [, $p]) {
            $hit = $p === '/' ? $path === '/' : ($path === $p || str_starts_with($path, "$p/"));
            if ($hit && strlen($p) > $len) { $best = $key; $len = strlen($p); }
        }
        return $best;
    }
}
