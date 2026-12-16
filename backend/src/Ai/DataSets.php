<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Rules;
use App\Domain\Bank;
use App\Domain\Settlement;
use App\Domain\SupplierDisputes;
use App\Domain\Purchase;
use App\Domain\PurchaseChecklist;
use App\Domain\PurchaseInsights;
use App\Domain\PurchaseVerification;
use App\Domain\Stock;
use App\Domain\Reports;
use App\Domain\OwnerReports;

/** Fixed, bound SQL the agent may read (no model-written SQL). Each returns compact rows + a card. */
final class DataSets
{
    /** Datasets computed here. Every other catalogued dataset reads its screen's API route (EntityReader). */
    public const BUILTIN = ['needs_you', 'open_deals', 'deal', 'stock', 'party_balances', 'lorries_recent', 'unit_cost', 'buyer_dues',
        'sales_recent', 'bank_open', 'books_summary', 'monthly_review', 'purchase_checklist', 'purchase_insights', 'briefing', 'notes', 'checklist_template', 'milling_yield_proposal'];

    public static function read(string $set, array $f): array
    {
        $f = self::normalizeFilters($set, $f);
        if (!in_array($set, self::BUILTIN, true)) return EntityReader::read($set, $f);
        if ($set === 'briefing') return Briefing::read(null);
        $money = Auth::seesMoney();
        if ((Auth::user()['role'] ?? '') === 'qc' && !in_array($set, ['lorries_recent'], true)) {
            throw new HttpError('Your role does not have access to this data.', 403);
        }
        return match ($set) {
            'needs_you' => $money ? self::needsYou() : (function () { $m = self::needsYouFor(); return ['result' => $m, 'card' => ['type' => 'needs_you', 'items' => $m['items'], 'accepted_silently' => $m['accepted_silently_7d']]]; })(),
            'open_deals' => self::openDeals($money),
            'deal' => self::deal((int)($f['ref_no'] ?? 0), $money),
            'stock' => self::stock($money),
            'party_balances' => $money ? self::balances((string)($f['name'] ?? '')) : throw new HttpError('Balances are visible to owner, manager and accountant only', 403),
            'lorries_recent' => self::lorries(),
            'unit_cost' => $money ? self::unitCost() : throw new HttpError('Ask the owner or accounts staff to view unit costs.', 403),
            'buyer_dues' => $money ? self::dues((string)($f['name'] ?? '')) : throw new HttpError('Dues are visible to owner, manager and accountant only', 403),
            'sales_recent' => $money ? self::salesRecent() : throw new HttpError('Sales are visible to owner, manager and accountant only', 403),
            'bank_open' => $money ? self::bankOpen() : throw new HttpError('Bank lines are visible to owner, manager and accountant only', 403),
            'books_summary' => $money ? self::booksSummary() : throw new HttpError('Accounts are visible to owner, manager and accountant only', 403),
            'monthly_review' => $money ? self::monthlyReview((string)($f['month'] ?? '')) : throw new HttpError('Accounts are visible to owner, manager and accountant only', 403),
            'purchase_checklist' => $money ? self::purchaseChecklist($f) : throw new HttpError('Ask the owner or accounts staff for the purchase checklist.', 403),
            'purchase_insights' => $money ? self::purchaseInsights((string)($f['month'] ?? '')) : throw new HttpError('Ask the owner or accounts staff for purchase insights.', 403),
            'notes' => self::notes($f, $money),
            'checklist_template' => self::checklistTemplate(),
            'milling_yield_proposal' => Auth::is('manager', 'mill', 'accountant', 'store')
                ? self::millingYieldProposal($f)
                : throw new HttpError('Milling yield breakdown is visible to mill and manager staff only.', 403),
            default => throw new HttpError("Unknown dataset $set", 422),
        };
    }

    /** Datasets about one purchase order, read by its record id. */
    private const ORDER_SETS = ['purchase_order', 'purchase_clearance', 'purchase_verification', 'purchase_settlement', 'purchase_delivery_schedule'];

    private static function normalizeFilters(string $set, array $f): array
    {
        if (in_array($set, [...self::ORDER_SETS, 'purchase_checklist', 'deal'], true)) return self::orderFilters($set, $f);
        if (isset($f['id']) && $f['id'] !== '' && $f['id'] !== null) return $f;
        $aliases = match ($set) {
            'supplier_position', 'ledger_statement' => ['party_ledger_id', 'supplier_id', 'ledger_id'],
            default => [],
        };
        foreach ($aliases as $key) {
            if (isset($f[$key]) && $f[$key] !== '' && $f[$key] !== null) {
                $f['id'] = $f[$key];
                break;
            }
        }
        return $f;
    }

