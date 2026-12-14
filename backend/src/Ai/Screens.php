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
        'dashboard' => ['Dashboard', '/', ['manager', 'accountant', 'mill', 'store', 'sales']],
        'needs_you' => ['Needs you', '/needs-you', 'money'],
        'purchase_deals' => ['Purchase deals', '/purchase/deals', null],
        'purchase_checklist' => ['Purchase checklist', '/purchase/checklist', 'money'],
        'lorries' => ['Lorries & documents', '/purchase/lorries', ['manager', 'accountant', 'mill', 'store', 'qc']],
        'qc_queue' => ['QC queue', '/purchase/qc', ['qc', 'mill', 'manager']],
        'lorry_incidents' => ['Problem Box & Watchlist', '/purchase/incidents', ['manager', 'mill', 'store', 'qc']],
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
        'staff_kpi' => ['Staff KPI & Batta', '/reports/staff-kpi', ['manager']],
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
            default => !in_array($role, ['sales', 'qc'], true),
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

    /** True when a path (or path template) belongs to an ERP screen. */
    public static function isScreen(string $path): bool
    {
        return self::screenFor(parse_url(self::listPart($path), PHP_URL_PATH) ?: '/') !== null;
    }

    /** The path when the signed-in user may open its screen, otherwise null. */
    public static function openable(?string $path): ?string
    {
        if (!is_string($path) || !preg_match('~^/[A-Za-z0-9/\-]*(\?[A-Za-z0-9_=&\-]*)?$~', $path)) return null;
        $key = self::screenFor(parse_url($path, PHP_URL_PATH) ?: '/');
        return $key !== null && self::allowed(self::LIST[$key][2]) ? $path : null;
    }

    /**
     * The screen the agent's work is on, so the browser can follow along during Chat and Live Talk: the record a read
     * or lookup landed on, else the screen named for the tool in workflows.json ({field} filled from the tool's values,
     * else its list screen). Null when the work has no screen of its own (a greeting brief, a step's rules).
     */
    public static function follow(string $tool, array $args, array $result, ?array $card): ?string
    {
        if (in_array($tool, ['open_screen', 'purchase_step'], true) || ($tool === 'read_data' && ($args['dataset'] ?? null) === 'briefing')) return null;
        $card ??= [];
        $path = match (true) {
            ($card['type'] ?? null) === 'lorry' && isset($card['load']['id']) => '/purchase/lorries/' . (int)$card['load']['id'],
            ($card['type'] ?? null) === 'deal' && isset($card['po']['id']) => '/purchase/deals/' . (int)$card['po']['id'],
            $tool === 'find_records' && count($result['records'] ?? []) === 1 => $result['records'][0]['link'] ?? null,
            is_string($card['link'] ?? null) => $card['link'],
            is_string($result['link'] ?? null) => $result['link'],
            // A summary without a link of its own opens the screen named for it in entities.json.
            $tool === 'read_data' => Meta::datasets()[(string)($args['dataset'] ?? '')]['link'] ?? null,
            default => null,
        };
        if ($path !== null && str_contains($path, '{')) $path = self::listPart($path);
        if ($path === null) {
            $w = $tool === Meta::ACTION_TOOL
                ? (Meta::actions()[(string)($result['action'] ?? $args['action'] ?? '')] ?? [])
                : (Meta::workflow($tool) ?? []);
            if (isset($w['screen'])) {
                $values = $args + ($card['payload'] ?? []);
                $path = preg_replace_callback('/\{([a-z_]+)\}/', fn($m) => is_scalar($values[$m[1]] ?? null) && (string)$values[$m[1]] !== ''
                    ? rawurlencode((string)$values[$m[1]]) : '{' . $m[1] . '}', (string)$w['screen']);
                $path = self::listPart($path);
            }
        }
        return self::openable($path);
    }

    /** A path template cut before any value still missing: "/purchase/lorries/{load_id}" becomes "/purchase/lorries". */
    private static function listPart(string $path): string
    {
        $cut = strcspn($path, '{');
        if ($cut === strlen($path)) return $path;
        return rtrim(preg_replace('~[/?][^/?]*$~', '', substr($path, 0, $cut)) ?: '/', '?=&') ?: '/';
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
