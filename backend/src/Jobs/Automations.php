<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Core\DB;
use App\Core\Fmt;
use App\Core\Notify;
use App\Core\Rules;
use App\Domain\OwnerReports;
use App\Domain\PurchaseChecklist;
use App\Domain\PurchaseInsights;
use App\Domain\Settlement;
use App\Domain\StaffKpi;

/**
 * The automations Kynetropo Agent runs by itself. Each one is idempotent for its period (hour or day), so the worker can
 * run every few minutes from cron or Task Scheduler without repeating a message. Everything lands in notifications
 * (bell + push); email and WhatsApp read the same rows later.
 */
final class Automations
{
    /** Convenience alias for callers running all automation watches. */
    public static function runAll(?\DateTimeImmutable $now = null): array
    {
        return self::runDue($now);
    }

    /** Runs whatever is due now. Returns [kind => result] for the log. */
    public static function runDue(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');
        $out = [];
        $out['po_watch'] = self::once('po_watch', $now->format('Y-m-d H'), fn() => self::poWatch());
        try {
            $out['milling_schedule_due'] = self::millingScheduleDueWatch($now);
        } catch (\Throwable $e) {
            $out['milling_schedule_due'] = ['error' => $e->getMessage()];
        }
        try {
            $out['milling_batch_ready'] = self::millingReadyWatch($now);
        } catch (\Throwable $e) {
            $out['milling_batch_ready'] = ['error' => $e->getMessage()];
        }
        if ($now->format('H:i') >= (string)Rules::get('morning_checklist_time', '07:30')) {
            $out['morning_checklist'] = self::once('morning_checklist', $now->format('Y-m-d'), fn() => self::morning($now));
        }
        if ($now->format('H:i') >= (string)Rules::get('evening_report_time', '20:00')) {
            $out['evening_report'] = self::once('evening_report', $now->format('Y-m-d'), fn() => self::evening($now));
        }
        try {
            $out['claim_follow_ups'] = self::claimFollowUps($now);
        } catch (\Throwable $e) {
            $out['claim_follow_ups'] = ['error' => $e->getMessage()];
        }
        $out['supplier_receivable_followup'] = self::once('supplier_receivable_followup', $now->format('Y-m-d H'),
            fn() => self::supplierReceivableFollowUps($now));
        $out['customer_follow_ups'] = self::customerFollowUps($now);
        $out['operator_compliance_watch'] = self::operatorComplianceWatch($now);
        if ($now->format('j') === '1') {
            $out['month_end_ledger_check'] = self::monthEndLedgerCheck($now);
            $out['monthly_review'] = self::monthlyReview($now);
        }
        return array_filter($out, fn($v) => $v !== null);
    }

    private static function ownerReport(string $kind, string $period, callable $run): ?array
    {
        try {
            return DB::tx(function () use ($kind, $period, $run) {
                DB::value('SELECT pg_advisory_xact_lock(hashtext(?))', [$kind]);
                if (DB::value("SELECT 1 FROM jobs WHERE kind = ? AND payload->>'period' = ? AND status = 'done'", [$kind, $period])) return null;
                $result = $run();
                DB::insert('jobs', ['kind' => $kind, 'status' => 'done', 'attempts' => 1, 'finished_at' => date('c'),
                    'payload' => ['period' => $period, 'result' => $result]]);
                return $result;
            });
        } catch (\Throwable $e) {
            error_log("$kind: " . $e->getMessage());
            return ['error' => 'Could not prepare the owner report.'];
        }
    }

