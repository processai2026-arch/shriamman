<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\Rules;

final class PurchaseChecklist
{
    public static function silentPoTracking(): bool
    {
        $v = Rules::get('po_silent_remaining_tracking', true);
        return is_bool($v) ? $v : filter_var((string)$v, FILTER_VALIDATE_BOOLEAN);
    }

    /** Open deals with no recent activity that should trigger a po_watch / inactive_deal alert. */
    public static function quietDeals(int $hours): array
    {
        $silentPo = self::silentPoTracking();
        return DB::all(
            "SELECT p.id, p.ref_no, l.name AS party, p.last_activity_at
             FROM purchase_orders p
             JOIN ledgers l ON l.id = p.party_ledger_id
             JOIN po_progress pg ON pg.po_id = p.id
             WHERE p.status = 'open'
               AND p.last_activity_at < now() - make_interval(hours => ?)
               AND (
                   NOT ?::boolean
                   OR COALESCE(pg.received_kg, 0) <= 0
                   OR (p.delivery_to IS NOT NULL AND p.delivery_to < CURRENT_DATE)
                   OR EXISTS (
                       SELECT 1 FROM purchase_delivery_schedule s
                       WHERE s.po_id = p.id AND s.status = 'planned'
                         AND COALESCE(s.expected_to, s.expected_from) < CURRENT_DATE
                   )
               )
             ORDER BY p.id",
            [$hours, $silentPo ? 'true' : 'false']
        );
    }