    /**
     * One order by its Ref or record id, whichever filter it came in: people and the agent say the Ref (3796), screens use
     * the id (22). An id that is no order's is read as a Ref.
     */
    private static function orderFilters(string $set, array $f): array
    {
        $value = fn(string ...$keys) => array_values(array_filter(array_map(fn($k) => $f[$k] ?? null, $keys), fn($v) => $v !== null && $v !== ''))[0] ?? null;
        $number = fn(mixed $v) => is_scalar($v) ? PurchaseOrderResolver::parseRefFromChoice((string)$v) : null;
        [$saidRef, $saidId] = [$value('ref_no'), $value('id', 'po_id')];
        $byRef = fn(?int $ref) => $ref === null ? null : DB::one('SELECT id, ref_no FROM purchase_orders WHERE ref_no = ?', [$ref]);
        $po = $byRef($number($saidRef))
            ?? (($id = $number($saidId)) === null ? null : (DB::one('SELECT id, ref_no FROM purchase_orders WHERE id = ?', [$id]) ?? $byRef($id)));
        if ($po === null) {
            if ($saidRef !== null && $saidId === null && in_array($set, self::ORDER_SETS, true)) {
                throw new HttpError("No purchase order with Ref $saidRef. Use find_records to look it up by supplier or item.", 404);
            }
            return in_array($set, self::ORDER_SETS, true) && $saidId !== null ? ['id' => $saidId] + $f : $f;
        }
        $f = array_diff_key($f, ['id' => true, 'po_id' => true, 'ref_no' => true]);
        return $f + (in_array($set, self::ORDER_SETS, true) ? ['id' => (int)$po['id']] : ['ref_no' => (int)$po['ref_no']]);
    }

