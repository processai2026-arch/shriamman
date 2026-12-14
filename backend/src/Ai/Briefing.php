<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;
use App\Core\DB;
use App\Domain\PurchaseChecklist;

/**
 * What the agent tells someone who says hi: unfinished work first (an open draft or arrival follow-up in this chat,
 * drafts left in their other recent chats), then purchase tasks due today, decisions waiting, and the rest, each
 * with a link. Read as read_data dataset "briefing"; the agent then asks which one to do.
 */
final class Briefing
{
    public static function read(?int $cid): array
    {
        $rows = [];
        $add = function (string $area, string $item, string $when, ?string $link = null, ?string $prompt = null, ?string $short = null) use (&$rows): void {
            $cleanShort = $short ?? $item;
            if (mb_strlen($cleanShort, 'UTF-8') > 95) {
                $cleanShort = rtrim(mb_substr($cleanShort, 0, 92, 'UTF-8')) . '…';
            }
            $rows[] = [
                'area' => $area,
                'item' => $item,
                'short' => $cleanShort,
                'when' => $when,
                'link' => $link,
                'prompt' => $prompt ?? ('Work on: ' . $cleanShort),
            ];
        };
        if ($cid) {
            $state = AgentState::snapshot($cid);
            if ($state['workflow'] !== null) {
                $next = $state['question']['text'] ?? (isset($state['approval']) ? 'Waiting for your Yes on: ' . $state['approval']['title'] : 'In progress');
                $add('Unfinished in this chat', $state['workflow']['name'] . ' · ' . $next, 'Now', null,
                    'Continue the unfinished ' . $state['workflow']['name'],
                    $state['workflow']['name'] . ' (in this chat)');
            }
            if (isset($state['set_aside'])) {
                $add('Unfinished in this chat', $state['set_aside']['name'] . ' · set aside, ask to continue it', 'When you want', null,
                    'Continue the ' . $state['set_aside']['name'],
                    $state['set_aside']['name'] . ' (set aside)');
            }
            if (isset($state['follow_up']['question'])) {
                $lid = (int)$state['follow_up']['lorry_id'];
                $add('Unfinished in this chat', 'Lorry follow-up · ' . $state['follow_up']['question'], 'Now', '/purchase/lorries/' . $lid,
                    "Continue the arrival follow-up for lorry #$lid",
                    "Lorry #$lid arrival follow-up");
            }
        }
        $otherDrafts = [];
        foreach (DB::all("SELECT id, title FROM ai_conversations WHERE user_id = ? AND NOT archived AND id IS DISTINCT FROM ?
                AND updated_at > now() - interval '7 days' ORDER BY updated_at DESC LIMIT 10", [Auth::id(), $cid]) as $chat) {
            $other = PurchaseConversation::state((int)$chat['id']);
            $tool = $other['active'] ?? (isset($other['set_aside'], $other[$other['set_aside']]) ? $other['set_aside'] : null);
            if ($tool && ($w = Meta::workflow($tool))) {
                $otherDrafts[] = ['label' => $w['label'], 'title' => $chat['title']];
            }
        }
        $counts = [];
        if ($otherDrafts) {
            $counts['unfinished_other_chats'] = count($otherDrafts);
            foreach (array_slice($otherDrafts, 0, 2) as $od) {
                $add('Unfinished in another chat', "{$od['label']} · chat \"{$od['title']}\"", 'Open that chat', null,
                    "Start a fresh {$od['label']}",
                    "{$od['label']} (in another chat)");
            }
        }
        if (Auth::seesMoney()) {
            $list = PurchaseChecklist::read();
            $due = array_values(array_filter($list['tasks'], fn($t) => $t['due']));
            foreach (array_slice($due, 0, 6) as $task) {
                $detail = (string)$task['detail'];
                $shortDetail = str_contains($detail, ' — not uploaded:')
                    ? explode(' — ', $detail, 2)[0] . ' documents pending'
                    : $detail;
                $add('Due today', "Ref {$task['ref_no']} · {$detail}", 'Due', $task['link'],
                    "Work on Ref {$task['ref_no']}: {$shortDetail}",
                    "Ref {$task['ref_no']} · {$shortDetail}");
            }
            $counts['purchase_tasks_due'] = count($due);
            $counts['purchase_tasks_upcoming'] = count($list['tasks']) - count($due);
            $counts['unverified_purchase_orders'] = count(array_filter($list['deals'], fn($d) => $d['verification'] === 'unverified'));
        }
        $needs = DataSets::needsYouFor();
        if (Auth::seesMoney()) {
            $counts['bank_allocations_pending'] = count($needs['bank_allocations_pending'] ?? []);
            $counts['supplier_disputes'] = count($needs['supplier_disputes'] ?? []);
            foreach (array_slice($needs['bank_allocations_pending'] ?? [], 0, 4) as $line) {
                $add('Supplier bank payment', $line['prompt'], 'Allocate', $line['link'],
                    "Allocate bank line #{$line['bank_line_id']} for {$line['supplier']}",
                    "{$line['supplier']} bank payment to allocate");
            }
            foreach (array_slice($needs['supplier_disputes'] ?? [], 0, 4) as $d) {
                $add('Supplier dispute', "{$d['supplier']} · Dispute #{$d['id']} · {$d['summary']}", 'Received or adjusted?', '/needs-you',
                    "Review supplier dispute #{$d['id']} for {$d['supplier']}",
                    "{$d['supplier']} dispute #{$d['id']} receivable");
            }
        }
        $otherNeeds = array_values(array_filter($needs['items'], fn($i) => !in_array($i['kind'] ?? '', ['processing_wait_due', 'milling_ready'], true)));
        $waitDue = array_values(array_filter($needs['items'], fn($i) => ($i['kind'] ?? '') === 'processing_wait_due'));
        $millingReady = array_values(array_filter($needs['items'], fn($i) => ($i['kind'] ?? '') === 'milling_ready'));
        $hasIncidentRow = false;
        $hasBattaRow = false;
        foreach (array_slice($otherNeeds, 0, 5) as $item) {
            $kind = (string)($item['kind'] ?? '');
            if ($kind === 'lorry_incident') $hasIncidentRow = true;
            if ($kind === 'batta_recommendation') $hasBattaRow = true;
            $link = $item['link'] ?? match ($kind) {
                'lorry_incident' => '/purchase/incidents',
                'batta_recommendation' => '/reports/staff-kpi',
                default => isset($item['exception_id']) ? '/needs-you?claim=' . $item['exception_id'] : '/needs-you',
            };
            $prompt = match ($kind) {
                'lorry_incident' => 'Show pending Problem Box incidents so I can decide',
                'batta_recommendation' => 'Show pending operator batta deduction recommendations so I can decide',
                'watchlist_lorry_arrival' => "Check watchlisted lorry on Ref {$item['ref_no']}",
                default => isset($item['ref_no']) ? "Show Ref {$item['ref_no']} details: {$item['text']}" : "Review: {$item['text']}",
            };
            $add('Decision waiting', $item['text'], 'Needs you', $link, $prompt, $item['text']);
        }
        foreach (array_slice($waitDue, 0, 4) as $item) {
            $add('Milling wait due', $item['text'], 'Due', $item['link'] ?? '/purchase/checklist',
                "Start milling or extend wait for {$item['vehicle_no']}",
                "Wait due · {$item['vehicle_no']}");
        }
        foreach (array_slice($millingReady, 0, 4) as $item) {
            $add('Milling batch ready', $item['text'], '48h Ready', $item['link'] ?? '/milling',
                "Open yield breakdown box to finish batch {$item['batch_no']}",
                "Batch {$item['batch_no']} ready (48h)");
        }
        $counts['decisions_waiting'] = $needs['count'];
        $counts['processing_wait_due'] = count($waitDue);
        $counts['milling_batches_ready'] = count($millingReady);
        if (Auth::is('manager')) {
            $toConfirm = (int)DB::value("SELECT count(*) FROM sales_orders WHERE status = 'draft'");
            $counts['sales_orders_to_confirm'] = $toConfirm;
            if ($toConfirm > 0) {
                $add('Sales orders', "$toConfirm sales order" . ($toConfirm === 1 ? '' : 's') . ' waiting for confirmation', 'Pending', '/sales/orders',
                    'Show draft sales orders waiting for confirmation');
            }
        }
        if (Auth::is('store', 'manager')) {
            $dispatches = DB::all("SELECT o.id, o.order_no, l.name AS customer FROM sales_orders o
                JOIN ledgers l ON l.id = o.customer_ledger_id
                WHERE o.status IN ('confirmed', 'part_dispatched') ORDER BY o.delivery_date NULLS LAST, o.id");
            $counts['sales_orders_to_dispatch'] = count($dispatches);
            foreach (array_slice($dispatches, 0, 5) as $so) {
                $add('Dispatch waiting', "Order {$so['order_no']} · {$so['customer']}", 'Ready', '/sales/orders',
                    "Check dispatch for sales order {$so['order_no']} ({$so['customer']})");
            }
        }
        if (Auth::is('qc', 'mill', 'manager')) {
            $qcPending = (int)DB::value("SELECT COUNT(*) FROM loads ld WHERE ld.status <> 'rejected' AND NOT EXISTS (SELECT 1 FROM qc_reports q WHERE q.load_id = ld.id)");
            $counts['qc_pending'] = $qcPending;
            if ($qcPending > 0) {
                $add('QC Queue', "$qcPending " . ($qcPending === 1 ? 'lorry' : 'lorries') . ' waiting for QC inspection', 'Pending', '/purchase/qc',
                    'Show QC inspection queue');
            }
        }
        if (Auth::is('owner')) {
            $incPending = (int)DB::value("SELECT COUNT(*) FROM lorry_incidents WHERE owner_action = 'pending'");
            $counts['lorry_incidents_pending'] = $incPending;
            if ($incPending > 0 && !$hasIncidentRow) {
                $add('Problem Box', "$incPending lorry incident" . ($incPending === 1 ? '' : 's') . ' waiting for owner decision', 'Needs you', '/purchase/incidents',
                    'Show pending Problem Box incidents so I can decide');
            }
            $battaPending = (int)DB::value("SELECT COUNT(*) FROM staff_batta_recommendations WHERE status = 'pending'");
            $counts['batta_pending'] = $battaPending;
            if ($battaPending > 0 && !$hasBattaRow) {
                $add('Staff Batta', "$battaPending batta deduction recommendation" . ($battaPending === 1 ? '' : 's') . ' waiting', 'Needs you', '/reports/staff-kpi',
                    'Show pending operator batta deduction recommendations so I can decide');
            }
        }
        $topItems = [];
        foreach (array_slice($rows, 0, 4) as $idx => $r) {
            $topItems[] = ($idx + 1) . '. ' . $r['short'];
        }
        $result = [
            'pending' => array_map(fn($r) => array_filter($r, fn($v) => $v !== null), $rows),
            'top_items' => $topItems,
            'total_pending' => count($rows),
            'counts' => $counts,
            'next' => 'The full pending list is shown on screen. Keep your reply short (2 to 3 crisp sentences): mention unfinished work in this chat first if any, then briefly name at most the top 3 or 4 items from top_items (never read long document lists or every old chat aloud). Always end by asking which one to do now, or whether they want to do any other task. Then proceed directly with whichever pending item or new task the user chooses.',
        ];
        $defaultLink = Auth::seesMoney() ? '/purchase/checklist'
            : ($rows[0]['link'] ?? (Auth::is('qc') ? '/purchase/qc' : (Auth::is('store', 'sales') ? '/sales/orders' : (Auth::is('mill') ? '/milling' : '/'))));
        $cardItems = [];
        foreach ($rows as $idx => $r) {
            $cardItems[] = [
                'index' => $idx + 1,
                'area' => $r['area'],
                'label' => $r['item'],
                'short' => $r['short'],
                'when' => $r['when'],
                'link' => $r['link'] ?? '',
                'prompt' => $r['prompt'],
            ];
        }
        $card = [
            'type' => 'table',
            'briefing' => true,
            'title' => $rows ? "What's pending" : 'Nothing pending right now',
            'link' => $defaultLink,
            'columns' => ['Item', ''],
            'rows' => array_map(fn($r) => [$r['item'], $r['area']], $rows),
            'row_links' => array_map(fn($r) => $r['link'] ?? '', $rows),
            'items' => $cardItems,
            'other_task_prompt' => 'I want to do another task',
        ];
        return ['result' => $result, 'card' => $card];
    }
}