    public static function monthEndLedgerCheck(\DateTimeImmutable $now): ?array
    {
        $through = $now->modify('last day of previous month');
        return self::ownerReport('month_end_ledger_check', $through->format('Y-m'), function () use ($through) {
            $rows = OwnerReports::ledgerCheck($through->format('Y-m-d'));
            $month = $through->format('F Y');
            foreach ($rows as $r) {
                $balance = (float)$r['balance'];
                self::notify('month_end_ledger_check', 'Month-end ledger check',
                    "$month · {$r['name']} · " . Fmt::inr(abs($balance), 2) . ($balance > 0 ? ' Dr' : ' Cr'),
                    'warn', "/ledgers/{$r['id']}");
            }
            if (!$rows) self::notify('month_end_ledger_check', 'Month-end ledger check', "No balances to review for $month.", 'info', '/reports/trial-balance');
            $stock = array_filter(PurchaseInsights::negativeStock($through->format('Y-m-01'), $through->format('Y-m-d')),
                fn($exception) => !$exception['resolved_by_voucher']);
            if ($stock) self::notify('month_end_ledger_check', "Stock exceptions for $month",
                count($stock) . ' stock movements need review. Open purchase insights to see the affected vouchers and quantities.',
                'warn', '/purchase/checklist?month=' . $through->modify('first day of next month')->format('Y-m'));
            $overpaid = PurchaseInsights::overpayments($through->format('Y-m-d'));
            if ($overpaid) self::notify('month_end_ledger_check', "Purchase overpayments for $month",
                count($overpaid) . ' purchase orders had a supplier debit balance at month-end. Total ' . Fmt::inr(array_sum(array_column($overpaid, 'overpaid')), 2) . '.',
                'warn', '/purchase/checklist?month=' . $through->modify('first day of next month')->format('Y-m'));
            return ['through' => $through->format('Y-m-d'), 'ledgers' => count($rows), 'stock_exceptions' => count($stock),
                'overpaid_deals' => count($overpaid)];
        });
    }

