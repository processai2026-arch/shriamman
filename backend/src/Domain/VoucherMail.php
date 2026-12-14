<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Mailer;

/** Email a voucher (Debit Note to a supplier, Tax Invoice to a buyer) as a clean HTML copy of the printed voucher. */
final class VoucherMail
{
    public static function send(int $voucherId, ?string $to, ?string $deliveryKey = null): array
    {
        $v = DB::one("SELECT v.*, t.name AS type, t.base_type, l.name AS party, l.email AS party_email, l.gstin AS party_gstin, l.address AS party_address
                        FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id LEFT JOIN ledgers l ON l.id = v.party_ledger_id
                       WHERE v.id = ?", [$voucherId]) ?? throw new HttpError('Voucher not found', 404);
        if ($v['status'] !== 'active') throw new HttpError('A cancelled voucher cannot be emailed', 422);
        if (!in_array($v['base_type'], ['Debit Note', 'Sales', 'Credit Note', 'Payment', 'Receipt'], true)) throw new HttpError('Only Debit Notes, invoices, payments and receipts are emailed', 422);
        $to = trim((string)($to ?: $v['party_email']));
        if ($to === '') throw new HttpError('No email on this party\'s ledger. Type the address to send to.', 422);
        $title = match ($v['base_type']) { 'Sales' => 'Tax Invoice', 'Debit Note' => 'Debit Note', 'Credit Note' => 'Credit Note', 'Payment' => 'Payment Advice', default => 'Receipt' };
        $subject = "$title No. {$v['voucher_no']} dated " . date('d-m-Y', strtotime($v['voucher_date'])) . ' - Shri Amman Dhall Mill';
        $effectiveKey = $deliveryKey ?? ('voucher-mail:' . $voucherId . ':' . sha1(strtolower($to) . ':' . date('Y-m-d')));
        $res = Mailer::queue($to, $subject, self::html($v, $title), strtolower(str_replace(' ', '_', $title)), $voucherId, true, $effectiveKey);
        // Remember the address on the ledger for next time if it had none.
        if (!$v['party_email'] && $v['party_ledger_id']) DB::exec('UPDATE ledgers SET email = ? WHERE id = ? AND email IS NULL', [$to, $v['party_ledger_id']]);
        return $res + ['to' => $to];
    }

    private static function html(array $v, string $title): string
    {
        $c = DB::one('SELECT * FROM company WHERE id = 1');
        $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
        $td = 'style="padding:6px 8px;border:1px solid #cbd5e1"';
        $tdr = 'style="padding:6px 8px;border:1px solid #cbd5e1;text-align:right;white-space:nowrap"';
        $rows = '';
        $lines = DB::all('SELECT s.*, i.name AS item FROM sales_lines s JOIN stock_items i ON i.id = s.item_id WHERE s.voucher_id = ? ORDER BY s.sort', [$v['id']]);
        if ($lines) {
            $rows .= "<tr style=\"background:#f1f5f9\"><th $td>Item</th><th $td>HSN</th><th $tdr>Bags</th><th $tdr>Kg</th><th $tdr>Rate / kg</th><th $tdr>Taxable</th><th $tdr>GST</th></tr>";
            foreach ($lines as $l) {
                $tax = (float)$l['cgst'] + (float)$l['sgst'] + (float)$l['igst'];
                $rows .= "<tr><td $td>{$e($l['item'])}</td><td $td>{$e($l['hsn'])}</td><td $tdr>" . number_format((float)$l['bags']) . "</td><td $tdr>" . number_format((float)$l['kg'], 2)
                       . "</td><td $tdr>" . number_format((float)$l['rate_per_kg'], 2) . "</td><td $tdr>" . Fmt::inr((float)$l['taxable'], 2) . "</td><td $tdr>" . ($tax ? Fmt::inr($tax, 2) : 'Nil') . '</td></tr>';
            }
        } else {
            $rows .= "<tr style=\"background:#f1f5f9\"><th $td>Particulars</th><th $tdr>Debit</th><th $tdr>Credit</th></tr>";
            foreach (DB::all('SELECT e.amount, e.bill_ref_no, l.name FROM voucher_entries e JOIN ledgers l ON l.id = e.ledger_id WHERE e.voucher_id = ? ORDER BY e.sort', [$v['id']]) as $x) {
                $a = (float)$x['amount'];
                $rows .= "<tr><td $td>{$e($x['name'])}" . ($x['bill_ref_no'] ? "<div style=\"color:#64748b;font-size:12px\">Agst Ref {$e($x['bill_ref_no'])}</div>" : '') . "</td><td $tdr>"
                       . ($a > 0 ? Fmt::inr($a, 2) : '') . "</td><td $tdr>" . ($a < 0 ? Fmt::inr(-$a, 2) : '') . '</td></tr>';
            }
        }
        $total = abs((float)DB::value('SELECT amount FROM voucher_entries WHERE voucher_id = ? AND ledger_id = ? LIMIT 1', [$v['id'], $v['party_ledger_id']]));
        return '<div style="font-family:Arial,sans-serif;font-size:14px;color:#1e293b;max-width:720px">'
            . "<div style=\"border-bottom:2px solid #2ea0da;padding-bottom:8px;margin-bottom:12px\"><div style=\"font-size:20px;font-weight:bold\">{$e($c['name'])}</div>"
            . "<div style=\"color:#475569;font-size:12px\">{$e($c['address'])}<br>GSTIN {$e($c['gstin'])}" . ($c['phone'] ? " · {$e($c['phone'])}" : '') . '</div></div>'
            . "<div style=\"font-size:18px;font-weight:bold;margin:8px 0\">$title No. {$e($v['voucher_no'])}</div>"
            . '<table style="width:100%;margin-bottom:12px;font-size:13px"><tr><td><b>To</b><br>' . $e($v['party']) . ($v['party_address'] ? '<br>' . nl2br($e($v['party_address'])) : '')
            . ($v['party_gstin'] ? '<br>GSTIN ' . $e($v['party_gstin']) : '') . '</td><td style="text-align:right;vertical-align:top">Date: ' . date('d-m-Y', strtotime($v['voucher_date']))
            . ($v['vehicle_no'] ? '<br>Vehicle: ' . $e($v['vehicle_no']) : '') . ($v['supplier_inv_no'] ? '<br>Your bill: ' . $e($v['supplier_inv_no']) : '') . '</td></tr></table>'
            . "<table style=\"border-collapse:collapse;width:100%;font-size:13px\">$rows</table>"
            . '<p style="font-size:16px;font-weight:bold;text-align:right">Total ' . Fmt::inr($total, 2) . '</p>'
            . ($v['narration'] ? '<p><b>Narration:</b> ' . $e($v['narration']) . '</p>' : '')
            . '<p style="color:#64748b;font-size:12px;margin-top:24px">This is a computer generated voucher from Shri Amman Dhall Mill. Please reply to this email with any question.</p></div>';
    }
}
