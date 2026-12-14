<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Router;
use App\Core\V;
use App\Domain\Bank;
use App\Domain\PurchaseAdjustments;
use App\Domain\PurchaseBankPosting;
use App\Domain\Settlement;

/**
 * ERP actions beyond purchase (receipts, expenses, sales orders, repacking, milling output, claim follow-ups) behind
 * one tool, draft_erp_action. Each action is defined in workflows.json: its fields, how names resolve to ledgers,
 * items, batches or claims, and the screen route it calls. The card is minted here; on approval the route runs as the
 * signed-in user, so the screen's roles and checks apply.
 */
final class RouteActions
{
    /** @return array{0: array, 1: ?array, 2: bool} result for the model, card, is-action */
    public static function propose(array $a, int $cid): array
    {
        $action = V::oneOf($a, 'action', array_keys(Meta::actions())) ?? throw new HttpError('Choose one of the listed ERP actions.', 422);
        $def = Meta::actions()[$action];
        $values = [];
        $lines = [];
        $missing = [];
        $choices = [];
        foreach ($def['fields'] as $key => $f) {
            $raw = $a[$key] ?? null;
            if (is_string($raw)) $raw = trim($raw);
            if ($raw === null || $raw === '') {
                if (!empty($f['required'])) $missing[] = $f['label'];
                continue;
            }
            if (isset($f['resolve'])) {
                $found = self::resolve($f['resolve'], $raw);
                if ($found && !empty($found[0]['fuzzy'])) {
                    $missing[] = "{$f['label']}: \"$raw\" is not in the master; ask whether they meant one of these";
                    $choices[$f['label']] = array_column($found, 'name');
                    continue;
                }
                if (count($found) > 1) {
                    $missing[] = "{$f['label']}: more than one match";
                    $choices[$f['label']] = array_slice(array_column($found, 'name'), 0, 12);
                    continue;
                }
                if (!$found) {
                    // No near match: say so plainly; a list of unrelated names only confuses.
                    $customer = in_array('Sundry Debtors', $f['resolve']['ledger'] ?? [], true);
                    $missing[] = "{$f['label']}: \"$raw\" is not in the master" . ($customer ? '; ask whether to add it with create_customer' : '; ask for the exact name');
                    continue;
                }
                $values[$key] = (int)$found[0]['id'];
                $lines[] = [$f['label'], $found[0]['name']];
                continue;
            }
            [$value, $problem] = self::value($f, $raw);
            if ($problem !== null) {
                $missing[] = "{$f['label']}: $problem";
                continue;
            }
            $values[$key] = $value;
            $lines[] = [$f['label'], self::show($f, $value)];
        }
        foreach ($def['any_of'] ?? [] as $group) {
            if (!array_intersect_key($values, array_flip($group))) {
                $missing[] = 'one of ' . implode(', ', array_map(fn($k) => $def['fields'][$k]['label'], $group));
            }
        }
        if (!$missing && isset($def['unique_ledger'])) {
            $name = self::text($def['unique_ledger'], $values);
            if (DB::value('SELECT id FROM ledgers WHERE lower(name) = lower(?)', [$name])) $missing[] = "a different name: the ledger $name already exists, so use it";
        }
        if ($missing) {
            return [['action' => $action, 'missing' => $missing, 'ask' => 'Ask the user for ' . implode('; ', $missing) . '.']
                + ($choices ? ['choices' => $choices] : []), null, false];
        }
        if ($action === 'record_purchase_adjustment') {
            $po = DB::one('SELECT * FROM purchase_orders WHERE id = ?', [$values['po_id']]);
            $values['reason'] ??= isset($values['resold_kg']) ? 'Resale profit credit' : 'Agreed supplier rate credit';
            $terms = PurchaseAdjustments::terms($values, $po);
            $lines[] = ['Agreed rate per kg', Fmt::inr((float)$po['rate_per_kg'], 4)];
            if (!isset($values['profit_credit_inr'])) $lines[] = ['Resale credit', Fmt::rupees($terms['profit_credit_inr'])];
            if (!isset($values['adjusted_rate_per_kg']) && $terms['adjusted_rate_per_kg']) {
                $lines[] = ['Adjusted rate per kg', Fmt::inr($terms['adjusted_rate_per_kg'], 4)];
            }
        }
        if ($action === 'allocate_bank_payment') {
            $id = $values['bank_line_id'];
            $review = Bank::review($id);
            $line = DB::one('SELECT b.*, l.name AS bank FROM bank_lines b JOIN bank_statements s ON s.id = b.statement_id
                JOIN ledgers l ON l.id = s.bank_ledger_id WHERE b.id = ?', [$id]);
            $po = $values['po_id'];
            $allocation = PurchaseBankPosting::allocation($values);
            PurchaseBankPosting::tranche($allocation, $po, (float)$line['credit'] > 0);
            if (!$review['can_post'] || ($review['suggestion']['ledger_id'] ?? $allocation['ledger_id']) !== $allocation['ledger_id']) {
                throw new HttpError($review['posting_message'] ?? 'Check the supplier on this statement line.', 409);
            }
            $payment = Settlement::paymentReview($po, $allocation + ['amount' => $line['debit'], 'date' => $line['line_date']]);
            $discount = $payment['cash_discount'];
            if ($discount['ask']) return [['missing' => ['Does this payment get cash cutting?']], null, false];
            $values['review_token'] = $review['review_token'];
            $values['expected_cash_cutting'] = $discount['amount'];
            $lines[] = ['Paid from', $line['bank']];
            $lines[] = ['Statement debit', Fmt::rupees((float)$line['debit']) . ' · ' . $line['line_date']];
            $lines[] = ['Narration', $line['description']];
            $lines[] = ['Balance before payment', Fmt::rupees($payment['balance'])];
            if ($discount['amount']) $lines[] = ['Cash cutting', Fmt::rupees($discount['amount'])];
        }
        if ($action === 'settle_supplier_dispute') {
            $dispute = DB::one("SELECT d.*, l.name AS supplier, d.amount_inr - d.settled_amount_inr AS pending
                FROM supplier_disputes d JOIN ledgers l ON l.id = d.party_ledger_id WHERE d.id = ?
                AND d.status IN ('agreed_pending_receipt','partially_settled')", [$values['dispute_id']])
                ?? throw new HttpError('Choose an outstanding supplier dispute.', 409);
            $values['expected_pending_inr'] = (float)$dispute['pending'];
            if (($values['amount_inr'] ?? 0) > $values['expected_pending_inr']) throw new HttpError('Settlement exceeds the pending amount.', 422);
            $lines[] = ['Supplier', $dispute['supplier']];
            $lines[] = ['Dispute', $dispute['reason']];
            $lines[] = ['Pending', Fmt::rupees($values['expected_pending_inr'])];
            if (!isset($values['amount_inr'])) $lines[] = ['Settle in full', Fmt::rupees($values['expected_pending_inr'])];
            if (!isset($values['method'])) $lines[] = ['Settlement method', 'Receipt'];
            $lines[] = ['Books', 'Record the voucher separately.'];
        }
        if ($action === 'confirm_deal_terms' && isset($values['order_ref'])) {
            $po = DB::one('SELECT p.qty_kg, p.rate_input, p.rate_unit, p.rate_per_kg, p.delivery_place, p.payment_terms, p.cd_percent, i.name AS item
                FROM purchase_orders p JOIN stock_items i ON i.id = p.item_id WHERE p.id = ?', [(int)$values['order_ref']]);
            if ($po) {
                $pending = array_column(DB::all("SELECT label FROM po_checklist WHERE po_id = ? AND status = 'pending' ORDER BY key", [(int)$values['order_ref']]), 'label');
                $lines[] = ['Item', $po['item']];
                $lines[] = ['Quantity', rtrim(rtrim(number_format((float)$po['qty_kg'] / 1000, 3), '0'), '.') . ' t'];
                $rate = $po['rate_input'] !== null ? Fmt::inr((float)$po['rate_input'], 2) . '/' . $po['rate_unit'] : Fmt::inr((float)$po['rate_per_kg'], 2) . '/kg';
                $lines[] = ['Rate & delivery', $rate . ' · ' . ucfirst((string)$po['delivery_place']) . ' · ' . strtoupper((string)$po['payment_terms'])];
                $lines[] = ['Pending terms', $pending ? implode(', ', $pending) : 'All already checked'];
            }
        }
        if ($action === 'email_voucher' && isset($values['voucher']) && empty($values['to'])) {
            $partyEmail = trim((string)DB::value('SELECT l.email FROM vouchers v LEFT JOIN ledgers l ON l.id = v.party_ledger_id WHERE v.id = ?', [(int)$values['voucher']]));
            if ($partyEmail === '') {
                return [['action' => $action, 'missing' => ['Email address: no email is saved on this party ledger'],
                    'ask' => 'Ask the user for the email address to send this voucher to.'], null, false];
            }
            $values['to'] = $partyEmail;
            $lines[] = ['Email to', $partyEmail];
        }
        [$result, $card, $isAction] = PurchaseAssistant::card($action, ['action' => $action, 'values' => $values,
            'expected_hash' => self::snapshotHash($def, $values, false)], $cid, $def['title'], $lines);
        return [$result + ['action' => $action], $card + ['workflow' => $def['label']], $isAction];
    }

    /** Runs the approved action through its screen route as the signed-in user after verifying target state did not change. */
    public static function execute(string $action, array $payload): array
    {
        $def = Meta::actions()[$action] ?? throw new HttpError('This action is no longer available. Ask again.', 409);
        $values = (array)($payload['values'] ?? []);
        if (!empty($payload['expected_hash'])) {
            $currentHash = self::snapshotHash($def, $values, true);
            if ($currentHash !== $payload['expected_hash']) {
                throw new HttpError('Details changed since this card was prepared; review the updated values.', 409);
            }
        }
        [$method, $route] = explode(' ', $def['route'], 2);
        $path = preg_replace_callback('/\{(\w+)\}/', fn($m) => rawurlencode((string)($values[$m[1]]
            ?? throw new HttpError('This card is missing a value. Ask again.', 409))), $route);
        $body = self::fill($def['body'], $values);
        // Server-generated checks are stored on the card and never accepted as model arguments.
        $body += array_intersect_key($values, array_flip(['review_token', 'expected_cash_cutting', 'expected_pending_inr']));
        if (is_array($body)) $body['via'] ??= 'agent';
        $data = Router::call($method, $path, [], $body)['data'];
        $vars = $values + (is_array($data) ? array_filter($data, 'is_scalar') : []);
        $open = isset($def['open']) ? preg_replace_callback('/\{(\w+)\}/', fn($m) => (string)($vars[$m[1]] ?? $m[0]), $def['open']) : null;
        return ['text' => $def['done'] . (isset($data['tallied_message']) ? ' ' . $data['tallied_message'] : ''), 'action' => $action, 'record' => is_array($data) ? array_filter($data, 'is_scalar') : []]
            + ($open !== null && !str_contains($open, '{') ? ['destination' => $open] : []);
    }

    /** Deterministic SHA-256 of target financial/status/checklist revisions (immune to jsonb key reordering). */
    private static function snapshotHash(array $def, array $values, bool $lock): string
    {
        return hash('sha256', json_encode(self::snapshot($def, $values, $lock), JSON_UNESCAPED_UNICODE));
    }

    /** Snapshot key financial/status/checklist revisions for every resolved record so execute() rejects stale cards with 409. */
    private static function snapshot(array $def, array $values, bool $lock): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $snap = [];
        if (isset($values['dispute_id'])) {
            $snap['dispute'] = DB::one("SELECT party_ledger_id, status, reason, amount_inr, settled_amount_inr
                FROM supplier_disputes WHERE id = ?$suffix", [$values['dispute_id']]);
        }
        if (isset($values['party_ledger_id'])) {
            $snap['supplier'] = DB::one("SELECT name, group_id, is_active FROM ledgers WHERE id = ?$suffix", [$values['party_ledger_id']]);
        }
        foreach ($def['fields'] ?? [] as $key => $f) {
            if (!isset($f['resolve'], $values[$key])) continue;
            $id = (int)$values[$key];
            if (isset($f['resolve']['purchase_order'])) {
                $po = DB::one("SELECT id, ref_no, party_ledger_id, status, qty_kg, rate_input, rate_unit, rate_per_kg, delivery_place, payment_terms, cd_percent
                    FROM purchase_orders WHERE id = ?$suffix", [$id]);
                $terms = DB::all("SELECT key, value, status FROM po_checklist WHERE po_id = ? ORDER BY key", [$id]);
                $loads = DB::all("SELECT id, status, origin_net_kg, theni_net_kg FROM loads WHERE po_id = ? ORDER BY id", [$id]);
                $claims = DB::all("SELECT id, kind, status, amount FROM exceptions WHERE po_id = ? ORDER BY id", [$id]);
                if (isset($values['bank_line_id'])) {
                    $snap['payment'] = DB::all("SELECT id, status FROM vouchers WHERE po_id = ? ORDER BY id", [$id]);
                }
                $snap[$key] = ['po' => $po, 'terms' => $terms, 'loads' => $loads, 'claims' => $claims];
            } elseif (isset($f['resolve']['sales_order'])) {
                $so = DB::one("SELECT id, status, order_date, delivery_date, delivery_place, note FROM sales_orders WHERE id = ?$suffix", [$id]);
                $lines = DB::all("SELECT id, item_id, bags, kg, rate_per_kg FROM sales_order_lines WHERE order_id = ? ORDER BY id", [$id]);
                $snap[$key] = ['so' => $so, 'lines' => $lines];
            } elseif (isset($f['resolve']['milling_batch'])) {
                $snap[$key] = DB::one("SELECT id, status, input_kg, expected_dal_pct FROM milling_batches WHERE id = ?$suffix", [$id]);
            } elseif (isset($f['resolve']['claim'])) {
                $snap[$key] = DB::one("SELECT id, status, kind, amount, detail FROM exceptions WHERE id = ?$suffix", [$id]);
            } elseif (isset($f['resolve']['voucher'])) {
                $v = DB::one("SELECT id, status, voucher_no, voucher_date, party_ledger_id
                    FROM vouchers WHERE id = ?$suffix", [$id]);
                $partyEmail = ($v && $v['party_ledger_id'])
                    ? DB::value('SELECT email FROM ledgers WHERE id = ?', [(int)$v['party_ledger_id']]) : null;
                $snap[$key] = $v ? $v + ['party_email' => $partyEmail] : null;
            } elseif (isset($f['resolve']['load'])) {
                $snap[$key] = DB::one("SELECT id, status, scanner_status, origin_gross_kg, origin_tare_kg, theni_gross_kg, theni_tare_kg, tare_diff_kg, gross_diff_kg, weight_variance_explained_at
                    FROM loads WHERE id = ?$suffix", [$id]);
            } elseif (isset($f['resolve']['lorry_incident'])) {
                $snap[$key] = DB::one("SELECT id, owner_action, decided_at FROM lorry_incidents WHERE id = ?$suffix", [$id]);
            } elseif (isset($f['resolve']['batta_recommendation'])) {
                $snap[$key] = DB::one("SELECT id, status, recommended_amount, decided_at FROM staff_batta_recommendations WHERE id = ?$suffix", [$id]);
            }
        }
        return $snap;
    }

    /** "{place} - {name}" with the values filled in. */
    private static function text(string $template, array $values): string
    {
        return preg_replace_callback('/\{(\w+)\}/', fn($m) => (string)($values[$m[1]] ?? ''), $template);
    }

    /** Replaces "{field}" placeholders with values and drops what the user did not give. */
    private static function fill(mixed $template, array $values): mixed
    {
        if (is_string($template) && preg_match('/^\{(\w+)\}$/', $template, $m)) return $values[$m[1]] ?? null;
        if (is_string($template) && str_contains($template, '{')) return self::text($template, $values);
        if (!is_array($template)) return $template;
        $out = [];
        foreach ($template as $key => $item) {
            $filled = self::fill($item, $values);
            if ($filled !== null && $filled !== []) $out[$key] = $filled;
        }
        return array_is_list($template) ? array_values($out) : $out;
    }

    /** @return array<int, array{id: int, name: string}> matches for a name (every word said must appear), exact first; all candidates for '' */
    public static function resolve(array $spec, mixed $query): array
    {
        $q = trim((string)$query);
        $words = array_values(array_filter(array_map(fn($w) => mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u', '', $w)), preg_split('/\s+/u', $q) ?: [])));
        if (isset($spec['ledger'])) {
            [$where, $args] = self::words('lower(l.name || \' \' || coalesce(l.party_name, \'\'))', $words);
            $rows = DB::all("SELECT l.id, l.name, coalesce(l.party_name, '') AS party FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                WHERE l.is_active AND g.name = ANY(?::text[]) $where ORDER BY l.name LIMIT 60", [DB::arr($spec['ledger']), ...$args]);
            $exact = array_values(array_filter($rows, fn($r) => strcasecmp($r['name'], $q) === 0 || strcasecmp($r['party'], $q) === 0));
            if (!$rows && $q !== '') {
                // Nothing by its words: names that sound alike (or a name the user taught), to ask about, never to pick.
                return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'fuzzy' => true], \App\Domain\Ledgers::candidatesIn($spec['ledger'], $q));
            }
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], $exact ?: $rows);
        }
        if (isset($spec['item'])) {
            $alias = [];
            foreach (Meta::glossary()['commodities'] as $canonical => $names) foreach ($names as $name) $alias[mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u', '', $name))] = $canonical;
            [$where, $args] = self::words('lower(name || \' \' || coalesce(commodity, \'\'))', array_map(fn($w) => $alias[$w] ?? $w, $words));
            $rows = DB::all("SELECT id, name FROM stock_items WHERE is_active AND kind = ANY(?::text[]) $where ORDER BY name LIMIT 60",
                [DB::arr($spec['item']), ...$args]);
            $exact = array_values(array_filter($rows, fn($r) => strcasecmp($r['name'], $q) === 0));
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], $exact ?: $rows);
        }
        if (isset($spec['milling_batch'])) {
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], DB::all("SELECT b.id, b.batch_no || ' · ' || i.name AS name
                FROM milling_batches b JOIN stock_items i ON i.id = b.input_item_id WHERE b.status = 'running'
                AND (? = '' OR lower(b.batch_no) = lower(?) OR b.id::text = ?) ORDER BY b.id LIMIT 20", [$q, $q, $q]));
        }
        if (isset($spec['sales_order'])) {
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], DB::all("SELECT o.id, 'Order ' || o.order_no || ' · ' || l.name AS name
                FROM sales_orders o JOIN ledgers l ON l.id = o.customer_ledger_id WHERE o.status = ?
                AND (? = '' OR o.order_no::text = ? OR strpos(lower(l.name), lower(?)) > 0) ORDER BY o.id DESC LIMIT 20", [$spec['sales_order'], $q, $q, $q]));
        }
        if (isset($spec['voucher'])) {
            $number = preg_replace('/^(?:voucher|invoice|bill|no\.?|number|#)\s*/i', '', $q);
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], DB::all("SELECT v.id, t.name || ' ' || v.voucher_no || coalesce(' · ' || l.name, '') AS name
                FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id LEFT JOIN ledgers l ON l.id = v.party_ledger_id
                WHERE v.status = 'active' AND ? <> '' AND (lower(v.voucher_no) = lower(?) OR right(lower(v.voucher_no), length(?) + 1) IN ('/' || lower(?), '-' || lower(?)))
                ORDER BY v.id DESC LIMIT 20", [$number, $number, $number, $number, $number]));
        }
        if (isset($spec['purchase_order'])) {
            if ($spec['purchase_order'] === 'payable') {
                if (!preg_match('/^(?:(?:ref|po)\s*)?#?\s*(\d+)$/i', $q, $m)) return [];
                $byRef = DB::all("SELECT p.id, 'Ref ' || p.ref_no || ' · ' || l.name AS name
                    FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id
                    WHERE p.status IN ('open','complete') AND p.ref_no::text = ?", [$m[1]]);
                if ($byRef || preg_match('/^ref\b/i', $q)) return $byRef;
                return DB::all("SELECT p.id, 'Ref ' || p.ref_no || ' · ' || l.name AS name
                    FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id
                    WHERE p.status IN ('open','complete') AND p.id::text = ?", [$m[1]]);
            }
            $ref = preg_replace('/\D+/', '', $q);
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], DB::all("SELECT p.id, 'Ref ' || p.ref_no || ' · ' || l.name AS name
                FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id WHERE p.status IN ('open', 'draft')
                AND (? = '' OR p.ref_no::text = ? OR strpos(lower(l.name), lower(?)) > 0) ORDER BY p.id DESC LIMIT 20", [$q, $ref === '' ? '-' : $ref, $q]));
        }
        if (isset($spec['claim'])) {
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], DB::all("SELECT id, initcap(replace(kind, '_', ' ')) || ' #' || id AS name
                FROM exceptions WHERE status IN ('open', 'deferred') AND (? = '' OR id::text = ?) ORDER BY id DESC LIMIT 20", [$q, $q]));
        }
        if (isset($spec['load'])) {
            $plate = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $q));
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], DB::all("SELECT ld.id, ld.vehicle_no || ' · Ref ' || p.ref_no || ' (L' || ld.load_no || ')' AS name
                FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id
                WHERE ld.status <> 'rejected' AND (? = '' OR ld.id::text = ? OR (? <> '' AND strpos(upper(ld.vehicle_no), ?) > 0) OR p.ref_no::text = ?)
                ORDER BY ld.id DESC LIMIT 20", [$q, $q, $plate, $plate, $q]));
        }
        if (isset($spec['lorry_incident'])) {
            $plate = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $q));
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], DB::all("SELECT i.id, i.vehicle_no || ' · ' || replace(i.category, '_', ' ') || ' #' || i.id AS name
                FROM lorry_incidents i
                WHERE i.owner_action = 'pending' AND (? = '' OR i.id::text = ? OR (? <> '' AND strpos(upper(i.vehicle_no), ?) > 0))
                ORDER BY i.id DESC LIMIT 20", [$q, $q, $plate, $plate]));
        }
        if (isset($spec['batta_recommendation'])) {
            $plate = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $q));
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], DB::all("SELECT r.id, ld.vehicle_no || ' · ' || COALESCE(u.name, 'Operator') || ' · ₹' || r.recommended_amount::int || ' #' || r.id AS name
                FROM staff_batta_recommendations r JOIN loads ld ON ld.id = r.load_id LEFT JOIN users u ON u.id = r.operator_user_id
                WHERE r.status = 'pending' AND (? = '' OR r.id::text = ? OR (? <> '' AND strpos(upper(ld.vehicle_no), ?) > 0) OR strpos(lower(COALESCE(u.name, '')), lower(?)) > 0)
                ORDER BY r.id DESC LIMIT 20", [$q, $q, $plate, $plate, $q]));
        }
        throw new HttpError('This action cannot look up that kind of record.', 500);
    }

