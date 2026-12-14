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
        $add = function (string $area, string $item, string $when, ?string $link = null) use (&$rows): void {
            $rows[] = compact('area', 'item', 'when', 'link');
        };
        if ($cid) {
            $state = AgentState::snapshot($cid);
            if ($state['workflow'] !== null) {
                $next = $state['question']['text'] ?? (isset($state['approval']) ? 'Waiting for your Yes on: ' . $state['approval']['title'] : 'In progress');
                $add('Unfinished in this chat', $state['workflow']['name'] . ' · ' . $next, 'Now');
            }
            if (isset($state['set_aside'])) {
                $add('Unfinished in this chat', $state['set_aside']['name'] . ' · set aside, ask to continue it', 'When you want');
            }
            if (isset($state['follow_up']['question'])) {
                $add('Unfinished in this chat', 'Lorry follow-up · ' . $state['follow_up']['question'], 'Now', '/purchase/lorries/' . $state['follow_up']['lorry_id']);
            }
        }
        foreach (DB::all("SELECT id, title FROM ai_conversations WHERE user_id = ? AND NOT archived AND id IS DISTINCT FROM ?
                AND updated_at > now() - interval '7 days' ORDER BY updated_at DESC LIMIT 10", [Auth::id(), $cid]) as $chat) {
            $other = PurchaseConversation::state((int)$chat['id']);
            $tool = $other['active'] ?? (isset($other['set_aside'], $other[$other['set_aside']]) ? $other['set_aside'] : null);
            if ($tool && ($w = Meta::workflow($tool))) $add('Unfinished in another chat', "{$w['label']} · chat \"{$chat['title']}\"", 'Open that chat');
        }
        $counts = [];
        if (Auth::seesMoney()) {
            $list = PurchaseChecklist::read();
            $due = array_values(array_filter($list['tasks'], fn($t) => $t['due']));
            foreach (array_slice($due, 0, 8) as $task) $add('Due today', "Ref {$task['ref_no']} · {$task['detail']}", 'Due', $task['link']);
            $counts['purchase_tasks_due'] = count($due);
            $counts['purchase_tasks_upcoming'] = count($list['tasks']) - count($due);
            $counts['unverified_purchase_orders'] = count(array_filter($list['deals'], fn($d) => $d['verification'] === 'unverified'));
        }
        $needs = DataSets::needsYouFor();
        if (Auth::seesMoney()) {
            $counts['bank_allocations_pending'] = count($needs['bank_allocations_pending'] ?? []);
            $counts['supplier_disputes'] = count($needs['supplier_disputes'] ?? []);
            foreach (array_slice($needs['bank_allocations_pending'] ?? [], 0, 5) as $line) {
                $add('Supplier bank payment', $line['prompt'], 'Allocate', $line['link']);
            }
            foreach (array_slice($needs['supplier_disputes'] ?? [], 0, 5) as $d) {
                $add('Supplier dispute', "{$d['supplier']} · Dispute #{$d['id']} · {$d['summary']}", 'Received or adjusted?', '/needs-you');
            }
        }
        $otherNeeds = array_values(array_filter($needs['items'], fn($i) => !in_array($i['kind'] ?? '', ['processing_wait_due', 'milling_ready'], true)));
        $waitDue = array_values(array_filter($needs['items'], fn($i) => ($i['kind'] ?? '') === 'processing_wait_due'));
        $millingReady = array_values(array_filter($needs['items'], fn($i) => ($i['kind'] ?? '') === 'milling_ready'));
        foreach (array_slice($otherNeeds, 0, 5) as $item) {
            $add('Decision waiting', $item['text'], 'Needs you', $item['link'] ?? (isset($item['exception_id']) ? '/needs-you?claim=' . $item['exception_id'] : '/needs-you'));
        }
        foreach (array_slice($waitDue, 0, 5) as $item) {
            $add('Milling wait due', $item['text'], 'Due', $item['link'] ?? '/purchase/checklist');
        }
        foreach (array_slice($millingReady, 0, 5) as $item) {
            $add('Milling batch ready', $item['text'], '48h Ready', $item['link'] ?? '/milling');
        }
        $counts['decisions_waiting'] = $needs['count'];
        $counts['processing_wait_due'] = count($waitDue);
        $counts['milling_batches_ready'] = count($millingReady);
        if (Auth::is('manager')) {
            $toConfirm = (int)DB::value("SELECT count(*) FROM sales_orders WHERE status = 'draft'");
            $counts['sales_orders_to_confirm'] = $toConfirm;
            if ($toConfirm > 0) {
                $add('Sales orders', "$toConfirm sales order" . ($toConfirm === 1 ? '' : 's') . ' waiting for confirmation', 'Pending', '/sales/orders');
            }
        }
        if (Auth::is('store', 'manager')) {
            $dispatches = DB::all("SELECT o.id, o.order_no, l.name AS customer FROM sales_orders o
                JOIN ledgers l ON l.id = o.customer_ledger_id
                WHERE o.status IN ('confirmed', 'part_dispatched') ORDER BY o.delivery_date NULLS LAST, o.id");
            $counts['sales_orders_to_dispatch'] = count($dispatches);
            foreach (array_slice($dispatches, 0, 5) as $so) {
                $add('Dispatch waiting', "Order {$so['order_no']} · {$so['customer']}", 'Ready', '/sales/orders');
            }
        }
        if (Auth::is('qc', 'mill', 'manager')) {
            $qcPending = (int)DB::value("SELECT COUNT(*) FROM loads ld WHERE ld.status <> 'rejected' AND NOT EXISTS (SELECT 1 FROM qc_reports q WHERE q.load_id = ld.id)");
            $counts['qc_pending'] = $qcPending;
            if ($qcPending > 0) {
                $add('QC Queue', "$qcPending lorry" . ($qcPending === 1 ? '' : 'ies') . ' waiting for QC inspection', 'Pending', '/purchase/qc');
            }
        }
        if (Auth::is('owner')) {
            $incPending = (int)DB::value("SELECT COUNT(*) FROM lorry_incidents WHERE owner_action = 'pending'");
            $counts['lorry_incidents_pending'] = $incPending;
            if ($incPending > 0) {
                $add('Problem Box', "$incPending lorry incident" . ($incPending === 1 ? '' : 's') . ' waiting for owner decision', 'Needs you', '/purchase/incidents');
            }
            $battaPending = (int)DB::value("SELECT COUNT(*) FROM staff_batta_recommendations WHERE status = 'pending'");
            $counts['batta_pending'] = $battaPending;
            if ($battaPending > 0) {
                $add('Staff Batta', "$battaPending batta deduction recommendation" . ($battaPending === 1 ? '' : 's') . ' waiting', 'Needs you', '/reports/staff-kpi');
            }
        }
        $result = ['pending' => array_map(fn($r) => array_filter($r, fn($v) => $v !== null), $rows), 'counts' => $counts,
            'next' => 'Tell the user the unfinished work first, then what is due today and the rest, then ask which one to do now or whether they want something else.'];
        $defaultLink = Auth::seesMoney() ? '/purchase/checklist'
            : ($rows[0]['link'] ?? (Auth::is('qc') ? '/purchase/qc' : (Auth::is('store', 'sales') ? '/sales/orders' : (Auth::is('mill') ? '/milling' : '/'))));
        $card = ['type' => 'table', 'title' => $rows ? "What's pending" : 'Nothing pending right now', 'link' => $defaultLink,
            'columns' => ['Item', ''], 'rows' => array_map(fn($r) => [$r['item'], $r['area']], $rows),
            'row_links' => array_map(fn($r) => $r['link'] ?? '', $rows)];
        return ['result' => $result, 'card' => $card];
    }
}
