<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Ai\DataSets;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\Rules;

/**
 * The automations Kynetropo Agent runs by itself. Each one is idempotent for its period (hour or day), so the worker can
 * run every few minutes from cron or Task Scheduler without repeating a message. Everything lands in notifications
 * (bell + push); email and WhatsApp read the same rows later.
 */
final class Automations
{
    /** Runs whatever is due now. Returns [kind => result] for the log. */
    public static function runDue(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');
        $out = [];
        $out['po_watch'] = self::once('po_watch', $now->format('Y-m-d H'), fn() => self::poWatch());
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
        return array_filter($out, fn($v) => $v !== null);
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
        $rows = DB::all("SELECT p.id, p.ref_no, l.name AS party, p.last_activity_at FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id
                          WHERE p.status = 'open' AND p.last_activity_at < now() - make_interval(hours => ?)", [$hours]);
        $sent = 0;
        foreach ($rows as $p) {
            $seen = DB::value("SELECT 1 FROM notifications WHERE kind = 'po_watch' AND link = ? AND created_at > now() - interval '20 hours'", ["/purchase/deals/{$p['id']}"]);
            if ($seen) continue;
            self::notify('po_watch', "Ref {$p['ref_no']} is quiet", "No lorry, document or payment on {$p['party']} for over {$hours} hours. Call the party or broker?", 'warn', "/purchase/deals/{$p['id']}");
            $sent++;
        }
        return ['quiet_deals' => count($rows), 'reminders' => $sent];
    }

    /** 7:30 AM: what needs the owner today, in one message. */
    public static function morning(\DateTimeImmutable $now): array
    {
        $ny = DataSets::needsYou()['result']['items'];
        $deals = DB::all("SELECT p.ref_no, l.name AS party, pg.received_kg, p.qty_kg FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id
                           JOIN po_progress pg ON pg.po_id = p.id WHERE p.status = 'open' ORDER BY p.ref_no");
        $lines = [];
        $lines[] = count($ny) ? count($ny) . ' item' . (count($ny) > 1 ? 's' : '') . ' need your decision' : 'Nothing waiting for your decision';
        $sum = array_sum(array_map(fn($i) => (float)($i['amount'] ?? 0), $ny));
        if ($sum > 0) $lines[0] .= ' (' . Fmt::inr($sum) . ' in shortages and differences)';
        foreach ($deals as $d) {
            $lines[] = "Ref {$d['ref_no']} {$d['party']}: " . number_format((float)$d['received_kg'] / 1000, 1) . ' of ' . number_format((float)$d['qty_kg'] / 1000, 1) . ' t received';
        }
        $raw = (float)DB::value("SELECT COALESCE(SUM(kg),0) FROM stock_balances WHERE state = 'raw'");
        $lines[] = 'Raw urad in stock: ' . number_format($raw / 1000, 1) . ' t';
        self::notify('morning_checklist', 'Good morning - today\'s checklist', implode("\n", $lines), count($ny) ? 'warn' : 'info', '/needs-you');
        return ['needs_you' => count($ny), 'open_deals' => count($deals)];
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
}