    /** SQL requiring every word inside the letters and digits of $column. @return array{0: string, 1: string[]} */
    private static function words(string $column, array $words): array
    {
        $words = array_slice(array_values(array_filter($words)), 0, 8);
        $sql = implode('', array_map(fn() => " AND strpos(regexp_replace($column, '[^[:alnum:]]', '', 'g'), ?) > 0", $words));
        return [$sql, $words];
    }

    /** @return array{0: mixed, 1: ?string} the typed value, or what is wrong with it */
    private static function value(array $f, mixed $raw): array
    {
        switch ($f['type']) {
            case 'number':
            case 'integer':
                if (!is_numeric($raw)) return [null, 'give a number'];
                if ($f['type'] === 'integer' && (float)$raw != (int)$raw) return [null, 'give a whole number'];
                $n = $f['type'] === 'integer' ? (int)$raw : round((float)$raw, $f['decimals'] ?? 3);
                if ((isset($f['min']) && $n < $f['min']) || (isset($f['max']) && $n > $f['max'])) return [null, 'that number is out of range'];
                return [$n, null];
            case 'date':
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$raw);
                return $d && $d->format('Y-m-d') === $raw ? [$raw, null] : [null, 'give the date as YYYY-MM-DD'];
            default:
                $text = mb_substr((string)$raw, 0, 300);
                if (!empty($f['code'])) $text = Meta::code($text);
                if (isset($f['pattern']) && !preg_match('/' . $f['pattern'] . '/uD', $text)) return [null, 'it should be ' . rtrim($f['format'] ?? 'in the right format', '.')];
                return [$text, null];
        }
    }

    private static function show(array $f, mixed $value): string
    {
        if (!empty($f['money'])) return Fmt::inr((float)$value, 2);
        if (in_array($value, ['supplier_advance', 'supplier_final', 'next_bill_offset'], true)) return ucfirst(str_replace('_', ' ', $value));
        if (is_float($value)) return rtrim(rtrim(number_format($value, $f['decimals'] ?? 3, '.', ','), '0'), '.');
        return (string)$value;
    }
}
