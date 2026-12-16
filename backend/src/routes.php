<?php
declare(strict_types=1);

/** @var \App\Core\Router $router */

use App\Ai\Agent;
use App\Ai\CorrectionFlow;
use App\Ai\DataSets;
use App\Ai\DocumentPrivacy;
use App\Ai\Documents;
use App\Ai\Drafts;
use App\Ai\LiveVoice;
use App\Ai\Masker;
use App\Ai\ModelRouter;
use App\Ai\PurchaseRules;
use App\Ai\RazorpaySettings;
use App\Ai\Wallet;
use App\Ai\WalletTopups;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Request;
use App\Core\Response;
use App\Core\V;
use App\Core\WhatsApp;
use App\Domain\Books;
use App\Domain\Bank;
use App\Domain\Claims;
use App\Domain\LoadEvidence;
use App\Domain\Loads;
use App\Domain\LorryControls;
use App\Domain\Ledgers;
use App\Domain\OwnerReports;
use App\Domain\Purchase;
use App\Domain\PurchaseAdjustments;
use App\Domain\SupplierDisputes;
use App\Domain\PurchaseChecklist;
use App\Domain\PurchaseDeliverySchedule;
use App\Domain\PurchaseInsights;
use App\Domain\PurchasePlanning;
use App\Domain\PurchaseTax;
use App\Domain\PurchaseVerification;
use App\Domain\QualityControl;
use App\Domain\SalesOrders;
use App\Domain\Settlement;
use App\Domain\StaffKpi;
use App\Domain\Stock;
use App\Domain\StockCounts;
use App\Domain\TallyIO;

defined('OWNER') || define('OWNER', ['owner']);
defined('MONEY') || define('MONEY', ['manager', 'accountant']);
defined('PURCHASE_ROLES') || define('PURCHASE_ROLES', ['manager', 'accountant', 'mill', 'store']);
defined('QC_LORRY_ROLES') || define('QC_LORRY_ROLES', ['manager', 'accountant', 'mill', 'store', 'qc']);
defined('ACCOUNT_ROLES') || define('ACCOUNT_ROLES', ['manager', 'accountant', 'mill', 'store', 'sales', 'qc']);
defined('SALES_ROLES') || define('SALES_ROLES', ['sales', 'manager', 'accountant']);
defined('ORDER_ROLES') || define('ORDER_ROLES', ['sales', 'store', 'manager', 'accountant']);
defined('DISPATCH_ROLES') || define('DISPATCH_ROLES', ['store', 'manager', 'accountant']);

// ── Auth ──────────────────────────────────────────────────────────────────────
$router->get('/health', function () {
    $release = is_file(APP_ROOT . '/RELEASE') ? trim((string)file_get_contents(APP_ROOT . '/RELEASE')) : null;
    Response::json(['ok' => true, 'db' => (bool)DB::value('SELECT 1'), 'time' => date('c'),
        'release' => $release && preg_match('/^[a-f0-9]{7,40}$/D', $release) ? $release : null]);
}, []);