    /**
     * Notes search: words in any spelling (full text plus trigram likeness), narrowed by Ref, party and dates. Deal
     * notes, revision reasons, claim notes and visit notes can carry rates and amounts, so they are for money roles;
     * material plan notes are for every purchase role.
     */
    private static function notes(array $f, bool $money): array
    {
        $q = trim((string)($f['q'] ?? ''));
        $ref = (int)($f['ref_no'] ?? 0);
        $name = trim((string)($f['name'] ?? ''));
        $from = is_string($f['from'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['from']) ? $f['from'] : '1900-01-01';
        $to = is_string($f['to'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['to']) ? $f['to'] : '2999-12-31';
        if ($q === '' && !$ref && $name === '') throw new HttpError('Say what to look for in the notes: words, a Ref or a party.', 422);
        // Non-money roles see operational material plan notes only; exclude any commercial/rate/rupee/payment/deduction phrases at source.
        $planMoneyFilter = $money ? ''
            : " AND pl.notes !~* '(₹|\\y(?:rs|inr|rupees?|rubai|rooba|ரூபாய்)\\y|/\\s*(?:kg|qtl|mt|ton)|\\y(?:rate|price)\\s*(?:of|is|=|:|@|\\d)|\\y(?:debit\\s*note|credit\\s*note|deduct(?:ion)?|rebate|discount|reduction|cutting|cd|tds|gst|freight\\s*(?:charge|amount|rs|₹|\\d)|settlement|payment|balance|advance\\s+amount|per\\s+(?:kg|qtl|quintal|ton))\\y|விலை|குறைப்பு|தள்ளுபடி|கழிவு|வாடகை|பணம்)'";
        $sources = ["SELECT 'Material plan' AS source, pl.updated_at AS at, p.ref_no, l.name AS party, pl.notes AS text, '/purchase/lorries/' || ld.id AS link
              FROM purchase_load_plans pl JOIN loads ld ON ld.id = pl.load_id JOIN purchase_orders p ON p.id = ld.po_id JOIN ledgers l ON l.id = p.party_ledger_id
              WHERE pl.notes IS NOT NULL$planMoneyFilter"];
        if ($money) {
            $sources[] = "SELECT 'Deal note', p.created_at, p.ref_no, l.name, p.note, '/purchase/deals/' || p.id FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id WHERE p.note IS NOT NULL";
            $sources[] = "SELECT 'Change: ' || r.field || ' ' || coalesce(r.old_value, '') || ' → ' || coalesce(r.new_value, ''), r.at, p.ref_no, l.name, r.reason, '/purchase/deals/' || p.id
                FROM po_revisions r JOIN purchase_orders p ON p.id = r.po_id JOIN ledgers l ON l.id = p.party_ledger_id WHERE r.reason IS NOT NULL";
            $sources[] = "SELECT 'Claim ' || x.kind || ': ' || e.action, e.at, p.ref_no, l.name, e.note, '/needs-you?claim=' || x.id
                FROM exception_events e JOIN exceptions x ON x.id = e.exception_id JOIN loads ld ON ld.id = x.load_id JOIN purchase_orders p ON p.id = ld.po_id
                JOIN ledgers l ON l.id = p.party_ledger_id WHERE e.note IS NOT NULL";
            $sources[] = "SELECT 'Customer visit', v.visit_date::timestamptz, NULL::integer, l.name, v.note, '/sales' FROM customer_visits v JOIN ledgers l ON l.id = v.customer_ledger_id";
        }
        // Past voice and chat conversations belonging to the signed-in user: preserve per-message channel and extract Ref mentions.
        $uid = Auth::id();
        $sources[] = "SELECT CASE WHEN COALESCE(m.source_channel, c.channel) = 'voice' THEN 'Voice call note' ELSE 'Chat note' END,
                m.created_at,
                COALESCE(m.ref_no, substring(m.masked_content FROM '(?i)\\yref\\s*#?\\s*(\\d{1,8})\\y')::integer),
                COALESCE(c.title, ''),
                m.masked_content,
                ''
            FROM ai_messages m JOIN ai_conversations c ON c.id = m.conversation_id
            WHERE c.user_id = $uid AND NOT c.archived AND m.role IN ('user', 'assistant') AND m.masked_content IS NOT NULL AND length(btrim(m.masked_content)) >= 12
              AND m.masked_content NOT LIKE '[ERP %'";
        $rows = DB::all('SELECT source, at::date AS date, ref_no, party, text, link,
                (CASE WHEN ? = \'\' THEN 0 ELSE ts_rank(to_tsvector(\'simple\', text), websearch_to_tsquery(\'simple\', ?)) + word_similarity(lower(?), lower(text)) END) AS score
            FROM (' . implode(' UNION ALL ', $sources) . ') n
            WHERE btrim(text) <> \'\' AND at::date BETWEEN ? AND ?
              AND (? = 0 OR ref_no = ? OR text ~* (\'(?i)\\yref\\s*#?\\s*\' || ?::text || \'\\y\'))
              AND (? = \'\' OR party ILIKE \'%\' || ? || \'%\')
              AND (? = \'\' OR to_tsvector(\'simple\', text) @@ websearch_to_tsquery(\'simple\', ?) OR word_similarity(lower(?), lower(text)) > 0.4)
            ORDER BY score DESC, at DESC LIMIT 20', [$q, $q, $q, $from, $to, $ref, $ref, $ref, $name, $name, $q, $q, $q]);
        $rows = array_map(fn($r) => ['source' => $r['source'], 'date' => $r['date'], 'ref_no' => $r['ref_no'], 'party' => $r['party'],
            'text' => mb_substr((string)$r['text'], 0, 600), 'link' => $r['link']], $rows);
        return ['result' => ['matches' => $rows, 'count' => count($rows)] + ($rows ? [] : ['note' => 'Nothing written down matches.']),
            'card' => ['type' => 'table', 'title' => 'Notes · ' . ($q !== '' ? "“{$q}”" : ($ref ? "Ref $ref" : $name)), 'columns' => ['Date', 'Ref', 'Note'],
                'rows' => array_map(fn($r) => [$r['date'], $r['ref_no'] ?? '', $r['source'] . ': ' . mb_substr($r['text'], 0, 140)], $rows)]];
    }

    /** The permanent checklist points every deal carries. */
    private static function checklistTemplate(): array
    {
        $rows = DB::all('SELECT key, label, hint FROM checklist_templates WHERE is_active ORDER BY sort');
        return ['result' => ['points' => $rows], 'card' => ['type' => 'table', 'title' => 'Deal checklist points', 'link' => '/purchase/checklist',
            'columns' => ['Point', 'Means'], 'rows' => array_map(fn($r) => [$r['label'], (string)($r['hint'] ?? '')], $rows)]];
    }

    private static function purchaseChecklist(array $f): array
    {
        $list = PurchaseChecklist::read();
        $ref = (int)($f['ref_no'] ?? 0);
        $tasks = array_values(array_filter($list['tasks'], fn($task) => !$ref || $task['ref_no'] === $ref));
        $deals = array_values(array_filter($list['deals'], fn($deal) => !$ref || $deal['ref_no'] === $ref));
        $due = array_filter($tasks, fn($task) => $task['due']);
        $rows = array_slice($tasks, 0, 20);
        return ['result' => ['date' => $list['date'], 'due_count' => count($due), 'tasks' => $rows,
                'deals' => array_slice($deals, 0, 10), 'total_rows' => count($deals), 'partial_coverage' => count($deals) > 10],
            'card' => ['type' => 'table', 'title' => 'Purchase checklist', 'link' => '/purchase/checklist',
                'columns' => ['Ref', 'Task', 'When'], 'rows' => array_map(fn($task) => [$task['ref_no'], $task['detail'],
                    $task['due'] ? 'Due' : 'Upcoming'], $rows)]];
    }

    private static function purchaseInsights(string $month): array
    {
        $month = $month ?: (new \DateTimeImmutable('first day of next month'))->format('Y-m');
        $insights = PurchaseInsights::summary($month);
        $season = array_slice($insights['season'], 0, 12);
        return ['result' => ['month' => $month, 'season' => $season, 'negative_stock' => array_slice($insights['negative_stock'], 0, 15),
            'overpayments_through' => $insights['overpayments_through'], 'overpayments' => array_slice($insights['overpayments'], 0, 15)],
            'card' => ['type' => 'table', 'title' => 'Seasonal purchase planning', 'link' => '/purchase/checklist?month=' . $month,
                'columns' => ['Item', 'Sales history (kg)', 'Finished on hand (kg)', 'Estimated raw purchase (kg)'],
                'rows' => array_map(fn($row) => [$row['item'], $row['demand_kg'], $row['finished_kg'], $row['raw_purchase_kg'] ?? 'Insufficient basis'], $season)]];
    }

    private static function monthlyReview(string $month): array
    {
        $month = $month ?: (new \DateTimeImmutable('first day of previous month'))->format('Y-m');
        $report = OwnerReports::monthlyReview($month);
        return ['result' => $report, 'card' => ['type' => 'table', 'title' => 'Monthly buying and selling review',
            'link' => '/reports/monthly-review?month=' . $month, 'columns' => ['What changed'],
            'rows' => array_map(fn($note) => [$note], $report['notes'])]];
    }

    /** Needs-you list as a screen shows it: rupee amounts only for owner, manager and accountant. */
    public static function needsYouFor(): array
    {
        $r = self::needsYou()['result'];
        if (Auth::seesMoney()) return $r;
        foreach ($r['items'] as &$i) { $i['amount'] = null; $i['text'] = trim(preg_replace('/\s*-?\s*₹[\d,\.]+\s*/u', ' ', (string)$i['text'])); }
        unset($r['total_amount']);
        return $r;
    }

    public static function needsYou(): array
    {
        $items = [];
        foreach (DB::all("SELECT e.id, e.kind, e.amount, e.detail, ld.vehicle_no, ld.id AS load_id, p.ref_no, l.name AS party
                            FROM exceptions e LEFT JOIN loads ld ON ld.id = e.load_id LEFT JOIN purchase_orders p ON p.id = COALESCE(e.po_id, ld.po_id)
                            LEFT JOIN ledgers l ON l.id = p.party_ledger_id WHERE e.status = 'open' ORDER BY e.id") as $e) {
            $d = json_decode((string)$e['detail'], true) ?: [];
            $text = match ($e['kind']) {
                'weight_shortage' => sprintf('%s short %s kg - %s (%s)', $e['party'] ?? '', $d['short_kg'] ?? '?', Fmt::inr((float)$e['amount']), $e['vehicle_no']),
                'rate_difference' => sprintf('Rate ₹%s agreed vs ₹%s billed - %s', $d['agreed'] ?? '?', $d['billed'] ?? '?', $e['party'] ?? ''),
                'gps_missing' => 'GPS photo missing - lorry ' . $e['vehicle_no'] . (isset($d['why']) ? ' (' . $d['why'] . ')' : ''),
                'yield' => sprintf('Yield %s%% vs %s%% expected - batch %s', $d['dal_pct'] ?? '?', $d['expected'] ?? '?', $d['batch_id'] ?? ''),
                default => ucfirst(str_replace('_', ' ', $e['kind'])) . ($e['kind'] === 'quality' ? ' claim' : '')
                    . ($e['ref_no'] ? " - Ref {$e['ref_no']}" : '') . ($e['party'] ? " ({$e['party']})" : '') . ($e['vehicle_no'] ? " {$e['vehicle_no']}" : ''),
            };
            $items[] = ['exception_id' => (int)$e['id'], 'kind' => $e['kind'], 'text' => $text, 'amount' => $e['amount'] !== null ? (float)$e['amount'] : null,
                        'ref_no' => $e['ref_no'], 'load_id' => $e['load_id'] ? (int)$e['load_id'] : null];
        }
        $hours = (int)Rules::num('po_inactivity_hours', 24);
        foreach (PurchaseChecklist::quietDeals($hours) as $p) {
            $items[] = ['kind' => 'inactive_deal', 'text' => "No activity on Ref {$p['ref_no']} ({$p['party']}) for over {$hours} h", 'ref_no' => $p['ref_no']];
        }
        if (Auth::is('manager', 'accountant', 'mill', 'store')) {
            foreach (DB::all("SELECT pl.load_id, l.vehicle_no, po.ref_no, i.name AS item,
                    COALESCE(rl.kg_left, l.theni_net_kg, 0) AS kg, pl.wait_days, pl.planned_on
                FROM purchase_load_plans pl
                JOIN loads l ON l.id = pl.load_id
                JOIN purchase_orders po ON po.id = l.po_id
                JOIN stock_items i ON i.id = po.item_id
                LEFT JOIN raw_lots rl ON rl.load_id = pl.load_id
                WHERE pl.mode = 'wait'
                  AND pl.milling_batch_id IS NULL
                  AND pl.completed_at IS NULL
                  AND pl.remind_at IS NOT NULL
                  AND pl.remind_at <= clock_timestamp()
                  AND l.status <> 'rejected'
                ORDER BY pl.remind_at, pl.load_id") as $w) {
                $kgStr = rtrim(rtrim(number_format((float)$w['kg'], 3), '0'), '.') . ' kg';
                $items[] = [
                    'kind' => 'processing_wait_due',
                    'load_id' => (int)$w['load_id'],
                    'ref_no' => (int)$w['ref_no'],
                    'vehicle_no' => $w['vehicle_no'],
                    'kg' => round((float)$w['kg'], 3),
                    'text' => "Milling wait due for lorry {$w['vehicle_no']} · Ref {$w['ref_no']} ({$w['item']} · {$kgStr})",
                    'link' => "/purchase/lorries/{$w['load_id']}",
                ];
            }
        }
        if (Auth::is('manager', 'mill')) {
            foreach (DB::all("SELECT b.id, b.batch_no, b.input_kg, b.alert_hours, i.name AS item,
                    EXTRACT(EPOCH FROM (clock_timestamp() - b.started_at)) / 3600.0 AS elapsed_hours
                FROM milling_batches b JOIN stock_items i ON i.id = b.input_item_id
                WHERE b.status = 'running'
                  AND (
                      b.expected_end <= clock_timestamp()
                      OR b.started_at + make_interval(hours => COALESCE(b.alert_hours, 48)) <= clock_timestamp()
                  )
                  AND (b.ready_snoozed_until IS NULL OR b.ready_snoozed_until <= clock_timestamp())
                ORDER BY b.started_at, b.id") as $mb) {
                $hrs = (int)($mb['alert_hours'] ?? 48);
                $kgStr = rtrim(rtrim(number_format((float)$mb['input_kg'], 3), '0'), '.') . ' kg';
                $items[] = [
                    'kind' => 'milling_ready',
                    'batch_id' => (int)$mb['id'],
                    'batch_no' => $mb['batch_no'],
                    'input_kg' => round((float)$mb['input_kg'], 3),
                    'alert_hours' => $hrs,
                    'elapsed_hours' => round((float)$mb['elapsed_hours'], 1),
                    'text' => "Batch {$mb['batch_no']} ({$mb['item']} · {$kgStr}) reached {$hrs}h — confirm yield breakdown to finish",
                    'link' => "/milling/{$mb['id']}",
                ];
            }
        }
        if (Auth::is('manager', 'mill', 'store', 'qc')) {
            foreach (DB::all("SELECT i.id, i.vehicle_no, i.category, i.load_id FROM lorry_incidents i WHERE i.owner_action = 'pending' ORDER BY i.id") as $inc) {
                $items[] = ['kind' => 'lorry_incident', 'incident_id' => (int)$inc['id'], 'load_id' => $inc['load_id'] ? (int)$inc['load_id'] : null,
                    'text' => 'Problem Box incident pending: ' . $inc['vehicle_no'] . ' (' . str_replace('_', ' ', $inc['category']) . ')'];
            }
            foreach (DB::all("SELECT ld.id AS load_id, ld.vehicle_no, v.watchlist_reason, p.ref_no FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id
                               JOIN vehicles v ON v.regn_no = ld.vehicle_no WHERE v.watchlisted = TRUE AND ld.status IN ('arriving','reading','needs_you','accepted') ORDER BY ld.id DESC LIMIT 20") as $wl) {
                $items[] = ['kind' => 'watchlist_lorry_arrival', 'load_id' => (int)$wl['load_id'], 'ref_no' => $wl['ref_no'],
                    'text' => "Watchlisted lorry {$wl['vehicle_no']} in yard (Ref {$wl['ref_no']}) — {$wl['watchlist_reason']}"];
            }
        }
        if (Auth::is('owner')) {
            foreach (DB::all("SELECT r.id, r.load_id, r.recommended_amount, ld.vehicle_no, u.name AS op_name FROM staff_batta_recommendations r
                               JOIN loads ld ON ld.id = r.load_id LEFT JOIN users u ON u.id = r.operator_user_id WHERE r.status = 'pending' ORDER BY r.id") as $b) {
                $items[] = ['kind' => 'batta_recommendation', 'batta_id' => (int)$b['id'], 'load_id' => (int)$b['load_id'],
                    'amount' => (float)$b['recommended_amount'],
                    'text' => sprintf('Batta cut review: %s (%s) · %s', $b['op_name'] ?: 'Operator', $b['vehicle_no'], Fmt::inr((float)$b['recommended_amount'], 0))];
            }
        }
        $accepted = (int)DB::value("SELECT COUNT(*) FROM loads WHERE accepted_by = 'auto' AND created_at > now() - interval '7 days'");
        $result = ['count' => count($items), 'items' => $items, 'accepted_silently_7d' => $accepted];
        $cardItems = $items;
        if (Auth::seesMoney()) {
            $bank = Bank::pendingAllocations();
            $disputes = SupplierDisputes::list(null, 'pending');
            $positions = array_column(Settlement::listSupplierPositions(array_unique(array_column($disputes, 'party_ledger_id'))),
                null, 'party_ledger_id');
            foreach ($bank as $line) $cardItems[] = ['kind' => 'bank_allocation', 'text' => $line['prompt']];
            foreach ($disputes as &$dispute) {
                $position = $positions[$dispute['party_ledger_id']];
                $dispute += array_intersect_key($position, array_flip(['ledger_balance','agreed_disputes_pending',
                    'net_receivable','net_payable','summary']));
                $cardItems[] = ['kind' => 'supplier_dispute', 'text' => $dispute['supplier'] . ' · Dispute #' . $dispute['id']
                    . ' · ' . Fmt::rupees((float)$dispute['pending_inr']) . ' pending. ' . $position['summary']];
            }
            unset($dispute);
            $result['bank_allocations_pending'] = $bank;
            $result['supplier_disputes'] = $disputes;
            $result['count'] = count($cardItems);
        }
        $card = ['type' => 'needs_you', 'items' => $cardItems, 'accepted_silently' => $accepted];
        return ['result' => $result, 'card' => $card];
    }

    private static function openDeals(bool $money): array
    {
        $totalRows = (int)DB::value("SELECT count(*) FROM purchase_orders WHERE status IN ('open','draft')");
        $rows = DB::all("SELECT p.id, p.ref_no, p.order_date, l.name AS party, i.name AS item, p.qty_kg, p.rate_per_kg, pg.loads, pg.billed_kg, pg.received_kg, pg.short_kg, p.status
                           FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id JOIN stock_items i ON i.id = p.item_id JOIN po_progress pg ON pg.po_id = p.id
                          WHERE p.status IN ('open','draft') ORDER BY p.ref_no DESC LIMIT 30");
        foreach ($rows as &$r) {
            if (!$money) unset($r['rate_per_kg']);
            $r['remaining_kg'] = max(0.0, round((float)$r['qty_kg'] - (float)$r['received_kg'], 3));
        }
        unset($r);
        return ['result' => ['deals' => $rows, 'total_rows' => $totalRows, 'partial_coverage' => $totalRows > count($rows)],
            'card' => ['type' => 'table', 'title' => 'Open deals', 'link' => '/purchase/deals',
                'columns' => ['Ref', 'Party', 'Qty', 'Received', 'Loads'],
                'rows' => array_map(fn($r) => [$r['ref_no'], $r['party'], number_format((float)$r['qty_kg'] / 1000, 1) . ' t', number_format((float)$r['received_kg'] / 1000, 2) . ' t', $r['loads']], $rows)]];
    }

    private static function deal(int $ref, bool $money): array
    {
        $id = DB::value('SELECT id FROM purchase_orders WHERE ref_no = ?', [$ref]) ?? throw new HttpError("No deal with Ref $ref", 404);
        $po = Purchase::get((int)$id);
        $clear = $money ? Purchase::clearance((int)$id) : null;
        $remainingKg = max(0.0, round((float)$po['qty_kg'] - (float)$po['received_kg'], 3));
        $result = ['ref_no' => $po['ref_no'], 'party' => $po['party'], 'qty_kg' => (float)$po['qty_kg'], 'billed_kg' => (float)$po['billed_kg'],
                   'received_kg' => (float)$po['received_kg'], 'remaining_kg' => $remainingKg, 'short_kg' => (float)$po['short_kg'], 'status' => $po['status'],
                   'balance_payable' => $clear['balance_payable'] ?? null, 'loads' => (int)$po['loads'], 'pending_loads' => (int)$po['pending_loads']];
        if ($money) {
            $verify = PurchaseVerification::read((int)$id);
            if (isset($verify['adjustments'])) $result['adjustments'] = $verify['adjustments'];
            $result += ['verification' => $verify['verification'], 'clearance' => $verify['clearance'],
                'pending_tasks' => array_slice($verify['tasks'], 0, 10), 'petty_expense_total' => $verify['petty_expense_total'],
                'verification_link' => "/purchase/deals/$id?tab=verification"];
        }
        return ['result' => $result, 'card' => ['type' => 'deal', 'po' => $po, 'clearance' => $clear]];
    }

    private static function millingYieldProposal(array $f): array
    {
        $batchId = (int)($f['id'] ?? 0);
        if ($batchId <= 0) {
            $q = trim((string)($f['q'] ?? ''));
            if ($q !== '') {
                $batchId = (int)(DB::value("SELECT id FROM milling_batches WHERE status = 'running' AND batch_no ILIKE '%' || ? || '%' ORDER BY id DESC LIMIT 1", [$q]) ?? 0);
            }
            if ($batchId <= 0) {
                $batchId = (int)(DB::value("SELECT id FROM milling_batches WHERE status = 'running' ORDER BY expected_end NULLS LAST, id DESC LIMIT 1") ?? 0);
            }
        }
        if ($batchId <= 0) {
            throw new HttpError('No running milling batch found. Open a milling batch first.', 404);
        }
        $prop = Stock::yieldProposal($batchId);
        return ['result' => $prop, 'card' => ['type' => 'milling_yield_box'] + $prop];
    }

    private static function stock(bool $money): array
    {
        $s = Stock::visible();
        $rows = array_map(fn($r) => ['item' => $r['name'], 'state' => $r['state'], 'bags' => (float)$r['bags'], 'kg' => (float)$r['kg']] + ($money ? ['value' => (float)$r['value']] : []), $s['rows']);
        return ['result' => ['rows' => $rows, 'totals' => $s['totals'], 'below_reorder' => $s['below_reorder']],
                'card' => ['type' => 'stock', 'rows' => $rows, 'totals' => $s['totals'], 'link' => '/stock']];
    }

    private static function balances(string $name): array
    {
        $rows = DB::all("SELECT b.ledger_id, b.name, b.balance, count(*) OVER () AS total_rows
            FROM ledger_balances b JOIN ledger_groups g ON g.id = b.group_id
            WHERE g.name IN ('Sundry Creditors','Sundry Debtors')
              AND (? = '' OR b.name ILIKE '%' || ? || '%' OR similarity(b.name, ?) > 0.25)
              AND (b.balance <> 0 OR (g.name = 'Sundry Creditors' AND (? <> '' OR EXISTS (
                  SELECT 1 FROM supplier_disputes d WHERE d.party_ledger_id = b.ledger_id
                    AND d.status IN ('agreed_pending_receipt','partially_settled')))))
            ORDER BY lower(b.name) = lower(?) DESC, abs(b.balance) DESC, b.ledger_id LIMIT 15", array_fill(0, 5, $name));
        $totalRows = (int)($rows[0]['total_rows'] ?? 0);
        $positions = array_column(Settlement::listSupplierPositions(array_column($rows, 'ledger_id')), null, 'party_ledger_id');
        $rows = array_map(function ($r) use ($positions) {
            $balance = (float)$r['balance'];
            $row = ['party' => $r['name'], 'ledger_id' => $r['ledger_id'], 'balance' => $balance,
                'side' => $balance < 0 ? 'Cr (we owe)' : ($balance > 0 ? 'Dr (they owe)' : 'Settled')];
            $p = $positions[$r['ledger_id']] ?? null;
            if ($p) $row += ['invoiced' => $p['total_invoiced'], 'paid' => $p['total_paid'],
                'agreed_disputes' => $p['agreed_disputes_pending'], 'open_load_claims' => $p['open_load_claims'],
                'net_receivable' => $p['net_receivable'], 'net_payable' => $p['net_payable'], 'position_summary' => $p['summary']];
            return $row;
        }, $rows);
        return ['result' => ['rows' => $rows, 'total_rows' => $totalRows, 'partial_coverage' => $totalRows > count($rows)],
            'card' => ['type' => 'table', 'title' => 'Party balances', 'columns' => ['Party', 'Ledger balance', 'Position'],
                'rows' => array_map(fn($r) => [$r['party'], Fmt::inr(abs($r['balance']), 2), $r['position_summary'] ?? $r['side']], $rows)]];
    }

    private static function lorries(): array
    {
        $totalRows = (int)DB::value('SELECT count(*) FROM loads');
        $rows = DB::all("SELECT ld.id, ld.vehicle_no, p.ref_no, ld.load_no, ld.status, ld.origin_net_kg, ld.theni_net_kg, ld.shortage_kg, ld.created_at
                           FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id ORDER BY ld.id DESC LIMIT 10");
        return ['result' => ['lorries' => $rows, 'total_rows' => $totalRows, 'partial_coverage' => $totalRows > count($rows)],
            'card' => ['type' => 'table', 'title' => 'Recent lorries', 'link' => '/purchase/lorries',
                'columns' => ['Lorry', 'Ref', 'Status', 'Short kg'],
                'rows' => array_map(fn($r) => [$r['vehicle_no'], $r['ref_no'] . ' / L' . $r['load_no'], str_replace('_', ' ', $r['status']), $r['shortage_kg']], $rows)]];
    }

    /** Frozen batch cost, apportioned across saleable outputs when the batch closed. */
    private static function unitCost(): array
    {
        $b = Reports::unitCosts(limit: 1)[0] ?? null;
        if (!$b) return ['result' => ['note' => 'No finished milling batch yet'], 'card' => ['type' => 'notice', 'text' => 'Unit cost appears after the first finished milling batch.']];
        $raw = (float)$b['raw_cost'];
        $exp = (float)$b['expense_value'];
        $dal = (float)$b['dal_kg'];
        $cost = $b['cost_per_kg_dal'] !== null ? (float)$b['cost_per_kg_dal'] : null;
        return ['result' => ['batch' => $b['batch_no'], 'lots' => $b['lots'], 'raw_cost' => $raw, 'expenses' => $exp, 'dal_kg' => $dal, 'cost_per_kg' => $cost],
                'card' => ['type' => 'table', 'title' => 'Unit cost - ' . $b['batch_no'], 'columns' => ['', ''],
                    'rows' => [['Raw urad', Fmt::inr($raw)], ['Production expenses', Fmt::inr($exp)], ['Dal produced', number_format($dal) . ' kg'], ['Dal cost', $cost !== null ? Fmt::inr($cost, 2) . ' / kg' : '-']]]];
    }

    /** Buyers' unpaid bills, oldest first. */
    private static function dues(string $name): array
    {
        $rows = array_values(array_filter(\App\Domain\Sales::dues(), fn($r) => $name === '' || stripos($r['party'], $name) !== false));
        $total = array_sum(array_map(fn($r) => (float)$r['pending'], $rows));
        return ['result' => ['total_pending' => $total, 'bills' => array_map(fn($r) => ['party' => $r['party'], 'invoice' => $r['bill'], 'pending' => (float)$r['pending'],
                    'bill_date' => $r['bill_date'], 'days_overdue' => $r['days_overdue']], $rows)],
                'card' => ['type' => 'table', 'title' => 'Buyer dues - ' . Fmt::inr($total), 'link' => '/sales',
                    'columns' => ['Party', 'Invoice', 'Pending', 'Overdue'],
                    'rows' => array_map(fn($r) => [$r['party'], $r['bill'], Fmt::inr((float)$r['pending']), $r['days_overdue'] ? $r['days_overdue'] . ' days' : '-'], $rows)]];
    }

    private static function salesRecent(): array
    {
        $from = date('Y-m-d', strtotime('-60 days'));
        $to = date('Y-m-d');
        $raw = \App\Domain\Sales::list($from, $to);
        $partial = count($raw) >= 500;
        // Exclude cancelled sales vouchers so neither tables nor charts overstate sales.
        $rows = array_values(array_filter($raw, fn($r) => ($r['status'] ?? 'active') === 'active'));
        return ['result' => ['invoices' => array_map(fn($r) => ['no' => $r['voucher_no'], 'date' => $r['voucher_date'], 'party' => $r['party'], 'kg' => (float)$r['kg'], 'total' => (float)$r['total']], $rows),
            'total_rows' => count($rows), 'partial_coverage' => $partial],
                'card' => ['type' => 'table', 'title' => 'Sales - last 60 days', 'link' => '/sales', 'columns' => ['Invoice', 'Party', 'Kg', 'Total'],
                    'rows' => array_map(fn($r) => [$r['voucher_no'], $r['party'], number_format((float)$r['kg']), Fmt::inr((float)$r['total'])], $rows)]];
    }

    /** Bank statement lines not yet in the books. */
    private static function bankOpen(): array
    {
        $rows = array_values(array_filter(\App\Domain\Bank::lines(null), fn($r) => in_array($r['status'], ['unmatched', 'suggested'], true)));
        $sug = fn($r) => json_decode((string)$r['suggestion'], true)['name'] ?? null;
        return ['result' => ['open_lines' => count($rows), 'lines' => array_map(fn($r) => [
                    'bank_line_id' => $r['id'], 'candidate_pos' => json_decode((string)$r['suggestion'], true)['candidate_pos'] ?? [],
                    'date' => $r['line_date'], 'narration' => $r['description'],
                    'withdrawal' => (float)$r['debit'], 'deposit' => (float)$r['credit'], 'suggested_party' => $sug($r)], $rows)],
                'card' => ['type' => 'table', 'title' => count($rows) . ' bank lines to post', 'link' => '/bank', 'columns' => ['Date', 'Narration', 'Amount', 'Suggested'],
                    'rows' => array_map(fn($r) => [date('d M', strtotime($r['line_date'])), mb_substr($r['description'], 0, 40),
                        ((float)$r['credit'] > 0 ? '+' : '-') . Fmt::inr((float)max($r['credit'], $r['debit'])), $sug($r) ?? '-'], $rows)]];
    }

    /** This year's purchases, sales, result with closing stock, and TDS 194Q status. */
    private static function booksSummary(): array
    {
        $fy = \App\Domain\Books::fy(date('Y-m-d'));
        $from = substr($fy, 0, 4) . '-04-01'; $to = date('Y-m-d');
        $sum = fn(array $rows, string $k) => array_sum(array_map(fn($r) => (float)$r[$k], $rows));
        $p = \App\Domain\Reports::register('Purchase', $from, $to);
        $s = \App\Domain\Reports::register('Sales', $from, $to);
        $tb = \App\Domain\Reports::trialBalance($to);
        $tds = \App\Domain\Reports::tds194q($fy);
        $short = array_sum(array_map(fn($r) => max(0, $r['short']), $tds['rows']));
        $res = ['fy' => $fy, 'purchases' => $sum($p, 'total'), 'purchase_kg' => $sum($p, 'kg'), 'sales' => $sum($s, 'total'), 'sales_kg' => $sum($s, 'kg'),
                'closing_stock' => $tb['closing_stock'], 'profit_or_loss' => $tb['result'], 'books_tally' => $tb['difference'] == 0,
                'tds_194q_deducted' => array_sum(array_column($tds['rows'], 'tds_deducted')), 'tds_194q_short' => $short];
        return ['result' => $res, 'card' => ['type' => 'table', 'title' => "Books FY $fy (to " . date('d M Y', strtotime($to)) . ')', 'link' => '/reports', 'columns' => ['', ''],
            'rows' => [['Purchases', Fmt::inr($res['purchases'])], ['Sales', Fmt::inr($res['sales'])], ['Closing stock', Fmt::inr($res['closing_stock'])],
                       [$res['profit_or_loss'] >= 0 ? 'Profit' : 'Loss', Fmt::inr(abs($res['profit_or_loss']))], ['TDS 194Q deducted', Fmt::inr($res['tds_194q_deducted'])],
                       ['TDS short', $short ? Fmt::inr($short) : 'None'], ['Trial balance', $res['books_tally'] ? 'Tallies' : 'Difference - check']]]];
    }
}
