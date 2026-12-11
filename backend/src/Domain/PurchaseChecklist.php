<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\DB;
use App\Core\Fmt;

final class PurchaseChecklist
{
    public static function read(string $day = ''): array
    {
        $day = $day ?: date('Y-m-d');
        $deals = DB::all("SELECT p.*, s.name AS party, i.name AS item, pg.received_kg, pg.pending_loads,
            EXISTS (SELECT 1 FROM purchase_delivery_schedule planned WHERE planned.po_id = p.id) AS has_delivery_schedule,
            (SELECT COUNT(*) FROM loads l WHERE l.po_id = p.id AND l.status <> 'rejected'
                AND COALESCE(l.theni_at, l.created_at)::date = ?::date) AS arrivals_today,
            (SELECT COALESCE(SUM(e.amount), 0) FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = p.party_ledger_id
                WHERE v.po_id = p.id AND v.status = 'active' AND v.voucher_date = ? AND t.base_type = 'Payment') AS paid_today
            FROM purchase_orders p JOIN ledgers s ON s.id = p.party_ledger_id
            JOIN stock_items i ON i.id = p.item_id JOIN po_progress pg ON pg.po_id = p.id
            WHERE p.status IN ('draft', 'open', 'complete') ORDER BY p.delivery_to NULLS LAST, p.order_date, p.id", [$day, $day]);
        $loads = DB::all("SELECT l.id, l.po_id, l.vehicle_no, l.status, l.theni_net_kg, l.theni_at,
            pl.disposition, pl.planned_on, pl.notes AS plan_note, pl.completed_at,
            l.quality_checked_at, qc.id AS quality_check_id,
            COUNT(le.kind) FILTER (WHERE le.status IN ('missing','review','mismatch')) AS evidence_remaining
            FROM loads l JOIN purchase_orders po ON po.id = l.po_id LEFT JOIN purchase_load_plans pl ON pl.load_id = l.id
            LEFT JOIN load_evidence le ON le.load_id = l.id
            LEFT JOIN LATERAL (SELECT q.id FROM quality_checks q WHERE q.load_id = l.id ORDER BY q.id DESC LIMIT 1) qc ON true
            WHERE po.status NOT IN ('settled', 'cancelled') AND l.status <> 'rejected'
            GROUP BY l.id, pl.load_id, qc.id ORDER BY l.load_no, l.id");
        $claims = DB::all("SELECT e.id, COALESCE(e.po_id, l.po_id) AS po_id, e.kind, e.amount, e.status, e.follow_up_on
            FROM exceptions e LEFT JOIN loads l ON l.id = e.load_id WHERE e.status IN ('open','deferred') ORDER BY e.id");
        $loadsByDeal = $claimsByDeal = [];
        foreach ($loads as $load) $loadsByDeal[$load['po_id']][] = $load;
        foreach ($claims as $claim) $claimsByDeal[$claim['po_id'] ?? 0][] = $claim;

        $tasks = PurchaseDeliverySchedule::dueTasks($day);
        $rows = [];
        foreach ($deals as $deal) {
            $id = (int)$deal['id'];
            $ref = (int)$deal['ref_no'];
            $href = "/purchase/deals/$id";
            $receipt = (float)$deal['received_kg'];
            $remaining = max(0, (float)$deal['qty_kg'] - $receipt);
            $values = Settlement::bookValues($deal);
            if ($deal['status'] === 'draft') {
                $tasks[] = self::task($ref, 'terms', 'Finish and approve the purchase terms.', $href);
            } elseif (!$deal['has_delivery_schedule'] && $deal['status'] === 'open' && $remaining > 0
                && ($deal['delivery_from'] || $deal['delivery_to'])) {
                $from = $deal['delivery_from'] ?? $deal['delivery_to'];
                $to = $deal['delivery_to'] ?? $deal['delivery_from'];
                $text = $to < $day ? 'Delivery window passed' : ($from <= $day ? 'Delivery due' : 'Delivery expected');
                $remainingKg = number_format($remaining, 3);
                $tasks[] = self::task($ref, 'arrival', "$text. $remainingKg kg remaining. $from to $to.", $href, $from <= $day);
            }
            $balance = $values['balance_payable'];
            if ($balance > 0) $tasks[] = self::task($ref, 'payment', 'Balance to pay ' . Fmt::inr($balance, 2) . '.', $href);
            if ($balance < 0 && $values['billed'] > 0) {
                $tasks[] = self::task($ref, 'overpayment', 'Supplier has ' . Fmt::inr(-$balance, 2) . ' more than the booked balance. Review the payment or refund.', $href);
            }
            if ($values['freight_pending'] > 0) {
                $tasks[] = self::task($ref, 'freight', 'Claim or waive ' . Fmt::inr($values['freight_pending'], 2) . ' in supplier freight.', $href);
            }
            if ($values['cash_discount_status'] === 'pending' && $values['cash_discount_expected'] > 0) {
                $tasks[] = self::task($ref, 'discount', 'Review ' . Fmt::inr($values['cash_discount_expected'], 2) . ' in cash cutting before the next immediate payment.', $href);
            }
            foreach ($loadsByDeal[$id] ?? [] as $load) {
                $loadHref = "/purchase/lorries/{$load['id']}";
                if ($load['status'] !== 'posted') {
                    $left = (int)$load['evidence_remaining'];
                    $detail = $left ? "$left documents to resolve for {$load['vehicle_no']}." : "Check the posting status for {$load['vehicle_no']}.";
                    $tasks[] = self::task($ref, 'evidence', $detail, $loadHref);
                }
                if ($load['theni_net_kg'] === null && !$load['theni_at']) continue;
                if (!$load['quality_check_id'] && !$load['quality_checked_at']) {
                    $tasks[] = self::task($ref, 'quality', "Check whether {$load['vehicle_no']} has a quality dispute.", $loadHref);
                }
                if (!$load['disposition']) {
                    $tasks[] = self::task($ref, 'planning', "Plan storage or production for {$load['vehicle_no']}.", $loadHref);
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
            $rows[] = ['id' => $id, 'ref_no' => $ref, 'party' => $deal['party'], 'item' => $deal['item'],
                'status' => $deal['status'], 'ordered_kg' => (float)$deal['qty_kg'], 'received_kg' => $receipt,
                'pending_loads' => (int)$deal['pending_loads'], 'arrivals_today' => (int)$deal['arrivals_today'],
                'paid_today' => (float)$deal['paid_today'], 'last_activity_at' => $deal['last_activity_at']] + $values;
        }
        return ['date' => $day, 'deals' => $rows, 'tasks' => $tasks];
    }

    public static function plan(int $loadId): ?array
    {
        return DB::one('SELECT load_id, disposition, planned_on, notes, completed_at FROM purchase_load_plans WHERE load_id = ?', [$loadId]);
    }

    private static function task(int $ref, string $kind, string $detail, string $link, bool $due = true): array
    {
        return ['ref_no' => $ref, 'kind' => $kind, 'detail' => $detail, 'link' => $link, 'due' => $due];
    }
}