    public static function read(string $day = '', ?int $onlyDeal = null): array
    {
        $day = $day ?: date('Y-m-d');
        $silentPo = self::silentPoTracking();
        $deals = DB::all("SELECT p.*, s.name AS party, i.name AS item, pg.received_kg, pg.billed_kg, pg.pending_loads,
            (SELECT count(*) FROM po_checklist c WHERE c.po_id = p.id AND c.status IN ('pending','issue')) AS terms_pending,
            EXISTS (SELECT 1 FROM purchase_delivery_schedule planned WHERE planned.po_id = p.id) AS has_delivery_schedule,
            EXISTS (SELECT 1 FROM purchase_delivery_schedule planned WHERE planned.po_id = p.id AND planned.status = 'planned'
                AND planned.expected_from IS NULL) AS has_undated_plan,
            (SELECT COUNT(*) FROM loads l WHERE l.po_id = p.id AND l.status <> 'rejected'
                AND COALESCE(l.theni_at, l.created_at)::date = ?::date) AS arrivals_today,
            (SELECT COALESCE(SUM(e.amount), 0) FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = p.party_ledger_id
                WHERE v.po_id = p.id AND v.status = 'active' AND v.voucher_date = ? AND t.base_type = 'Payment') AS paid_today
            FROM purchase_orders p JOIN ledgers s ON s.id = p.party_ledger_id
            JOIN stock_items i ON i.id = p.item_id JOIN po_progress pg ON pg.po_id = p.id
            WHERE (p.status IN ('draft', 'open', 'complete') OR p.id = ?) AND (?::bigint IS NULL OR p.id = ?)
            ORDER BY p.delivery_to NULLS LAST, p.order_date, p.id", [$day, $day, $onlyDeal, $onlyDeal, $onlyDeal]);
        $loads = DB::all("SELECT l.id, l.po_id, l.vehicle_no, l.status, l.theni_net_kg, l.theni_at,
            pl.disposition, pl.mode, pl.wait_days, pl.planned_on, pl.remind_at, pl.reminded_at, pl.milling_batch_id,
            pl.notes AS plan_note, pl.completed_at,
            l.quality_checked_at, qc.id AS quality_check_id,
            COUNT(le.kind) FILTER (WHERE le.status IN ('missing','review','mismatch')) AS evidence_remaining
            FROM loads l JOIN purchase_orders po ON po.id = l.po_id LEFT JOIN purchase_load_plans pl ON pl.load_id = l.id
            LEFT JOIN load_evidence le ON le.load_id = l.id
            LEFT JOIN LATERAL (SELECT q.id FROM quality_checks q WHERE q.load_id = l.id ORDER BY q.id DESC LIMIT 1) qc ON true
            WHERE po.status <> 'cancelled' AND l.status <> 'rejected' AND (?::bigint IS NULL OR po.id = ?)
            GROUP BY l.id, pl.load_id, qc.id ORDER BY l.load_no, l.id", [$onlyDeal, $onlyDeal]);
        $claims = DB::all("SELECT e.id, COALESCE(e.po_id, l.po_id) AS po_id, e.kind, e.amount, e.status, e.follow_up_on
            FROM exceptions e LEFT JOIN loads l ON l.id = e.load_id WHERE e.status IN ('open','deferred')
            AND (?::bigint IS NULL OR COALESCE(e.po_id, l.po_id) = ?) ORDER BY e.id", [$onlyDeal, $onlyDeal]);
        $loadsByDeal = $claimsByDeal = [];
        foreach ($loads as $load) $loadsByDeal[$load['po_id']][] = $load;
        foreach ($claims as $claim) $claimsByDeal[$claim['po_id'] ?? 0][] = $claim;

        $tasks = PurchaseDeliverySchedule::dueTasks($day);
        if ($onlyDeal !== null) $tasks = array_values(array_filter($tasks, fn($task) => $task['deal_id'] === $onlyDeal));
        $rows = [];
        foreach ($deals as $deal) {
            $id = (int)$deal['id'];
            $ref = (int)$deal['ref_no'];
            $href = "/purchase/deals/$id";
            $receipt = (float)$deal['received_kg'];
            $remaining = max(0, (float)$deal['qty_kg'] - $receipt);
            $values = Settlement::bookValues($deal);
            if ($deal['status'] === 'cancelled') continue;
            if ($deal['status'] === 'draft' || (int)$deal['terms_pending'] > 0) {
                $tasks[] = self::task($ref, 'terms', 'Finish and approve the purchase terms.', $href);
            }
            if ($deal['status'] !== 'draft' && $deal['has_undated_plan']) {
                $tasks[] = self::task($ref, 'arrival', 'Confirm the date or arrival of the unscheduled delivery plan.', "$href?tab=delivery", false);
            }
            if (!$deal['has_delivery_schedule'] && $deal['status'] === 'open' && $remaining > 0
                && ($deal['delivery_from'] || $deal['delivery_to'])) {
                $from = $deal['delivery_from'] ?? $deal['delivery_to'];
                $to = $deal['delivery_to'] ?? $deal['delivery_from'];
                if (!$silentPo || $receipt <= 0 || $to < $day) {
                    $text = $to < $day ? 'Delivery window passed' : ($from <= $day ? 'Delivery due' : 'Delivery expected');
                    $remainingKg = number_format($remaining, 3);
                    $tasks[] = self::task($ref, 'arrival', "$text. $remainingKg kg remaining. $from to $to.", $href, $from <= $day);
                }
            }
            $balance = $values['balance_payable'];
            if ($balance > 0) $tasks[] = self::task($ref, 'payment', 'Balance to pay ' . Fmt::inr($balance, 2) . '.', $href);
            if ($balance < 0 && $values['billed'] > 0) {
                $tasks[] = self::task($ref, 'overpayment', 'Supplier has ' . Fmt::inr(-$balance, 2) . ' more than the booked balance. Review the payment or refund.', $href);
            }
            if ($values['freight_pending'] > 0) {
                $tasks[] = self::task($ref, 'freight', 'Claim or waive ' . Fmt::inr($values['freight_pending'], 2) . ' in supplier freight.', $href);
            }
            if ($balance > 0 && $values['cash_discount_status'] === 'pending' && $values['cash_discount_expected'] > 0) {
                $tasks[] = self::task($ref, 'discount', 'Review ' . Fmt::inr($values['cash_discount_expected'], 2) . ' in cash cutting before the next immediate payment.', $href);
            }
            foreach ($loadsByDeal[$id] ?? [] as $load) {
                $loadHref = "/purchase/lorries/{$load['id']}";
                if ($load['status'] !== 'posted') {
                    $left = (int)$load['evidence_remaining'];
                    // Name the documents, so the reminder (checklist, briefing, morning alert) says exactly what is missing.
                    $named = $left ? LoadEvidence::pendingText((int)$load['id']) : '';
                    $detail = $left ? ($named !== '' ? "{$load['vehicle_no']} — $named." : "$left documents to resolve for {$load['vehicle_no']}.")
                        : "Check the posting status for {$load['vehicle_no']}.";
                    $tasks[] = self::task($ref, 'evidence', $detail, $loadHref);
                }
                if ($load['theni_net_kg'] === null && !$load['theni_at']) continue;
                if (!$load['quality_check_id'] && !$load['quality_checked_at']) {
                    $tasks[] = self::task($ref, 'quality', "Check whether {$load['vehicle_no']} has a quality dispute.", $loadHref);
                }
                if (!$load['disposition']) {
                    $tasks[] = self::task($ref, 'planning', "Plan storage or production for {$load['vehicle_no']}.", $loadHref);
                } elseif ($load['mode'] === 'immediate' && !$load['milling_batch_id'] && !$load['completed_at']) {
                    $tasks[] = self::task($ref, 'planning', "Start immediate milling batch for {$load['vehicle_no']}.", '/milling', true);
                } elseif ($load['mode'] === 'wait' && !$load['milling_batch_id'] && !$load['completed_at']) {
                    $isDue = !empty($load['remind_at'])
                        ? strtotime((string)$load['remind_at']) <= time()
                        : (!empty($load['planned_on']) && $load['planned_on'] <= $day);
                    $when = $load['planned_on'] ?: 'scheduled date';
                    $tasks[] = self::task($ref, 'planning',
                        $isDue ? "Milling wait timer finished for {$load['vehicle_no']} — ready to process." : "Waiting to process {$load['vehicle_no']} (reminder on {$when}).",
                        $loadHref, $isDue);
                } elseif (!$load['completed_at'] && !$load['planned_on']) {
                    $tasks[] = self::task($ref, 'planning', "Set the production or storage review date for {$load['vehicle_no']} when it is known.", $loadHref);
                } elseif (!$load['completed_at'] && $load['planned_on']) {
                    $action = $load['disposition'] === 'production' ? 'Production planned' : 'Review stored material';
                    $tasks[] = self::task($ref, 'planning', "$action on {$load['planned_on']} for {$load['vehicle_no']}.",
                        $loadHref, $load['planned_on'] <= $day);
                }
            }
            foreach ($claimsByDeal[$id] ?? [] as $claim) {
                $kind = str_replace('_', ' ', $claim['kind']);
                $estimate = $claim['amount'] === null ? '' : ' · ' . Fmt::inr((float)$claim['amount'], 2);
                $when = $claim['follow_up_on'] ? " Follow up {$claim['follow_up_on']}." : ' Decide or schedule a follow-up.';
                $tasks[] = self::task($ref, 'claim', ucfirst($kind) . "$estimate.$when", "/needs-you?claim={$claim['id']}",
                    !$claim['follow_up_on'] || $claim['follow_up_on'] <= $day);
            }
            $shortClosed = !empty($deal['short_closed_at']);
            $uncovered = $shortClosed ? 0.0 : round((float)$deal['qty_kg'] - (float)$deal['billed_kg'], 3);
            if ($uncovered > 0 && $deal['status'] !== 'draft' && (int)$deal['pending_loads'] === 0
                && !array_filter($tasks, fn($task) => $task['ref_no'] === $ref && $task['kind'] === 'arrival')
                && (!$silentPo || $receipt <= 0)) {
                $tasks[] = self::task($ref, 'arrival', number_format($uncovered, 3) . ' kg still awaiting verification. Record the delivery or confirm a revised order quantity.', $href);
            }
            $verified = $deal['status'] !== 'draft' && ($shortClosed || $uncovered <= 0) && (int)$deal['pending_loads'] === 0
                && !array_filter($tasks, fn($task) => $task['ref_no'] === $ref);
            $rows[] = ['id' => $id, 'ref_no' => $ref, 'party' => $deal['party'], 'item' => $deal['item'],
                'status' => $deal['status'], 'verification' => $verified ? 'verified' : 'unverified',
                'ordered_kg' => (float)$deal['qty_kg'], 'received_kg' => $receipt,
                'remaining_kg' => round($remaining, 3), 'uncovered_kg' => max(0.0, $uncovered),
                'pending_loads' => (int)$deal['pending_loads'], 'arrivals_today' => (int)$deal['arrivals_today'],
                'paid_today' => (float)$deal['paid_today'], 'last_activity_at' => $deal['last_activity_at']] + $values;
        }
        return ['date' => $day, 'deals' => $rows, 'tasks' => $tasks];
    }

    public static function plan(int $loadId): ?array
    {
        $row = DB::one('SELECT p.load_id, p.disposition, p.mode, p.wait_days, p.planned_on, p.remind_at, p.reminded_at,
                p.milling_batch_id, p.notes, p.completed_at, mb.batch_no AS milling_batch_no,
                rl.kg_left AS lot_kg_left, ld.status AS load_status
            FROM purchase_load_plans p
            JOIN loads ld ON ld.id = p.load_id
            LEFT JOIN milling_batches mb ON mb.id = p.milling_batch_id
            LEFT JOIN raw_lots rl ON rl.load_id = p.load_id
            WHERE p.load_id = ?', [$loadId]);
        if (!$row) return null;
        if (!Auth::seesMoney() && $row['notes'] !== null
            && preg_match('/₹|\b(?:rs|inr|rupees?|rubai|rooba)\b|\/\s*(?:kg|qtl|mt|ton)|\b(?:rate|price)\s*(?:of|is|=|:|@|\d)|\b(?:debit\s*note|credit\s*note|deduct(?:ion)?|rebate|discount|reduction|cutting|cd|tds|gst|freight\s*(?:charge|amount|rs|₹|\d)|settlement|payment|balance|advance\s+amount|per\s+(?:kg|qtl|quintal|ton))\b|விலை|குறைப்பு|தள்ளுபடி|கழிவு|வாடகை|பணம்/iu', (string)$row['notes'])) {
            $row['notes'] = null;
        }
        $row['batch_ready'] = $row['load_status'] === 'posted' && (float)($row['lot_kg_left'] ?? 0) > 0 && empty($row['milling_batch_id']);
        $row['lot_kg_left'] = $row['lot_kg_left'] === null ? null : round((float)$row['lot_kg_left'], 3);
        unset($row['load_status']);
        return $row;
    }

    private static function task(int $ref, string $kind, string $detail, string $link, bool $due = true): array
    {
        return ['ref_no' => $ref, 'kind' => $kind, 'detail' => $detail, 'link' => $link, 'due' => $due];
    }
}