    /** One reminder per supplier, including debit balances with no linked dispute. */
    public static function supplierReceivableFollowUps(?\DateTimeImmutable $now = null): array
    {
        $at = ($now ?? new \DateTimeImmutable())->format(DATE_ATOM);
        $hours = max(1, (int)Rules::num('dispute_followup_interval_hours', 24));
        return DB::tx(function () use ($at, $hours) {
            DB::value("SELECT pg_advisory_xact_lock(hashtext('supplier_receivable_followup'))");
            $due = DB::all("SELECT b.ledger_id FROM ledger_balances b JOIN ledger_groups g ON g.id = b.group_id
                LEFT JOIN supplier_receivable_reminders r ON r.party_ledger_id = b.ledger_id
                LEFT JOIN supplier_disputes d ON d.party_ledger_id = b.ledger_id
                    AND d.status IN ('agreed_pending_receipt','partially_settled')
                WHERE g.name = 'Sundry Creditors' AND (b.balance > 0 OR d.id IS NOT NULL)
                GROUP BY b.ledger_id, r.last_reminded_at
                HAVING CASE WHEN count(d.id) > 0 THEN bool_or(d.last_reminded_at IS NULL)
                    OR min(d.last_reminded_at) <= ?::timestamptz - make_interval(hours => ?)
                ELSE r.last_reminded_at IS NULL OR r.last_reminded_at <= ?::timestamptz - make_interval(hours => ?) END",
                [$at, $hours, $at, $hours]);
            $ids = array_column($due, 'ledger_id');
            if ($ids) DB::all("SELECT id FROM supplier_disputes WHERE party_ledger_id = ANY(?::bigint[])
                AND status IN ('agreed_pending_receipt','partially_settled') ORDER BY id FOR UPDATE", [DB::arr($ids)]);
            $sent = [];
            foreach (Settlement::listSupplierPositions($ids) as $position) {
                if ($position['net_receivable'] <= 0) continue;
                $id = $position['party_ledger_id'];
                $ledger = $position['ledger_balance'];
                $dispute = Fmt::rupees($position['agreed_disputes_pending']) . ' dispute';
                $parts = $ledger > 0 ? $dispute . ' less ' . Fmt::rupees($ledger) . ' payable'
                    : Fmt::rupees(-$ledger) . ' balance + ' . $dispute;
                $message = Fmt::rupees($position['net_receivable']) . " receivable from {$position['supplier']} ($parts). Have you received or adjusted it?";
                Notify::send('supplier_receivable_followup', 'Supplier receivable', $message, 'warn',
                    $position['agreed_disputes_pending'] ? '/needs-you' : "/ledgers/$id");
                DB::exec("UPDATE supplier_disputes SET last_reminded_at = ? WHERE party_ledger_id = ?
                    AND status IN ('agreed_pending_receipt','partially_settled')", [$at, $id]);
                DB::exec('INSERT INTO supplier_receivable_reminders (party_ledger_id,last_reminded_at) VALUES (?,?)
                    ON CONFLICT (party_ledger_id) DO UPDATE SET last_reminded_at = excluded.last_reminded_at', [$id, $at]);
                $sent[] = $id;
            }
            return ['suppliers' => $sent, 'reminders' => count($sent)];
        });
    }

    public static function customerFollowUps(\DateTimeImmutable $now): ?array
    {
        $day = $now->format('Y-m-d');
        return self::ownerReport('customer_follow_ups', $day, function () use ($now, $day) {
            $every = max(1, (int)Rules::num('customer_followup_every_days', 3));
            $after = $now->modify("-$every days")->format('Y-m-d');
            $pending = [];
            foreach (OwnerReports::customerFollowUps($day) as $customer) {
                $id = $customer['ledger_id'];
                if (DB::value('SELECT 1 FROM customer_followup_log WHERE ledger_id = ? AND sent_on > ? AND sent_on <= ?', [$id, $after, $day])) continue;
                $pending[] = $customer;
            }
            // The notification bell shows newest entries first, so insert the oldest overdue customers last.
            foreach (array_reverse($pending) as $customer) {
                $id = $customer['ledger_id'];
                DB::insert('customer_followup_log', ['ledger_id' => $id, 'sent_on' => $day], false);
                self::notify('customer_follow_ups', 'Payment follow-up for ' . $customer['party'],
                    Fmt::inr($customer['amount'], 2) . ' overdue. Oldest bill is ' . $customer['days_overdue'] . " days overdue.\n\n"
                    . $customer['message'], 'warn', "/sales/customers/$id?tab=bills");
            }
            return ['customers' => array_column($pending, 'ledger_id'), 'reminders' => count($pending)];
        });
    }

    public static function monthlyReview(\DateTimeImmutable $now): ?array
    {
        $month = $now->modify('first day of previous month');
        return self::ownerReport('monthly_review', $month->format('Y-m'), function () use ($month) {
            $key = $month->format('Y-m');
            $report = OwnerReports::monthlyReview($key);
            self::notify('monthly_review', 'Buying and selling review for ' . $month->format('F Y'),
                implode("\n", $report['notes']), 'info', "/reports/monthly-review?month=$key");
            return ['month' => $key, 'purchase_rows' => count($report['purchases']), 'sales_rows' => count($report['sales'])];
        });
    }

    /** Run $fn at most once per period; the jobs table is the record. */
    public static function once(string $kind, string $period, callable $fn): ?array
    {
        if (DB::value("SELECT 1 FROM jobs WHERE kind = ? AND payload->>'period' = ? AND status IN ('running','done')", [$kind, $period])) return null;
        $id = DB::insert('jobs', ['kind' => $kind, 'payload' => ['period' => $period], 'status' => 'running', 'attempts' => 1]);
        try {
            $res = $fn();
            DB::exec("UPDATE jobs SET status = 'done', finished_at = now(), payload = payload || ?::jsonb WHERE id = ?", [json_encode(['result' => $res], JSON_UNESCAPED_UNICODE), $id]);
            return $res;
        } catch (\Throwable $e) {
            DB::exec("UPDATE jobs SET status = 'failed', finished_at = now(), last_error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 500), $id]);
            return ['error' => $e->getMessage()];
        }
    }

    private static function notify(string $kind, string $title, string $body, string $severity = 'info', ?string $link = null, string $role = 'owner'): void
    {
        \App\Core\Notify::send($kind, $title, $body, $severity, $link, $role);
    }

    /** Notify the owner once a day for each claim still waiting on the supplier. */
    public static function claimFollowUps(\DateTimeImmutable $now): ?array
    {
        $day = $now->format('Y-m-d');
        return DB::tx(function () use ($day) {
            DB::value("SELECT pg_advisory_xact_lock(hashtext('claim_follow_ups'), hashtext(?))", [$day]);
            if (DB::value("SELECT 1 FROM jobs WHERE kind = 'claim_follow_ups' AND payload->>'period' = ? AND status = 'done'", [$day])) return null;
            $rows = DB::all("SELECT e.id, e.kind, l.vehicle_no, s.name AS party
                         FROM exceptions e LEFT JOIN loads l ON l.id = e.load_id
                         LEFT JOIN purchase_orders p ON p.id = COALESCE(e.po_id,l.po_id)
                         LEFT JOIN ledgers s ON s.id = p.party_ledger_id
                         WHERE e.status = 'deferred' AND e.follow_up_on <= ? ORDER BY e.id", [$day]);
            foreach ($rows as $row) {
                $party = $row['party'] ?: 'the supplier';
                $kind = $row['kind'] === 'weight_shortage' ? 'shortage' : str_replace('_', ' ', $row['kind']);
                $lorry = $row['vehicle_no'] ? " for {$row['vehicle_no']}" : '';
                self::notify('claim_follow_ups', 'Supplier follow-up due', "Follow up with $party on the $kind claim$lorry.", 'warn', "/needs-you?claim={$row['id']}");
            }
            $result = ['reminders' => count($rows)];
            DB::insert('jobs', ['kind' => 'claim_follow_ups', 'status' => 'done', 'attempts' => 1, 'finished_at' => date('c'),
                'payload' => ['period' => $day, 'result' => $result]]);
            return $result;
        });
    }

    /** Deals with no lorry, document or payment for the set hours (24 by default): one reminder per deal per day. */
    public static function poWatch(): array
    {
        $hours = (int)Rules::num('po_inactivity_hours', 24);
        $rows = PurchaseChecklist::quietDeals($hours);
        $sent = 0;
        foreach ($rows as $p) {
            $seen = DB::value("SELECT 1 FROM notifications WHERE kind = 'po_watch' AND link = ? AND created_at > now() - interval '20 hours'", ["/purchase/deals/{$p['id']}"]);
            if ($seen) continue;
            self::notify('po_watch', "Ref {$p['ref_no']} is quiet", "No lorry, document or payment on {$p['party']} for over {$hours} hours. Call the party or broker?", 'warn', "/purchase/deals/{$p['id']}");
            $sent++;
        }
        return ['quiet_deals' => count($rows), 'reminders' => $sent];
    }

    /** Remind once when a post-arrival milling wait timer expires without a milling batch started. */
    public static function millingScheduleDueWatch(?\DateTimeImmutable $now = null): array
    {
        $nowStr = ($now ?? new \DateTimeImmutable('now'))->format('c');
        return DB::tx(function () use ($nowStr) {
            DB::value("SELECT pg_advisory_xact_lock(hashtext('milling_schedule_due_watch'))");
            $rows = DB::all(
                "SELECT pl.load_id, l.vehicle_no, po.ref_no, i.name AS item,
                        COALESCE(rl.kg_left, l.theni_net_kg, 0) AS kg
                 FROM purchase_load_plans pl
                 JOIN loads l ON l.id = pl.load_id
                 JOIN purchase_orders po ON po.id = l.po_id
                 JOIN stock_items i ON i.id = po.item_id
                 LEFT JOIN raw_lots rl ON rl.load_id = pl.load_id
                 WHERE pl.mode = 'wait'
                   AND pl.milling_batch_id IS NULL
                   AND pl.completed_at IS NULL
                   AND pl.reminded_at IS NULL
                   AND pl.remind_at IS NOT NULL
                   AND pl.remind_at <= ?::timestamptz
                   AND l.status <> 'rejected'
                 ORDER BY pl.remind_at, pl.load_id
                 FOR UPDATE OF pl",
                [$nowStr]
            );
            $sent = 0;
            foreach ($rows as $r) {
                DB::exec('UPDATE purchase_load_plans SET reminded_at = clock_timestamp(), updated_at = now() WHERE load_id = ?', [(int)$r['load_id']]);
                $kgStr = rtrim(rtrim(number_format((float)$r['kg'], 3), '0'), '.') . ' kg';
                self::notify(
                    'milling_schedule_due',
                    "Lorry {$r['vehicle_no']} wait timer finished",
                    "Ref {$r['ref_no']} · {$r['item']} ({$kgStr}) is due for milling — start batch or snooze.",
                    'warn',
                    "/purchase/lorries/{$r['load_id']}"
                );
                $sent++;
            }
            return ['due' => count($rows), 'reminders' => $sent];
        });
    }

    /** Notify once when a running milling batch reaches its 48-hour readiness timer (or after snooze expires). */
    public static function millingReadyWatch(?\DateTimeImmutable $now = null): array
    {
        $nowStr = ($now ?? new \DateTimeImmutable('now'))->format('c');
        return DB::tx(function () use ($nowStr) {
            DB::value("SELECT pg_advisory_xact_lock(hashtext('milling_ready_watch'))");
            $rows = DB::all(
                "SELECT b.id, b.batch_no, b.input_kg, b.alert_hours, i.name AS item
                 FROM milling_batches b
                 JOIN stock_items i ON i.id = b.input_item_id
                 WHERE b.status = 'running'
                   AND (
                       b.expected_end <= ?::timestamptz
                       OR b.started_at + make_interval(hours => COALESCE(b.alert_hours, 48)) <= ?::timestamptz
                   )
                   AND b.ready_alerted_at IS NULL
                   AND (b.ready_snoozed_until IS NULL OR b.ready_snoozed_until <= ?::timestamptz)
                 ORDER BY b.started_at, b.id
                 FOR UPDATE OF b",
                [$nowStr, $nowStr, $nowStr]
            );
            $sent = 0;
            foreach ($rows as $r) {
                DB::exec('UPDATE milling_batches SET ready_alerted_at = clock_timestamp(), ready_snoozed_until = NULL WHERE id = ?', [(int)$r['id']]);
                $hrs = (int)($r['alert_hours'] ?? 48);
                $kgStr = rtrim(rtrim(number_format((float)$r['input_kg'], 3), '0'), '.') . ' kg';
                self::notify(
                    'milling_batch_ready',
                    "Batch {$r['batch_no']} ready for finish check",
                    "{$r['item']} ({$kgStr}) reached {$hrs}h — review dal, split, kurunai, dust, husk & loss yield breakdown.",
                    'warn',
                    "/milling/{$r['id']}"
                );
                $sent++;
            }
            return ['ready' => count($rows), 'reminders' => $sent];
        });
    }

    /** 7:30 AM: what needs the owner today, in one message. */
    public static function morning(\DateTimeImmutable $now): array
    {
        $checklist = PurchaseChecklist::read($now->format('Y-m-d'));
        $due = array_values(array_filter($checklist['tasks'], fn($task) => $task['due']));
        $deals = $checklist['deals'];
        $lines = [];
        $lines[] = $due ? count($due) . ' purchase tasks due.' : 'No purchase tasks due.';
        foreach (array_slice($due, 0, 12) as $item) $lines[] = "Ref {$item['ref_no']} · {$item['detail']}";
        if (count($due) > 12) $lines[] = 'Open Purchase checklist to see the full list.';
        $raw = (float)DB::value("SELECT COALESCE(SUM(kg),0) FROM stock_balances WHERE state = 'raw'");
        $lines[] = 'Raw urad in stock: ' . number_format($raw / 1000, 1) . ' t';
        self::notify('morning_checklist', 'Good morning - today\'s checklist', implode("\n", $lines), $due ? 'warn' : 'info', '/purchase/checklist');
        return ['needs_you' => count($due), 'open_deals' => count($deals)];
    }

    /** Evening: what happened today. */
    public static function evening(\DateTimeImmutable $now): array
    {
        $day = $now->format('Y-m-d');
        $lorries = DB::one("SELECT COUNT(*) AS n, COALESCE(SUM(theni_net_kg),0) AS kg FROM loads WHERE theni_at::date = ?", [$day]);
        $posted = (int)DB::value("SELECT COUNT(*) FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id WHERE t.base_type = 'Purchase' AND v.voucher_date = ? AND v.status = 'active'", [$day]);
        $paid = (float)DB::value("SELECT COALESCE(SUM(e.amount),0) FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id JOIN voucher_entries e ON e.voucher_id = v.id
                                   WHERE t.base_type = 'Payment' AND v.voucher_date = ? AND v.status = 'active' AND e.amount > 0", [$day]);
        $dal = (float)DB::value("SELECT COALESCE(SUM(o.kg),0) FROM milling_outputs o JOIN milling_batches b ON b.id = o.batch_id WHERE o.output_kind = 'dal' AND b.ended_at::date = ?", [$day]);
        $body = sprintf("Lorries received: %d (%s kg)\nPurchase bills posted: %d\nPaid out: %s\nDal produced: %s kg", (int)$lorries['n'], number_format((float)$lorries['kg']), $posted, Fmt::inr($paid), number_format($dal));
        self::notify('evening_report', 'Today at the mill', $body, 'info', '/');
        return ['lorries' => (int)$lorries['n'], 'posted' => $posted, 'paid' => $paid, 'dal_kg' => $dal];
    }

    /** Remind operators of pending yard controls (GPS / scanner / weight explanation) and escalate Rs 200 batta cuts after grace hours. */
    public static function operatorComplianceWatch(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');
        $graceHours = max(0.0, Rules::num('operator_check_grace_hours', 2));
        $battaAmount = max(0.0, Rules::num('operator_batta_deduction_inr', 200));

        $loads = DB::all(
            "SELECT id, vehicle_no, status, operator_user_id, evidence_started_at, created_at
               FROM loads
              WHERE status <> 'rejected'
                AND created_at >= now() - interval '7 days'
                AND (operator_user_id IS NOT NULL OR status IN ('arriving', 'reading', 'needs_you', 'accepted'))
              ORDER BY id"
        );

        $checked = 0;
        $reminders = 0;
        $recommendations = 0;

        foreach ($loads as $l) {
            $loadId = (int)$l['id'];
            $checked++;
            $eval = StaffKpi::evaluateLoad($loadId);
            $missed = $eval['missed_items'] ?? [];
            if (!$missed) continue;

            $labels = array_map(fn($k) => StaffKpi::CHECK_LABELS[$k] ?? $k, $missed);
            $missingText = implode(', ', $labels);
            $link = "/purchase/lorries/$loadId";
            $opId = !empty($l['operator_user_id']) ? (int)$l['operator_user_id'] : null;

            $recentReminder = DB::value(
                "SELECT 1 FROM notifications WHERE kind = 'yard_check_reminder' AND link = ? AND created_at > now() - interval '30 minutes' LIMIT 1",
                [$link]
            );
            if (!$recentReminder) {
                Notify::send(
                    'yard_check_reminder',
                    "Yard checks pending on {$l['vehicle_no']}",
                    "Complete pending yard controls for {$l['vehicle_no']}: $missingText.",
                    'warn',
                    $link,
                    $opId ? null : 'mill',
                    $opId
                );
                DB::exec(
                    'UPDATE operator_compliance_logs SET reminded_count = reminded_count + 1, last_reminded_at = now() WHERE load_id = ?',
                    [$loadId]
                );
                $reminders++;
            }

            $startedRaw = $l['evidence_started_at'] ?? $l['created_at'];
            $startedTs = $startedRaw ? strtotime((string)$startedRaw) : false;
            if ($startedTs !== false && ($now->getTimestamp() - $startedTs) >= ($graceHours * 3600)) {
                $exists = DB::value('SELECT id FROM staff_batta_recommendations WHERE load_id = ? LIMIT 1', [$loadId]);
                if (!$exists) {
                    $opName = $opId ? (DB::value('SELECT name FROM users WHERE id = ?', [$opId]) ?: "Operator #$opId") : 'Unassigned operator';
                    $reason = "Missed yard checks after {$graceHours}h grace period: $missingText";
                    DB::insert('staff_batta_recommendations', [
                        'load_id' => $loadId,
                        'operator_user_id' => $opId,
                        'recommended_amount' => $battaAmount,
                        'missed_items' => $missed,
                        'reason' => $reason,
                        'status' => 'pending',
                    ]);
                    Notify::send(
                        'batta_deduction_recommended',
                        'Rs ' . number_format($battaAmount, 0) . " batta deduction review: {$l['vehicle_no']}",
                        "$opName missed yard checks after {$graceHours}h grace period ($missingText). Approve or waive the Rs " . number_format($battaAmount, 0) . ' batta cut.',
                        'alert',
                        '/reports/staff-kpi',
                        'owner'
                    );
                    $recommendations++;
                }
            }
        }

        return ['checked' => $checked, 'reminders' => $reminders, 'recommendations' => $recommendations];
    }
}