$router->post('/auth/login', function () {
    $in = Request::body();
    $login = V::str($in, 'login', true, 60);
    $pass = (string)($in['password'] ?? '');
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    DB::exec("DELETE FROM login_failures WHERE at < now() - interval '1 day'");
    $recent = DB::one("SELECT COUNT(*) FILTER (WHERE lower(login) = lower(?)) AS by_login, COUNT(*) FILTER (WHERE ip = ?) AS by_ip
                         FROM login_failures WHERE at > now() - interval '15 minutes'", [$login, $ip]);
    if ((int)$recent['by_login'] >= 8 || (int)$recent['by_ip'] >= 20) throw new HttpError('Too many wrong tries. Wait 15 minutes and try again.', 429);
    $u = DB::one('SELECT * FROM users WHERE lower(login) = lower(?)', [$login]);
    if (!$u || !$u['is_active'] || !password_verify($pass, $u['password_hash'])) {
        DB::insert('login_failures', ['login' => mb_substr($login, 0, 60), 'ip' => $ip ?: null]);
        usleep(400000);
        throw new HttpError('Wrong login or password', 401);
    }
    DB::exec('DELETE FROM login_failures WHERE lower(login) = lower(?)', [$login]);
    Audit::log('login', 'user', (int)$u['id'], null, null, 'screen');
    Response::json(['access' => Auth::issue($u), 'refresh' => Auth::issue($u, 'refresh'),
        'user' => ['id' => (int)$u['id'], 'name' => $u['name'], 'role' => $u['role']]]);
}, []);

// Change your own password: the current one is required; every other session is signed out (token_version).
$router->post('/auth/password', function () {
    $in = Request::body();
    $u = DB::one('SELECT * FROM users WHERE id = ?', [Auth::id()]);
    if (!password_verify((string)($in['current'] ?? ''), $u['password_hash'])) { usleep(400000); throw new HttpError('Current password is wrong', 422); }
    $new = (string)($in['new'] ?? '');
    if (mb_strlen($new) < 10) throw new HttpError('Use at least 10 characters', 422);
    if (hash_equals((string)($in['current'] ?? ''), $new)) throw new HttpError('Choose a password different from the current one', 422);
    DB::exec('UPDATE users SET password_hash = ?, token_version = token_version + 1 WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
    Audit::log('password_change', 'user', (int)$u['id'], null, null, 'screen');
    $u = DB::one('SELECT * FROM users WHERE id = ?', [$u['id']]);
    Response::json(['access' => Auth::issue($u), 'refresh' => Auth::issue($u, 'refresh')]);
}, ACCOUNT_ROLES);

$router->post('/auth/refresh', function () {
    $p = Auth::verify((string)(Request::body()['refresh'] ?? ''));
    if (!$p || ($p['type'] ?? '') !== 'refresh') throw new HttpError('Please sign in again', 401);
    $u = DB::one('SELECT * FROM users WHERE id = ?', [(int)$p['uid']]);
    if (!$u || !$u['is_active'] || (int)$u['token_version'] !== (int)$p['tv']) throw new HttpError('Please sign in again', 401);
    Response::json(['access' => Auth::issue($u), 'refresh' => Auth::issue($u, 'refresh')]);
}, []);

$router->get('/me', fn() => Response::json(Auth::user() + ['file_token' => Auth::issue(Auth::user(), 'file'), 'company' => DB::one('SELECT name, address, gstin, pan, state_name, state_code, phone, email FROM company WHERE id = 1')]), ACCOUNT_ROLES);

// ── Header search: records of every kind the user may open ───────────────────
$router->get('/search', fn() => Response::json(\App\Ai\RecordFinder::everywhere(mb_substr((string)(Request::query('q') ?? ''), 0, 120))), QC_LORRY_ROLES + ['sales']);

// ── Dashboard ────────────────────────────────────────────────────────────────
$router->get('/dashboard', function () {
    // The figures over the dates chosen (default this month); balances, stock and counts are as of now.
    $from = V::date(['d' => Request::query('from')], 'd', false) ?? date('Y-m-01');
    $to = V::date(['d' => Request::query('to')], 'd', false) ?? date('Y-m-d');
    $money = Auth::seesMoney();
    // The party's side of each voucher of a base type in the dates: what the bill, payment or receipt was for.
    $party = fn(string $base) => "SELECT v.id, v.voucher_date AS d, l.id AS party_id, l.name AS party, abs(e.amount) AS amount
          FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = v.party_ledger_id
          JOIN ledgers l ON l.id = v.party_ledger_id WHERE t.base_type = '$base' AND v.status = 'active' AND v.voucher_date BETWEEN ? AND ?";
    $byDay = fn(string $sql) => DB::all("SELECT d, SUM(amount) AS total FROM ($sql) x GROUP BY d ORDER BY d", [$from, $to]);
    $top = fn(string $sql) => DB::all("SELECT party_id AS id, party AS name, SUM(amount) AS total, COUNT(*) AS n FROM ($sql) x GROUP BY party_id, party ORDER BY total DESC LIMIT 7", [$from, $to]);
    $sum = fn(string $sql) => DB::one("SELECT COALESCE(SUM(amount),0) AS total, COUNT(*) AS n FROM ($sql) x", [$from, $to]);

    $out = [
        'from' => $from, 'to' => $to,
        'received' => DB::one("SELECT COUNT(*) AS n, COALESCE(SUM(theni_net_kg),0) AS kg, COALESCE(SUM(shortage_kg),0) AS short_kg FROM loads
                                WHERE theni_net_kg IS NOT NULL AND COALESCE(theni_at, created_at)::date BETWEEN ? AND ?", [$from, $to]),
        'received_by_day' => DB::all("SELECT COALESCE(theni_at, created_at)::date AS d, SUM(theni_net_kg) AS total FROM loads
                                       WHERE theni_net_kg IS NOT NULL AND COALESCE(theni_at, created_at)::date BETWEEN ? AND ? GROUP BY 1 ORDER BY 1", [$from, $to]),
        'milled' => DB::one("SELECT COUNT(*) AS n, COALESCE(SUM(input_kg),0) AS kg, COALESCE(SUM((SELECT kg FROM milling_outputs o WHERE o.batch_id = b.id AND o.output_kind = 'dal')),0) AS dal_kg
                              FROM milling_batches b WHERE status = 'done' AND ended_at::date BETWEEN ? AND ?", [$from, $to]),
        'stock' => Stock::visible()['totals'],
        'stock_by_item' => DB::all("SELECT i.id, i.name, SUM(b.kg) AS total FROM stock_balances b JOIN stock_items i ON i.id = b.item_id
                                     WHERE b.kg > 0 GROUP BY i.id, i.name ORDER BY total DESC LIMIT 7"),
        'counts' => [
            'needs_you' => $money ? (int)(DataSets::needsYouFor()['count'] ?? 0) : null,
            'open_deals' => (int)DB::value("SELECT COUNT(*) FROM purchase_orders WHERE status = 'open'"),
            'draft_deals' => (int)DB::value("SELECT COUNT(*) FROM purchase_orders WHERE status = 'draft'"),
            'lorries_waiting' => (int)DB::value("SELECT COUNT(*) FROM loads WHERE status IN ('arriving','reading','accepted')"),
            'milling_running' => (int)DB::value("SELECT COUNT(*) FROM milling_batches WHERE status = 'running'"),
            'bank_unmatched' => $money ? (int)DB::value("SELECT COUNT(*) FROM bank_lines WHERE status IN ('unmatched','suggested')") : null,
        ],
        'recent_lorries' => DB::all("SELECT ld.id, ld.vehicle_no, ld.status, ld.theni_net_kg, p.ref_no, l.name AS party FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id
                                      JOIN ledgers l ON l.id = p.party_ledger_id ORDER BY ld.id DESC LIMIT 6"),
        'wallet' => Auth::is('owner') ? Wallet::state() : null,
    ];
    if ($money) {
        $dues = \App\Domain\Sales::dues();
        $owing = [];
        foreach ($dues as $d) {
            $owing[$d['ledger_id']] ??= ['id' => $d['ledger_id'], 'name' => $d['party'], 'balance' => 0, 'bills' => 0];
            $owing[$d['ledger_id']]['balance'] += (float)$d['pending']; $owing[$d['ledger_id']]['bills']++;
        }
        usort($owing, fn($a, $b) => $b['balance'] <=> $a['balance']);
        $expense = "SELECT v.id, v.voucher_date AS d, el.name AS head, e.amount FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                     JOIN voucher_entries e ON e.voucher_id = v.id AND e.amount > 0 JOIN ledgers el ON el.id = e.ledger_id
                    WHERE t.base_type = 'Payment' AND v.party_ledger_id IS NULL AND v.status = 'active' AND v.voucher_date BETWEEN ? AND ?";
        $out += [
            'purchases' => $sum($party('Purchase')), 'purchases_by_day' => $byDay($party('Purchase')), 'top_suppliers' => $top($party('Purchase')),
            'sales' => $sum($party('Sales')), 'sales_by_day' => $byDay($party('Sales')), 'top_buyers' => $top($party('Sales')),
            'collected' => $sum($party('Receipt')), 'paid_suppliers' => $sum($party('Payment')),
            'expenses' => DB::one("SELECT COALESCE(SUM(amount),0) AS total, COUNT(*) AS n FROM ($expense) x", [$from, $to]),
            'expenses_by_head' => DB::all("SELECT head AS name, SUM(amount) AS total FROM ($expense) x GROUP BY head ORDER BY total DESC LIMIT 7", [$from, $to]),
            'to_collect' => ['total' => array_sum(array_map(fn($d) => (float)$d['pending'], $dues)), 'bills' => count($dues),
                             'overdue' => count(array_filter($dues, fn($d) => ($d['days_overdue'] ?? 0) > 0))],
            'owing' => array_slice($owing, 0, 7),
            'payable' => (float)DB::value("SELECT COALESCE(-SUM(b.balance),0) FROM ledger_balances b JOIN ledgers l ON l.id = b.ledger_id JOIN ledger_groups g ON g.id = l.group_id
                                            WHERE g.name = 'Sundry Creditors' AND b.balance < 0"),
            'recent_invoices' => DB::all("SELECT v.id, v.voucher_no, v.voucher_date, v.status, l.name AS party, e.amount AS total FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                                           LEFT JOIN ledgers l ON l.id = v.party_ledger_id LEFT JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = v.party_ledger_id
                                          WHERE t.base_type = 'Sales' ORDER BY v.voucher_date DESC, v.id DESC LIMIT 6"),
        ];
    }
    Response::json($out);
});

// ── Masters (Tally terms) ────────────────────────────────────────────────────
$router->get('/masters/ledgers', function () {
    $group = Request::query('group'); $q = Request::query('q', '');
    // Mill and store staff pick parties by name; commercial identifiers and balances stay restricted to money roles.
    if (Auth::seesMoney()) {
        Response::json(DB::all("SELECT l.id, l.name, l.place, l.party_name, g.name AS group_name, l.gstin, l.pan, l.phone, l.is_broker, COALESCE(b.balance,0) AS balance
                                  FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id LEFT JOIN ledger_balances b ON b.ledger_id = l.id
                                 WHERE l.is_active AND (?::text IS NULL OR g.name = ?::text) AND (?::text = '' OR l.name ILIKE '%' || ? || '%')
                                 ORDER BY l.name LIMIT 500", [$group, $group, $q, $q]));
        return;
    }
    Response::json(DB::all("SELECT l.id, l.name, l.place, l.party_name, g.name AS group_name, l.is_broker
                              FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                             WHERE l.is_active AND (?::text IS NULL OR g.name = ?::text) AND (?::text = '' OR l.name ILIKE '%' || ? || '%')
                             ORDER BY l.name LIMIT 500", [$group, $group, $q, $q]));
});
$router->post('/masters/ledgers', fn() => Response::json(Ledgers::create(Request::body()), 201), MONEY);
$router->get('/masters/ledger-groups', fn() => Response::json(DB::all('SELECT id, name, nature FROM ledger_groups ORDER BY name')));
$router->get('/masters/items', fn() => Response::json(DB::all('SELECT i.*, u.symbol AS unit FROM stock_items i JOIN units u ON u.id = i.unit_id WHERE i.is_active ORDER BY i.kind, i.name')));
$router->post('/masters/items', function () {
    $in = Request::body();
    $id = DB::insert('stock_items', ['name' => V::str($in, 'name', true, 120), 'kind' => V::oneOf($in, 'kind', ['raw', 'finished', 'byproduct', 'packing', 'trading']),
        'commodity' => V::str($in, 'commodity', true, 40), 'grade' => V::str($in, 'grade', false, 40), 'brand' => V::str($in, 'brand', false, 40),
        'pack_kg' => V::num($in, 'pack_kg', false, 0), 'unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'Bag'"),
        'alt_unit_id' => DB::value("SELECT id FROM units WHERE symbol = 'kgs'"), 'hsn' => V::str($in, 'hsn', false, 10), 'gst_rate' => V::num($in, 'gst_rate', false, 0) ?? 0]);
    Audit::log('create', 'stock_item', $id, null, $in);
    Response::json(DB::one('SELECT * FROM stock_items WHERE id = ?', [$id]), 201);
}, ['manager']);
// One stock item: where it sits now and every movement in and out.
$router->get('/masters/items/{id}', function ($p) {
    $id = (int)$p['id'];
    $item = DB::one('SELECT i.*, u.symbol AS unit FROM stock_items i JOIN units u ON u.id = i.unit_id WHERE i.id = ?', [$id]) ?? throw new HttpError('Not found', 404);
    $bal = DB::all('SELECT g.name AS godown, b.state, b.bags, b.kg, b.value FROM stock_balances b JOIN godowns g ON g.id = b.godown_id
                     WHERE b.item_id = ? AND b.kg <> 0 ORDER BY g.name, b.state', [$id]);
    $moves = DB::all("SELECT m.id, v.id AS voucher_id, v.voucher_date, t.name AS type, v.voucher_no, v.narration, g.name AS godown, m.state, m.direction,
                             m.bags, m.kg, m.rate_per_kg, m.value
                        FROM stock_moves m JOIN vouchers v ON v.id = m.voucher_id JOIN voucher_types t ON t.id = v.voucher_type_id JOIN godowns g ON g.id = m.godown_id
                       WHERE m.item_id = ? AND v.status = 'active' ORDER BY v.voucher_date DESC, m.id DESC LIMIT 300", [$id]);
    if (!Auth::seesMoney()) {
        foreach ($bal as &$b) $b['value'] = null;
        unset($b);
        foreach ($moves as &$m) { $m['value'] = null; $m['rate_per_kg'] = null; }
        unset($m);
    }
    Response::json(['item' => $item, 'balances' => $bal, 'moves' => $moves]);
});
$router->get('/masters/godowns', fn() => Response::json(DB::all('SELECT * FROM godowns WHERE is_active ORDER BY name')));
$router->get('/masters/voucher-types', fn() => Response::json(DB::all('SELECT * FROM voucher_types WHERE is_active ORDER BY name')));

// ── Purchase deals and lorries ───────────────────────────────────────────────
$router->get('/purchase/deals/{id}/adjustments', fn($p) => Response::json(PurchaseAdjustments::listForPo((int)$p['id'])), ['manager']);
$router->post('/purchase/deals/{id}/adjustments', fn($p) => Response::json(
    PurchaseAdjustments::create(['po_id' => (int)$p['id']] + Request::body(), Auth::user()), 201), ['manager']);
$router->post('/purchase/adjustments/{id}/cancel', fn($p) => Response::json(
    PurchaseAdjustments::cancel((int)$p['id'], Auth::user(), V::str(Request::body(), 'reason'))), ['manager']);
$router->get('/purchase/suppliers/positions', fn() => Response::json(Settlement::listSupplierPositions()), MONEY);
$router->get('/purchase/suppliers/{id}/position', fn($p) => Response::json(Settlement::supplierPosition((int)$p['id'])), MONEY);
$router->get('/purchase/disputes', fn() => Response::json(SupplierDisputes::list(
    Request::query('party_ledger_id') ? (int)Request::query('party_ledger_id') : null, Request::query('status'))), MONEY);
$router->post('/purchase/disputes', fn() => Response::json(SupplierDisputes::create(Request::body(), Auth::user()), 201), ['manager']);
$router->post('/purchase/disputes/{id}/settle', fn($p) => Response::json(
    SupplierDisputes::settle((int)$p['id'], Request::body(), Auth::user())), ['manager']);
$router->post('/purchase/disputes/{id}/cancel', fn($p) => Response::json(
    SupplierDisputes::cancel((int)$p['id'], Auth::user(), V::str(Request::body(), 'reason'))), ['manager']);

$router->get('/purchase/deals', function () {
    $status = Request::query('status');
    $rows = DB::all("SELECT p.id, p.ref_no, p.order_date, p.status, p.source, l.name AS party, b.name AS broker, i.name AS item, p.qty_kg, p.rate_per_kg, p.rate_input, p.rate_unit,
                            p.payment_terms, p.delivery_place, p.cd_percent, pg.loads, pg.billed_kg, pg.received_kg, pg.short_kg, pg.billed_amount, p.last_activity_at,
                            pg.pending_loads, pg.pending_kg, pg.pending_amount,
                            (SELECT COUNT(*) FROM exceptions e WHERE e.po_id = p.id AND e.status = 'open') AS open_issues
                       FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id LEFT JOIN ledgers b ON b.id = p.broker_ledger_id
                       JOIN stock_items i ON i.id = p.item_id JOIN po_progress pg ON pg.po_id = p.id
                      WHERE (?::text IS NULL OR p.status = ?::text) ORDER BY p.ref_no DESC LIMIT 300", [$status, $status]);
    if (!Auth::seesMoney()) $rows = array_map([Purchase::class, 'withoutMoney'], $rows);
    Response::json($rows);
}, PURCHASE_ROLES);
$router->post('/purchase/deals', fn() => Response::json(Purchase::create(Request::body(), (string)(Request::body()['source'] ?? 'form')), 201), MONEY);
$router->get('/purchase/deals/{id}', fn($p) => Response::json(Purchase::get((int)$p['id'])), PURCHASE_ROLES);
$router->put('/purchase/deals/{id}', fn($p) => Response::json(Purchase::update((int)$p['id'], Request::body(), Request::body()['reason'] ?? null)), MONEY);
$router->post('/purchase/deals/{id}/short-close', fn($p) => Response::json(Purchase::shortClose((int)$p['id'], (string)(Request::body()['reason'] ?? ''))), OWNER);
$router->post('/purchase/deals/{id}/cancel-draft', fn($p) => Response::json(Purchase::cancelDraft((int)$p['id'], (string)(Request::body()['reason'] ?? ''), (string)(Request::body()['via'] ?? 'screen'))), OWNER);
$router->get('/purchase/deals/{id}/clearance', fn($p) => Response::json(Purchase::clearance((int)$p['id'])), MONEY);
$router->get('/purchase/deals/{id}/verification', fn($p) => Response::json(PurchaseVerification::read((int)$p['id'])), MONEY);
$router->put('/purchase/deals/{id}/checklist/{key}', fn($p) => Response::json(Purchase::setChecklist((int)$p['id'], $p['key'],
    V::oneOf(Request::body(), 'status', ['ok', 'issue', 'na']))), MONEY);
$router->post('/purchase/deals/{id}/checklist/confirm', fn($p) => Response::json(Purchase::setChecklist((int)$p['id'], null, null)), MONEY);
$router->get('/purchase/deals/open-for/{ledger_id}', fn($p) => Response::json(Settlement::openFor((int)$p['ledger_id'])), MONEY);
$router->post('/purchase/deals/{id}/payment-review', fn($p) => Response::json(Settlement::paymentReview((int)$p['id'], Request::body())), MONEY);
$router->get('/purchase/deals/{id}/delivery-schedule', fn($p) => Response::json(PurchaseDeliverySchedule::options((int)$p['id'])), MONEY);
$router->post('/purchase/deals/{id}/delivery-schedule', fn($p) => Response::json(
    PurchaseDeliverySchedule::addPlans((int)$p['id'], Request::body()['delivery_plans'] ?? null), 201), MONEY);
$router->put('/purchase/deals/{id}/delivery-schedule/{plan}', fn($p) => Response::json(
    PurchaseDeliverySchedule::edit((int)$p['id'], (int)$p['plan'], Request::body())), MONEY);
$router->post('/purchase/deals/{id}/delivery-schedule/{plan}/link', fn($p) => Response::json(
    PurchaseDeliverySchedule::link((int)$p['id'], (int)$p['plan'], Request::body())), MONEY);
$router->post('/purchase/deals/{id}/delivery-schedule/{plan}/dismiss', fn($p) => Response::json(
    PurchaseDeliverySchedule::dismiss((int)$p['id'], (int)$p['plan'], Request::body())), OWNER);
$router->get('/purchase/deals/{id}/settlement', fn($p) => Response::json(['chart' => Settlement::get((int)$p['id'])]), MONEY);
$router->post('/purchase/deals/{id}/settlement/build', fn($p) => Response::json(['chart' => Settlement::build((int)$p['id'])]), OWNER);
$router->put('/purchase/deals/{id}/settlement/lines/{line_id}', fn($p) => Response::json(['chart' => Settlement::editLine((int)$p['id'], (int)$p['line_id'], Request::body())]), OWNER);
$router->post('/purchase/deals/{id}/settlement/approve', fn($p) => Response::json(['chart' => Settlement::approve((int)$p['id'])]), OWNER);
$router->post('/purchase/deals/{id}/settlement/cancel', function ($p) {
    Settlement::cancel((int)$p['id'], V::str(Request::body(), 'reason'));
    Response::json(['ok' => true]);
}, OWNER);
$router->post('/purchase/deals/{id}/loads', fn($p) => Response::json(Loads::create((int)$p['id'], Request::body()), 201), PURCHASE_ROLES);

$router->get('/purchase/lorries', function () {
    $money = Auth::seesMoney();
    $rows = DB::all("SELECT ld.id, ld.load_no, ld.vehicle_no, ld.status, ld.bags, ld.origin_net_kg, ld.theni_net_kg, ld.shortage_kg, ld.bill_no,
            ld.created_at, ld.scanner_status, ld.lorry_sequence_of_day, ld.operator_user_id,
            COALESCE(v.watchlisted, false) AS watchlisted,
            COALESCE((SELECT q.status FROM qc_reports q WHERE q.load_id = ld.id ORDER BY q.id DESC LIMIT 1), 'pending') AS qc_status,
            op.name AS operator_name,
            p.ref_no, p.id AS po_id, l.name AS party,
            (SELECT COUNT(*) FROM documents d WHERE d.load_id = ld.id AND d.evidence_superseded_at IS NULL
                AND (?::boolean OR NOT (d.doc_type = ANY(?::text[])))) AS docs,
            (SELECT COUNT(*) FROM cross_checks c WHERE c.load_id = ld.id AND c.result IN ('mismatch')
                AND (?::boolean OR c.check_key <> 'rate')) AS mismatches
       FROM loads ld
       JOIN purchase_orders p ON p.id = ld.po_id
       JOIN ledgers l ON l.id = p.party_ledger_id
       LEFT JOIN vehicles v ON v.regn_no = ld.vehicle_no
       LEFT JOIN users op ON op.id = ld.operator_user_id
      ORDER BY ld.id DESC LIMIT 300", [$money ? 'true' : 'false', DB::arr(Documents::COMMERCIAL_TYPES), $money ? 'true' : 'false']);
    if (!$money) {
        $rows = array_map([Purchase::class, 'withoutMoney'], $rows);
        if ((Auth::user()['role'] ?? '') === 'qc') {
            foreach ($rows as &$r) unset($r['bill_no']);
        }
    }
    Response::json($rows);
}, QC_LORRY_ROLES);
$router->get('/purchase/lorries/{id}', fn($p) => Response::json(Loads::get((int)$p['id'])), QC_LORRY_ROLES);
$router->put('/purchase/lorries/{id}', fn($p) => Response::json(Loads::update((int)$p['id'], Request::body())), PURCHASE_ROLES);
$router->post('/purchase/lorries/{id}/check', fn($p) => Response::json(Loads::crossCheck((int)$p['id'])), PURCHASE_ROLES);
$router->post('/purchase/lorries/{id}/post', fn($p) => Response::json(Loads::post((int)$p['id'])), MONEY);
$router->post('/purchase/lorries/{id}/approve', fn($p) => Response::json(Loads::approve((int)$p['id'], (string)(Request::body()['reason'] ?? ''))), OWNER);
$router->post('/purchase/lorries/{id}/cancel-posting', fn($p) => Response::json(Loads::cancelPosting((int)$p['id'], (string)(Request::body()['reason'] ?? ''))), OWNER);

// ── Quality Control (qc), Problem Box, Watchlist, Scanner, Weight Variance ──
$router->get('/purchase/qc/queue', fn() => Response::json(QualityControl::queue()), ['qc', 'mill', 'manager']);
$router->get('/purchase/lorries/{id}/qc-report', fn($p) => Response::json(QualityControl::getForLoad((int)$p['id'])), ['qc', 'mill', 'manager']);
$router->post('/purchase/lorries/{id}/qc-report', fn($p) => Response::json(QualityControl::submit((int)$p['id'], Request::body(), (string)(Request::body()['via'] ?? 'screen')), 201), ['qc', 'mill', 'manager']);
$router->get('/purchase/lorry-incidents', fn() => Response::json(LorryControls::listIncidents([
    'vehicle_no' => Request::query('vehicle_no'),
    'load_id' => Request::query('load_id'),
    'owner_action' => Request::query('owner_action'),
])), ['manager', 'mill', 'store', 'qc']);
$router->post('/purchase/lorry-incidents', fn() => Response::json(LorryControls::reportIncident(Request::body(), Auth::user(), (string)(Request::body()['via'] ?? 'screen')), 201), ['manager', 'mill', 'store', 'qc']);
$router->post('/purchase/lorry-incidents/{id}/decide', fn($p) => Response::json(LorryControls::decideIncident((int)$p['id'], Request::body(), Auth::user(), (string)(Request::body()['via'] ?? 'screen'))), OWNER);
$router->get('/purchase/watchlist', fn() => Response::json(LorryControls::listWatchlist()), ['manager', 'mill', 'store']);
$router->post('/purchase/watchlist/clear', fn() => Response::json(LorryControls::clearWatchlist((string)(Request::body()['vehicle_no'] ?? ''), Auth::user(), (string)(Request::body()['via'] ?? 'screen'))), OWNER);
$router->post('/purchase/lorries/{id}/scanner-check', fn($p) => Response::json(LorryControls::recordScannerCheck((int)$p['id'], Request::body(), Auth::user(), (string)(Request::body()['via'] ?? 'screen'))), PURCHASE_ROLES);
$router->post('/purchase/lorries/{id}/weights', fn($p) => Response::json(LorryControls::recordWeights((int)$p['id'], Request::body(), Auth::user(), (string)(Request::body()['via'] ?? 'screen'))), PURCHASE_ROLES);
$router->post('/purchase/lorries/{id}/weight-explanation', fn($p) => Response::json(LorryControls::recordWeightExplanation((int)$p['id'], Request::body(), Auth::user(), (string)(Request::body()['via'] ?? 'screen'))), PURCHASE_ROLES);
$router->put('/purchase/lorries/{id}/operator', fn($p) => Response::json(LorryControls::assignOperator((int)$p['id'], Request::body())), ['manager', 'mill', 'store']);
$router->get('/purchase/operators', fn() => Response::json(DB::all("SELECT id, name, role FROM users WHERE is_active AND role IN ('mill', 'store', 'manager', 'owner') ORDER BY name")), ['manager', 'mill', 'store']);

$router->get('/exceptions', fn() => Response::json(Claims::board(DataSets::needsYouFor())));
$router->get('/exceptions/{id}/history', fn($p) => Response::json(Claims::history((int)$p['id'])), MONEY);
$router->post('/exceptions/{id}/defer', function ($p) {
    $in = Request::body();
    Response::json(Claims::defer((int)$p['id'], V::date($in, 'follow_up_on'), V::str($in, 'note')));
}, MONEY);
$router->post('/exceptions/{id}/reopen', fn($p) => Response::json(Claims::reopen((int)$p['id'], V::str(Request::body(), 'reason'))), OWNER);
$router->post('/exceptions/{id}/note', fn($p) => Response::json(Claims::reply((int)$p['id'], V::str(Request::body(), 'note', true, 3000))), MONEY);
$router->post('/exceptions/{id}/letter/draft', fn($p) => Response::json(Claims::draftLetter((int)$p['id'])), MONEY);
$router->put('/exceptions/{id}/letter/draft', fn($p) => Response::json(Claims::draftLetter((int)$p['id'], V::str(Request::body(), 'text', true, 12000))), OWNER);
$router->post('/exceptions/{id}/letter/send', function ($p) {
    $in = Request::body();
    Response::json(Claims::sendLetter((int)$p['id'], V::int($in, 'draft_id'), V::str($in, 'expected_supplier_email', false, 254)));
}, OWNER);
$router->get('/exceptions/{id}/letter/pdf', function ($p) {
    $id = (int)$p['id'];
    $pdf = Claims::letterPdf($id);
    header('Content-Type: application/pdf');
    header("Content-Disposition: attachment; filename=\"claim-letter-$id.pdf\"");
    header('Cache-Control: private, no-store');
    echo $pdf;
}, MONEY);
$router->get('/purchase/checklist', fn() => Response::json(PurchaseChecklist::read()), MONEY);
$router->get('/purchase/insights', fn() => Response::json(PurchaseInsights::summary(
    Request::query('month') ?? (new \DateTimeImmutable('first day of next month'))->format('Y-m'))), MONEY);
$router->get('/purchase/stock-exceptions/{id}/trail', fn($p) => Response::json(PurchaseInsights::stockTrail((int)$p['id'], [
    'item_id' => Request::query('item_id'), 'godown_id' => Request::query('godown_id'), 'state' => Request::query('state'),
])), MONEY);
$router->post('/purchase/stock-exceptions/{id}/resolve', fn($p) => Response::json(PurchaseInsights::resolveStock((int)$p['id'], Request::body())), OWNER);
$router->post('/purchase/lorries/{id}/quality-review', fn($p) => Response::json(Claims::reviewArrival((int)$p['id'], Request::body())), MONEY);
$router->get('/purchase/lorries/{id}/plan', fn($p) => Response::json(PurchaseChecklist::plan((int)$p['id'])), PURCHASE_ROLES);
$router->post('/purchase/lorries/{id}/evidence', fn($p) => Response::json(LoadEvidence::change((int)$p['id'], Request::body())), PURCHASE_ROLES);
$router->put('/purchase/lorries/{id}/plan', fn($p) => Response::json(PurchasePlanning::save((int)$p['id'], Request::body())), PURCHASE_ROLES);
$router->post('/purchase/lorries/{id}/plan/snooze', function ($p) {
    $days = V::int(Request::body(), 'days', false, 1, 30) ?? 1;
    Response::json(PurchasePlanning::snooze((int)$p['id'], $days));
}, PURCHASE_ROLES);
$router->post('/purchase/lorries/{id}/plan/complete', fn($p) => Response::json(PurchasePlanning::complete((int)$p['id'])), PURCHASE_ROLES);
$router->get('/agent/purchase-rules', fn() => Response::json(PurchaseRules::all()), OWNER);
$router->post('/agent/purchase-rules', fn() => Response::json(PurchaseRules::save(Request::body()), 201), OWNER);
$router->put('/agent/purchase-rules/{id}', fn($p) => Response::json(PurchaseRules::save(Request::body(), (int)$p['id'])), OWNER);
$router->get('/purchase/lorries/{id}/material-report', function ($p) {
    $id = (int)$p['id'];
    $email = DB::value('SELECT s.email FROM loads l JOIN purchase_orders p ON p.id = l.po_id JOIN ledgers s ON s.id = p.party_ledger_id WHERE l.id = ?', [$id]);
    Response::json(['report' => Claims::materialReport($id), 'supplier_email' => trim((string)$email) ?: null]);
}, MONEY);
$router->post('/purchase/lorries/{id}/quality-claim', fn($p) => Response::json(Claims::raiseQuality((int)$p['id'], Request::body()), 201), MONEY);
$router->get('/claim-debit-notes/{id}', function ($p) {
    $id = (int)$p['id'];
    $pdf = Claims::debitNotePdf($id, Request::query('token'));
    header('Content-Type: application/pdf');
    header("Content-Disposition: attachment; filename=\"debit-note-$id.pdf\"");
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    echo $pdf;
}, []);
$router->post('/exceptions/{id}/decide', function ($p) {
    $in = Request::body();
    Response::json(Loads::decide((int)$p['id'], (string)($in['decision'] ?? ''), $in['alter'] ?? null, $in['note'] ?? null));
}, MONEY);

// ── Documents ────────────────────────────────────────────────────────────────
$router->post('/documents', function () {
    if (empty($_FILES['file'])) {
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 100 * 1024 * 1024) throw new HttpError('Choose audio up to 100 MB, video up to 25 MB, or a photo or PDF up to 15 MB.', 413);
        throw new HttpError('Choose a file to upload.', 422);
    }
    if (array_key_exists('session_id', $_POST)) {
        Response::json(LiveVoice::uploadEvidence($_FILES['file'], $_POST), 201);
    }
    $load = isset($_POST['load_id']) && $_POST['load_id'] !== '' ? (int)$_POST['load_id'] : null;
    $po = isset($_POST['po_id']) && $_POST['po_id'] !== '' ? (int)$_POST['po_id'] : null;
    $manualMode = ($_POST['manual_mode'] ?? '') === '1';
    if (!$manualMode && isset($_POST['conversation_id']) && ctype_digit((string)$_POST['conversation_id'])) {
        $manualMode = DB::value('SELECT approval_mode FROM ai_conversations WHERE id = ? AND user_id = ?',
            [(int)$_POST['conversation_id'], Auth::id()]) === 'manual';
    }
    $docType = V::str($_POST, 'doc_type', false, 40);
    $meta = array_filter([
        'lat' => $_POST['lat'] ?? null,
        'lng' => $_POST['lng'] ?? null,
        'captured_at' => $_POST['captured_at'] ?? null,
        'place' => $_POST['place'] ?? null,
        'plate' => $_POST['plate'] ?? null,
    ], fn($v) => $v !== null && $v !== '');
    Response::json(Documents::upload($_FILES['file'], $load, $po, (string)($_POST['source'] ?? 'upload'),
        V::str($_POST, 'category', false, 30), ($_POST['send_once'] ?? '') === '1', null, $manualMode, $docType, $meta), 201);
}, QC_LORRY_ROLES);
$router->get('/documents/reading-mode', fn() => Response::json(['mode' => DocumentPrivacy::settings()['mode']]), QC_LORRY_ROLES);
$router->get('/documents/draft-options', fn() => Response::json(Drafts::options()), MONEY);
$router->post('/documents/draft-duplicates', function () {
    $rows = Request::body()['rows'] ?? [];
    if (!is_array($rows)) throw new HttpError('Choose register rows to check for duplicates.', 422);
    Response::json(array_map(fn($row) => is_array($row) ? Drafts::duplicate($row) : null, $rows));
}, MONEY);
$router->get('/documents', function () {
    $kind = Request::query('kind') ?? '';
    $money = Auth::seesMoney();
    if (!$money && $kind === 'purchase_register') {
        throw new HttpError('Ask the accounts team to view purchase registers.', 403);
    }
    $commercialTypes = DB::arr(Documents::COMMERCIAL_TYPES);
    $commercialCats = DB::arr(Documents::COMMERCIAL_CATEGORIES);
    Response::json(DB::all("SELECT d.id, d.doc_type, d.original_name, d.mime, d.status, d.source, d.created_at, d.load_id,
            d.page_no, d.upload_category, ld.vehicle_no, p.ref_no
            FROM documents d LEFT JOIN loads ld ON ld.id = d.load_id LEFT JOIN purchase_orders p ON p.id = COALESCE(d.po_id, ld.po_id)
            WHERE CASE WHEN ? = 'purchase_register' THEN (d.doc_type = 'purchase_register' OR d.upload_category = 'purchase_register')
                       ELSE d.parent_id IS NULL AND d.doc_type IS DISTINCT FROM 'bank_statement' END
                AND (?::boolean OR (
                    NOT (d.doc_type = ANY(?::text[]))
                    AND (d.upload_category IS NULL OR NOT (d.upload_category = ANY(?::text[])))
                    AND NOT EXISTS (
                        SELECT 1 FROM documents x
                        WHERE (x.parent_id = d.id OR (x.sha256 = d.sha256 AND x.file_path = d.file_path))
                          AND (x.doc_type = ANY(?::text[]) OR x.upload_category = ANY(?::text[]))
                    )
                ))
            ORDER BY d.id DESC LIMIT 100", [$kind, $money ? 'true' : 'false', $commercialTypes, $commercialCats, $commercialTypes, $commercialCats]));
}, QC_LORRY_ROLES);
$router->get('/documents/unmatched', fn() => Response::json(Documents::unmatched()), PURCHASE_ROLES);
$router->get('/documents/{id}', fn($p) => Response::json(Documents::get((int)$p['id'], true)), QC_LORRY_ROLES);
$router->post('/documents/{id}/assign', function ($p) {
    $in = Request::body();
    Response::json(Documents::assign((int)$p['id'], V::int($in, 'po_id'), V::int($in, 'load_id', false)));
}, PURCHASE_ROLES);
$router->post('/documents/{id}/read', fn($p) => Response::json(Documents::read((int)$p['id'],
    V::str(Request::body(), 'category', false, 30), (Request::body()['send_once'] ?? false) === true)), PURCHASE_ROLES);
$router->post('/documents/{id}/transcribe', fn($p) => Response::json(Documents::transcribe((int)$p['id'])), PURCHASE_ROLES);
$router->post('/documents/{id}/deal-review', fn($p) => Response::json(Drafts::fromDocument((int)$p['id'])), MONEY);
$router->post('/documents/{id}/draft-deals', function ($p) {
    $rows = Request::body()['rows'] ?? null;
    if (!is_array($rows)) throw new HttpError('Select the rows to save as draft deals.', 422);
    Response::json(Drafts::save((int)$p['id'], $rows), 201);
}, MONEY);
$router->get('/documents/{id}/file', function ($p) {
    [$abs, $mime, $name] = Documents::path((int)$p['id']);
    if (!is_file($abs)) throw new HttpError('File missing', 404);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . preg_replace('/[^\w.\-]/', '_', (string)$name) . '"');
    header('Cache-Control: private, max-age=3600');
    readfile($abs);
    exit;
}, QC_LORRY_ROLES);

// ── Stock and milling ────────────────────────────────────────────────────────
$router->get('/stock', function () {
    // Quantities for everyone, values for money roles only.
    Response::json(Stock::visible(Request::query('all') === '1'));
});
$router->get('/stock/items/{id}/ledger', function ($p) {
    Response::json(Stock::itemLedger((int)$p['id'],
        V::int(['godown_id' => Request::query('godown_id')], 'godown_id', false),
        V::date(['from' => Request::query('from')], 'from', false),
        V::date(['to' => Request::query('to')], 'to', false)));
});
$router->get('/stock/counts', fn() => Response::json(StockCounts::list()));
$router->get('/stock/counts/book/{godown}', fn($p) => Response::json(StockCounts::book((int)$p['godown'])));
$router->get('/stock/counts/{id}', fn($p) => Response::json(StockCounts::detail((int)$p['id'])));
$router->post('/stock/counts', fn() => Response::json(StockCounts::create(Request::body()), 201), PURCHASE_ROLES);
$router->post('/stock/counts/{id}/approve', fn($p) => Response::json(StockCounts::approve((int)$p['id'], Request::body())), OWNER);
$router->post('/stock/counts/{id}/cancel', fn($p) => Response::json(StockCounts::cancel((int)$p['id'])), PURCHASE_ROLES);
$router->get('/stock/lots', fn() => Response::json(Stock::millingSources()));
$millingForRole = function (array $batch): array {
    if (!Auth::seesMoney()) unset($batch['expense_value'], $batch['cost_per_kg_dal']);
    return $batch;
};
$router->get('/stock/milling', fn() => Response::json(array_map($millingForRole, DB::all(
    'SELECT b.*, i.name AS item, (SELECT json_agg(o) FROM milling_outputs o WHERE o.batch_id = b.id) AS outputs
       FROM milling_batches b JOIN stock_items i ON i.id = b.input_item_id ORDER BY b.id DESC LIMIT 50'))));
// One milling batch: input, outturn against the standard, the lorries milled and its vouchers.
$router->get('/stock/milling/{id}', function ($p) use ($millingForRole) {
    $id = (int)$p['id'];
    $b = DB::one('SELECT b.*, i.name AS item, g.name AS godown, u.name AS started_by FROM milling_batches b JOIN stock_items i ON i.id = b.input_item_id
                   LEFT JOIN godowns g ON g.id = b.input_godown_id LEFT JOIN users u ON u.id = b.created_by WHERE b.id = ?', [$id]) ?? throw new HttpError('Not found', 404);
    $b['outputs'] = DB::all('SELECT y.output_kind, y.label, y.pct, y.tolerance_pct, o.kg, i.name AS item FROM yield_standards y
                              LEFT JOIN milling_outputs o ON o.output_kind = y.output_kind AND o.batch_id = ? LEFT JOIN stock_items i ON i.id = COALESCE(o.item_id, y.item_id)
                             ORDER BY y.pct DESC', [$id]);
    $b['loads'] = DB::all('SELECT ld.id, ld.load_no, ld.vehicle_no, p.ref_no, p.id AS po_id, l.name AS party,
                                 bl.kg, bl.outturn_min, bl.outturn_max, bl.expected_pct, i.name AS item, g.name AS godown
                            FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id JOIN ledgers l ON l.id = p.party_ledger_id
                            LEFT JOIN milling_batch_lots bl ON bl.load_id = ld.id AND bl.batch_id = ?
                            LEFT JOIN stock_moves m ON m.load_id = ld.id AND m.voucher_id = ? AND m.state = \'raw\' AND m.direction = -1
                            LEFT JOIN stock_items i ON i.id = m.item_id LEFT JOIN godowns g ON g.id = m.godown_id
                           WHERE ld.id = ANY(?::bigint[]) ORDER BY ld.id', [$id, $b['issue_voucher_id'], $b['load_ids']]);
    $b['vouchers'] = DB::all('SELECT v.id, v.voucher_no, v.voucher_date, t.name AS type, v.status FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                               WHERE v.id IN (?, ?) ORDER BY v.id', [$b['issue_voucher_id'] ?? 0, $b['output_voucher_id'] ?? 0]);
    Response::json($millingForRole($b));
});
$router->post('/stock/milling', fn() => Response::json($millingForRole(Stock::startMilling(Request::body())), 201), ['manager', 'mill']);
$router->get('/stock/milling/{id}/yield-proposal', fn($p) => Response::json(Stock::yieldProposal((int)$p['id'])), ['manager', 'mill', 'accountant', 'store']);
$router->post('/stock/milling/{id}/snooze', function ($p) {
    $hours = V::int(Request::body(), 'hours', false, 1, 72) ?? 6;
    Response::json(Stock::snoozeMillingReady((int)$p['id'], $hours, Auth::user()));
}, ['manager', 'mill']);
$router->post('/stock/milling/{id}/finish', function ($p) use ($millingForRole) {
    $body = Request::body();
    $options = array_intersect_key($body, array_flip(['total_loss_approved', 'loss_reason']));
    $result = Stock::finishMilling((int)$p['id'], (array)($body['outputs'] ?? []), 'screen', $options);
    $result['batch'] = $millingForRole($result['batch']);
    Response::json($result);
}, ['manager', 'mill']);
$router->post('/stock/milling/{id}/cancel', function ($p) use ($millingForRole) {
    $reason = (string)(Request::body()['reason'] ?? '');
    Response::json($millingForRole(Stock::cancelMillingBatch((int)$p['id'], $reason)));
}, MONEY);
$router->post('/stock/repack', function () {
    $in = Request::body();
    Response::json(Stock::repack(V::int($in, 'from_item_id'), V::num($in, 'from_bags', true, 0.01), V::int($in, 'to_item_id')), 201);
}, ['manager', 'mill', 'store']);
$router->get('/yield-standards', fn() => Response::json(DB::all('SELECT y.*, i.name AS item FROM yield_standards y LEFT JOIN stock_items i ON i.id = y.item_id ORDER BY pct DESC')));

// ── Accounts ─────────────────────────────────────────────────────────────────
$router->get('/vouchers', function () {
    $from = Request::query('from', date('Y-m-01')); $to = Request::query('to', date('Y-m-d'));
    Response::json(DB::all("SELECT v.id, v.voucher_no, v.voucher_date, t.name AS type, t.base_type, l.name AS party, v.narration, v.status, v.via,
                                   (SELECT SUM(e.amount) FROM voucher_entries e WHERE e.voucher_id = v.id AND e.amount > 0) AS amount
                              FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id LEFT JOIN ledgers l ON l.id = v.party_ledger_id
                             WHERE v.voucher_date BETWEEN ? AND ? ORDER BY v.voucher_date DESC, v.id DESC LIMIT 500", [$from, $to]));
}, MONEY);
$router->get('/vouchers/{id}', function ($p) {
    $v = DB::one('SELECT v.*, t.name AS type, t.base_type, l.name AS party, l.gstin AS party_gstin, l.address AS party_address, l.state_name AS party_state, l.email AS party_email,
                        p.ref_no, d.order_id AS dispatch_order_id, d.stock_voucher_id AS delivery_note_id
                    FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id LEFT JOIN ledgers l ON l.id = v.party_ledger_id
                    LEFT JOIN purchase_orders p ON p.id = v.po_id LEFT JOIN dispatches d ON d.id = v.dispatch_id
                    WHERE v.id = ?', [(int)$p['id']]) ?? throw new HttpError('Not found', 404);
    $v['entries'] = DB::all('SELECT e.*, l.name AS ledger FROM voucher_entries e JOIN ledgers l ON l.id = e.ledger_id WHERE voucher_id = ? ORDER BY sort', [(int)$p['id']]);
    $v['moves'] = DB::all('SELECT m.*, i.name AS item, g.name AS godown FROM stock_moves m JOIN stock_items i ON i.id = m.item_id JOIN godowns g ON g.id = m.godown_id WHERE voucher_id = ?', [(int)$p['id']]);
    $v['lines'] = DB::all('SELECT s.*, i.name AS item, i.pack_kg FROM sales_lines s JOIN stock_items i ON i.id = s.item_id WHERE s.voucher_id = ? ORDER BY s.sort', [(int)$p['id']]);
    Response::json($v);
}, MONEY);
$router->post('/vouchers/{id}/email', function ($p) {
    $in = Request::body();
    Response::json(\App\Domain\VoucherMail::send((int)$p['id'], V::str($in, 'to', false, 120), V::str($in, 'delivery_key', false, 120)));
}, MONEY);
$router->get('/settings/email', function () {
    $r = DB::one('SELECT * FROM email_settings WHERE id = 1');
    Response::json(['smtp_host' => $r['smtp_host'], 'smtp_port' => (int)$r['smtp_port'], 'smtp_secure' => $r['smtp_secure'], 'smtp_user' => $r['smtp_user'],
        'has_password' => (bool)$r['smtp_pass_enc'], 'from_addr' => $r['from_addr'], 'from_name' => $r['from_name'], 'reply_to' => $r['reply_to'],
        'alert_emails' => DB::arrOut($r['alert_emails']), 'alert_kinds' => DB::arrOut($r['alert_kinds']), 'kinds' => \App\Core\Notify::KINDS,
        'configured' => \App\Core\Mailer::configured(), 'updated_at' => $r['updated_at']]);
}, OWNER);
$router->put('/settings/email', function () {
    $in = Request::body();
    $email = function (?string $v, string $what) { $v = trim((string)$v); if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) throw new HttpError("$what is not a valid email address", 422); return $v ?: null; };
    $host = V::str($in, 'smtp_host', false, 120);
    if ($host !== null && !preg_match('/^[A-Za-z0-9.-]+$/', $host)) throw new HttpError('Mail server should look like smtp.gmail.com', 422);
    $secure = (string)($in['smtp_secure'] ?? 'tls');
    if (!in_array($secure, ['ssl', 'tls', 'none'], true)) throw new HttpError('Security must be SSL, TLS or none', 422);
    $alerts = array_values(array_unique(array_filter(array_map(fn($e) => trim((string)$e), (array)($in['alert_emails'] ?? [])))));
    if (count($alerts) > 10) throw new HttpError('Up to 10 alert recipients', 422);
    foreach ($alerts as $a) $email($a, $a);
    $kinds = array_values(array_intersect((array)($in['alert_kinds'] ?? []), array_keys(\App\Core\Notify::KINDS)));
    $row = ['smtp_host' => $host, 'smtp_port' => (int)V::num($in, 'smtp_port', false, 1) ?: 587, 'smtp_secure' => $secure,
        'smtp_user' => V::str($in, 'smtp_user', false, 120), 'from_addr' => $email($in['from_addr'] ?? null, 'Send-from address'),
        'from_name' => V::str($in, 'from_name', false, 80) ?? 'Shri Amman Dhall Mill', 'reply_to' => $email($in['reply_to'] ?? null, 'Reply-to address'),
        'alert_emails' => DB::arr($alerts), 'alert_kinds' => DB::arr($kinds), 'updated_by' => Auth::id()];
    $pass = (string)($in['smtp_pass'] ?? '');
    $sql = 'UPDATE email_settings SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($row))) . ', updated_at = now()'
         . ($pass !== '' ? ', smtp_pass_enc = ?' : '') . (!empty($in['clear_password']) ? ', smtp_pass_enc = NULL' : '') . ' WHERE id = 1';
    DB::exec($sql, array_merge(array_values($row), $pass !== '' ? [\App\Core\Fmt::crypt($pass)] : []));
    Audit::log('update', 'email_settings', 1, null, array_diff_key($in, ['smtp_pass' => 1]) + ['password_changed' => $pass !== '']);
    Response::json(['ok' => true, 'configured' => \App\Core\Mailer::configured()]);
}, OWNER);
$router->get('/email/status', fn() => Response::json(['configured' => \App\Core\Mailer::configured(),
    'recent' => DB::all('SELECT id, to_addr, subject, kind, status, attempts, last_error, created_at, sent_at FROM email_outbox ORDER BY id DESC LIMIT 30')]), MONEY);
$router->post('/email/test', function () {
    $to = V::str(Request::body(), 'to', true, 120);
    Response::json(\App\Core\Mailer::queue($to, 'Test email from Shri Amman Dhall Mill ERP', '<p style="font-family:Arial">Email is working. Debit Notes, invoices and the daily briefs will arrive like this.</p>', 'test'));
}, OWNER);
$router->post('/email/{id}/retry', function ($p) {
    DB::exec("UPDATE email_outbox SET status = 'queued', attempts = 0 WHERE id = ? AND status <> 'sent'", [(int)$p['id']]);
    Response::json(['sent' => \App\Core\Mailer::deliver((int)$p['id'])]);
}, MONEY);
$router->get('/settings/whatsapp', fn() => Response::json(WhatsApp::settings()), OWNER);
$router->put('/settings/whatsapp', fn() => Response::json(WhatsApp::saveSettings(Request::body())), OWNER);
$router->get('/whatsapp/status', fn() => Response::json(['recent' => WhatsApp::recent()]), OWNER);
$router->post('/whatsapp/test', fn() => Response::json(WhatsApp::sendTest(Request::body())), OWNER);
$router->post('/vouchers/{id}/cancel', function ($p) {
    Books::cancelStandalone((int)$p['id'], (string)(Request::body()['reason'] ?? ''));
    Response::json(['ok' => true]);
}, OWNER);
// Accounting voucher entry as in Tally: Payment, Receipt, Contra, Journal with any number of Dr / Cr lines.
$router->post('/vouchers', function () {
    $in = Request::body();
    $type = V::str($in, 'type', true, 20);
    if (!in_array($type, ['Payment', 'Receipt', 'Contra', 'Journal'], true)) throw new HttpError('Voucher type must be Payment, Receipt, Contra or Journal', 422);
    $lines = array_values(array_filter((array)($in['lines'] ?? []), fn($l) => !empty($l['ledger_id']) && (round((float)($l['dr'] ?? 0), 2) != 0 || round((float)($l['cr'] ?? 0), 2) != 0)));
    if (count($lines) < 2 || count($lines) > 50) throw new HttpError('A voucher needs at least one debit and one credit line', 422);
    $ids = array_map(fn($l) => (int)$l['ledger_id'], $lines);
    $info = [];
    foreach (DB::all('SELECT l.id, l.is_active, g.name AS grp FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE l.id IN (' . implode(',', $ids) . ')') as $r) $info[(int)$r['id']] = $r;
    $cash = fn(int $id) => in_array($info[$id]['grp'] ?? '', ['Bank Accounts', 'Bank OD A/c', 'Cash-in-Hand'], true);
    $entries = []; $party = null; $hasCashDr = false; $hasCashCr = false;
    foreach ($lines as $l) {
        $id = (int)$l['ledger_id'];
        if (empty($info[$id]['is_active'])) throw new HttpError('One of the ledgers is not found or not active', 422);
        $dr = round((float)($l['dr'] ?? 0), 2); $cr = round((float)($l['cr'] ?? 0), 2);
        if ($dr < 0 || $cr < 0 || ($dr && $cr)) throw new HttpError('Each line is either a debit or a credit, not both', 422);
        $amt = $dr ?: -$cr;
        if ($cash($id)) { $amt > 0 ? $hasCashDr = true : $hasCashCr = true; }
        elseif ($type === 'Contra') throw new HttpError('Contra is only between cash and bank ledgers', 422);
        if (!$party && in_array($info[$id]['grp'], ['Sundry Debtors', 'Sundry Creditors'], true)) $party = $id;
        $ref = V::str($l, 'ref_no', false, 40);
        $entries[] = [$id, $amt, $ref ? (in_array($l['ref_kind'] ?? '', ['new', 'agst', 'advance'], true) ? $l['ref_kind'] : 'agst') : null, $ref];
    }
    if ($type === 'Payment' && !$hasCashCr) throw new HttpError('A Payment must credit a cash or bank ledger', 422);
    if ($type === 'Receipt' && !$hasCashDr) throw new HttpError('A Receipt must debit a cash or bank ledger', 422);
    $voucher = ['type' => $type, 'date' => V::date($in, 'date', false) ?? date('Y-m-d'), 'party_ledger_id' => $party,
        'narration' => V::str($in, 'narration', false, 300), 'created_by' => Auth::id()];
    $id = in_array($type, ['Payment', 'Receipt'], true)
        ? Settlement::postTransfer($voucher, $entries, $in)
        : Books::postManual($voucher, $entries, (array)($in['freight'] ?? []));
    Response::json(['voucher_id' => $id, 'voucher_no' => DB::value('SELECT voucher_no FROM vouchers WHERE id = ?', [$id])], 201);
}, MONEY);
$router->post('/vouchers/payment', function () {
    $in = Request::body();
    $party = V::int($in, 'party_ledger_id'); $bank = V::int($in, 'bank_ledger_id'); $amount = V::num($in, 'amount', true, 0.01);
    $ref = V::str($in, 'agst_ref', false);
    $kind = $ref ? 'agst' : (($in['payment_kind'] ?? '') === 'advance' ? 'advance' : 'on_account');
    $id = Settlement::postTransfer(['type' => 'Payment', 'date' => V::date($in, 'date', false) ?? date('Y-m-d'), 'party_ledger_id' => $party,
        'narration' => V::str($in, 'narration', false), 'created_by' => Auth::id()],
        [[$party, $amount, $kind, $ref], [$bank, -$amount]], $in);
    Response::json(['voucher_id' => $id], 201);
}, MONEY);
$router->get('/ledgers/{id}/statement', function ($p) {
    $id = (int)$p['id'];
    $l = DB::one('SELECT l.*, g.name AS group_name FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE l.id = ?', [$id]) ?? throw new HttpError('Not found', 404);
    $rows = DB::all("SELECT v.id AS voucher_id, v.voucher_date, t.name AS type, v.voucher_no, v.narration, e.amount, e.bill_ref_no
                       FROM voucher_entries e JOIN vouchers v ON v.id = e.voucher_id JOIN voucher_types t ON t.id = v.voucher_type_id
                      WHERE e.ledger_id = ? AND v.status = 'active' ORDER BY v.voucher_date, v.id", [$id]);
    $run = (float)$l['opening_balance'];
    foreach ($rows as &$r) { $run += (float)$r['amount']; $r['running'] = round($run, 2); }
    Response::json(['ledger' => $l, 'opening' => (float)$l['opening_balance'], 'rows' => $rows, 'closing' => round($run, 2)]);
}, MONEY);

// ── AI agent ─────────────────────────────────────────────────────────────────
$router->post('/agent/message', function () {
    $in = Request::body();
    $text = V::str($in, 'text', true, 4000);
    $cardToken = array_key_exists('card_token', $in) ? V::str($in, 'card_token', false, 200) : false;
    Response::json(Agent::message(isset($in['conversation_id']) ? (int)$in['conversation_id'] : null, $text,
        array_map('intval', (array)($in['attachments'] ?? [])), $in['screen'] ?? null, V::str($in, 'question_step', false, 24), $cardToken));
}, QC_LORRY_ROLES);
$router->get('/ai/agent-preferences', fn() => Response::json(\App\Ai\AgentPreferences::get()), OWNER);
$router->put('/ai/agent-preferences', fn() => Response::json(\App\Ai\AgentPreferences::save(Request::body())), OWNER);
$router->post('/agent/execute', function () {
    $in = Request::body();
    Response::json(Agent::execute(V::str($in, 'token', true, 64), (array)($in['edits'] ?? [])));
}, QC_LORRY_ROLES);
$router->post('/agent/live/session', function () {
    header('Cache-Control: no-store');
    Response::json(LiveVoice::start(Request::body()));
}, QC_LORRY_ROLES);
$router->post('/agent/live/tool', fn() => Response::json(LiveVoice::tool(Request::body())), QC_LORRY_ROLES);
$router->post('/agent/live/documents', fn() => Response::json(LiveVoice::registerEvidence(Request::body())), PURCHASE_ROLES);
$router->post('/agent/live/confirm', fn() => Response::json(LiveVoice::confirm(Request::body())), QC_LORRY_ROLES);
$router->post('/agent/live/end', fn() => Response::json(LiveVoice::end(Request::body())), QC_LORRY_ROLES);
$router->post('/agent/live/usage', fn() => Response::json(LiveVoice::usage(Request::body())), QC_LORRY_ROLES);
$router->post('/agent/live/events', fn() => Response::json(LiveVoice::events(Request::body())), QC_LORRY_ROLES);
$router->post('/agent/live/turn', fn() => Response::json(LiveVoice::turn(Request::body())), QC_LORRY_ROLES);
$router->get('/agent/corrections', fn() => Response::json(CorrectionFlow::list()), OWNER);
$router->post('/agent/corrections', fn() => Response::json(CorrectionFlow::create(Request::body()), 201), OWNER);
$router->post('/agent/corrections/{id}/answer', fn($p) => Response::json(CorrectionFlow::answer((int)$p['id'], Request::body())), OWNER);
$router->post('/agent/corrections/{id}/retry', fn($p) => Response::json(CorrectionFlow::retry((int)$p['id'])), OWNER);
$router->post('/agent/correction-worker/claim', fn() => Response::json(CorrectionFlow::claim()), []);
$router->post('/agent/correction-worker/{id}/renew', function ($p) {
    CorrectionFlow::renew((int)$p['id'], Request::body());
    Response::json(['ok' => true]);
}, []);
$router->post('/agent/correction-worker/{id}/release', function ($p) {
    CorrectionFlow::release((int)$p['id'], Request::body());
    Response::json(['ok' => true]);
}, []);
$router->post('/agent/correction-worker/{id}/finish', function ($p) {
    CorrectionFlow::finish((int)$p['id'], Request::body());
    Response::json(['ok' => true]);
}, []);
$router->get('/agent/conversations', fn() => Response::json(DB::all('SELECT id, title, updated_at, approval_mode, tokens_in_context FROM ai_conversations WHERE user_id = ? AND NOT archived ORDER BY updated_at DESC LIMIT 100', [Auth::id()])), QC_LORRY_ROLES);
$router->get('/agent/conversations/{id}', function ($p) {
    $c = DB::one('SELECT * FROM ai_conversations WHERE id = ? AND user_id = ?', [(int)$p['id'], Auth::id()]) ?? throw new HttpError('Not found', 404);
    $msgs = DB::all("SELECT id, role, content, cards, steps, feedback, created_at FROM ai_messages WHERE conversation_id = ? AND role IN ('user','assistant') ORDER BY id", [(int)$p['id']]);
    foreach ($msgs as &$m) { $m['cards'] = $m['cards'] ? json_decode($m['cards'], true) : []; $m['steps'] = $m['steps'] ? json_decode($m['steps'], true) : []; }
    Response::json(['conversation' => $c, 'messages' => $msgs, 'workflow_card' => \App\Ai\PurchaseConversation::currentCard((int)$p['id'])]);
}, QC_LORRY_ROLES);
$router->put('/agent/conversations/{id}', function ($p) {
    $in = Request::body();
    $row = array_filter(['title' => V::str($in, 'title', false, 80), 'approval_mode' => V::oneOf($in, 'approval_mode', ['auto', 'manual']),
                         'archived' => isset($in['archived']) ? (bool)$in['archived'] : null], fn($v) => $v !== null);
    DB::exec('UPDATE ai_conversations SET ' . implode(',', array_map(fn($k) => "$k = ?", array_keys($row))) . ' WHERE id = ? AND user_id = ?',
        [...array_map(fn($v) => is_bool($v) ? ($v ? 't' : 'f') : $v, array_values($row)), (int)$p['id'], Auth::id()]);
    Response::json(['ok' => true]);
}, QC_LORRY_ROLES);
// Close the pinned step in chat: the draft is set aside (resumable) or the lorry follow-up goes back to the checklist.
$router->post('/agent/conversations/{id}/set-aside', function ($p) {
    $closed = \App\Ai\PurchaseConversation::setAside((int)$p['id']);
    Response::json(['closed' => $closed, 'workflow_card' => \App\Ai\PurchaseConversation::currentCard((int)$p['id'])]);
}, QC_LORRY_ROLES);
$router->post('/agent/conversations/{id}/compact', function ($p) {
    $c = DB::one('SELECT * FROM ai_conversations WHERE id = ? AND user_id = ?', [(int)$p['id'], Auth::id()]) ?? throw new HttpError('Not found', 404);
    $steps = [];
    Agent::compactIfNeeded($c, $steps, true);
    Response::json(['steps' => $steps, 'pinned_memory' => DB::value('SELECT pinned_memory FROM ai_conversations WHERE id = ?', [(int)$p['id']])]);
}, QC_LORRY_ROLES);
$router->post('/agent/messages/{id}/feedback', function ($p) {
    $v = (int)(Request::body()['value'] ?? 0);
    DB::exec('UPDATE ai_messages m SET feedback = ? FROM ai_conversations c WHERE m.id = ? AND c.id = m.conversation_id AND c.user_id = ?', [$v === 1 ? 1 : -1, (int)$p['id'], Auth::id()]);
    Response::json(['ok' => true]);
}, QC_LORRY_ROLES);
$router->get('/agent/picker/{kind}', fn($p) => Response::json(\App\Ai\PurchaseConversation::pickerOptions((string)$p['kind'])), QC_LORRY_ROLES);
$router->get('/agent/privacy', function () {
    $cid = (int)(Request::query('conversation_id') ?? DB::value('SELECT id FROM ai_conversations WHERE user_id = ? ORDER BY updated_at DESC LIMIT 1', [Auth::id()]) ?? 0);
    if ($cid && !DB::value('SELECT 1 FROM ai_conversations WHERE id = ? AND user_id = ?', [$cid, Auth::id()])) throw new HttpError('Not found', 404);
    Response::json(['conversation_id' => $cid, 'map' => $cid ? (new Masker($cid))->map() : []]);
}, QC_LORRY_ROLES);

// ── AI models, routing, wallet (owner) ───────────────────────────────────────
$router->get('/ai/document-privacy', fn() => Response::json(DocumentPrivacy::settings()), OWNER);
$router->put('/ai/document-privacy', fn() => Response::json(DocumentPrivacy::save(Request::body())), OWNER);
$router->get('/ai/live-voice/models', fn() => Response::json(LiveVoice::models()), OWNER);
$router->put('/ai/live-voice', fn() => Response::json(LiveVoice::saveSettings(Request::body())), OWNER);
$router->put('/ai/models/{id}/prices', fn($p) => Response::json(LiveVoice::savePrices((int)$p['id'], Request::body())), OWNER);
$router->get('/ai/models', fn() => Response::json([
    'live_voice_enabled' => LiveVoice::enabled(),
    'providers' => array_map(fn($p) => ['key' => $p['key'], 'label' => $p['label'], 'kind' => $p['kind'], 'base_url' => $p['base_url'], 'is_active' => $p['is_active'],
        'keys' => count(json_decode(Fmt::decrypt($p['api_keys_enc']) ?? '[]', true) ?: []),
        // Only whether the server has its own key for this provider, never the key.
        'server_key' => (bool)env(strtoupper($p['key']) . '_API_KEY')], DB::all('SELECT * FROM ai_providers ORDER BY id')),
    'models' => DB::all('SELECT m.*, p.key AS provider FROM ai_models m JOIN ai_providers p ON p.id = m.provider_id ORDER BY p.id, m.id'),
    'routes' => DB::all('SELECT * FROM ai_routes ORDER BY task'),
    'calls_today' => DB::all("SELECT m.label, COUNT(*) AS calls, SUM(CASE WHEN ok THEN 0 ELSE 1 END) AS failed, SUM(c.input_tokens) AS input, SUM(c.cache_read_tokens) AS cached
                               FROM ai_model_calls c LEFT JOIN ai_models m ON m.id = c.model_id WHERE c.at > date_trunc('day', now()) GROUP BY m.label"),
]), OWNER);
$router->put('/ai/providers/{key}/keys', function ($p) {
    $keys = array_values(array_filter(array_map('trim', (array)(Request::body()['keys'] ?? []))));
    $old = DB::one('SELECT api_keys_enc FROM ai_providers WHERE key = ?', [$p['key']]) ?? throw new HttpError('Unknown provider', 404);
    // "append" adds a key next to the saved ones (a second free key for when the first hits its limit).
    if (!empty(Request::body()['append'])) $keys = array_values(array_unique([...(json_decode(Fmt::decrypt($old['api_keys_enc']) ?? '[]', true) ?: []), ...$keys]));
    DB::exec('UPDATE ai_providers SET api_keys_enc = ? WHERE key = ?', [$keys ? Fmt::crypt(json_encode($keys)) : null, $p['key']]);
    Audit::log('set_keys', 'ai_provider', null, null, ['provider' => $p['key'], 'count' => count($keys)]);
    Response::json(['ok' => true, 'keys' => count($keys)]);
}, OWNER);
$router->post('/ai/providers/{key}/test', fn($p) => Response::json(ModelRouter::test((string)$p['key'])), OWNER);
// One switch for the owner instead of editing each task: "free" for testing, "quality" for real work.
$router->put('/ai/preset', function () {
    $preset = V::oneOf(Request::body(), 'preset', ['free', 'quality']);
    $chains = $preset === 'free' ? [
        'agent_chat' => ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3.5-flash', 'openai/gpt-oss-120b'],
        'voice_thinker' => ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3.5-flash', 'openai/gpt-oss-120b'],
        'extract_entities' => ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3.5-flash', 'openai/gpt-oss-120b'],
        'ocr_document' => ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3.5-flash'], 'voice_transcribe' => ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3.5-flash'],
        'digest' => ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3.5-flash', 'openai/gpt-oss-120b'], 'bank_categorise' => ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3.5-flash', 'openai/gpt-oss-120b'], 'compact' => ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3.5-flash', 'openai/gpt-oss-120b'],
    ] : [
        // Best quality: Gemini 3.8 Flash on the paid Google key for every task, Claude next when connected. Live Talk keeps its own route.
        'agent_chat' => ['gemini-3.8-flash', 'claude-sonnet-5-5', 'claude-haiku-5-5', 'gemini-3.5-flash'],
        'voice_thinker' => ['gemini-3.8-flash', 'claude-haiku-5-5', 'gemini-3.5-flash'],
        'extract_entities' => ['gemini-3.8-flash', 'claude-haiku-5-5', 'gemini-3.5-flash'],
        'ocr_document' => ['gemini-3.8-flash', 'gemini-3.5-flash', 'claude-sonnet-5-5'], 'voice_transcribe' => ['gemini-3.8-flash', 'gemini-3.5-flash'],
        'digest' => ['gemini-3.8-flash', 'claude-haiku-5-5', 'gemini-3.5-flash-lite'], 'bank_categorise' => ['gemini-3.8-flash', 'claude-haiku-5-5', 'gemini-3.5-flash-lite'],
        'compact' => ['gemini-3.8-flash', 'claude-haiku-5-5', 'gemini-3.5-flash-lite'],
    ];
    DB::tx(function () use ($chains, $preset) {
        foreach ($chains as $task => $models) {
            // The built-in model always answers last, so the app never goes silent.
            $ids = DB::all("SELECT m.id FROM unnest(?::text[]) WITH ORDINALITY u(mid, ord)
                JOIN ai_models m ON m.model_id = u.mid JOIN ai_providers p ON p.id = m.provider_id
                WHERE p.key <> 'gemini_paid' OR ? = 'quality'
                ORDER BY u.ord, (p.key = 'gemini_paid') DESC", [DB::arr([...$models, 'scripted-v1']), $preset]);
            $effort = $task === 'agent_chat' ? ($preset === 'free' ? 'low' : 'medium')
                : ($task === 'voice_thinker' ? 'low' : null);
            DB::exec('UPDATE ai_routes SET model_ids = ?, mode = ?, effort = COALESCE(?, effort), updated_at = now() WHERE task = ?', [DB::arr(array_map(fn($r) => (int)$r['id'], $ids)), $preset === 'free' ? 'test' : 'production', $effort, $task]);
        }
    });
    Audit::log('route', 'ai_route', null, null, ['preset' => $preset]);
    Response::json(['ok' => true, 'preset' => $preset]);
}, OWNER);
$router->put('/ai/routes/{task}', function ($p) {
    if ($p['task'] === 'voice_live') throw new HttpError('Choose a Gemini model in the Live voice settings.', 422);
    $in = Request::body();
    $ids = array_values(array_map('intval', (array)($in['model_ids'] ?? [])));
    if (!$ids) throw new HttpError('Pick at least one model', 422);
    DB::exec('UPDATE ai_routes SET model_ids = ?, max_tokens = COALESCE(?, max_tokens), mode = COALESCE(?, mode), updated_at = now() WHERE task = ?',
        [DB::arr($ids), V::int($in, 'max_tokens', false), V::oneOf($in, 'mode', ['test', 'production']), $p['task']]);
    Audit::log('route', 'ai_route', null, null, ['task' => $p['task'], 'model_ids' => $ids]);
    Response::json(DB::one('SELECT * FROM ai_routes WHERE task = ?', [$p['task']]));
}, OWNER);
$router->post('/ai/models', function () {
    $in = Request::body();
    $prov = DB::value('SELECT id FROM ai_providers WHERE key = ?', [V::str($in, 'provider')]) ?? throw new HttpError('Unknown provider', 422);
    $id = DB::insert('ai_models', ['provider_id' => $prov, 'model_id' => V::str($in, 'model_id', true, 120), 'label' => V::str($in, 'label', true, 80),
        'vision' => !empty($in['vision']), 'audio' => !empty($in['audio']), 'tools' => !isset($in['tools']) || $in['tools'], 'cache' => !empty($in['cache']),
        'context_tokens' => min(V::int($in, 'context_tokens', false) ?? 128000, Agent::MAX_CONTEXT_TOKENS), 'in_usd' => V::num($in, 'in_usd', false, 0) ?? 0, 'out_usd' => V::num($in, 'out_usd', false, 0) ?? 0,
        'cache_write_usd' => V::num($in, 'cache_write_usd', false, 0) ?? 0, 'cache_read_usd' => V::num($in, 'cache_read_usd', false, 0) ?? 0]);
    Response::json(DB::one('SELECT * FROM ai_models WHERE id = ?', [$id]), 201);
}, OWNER);

$router->get('/wallet', fn() => Response::json(WalletTopups::overview()), OWNER);
$router->get('/wallet/usage', fn() => Response::json(Wallet::usage((int)(Request::query('days') ?? 30))), OWNER);
$router->post('/wallet/topup', function () {
    if (Auth::user()['role'] !== 'super_admin') throw new HttpError('Manual top-ups are entered by Kynetropo', 403);
    $in = Request::body();
    Response::json(Wallet::credit(V::num($in, 'amount', true, 1), 'manual', V::str($in, 'receipt_no', true, 60)), 201);
}, ['super_admin']);
$router->get('/wallet/razorpay-settings', fn() => Response::json(RazorpaySettings::get()), ['super_admin']);
$router->put('/wallet/razorpay-settings', fn() => Response::json(RazorpaySettings::save(Request::body())), ['super_admin']);
$router->delete('/wallet/razorpay-settings', fn() => Response::json(RazorpaySettings::remove()), ['super_admin']);
$router->post('/wallet/payment-link', fn() => Response::json((new WalletTopups())->create(Request::body()['amount'] ?? null), 201), OWNER);
$router->get('/wallet/return', function () {
    try {
        $result = (new WalletTopups())->callback($_GET);
    } catch (HttpError $e) {
        $result = $e->status >= 500 ? 'pending' : 'unverified';
    }
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: /settings/wallet?payment=' . rawurlencode($result), true, 303);
    exit;
}, []);
$router->post('/wallet/razorpay-webhook', function () {
    (new WalletTopups())->webhook(Request::raw(), $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? null);
    Response::json(['ok' => true]);
}, []);

// ── Sales ────────────────────────────────────────────────────────────────────
$router->get('/sales/customers', fn() => Response::json(SalesOrders::customers()), SALES_ROLES);
$router->put('/sales/customers/{id}/credit', fn($p) => Response::json(SalesOrders::setCreditTerms((int)$p['id'], Request::body())), MONEY);
$router->get('/sales/stock', fn() => Response::json(SalesOrders::stock()), ORDER_ROLES);
$router->get('/sales/orders', fn() => Response::json(SalesOrders::list()), ORDER_ROLES);
$router->post('/sales/orders', fn() => Response::json(SalesOrders::save(null, Request::body()), 201), SALES_ROLES);
$router->get('/sales/orders/{id}', fn($p) => Response::json(SalesOrders::detail((int)$p['id'])), ORDER_ROLES);
$router->put('/sales/orders/{id}', fn($p) => Response::json(SalesOrders::save((int)$p['id'], Request::body())), SALES_ROLES);
$router->post('/sales/orders/{id}/confirm', fn($p) => Response::json(SalesOrders::confirm((int)$p['id'])), ['manager']);
$router->post('/sales/orders/{id}/cancel', fn($p) => Response::json(SalesOrders::cancelOrder((int)$p['id'])), ['manager']);
$router->get('/sales/dispatches', fn() => Response::json(SalesOrders::dispatches()), DISPATCH_ROLES);
$router->post('/sales/orders/{id}/dispatches', fn($p) => Response::json(SalesOrders::load((int)$p['id'], Request::body()), 201), ['store']);
$router->post('/sales/dispatches/{id}/cancel', fn($p) => Response::json(SalesOrders::cancelDispatch((int)$p['id'])), ['store']);
$router->get('/sales/dispatches/{id}/invoice', fn($p) => Response::json(SalesOrders::invoiceDraft((int)$p['id'])), MONEY);
$router->get('/sales/visits', fn() => Response::json(SalesOrders::visits()), SALES_ROLES);
$router->post('/sales/visits', fn() => Response::json(SalesOrders::recordVisit(Request::body()), 201), SALES_ROLES);
$router->get('/sales/invoices', function () {
    $from = V::date(['d' => Request::query('from')], 'd', false) ?? date('Y-m-01'); $to = V::date(['d' => Request::query('to')], 'd', false) ?? date('Y-m-d');
    Response::json(\App\Domain\Sales::list($from, $to));
}, MONEY);
$router->post('/sales/invoices', fn() => Response::json(\App\Domain\Sales::create(Request::body()), 201), MONEY);
$router->get('/sales/dues', fn() => Response::json(\App\Domain\Sales::dues()), MONEY);
$router->post('/vouchers/receipt', fn() => Response::json(\App\Domain\Sales::receipt(Request::body()), 201), MONEY);

// ── Reports ──────────────────────────────────────────────────────────────────
$router->get('/reports/trial-balance', fn() => Response::json(\App\Domain\Reports::trialBalance(V::date(['d' => Request::query('to') ?: date('Y-m-d')], 'd'))), MONEY);
$router->get('/reports/register/{kind}', function ($p) {
    $base = $p['kind'] === 'sales' ? 'Sales' : ($p['kind'] === 'purchase' ? 'Purchase' : throw new HttpError('Unknown register', 404));
    Response::json(\App\Domain\Reports::register($base, V::date(['d' => Request::query('from') ?: date('Y-04-01')], 'd'), V::date(['d' => Request::query('to') ?: date('Y-m-d')], 'd')));
}, MONEY);
$router->get('/reports/tds-194q', function () {
    $fy = (string)(Request::query('fy') ?: \App\Domain\Books::fy(date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}$/', $fy)) throw new HttpError('Financial year looks like 2026-27', 422);
    Response::json(\App\Domain\Reports::tds194q($fy));
}, MONEY);
$router->get('/reports/tds-194q/opening', fn() => Response::json(PurchaseTax::opening(Request::query('fy') ?? Books::fy(date('Y-m-d')))), OWNER);
$router->put('/reports/tds-194q/opening', fn() => Response::json(PurchaseTax::saveOpening(Request::body())), OWNER);
$router->get('/purchase/tds/adjustments', fn() => Response::json(PurchaseTax::adjustments(Request::query('fy'), Request::query('status') ?? 'open')), MONEY);
$router->post('/purchase/tds/adjustments/{id}/resolve', fn($p) => Response::json(PurchaseTax::resolveAdjustment((int)$p['id'], Request::body())), OWNER);
$router->get('/masters/ledgers/aliases', fn() => Response::json(Ledgers::aliases(Request::query('ledger_id') ? (int)Request::query('ledger_id') : null)), MONEY);
$router->delete('/masters/ledgers/aliases/{id}', fn($p) => Response::json(Ledgers::deleteAlias((int)$p['id'])), OWNER);
$router->get('/reports/outstandings/{kind}', fn($p) => Response::json(\App\Domain\Reports::outstandings($p['kind'] === 'payables' ? 'payables' : 'receivables')), MONEY);
$router->get('/reports/gstr1', fn() => Response::json(\App\Domain\Gst::gstr1(V::date(['d' => Request::query('from') ?: date('Y-m-01')], 'd'), V::date(['d' => Request::query('to') ?: date('Y-m-t')], 'd'))), MONEY);
$router->get('/reports/gstr3b', fn() => Response::json(\App\Domain\Gst::gstr3b(V::date(['d' => Request::query('from') ?: date('Y-m-01')], 'd'), V::date(['d' => Request::query('to') ?: date('Y-m-t')], 'd'))), MONEY);
$router->get('/reports/stock-movement', fn() => Response::json(\App\Domain\Reports::stockMovement(V::date(['d' => Request::query('from') ?: date('Y-04-01')], 'd'), V::date(['d' => Request::query('to') ?: date('Y-m-d')], 'd'))), MONEY);
$router->get('/reports/daily-profit', fn() => Response::json(\App\Domain\Reports::dailyProfit(
    V::date(['d' => Request::query('from') ?: date('Y-m-01')], 'd'), V::date(['d' => Request::query('to') ?: date('Y-m-d')], 'd'))), MONEY);
$router->get('/reports/unit-cost-by-batch', fn() => Response::json(\App\Domain\Reports::unitCosts(
    V::date(['d' => Request::query('from')], 'd', false), V::date(['d' => Request::query('to')], 'd', false))), MONEY);
$router->get('/reports/monthly-review', fn() => Response::json(OwnerReports::monthlyReview(
    (string)(Request::query('month') ?: date('Y-m', strtotime('first day of previous month'))))), MONEY);
$router->get('/reports/staff-kpi', fn() => Response::json(StaffKpi::leaderboard(Request::query('from'), Request::query('to'))), ['manager']);
$router->get('/staff/batta-recommendations', fn() => Response::json(StaffKpi::listBattaRecommendations(Request::query('status'))), OWNER);
$router->post('/staff/batta-recommendations/{id}/decide', fn($p) => Response::json(StaffKpi::decideBatta((int)$p['id'], Request::body(), Auth::user(), (string)(Request::body()['via'] ?? 'screen'))), OWNER);

// ── Bank statements ──────────────────────────────────────────────────────────
$router->post('/bank/import', function () {
    $in = Request::body();
    $rows = (array)($in['rows'] ?? []);
    if (count($rows) > 10000 || array_filter($rows, fn($row) => !is_array($row))) throw new HttpError('Choose a statement with up to 10,000 lines.', 422);
    Response::json(Bank::import(V::int($in, 'bank_ledger_id'), $rows, V::int($in, 'document_id', false), true,
        V::str($in, 'source_name', false, 200)), 201);
}, MONEY);
$router->post('/bank/scan', function () {
    if (empty($_FILES['file'])) throw new HttpError('Choose a PDF or photo of the bank statement.', 422);
    Response::json(Documents::upload($_FILES['file'], null, null, 'upload', 'bank_statement', ($_POST['send_once'] ?? '') === '1'), 201);
}, MONEY);
$router->post('/bank/check-rows', function () {
    $in = Request::body();
    $rows = (array)($in['rows'] ?? []);
    if (count($rows) > 10000 || array_filter($rows, fn($row) => !is_array($row))) throw new HttpError('Check up to 10,000 statement lines at a time.', 422);
    if (($in['preview'] ?? false) === true) Response::json(Bank::spreadsheetPreview($rows));
    Response::json(Bank::checkRows($rows, ($in['spreadsheet'] ?? false) !== true));
}, MONEY);
$router->post('/bank/rematch', function () {
    $bank = V::int(Request::body(), 'bank_ledger_id');
    $t = ['matched' => 0, 'suggested' => 0, 'tallies' => []];
    DB::tx(function () use ($bank, &$t) {
        DB::value("SELECT pg_advisory_xact_lock(hashtext('bank_import'), hashtext(?))", [(string)$bank]);
        foreach (DB::all('SELECT id FROM bank_statements WHERE bank_ledger_id = ?', [$bank]) as $st) {
            $m = Bank::autoMatch((int)$st['id'], true);
            $t['matched'] += $m['matched']; $t['suggested'] += $m['suggested'];
            array_push($t['tallies'], ...$m['tallies']);
        }
    });
    Response::json($t);
}, MONEY);
$router->get('/bank/lines', fn() => Response::json(\App\Domain\Bank::lines(Request::query('bank_ledger_id') ? (int)Request::query('bank_ledger_id') : null)), MONEY);
$router->get('/bank/lines/{id}/review', fn($p) => Response::json(Bank::review((int)$p['id'])), MONEY);
$router->post('/bank/lines/{id}/review', fn($p) => Response::json(Bank::resolveReview((int)$p['id'], Request::body())), MONEY);
$router->post('/bank/lines/{id}/post', fn($p) => Response::json(Bank::post((int)$p['id'], Request::body(), true), 201), MONEY);
$router->post('/bank/lines/{id}/ignore', function ($p) {
    DB::exec("UPDATE bank_lines SET status = 'ignored' WHERE id = ? AND status <> 'matched'", [(int)$p['id']]);
    Response::json(['ok' => true]);
}, MONEY);

// ── Tally import / export ────────────────────────────────────────────────────
$download = function (string $body, string $name, string $mime): void {
    header("Content-Type: $mime; charset=utf-8");
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    echo $body;
    exit;
};
$range = fn() => [V::date(['d' => Request::query('from')], 'd', false) ?? date('Y-04-01', strtotime(date('n') >= 4 ? 'now' : '-1 year')), V::date(['d' => Request::query('to')], 'd', false) ?? date('Y-m-d')];
$router->get('/export/vouchers.xml', function () use ($download, $range) {
    [$f, $t] = $range();
    $mode = (string)(Request::query('mode') ?? 'full');
    $xml = TallyIO::vouchersXml($f, $t, $mode);
    $prefix = $mode === 'changes' ? 'daybook-changes' : 'daybook';
    $download($xml, "$prefix-$f-to-$t.xml", 'application/xml');
}, MONEY);
$router->get('/export/voucher-reconciliation.csv', function () use ($download, $range) {
    [$f, $t] = $range();
    $rows = array_map('array_values', TallyIO::reconciliation($f, $t));
    $download(TallyIO::csv(['Voucher type', 'Active vouchers', 'Cancelled vouchers', 'Debit', 'Credit', 'Stock in value', 'Stock out value'], $rows),
        "voucher-reconciliation-$f-to-$t.csv", 'text/csv');
}, MONEY);
$router->get('/export/vouchers.csv', function () use ($download, $range) {
    [$f, $t] = $range();
    $rows = array_map('array_values', \App\Domain\TallyIO::dayBookRows($f, $t));
    $download(\App\Domain\TallyIO::csv(['Date', 'Voucher Type', 'Vch No', 'Ledger', 'Debit', 'Credit', 'Bill Ref', 'Narration', 'Entered via'], $rows), "daybook-$f-to-$t.csv", 'text/csv');
}, MONEY);
$router->get('/export/ledgers.xml', fn() => $download(\App\Domain\TallyIO::ledgersXml(), 'ledgers.xml', 'application/xml'), MONEY);
$router->get('/export/ledgers.csv', function () use ($download) {
    $rows = DB::all("SELECT l.name, g.name AS grp, l.gstin, l.pan, l.phone, l.state_name, COALESCE(b.balance,0) AS bal FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                      LEFT JOIN ledger_balances b ON b.ledger_id = l.id WHERE l.is_active ORDER BY g.name, l.name");
    $download(\App\Domain\TallyIO::csv(['Name', 'Under', 'GSTIN', 'PAN', 'Phone', 'State', 'Closing Balance', 'Dr/Cr'],
        array_map(fn($r) => [$r['name'], $r['grp'], $r['gstin'], $r['pan'], $r['phone'], $r['state_name'], abs((float)$r['bal']), (float)$r['bal'] < 0 ? 'Cr' : 'Dr'], $rows)), 'ledgers.csv', 'text/csv');
}, MONEY);
$router->get('/export/stock.csv', function () use ($download) {
    $s = Stock::summary(true);
    $download(\App\Domain\TallyIO::csv(['Item', 'State', 'Godown', 'Bags', 'Kg', 'Value'], array_map(fn($r) => [$r['name'], $r['state'], $r['godown'], $r['bags'], $r['kg'], $r['value']], $s['rows'])), 'stock-summary.csv', 'text/csv');
}, MONEY);
$router->post('/import/ledgers', function () {
    $in = Request::body();
    $rows = isset($in['xml']) ? \App\Domain\TallyIO::parseLedgersXml((string)$in['xml']) : (array)($in['rows'] ?? []);
    if (!$rows) throw new HttpError('No rows found in that file', 422);
    if (count($rows) > 5000) throw new HttpError('Up to 5,000 rows at a time', 422);
    Response::json(\App\Domain\TallyIO::importLedgers($rows, !empty($in['apply'])));
}, MONEY);
$router->post('/import/items', function () {
    $in = Request::body();
    $rows = (array)($in['rows'] ?? []);
    if (!$rows) throw new HttpError('No rows found in that file', 422);
    if (count($rows) > 5000) throw new HttpError('Up to 5,000 rows at a time', 422);
    Response::json(\App\Domain\TallyIO::importItems($rows, !empty($in['apply'])));
}, MONEY);
foreach (['opening-bills' => 'importOpeningBills', 'opening-stock' => 'importOpeningStock'] as $path => $method) {
    $router->post("/import/$path", function () use ($method) {
        $in = Request::body();
        $rows = (array)($in['rows'] ?? []);
        if (!$rows || count($rows) > 5000 || array_filter($rows, fn($row) => !is_array($row))) {
            throw new HttpError('Choose a sheet with 1 to 5,000 rows.', 422);
        }
        $apply = !empty($in['apply']);
        Response::json($method === 'importOpeningBills'
            ? TallyIO::importOpeningBills($rows, $apply, !empty($in['confirm_difference']), V::str($in, 'difference_token', false, 64))
            : TallyIO::importOpeningStock($rows, $apply));
    }, MONEY);
}

// ── Automations (the jobs worker runs these; the AI panel's Jobs tab lists them) ──
$router->get('/jobs', function () {
    $defs = [
        ['kind' => 'po_watch', 'title' => 'Deal watch', 'when' => 'Every hour', 'what' => 'Flags any open deal with no lorry, document or payment for ' . (int)\App\Core\Rules::num('po_inactivity_hours', 24) . ' hours'],
        ['kind' => 'milling_schedule_due', 'title' => 'Milling wait schedule', 'when' => 'Every cycle', 'what' => 'Reminds when a wait-for-milling lorry reaches its scheduled day'],
        ['kind' => 'milling_batch_ready', 'title' => '48-hour milling timer', 'when' => 'Every cycle', 'what' => 'Alerts when a running batch reaches ' . (int)\App\Core\Rules::num('milling_alert_hours', 48) . ' hours so you can confirm its yield breakdown'],
        ['kind' => 'morning_checklist', 'title' => 'Morning checklist', 'when' => 'Daily ' . date('g:i A', strtotime((string)\App\Core\Rules::get('morning_checklist_time', '07:30'))), 'what' => 'What needs you today: open issues, lorries due, payments due'],
        ['kind' => 'evening_report', 'title' => 'Evening report', 'when' => 'Daily ' . date('g:i A', strtotime((string)\App\Core\Rules::get('evening_report_time', '20:00'))), 'what' => 'Lorries received, stock, milling output and cash for the day'],
        ['kind' => 'month_end_ledger_check', 'title' => 'Month-end ledger check', 'when' => 'First day of each month', 'what' => 'Balances to review for the previous month'],
        ['kind' => 'customer_follow_ups', 'title' => 'Customer payment follow-ups', 'when' => 'Daily', 'what' => 'Overdue bills and a reminder draft. Remind each customer at most every ' . max(1, (int)\App\Core\Rules::num('customer_followup_every_days', 3)) . ' days'],
        ['kind' => 'monthly_review', 'title' => 'Monthly buying and selling review', 'when' => 'First day of each month', 'what' => 'Compare purchases and sales with earlier periods, with buying rates and gross margins'],
        ['kind' => 'operator_compliance_watch', 'title' => 'Operator yard compliance & batta watch', 'when' => 'Every cycle', 'what' => 'Reminds operators of missing GPS/scanner/weight checks and recommends ₹' . (int)\App\Core\Rules::num('operator_batta_deduction_inr', 200) . ' batta cut after ' . (int)\App\Core\Rules::num('operator_check_grace_hours', 2) . ' hours'],
        ['kind' => 'wallet_low', 'title' => 'AI wallet watch', 'when' => 'After every AI call', 'what' => 'Alerts the owner when the AI wallet falls below the low mark'],
    ];
    foreach ($defs as &$d) {
        $d['last'] = DB::one("SELECT status, finished_at, created_at, last_error FROM jobs WHERE kind = ? ORDER BY id DESC LIMIT 1", [$d['kind']]);
    }
    Response::json(['automations' => $defs, 'recent' => DB::all('SELECT id, kind, status, attempts, run_after, finished_at, last_error FROM jobs ORDER BY id DESC LIMIT 30')]);
}, MONEY);

// ── Rules, notifications, audit ──────────────────────────────────────────────
$router->get('/rules', fn() => Response::json(DB::all("SELECT key, value, label, updated_at FROM rules WHERE key NOT IN ('document_ai_privacy', 'live_voice_enabled') ORDER BY key")), MONEY);
$router->put('/rules/{key}', function ($p) {
    if ($p['key'] === 'document_ai_privacy') throw new HttpError('Change document reading in Settings under AI assistant.', 403);
    if (in_array($p['key'], ['live_voice_enabled', 'agent_reply_language', 'live_voice_name', 'live_listening', 'live_design'], true)) throw new HttpError('Change this in Settings under AI assistant.', 403);
    $v = Request::body()['value'] ?? throw new HttpError('value is required', 422);
    $before = DB::one('SELECT value FROM rules WHERE key = ?', [$p['key']]) ?? throw new HttpError('Unknown rule', 404);
    DB::exec('UPDATE rules SET value = ?, updated_by = ?, updated_at = now() WHERE key = ?', [json_encode($v), Auth::id(), $p['key']]);
    Audit::log('update', 'rule', null, ['key' => $p['key'], 'value' => $before['value']], ['value' => $v]);
    Response::json(['ok' => true]);
}, OWNER);
$router->get('/notifications', fn() => Response::json(DB::all('SELECT * FROM notifications WHERE (user_id = ? OR role = ?) ORDER BY id DESC LIMIT 50', [Auth::id(), Auth::user()['role']])), ACCOUNT_ROLES);
$router->post('/notifications/read', function () {
    DB::exec('UPDATE notifications SET read_at = now() WHERE read_at IS NULL AND (user_id = ? OR role = ?)', [Auth::id(), Auth::user()['role']]);
    Response::json(['ok' => true]);
}, ACCOUNT_ROLES);
// What happened to one record, newest first: the Activity tab of its page.
$router->get('/audit/sales_order/{id}', fn($p) => Response::json(SalesOrders::activity((int)$p['id'])), ORDER_ROLES);
$router->get('/audit/{entity}/{id}', function ($p) {
    $entity = V::oneOf($p, 'entity', ['purchase_order', 'load', 'voucher', 'milling_batch', 'ledger', 'stock_item']);
    Response::json(DB::all('SELECT a.id, a.at, a.via, a.action, a.note, u.name AS user_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
                             WHERE a.entity = ? AND a.entity_id = ? ORDER BY a.id DESC LIMIT 100', [$entity, (int)$p['id']]));
}, MONEY);
$router->get('/audit', fn() => Response::json(DB::all('SELECT a.id, a.at, a.via, a.action, a.entity, a.entity_id, a.note, u.name AS user_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 200')), OWNER);
