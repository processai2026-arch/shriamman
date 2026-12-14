<?php
declare(strict_types=1);

namespace App\Core;

/**
 * One place for alerts: the bell always, with email and WhatsApp for the alert kinds chosen in Settings.
 */
final class Notify
{
    public const KINDS = [
        'needs_you' => 'A lorry or batch needs your decision',
        'morning_checklist' => 'Morning checklist',
        'evening_report' => 'Evening report (today at the mill)',
        'po_watch' => 'A deal has gone quiet',
        'bank_allocation_needed' => 'Supplier payment to allocate',
        'bank_supplier_tallied' => 'Supplier payment reconciled',
        'supplier_receivable_followup' => 'Supplier receivable follow-up',
        'milling_schedule_due' => 'Scheduled processing due',
        'milling_batch_ready' => 'Milling batch ready for finish check',
        'wallet_low' => 'AI wallet is low',
        'qc_issue_alert' => 'QC inspection flagged issues',
        'lorry_incident' => 'Lorry problem logged in Problem Box',
        'watchlist_lorry_arrival' => 'Watchlisted lorry arrived',
        'lorry_scanner_issue' => 'Lorry Ultra Scanner flagged anomaly',
        'weight_variance_alert' => 'Tare/Gross weight variance exceeds 50 kg',
        'batta_deduction_recommended' => 'Operator batta deduction recommended',
    ];

    public static function send(string $kind, string $title, string $body, string $severity = 'info', ?string $link = null, ?string $role = 'owner', ?int $userId = null): void
    {
        DB::insert('notifications', ['user_id' => $userId, 'role' => $role, 'kind' => $kind, 'title' => $title, 'body' => $body, 'severity' => $severity, 'link' => $link]);
        if ($role !== 'owner') return;
        $inTransaction = DB::pdo()->inTransaction();
        // A failed outbox write must leave the bell alert and its surrounding transaction usable.
        if ($inTransaction) DB::exec('SAVEPOINT notification_whatsapp');
        try {
            WhatsApp::queueAlert($kind, $title, $body);
        } catch (\Throwable) {
            if ($inTransaction) DB::exec('ROLLBACK TO SAVEPOINT notification_whatsapp');
        } finally {
            if ($inTransaction) DB::exec('RELEASE SAVEPOINT notification_whatsapp');
        }
        try {
            $c = Mailer::cfg();
            if (!$c['alert_emails'] || !in_array($kind, $c['alert_kinds'], true)) return;
            $html = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#1e293b"><h2 style="color:#2ea0da;font-size:18px">' . htmlspecialchars($title) . '</h2><p>'
                  . nl2br(htmlspecialchars($body)) . '</p><p style="color:#64748b;font-size:12px">Kynetropo Agent · Shri Amman Dhall Mill ERP</p></div>';
            // Inside a transaction only queue (the worker sends it); otherwise try at once.
            foreach ($c['alert_emails'] as $to) Mailer::queue($to, $title, $html, 'alert', null, !$inTransaction);
        } catch (\Throwable) {
            // the bell alert is already saved; email is best effort
        }
    }
}
