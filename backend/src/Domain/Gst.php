<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\DB;

/**
 * GST return helpers for a period (normally a month): GSTR-1 sections and the GSTR-3B summary, built from the same
 * vouchers. They prepare the figures for the accountant to file on the GST portal; nothing is filed from here.
 */
final class Gst
{
    private const STATES = ['01' => 'Jammu & Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand',
        '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim', '12' => 'Arunachal Pradesh',
        '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya', '18' => 'Assam', '19' => 'West Bengal',
        '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh', '24' => 'Gujarat', '26' => 'Dadra & Nagar Haveli and Daman & Diu',
        '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa', '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry',
        '35' => 'Andaman & Nicobar', '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh', '97' => 'Other Territory'];

    /** State code from the GSTIN, else from the ledger's state name, else the mill's own state. */
    public static function stateCode(?string $gstin, ?string $stateName, string $home): string
    {
        $gstin = strtoupper(trim((string)$gstin));
        if (preg_match('/^\d{2}[A-Z0-9]{13}$/', $gstin)) return substr($gstin, 0, 2);
        foreach (self::STATES as $code => $name) if ($stateName && strcasecmp(trim($stateName), $name) === 0) return (string)$code;
        return $home;
    }

    /** Sales invoices of the period with taxable value and tax, from item lines where present, else from the ledgers. */
    private static function invoices(string $from, string $to): array
    {
        $home = (string)DB::value('SELECT state_code FROM company WHERE id = 1') ?: '33';
        $rows = DB::all("SELECT v.id, v.voucher_no, v.voucher_date, l.name AS party, l.gstin, l.state_name,
                                (SELECT COUNT(*) FROM sales_lines s WHERE s.voucher_id = v.id) AS line_count,
                                COALESCE((SELECT SUM(abs(e.amount)) FROM voucher_entries e WHERE e.voucher_id = v.id AND e.ledger_id = v.party_ledger_id), 0) AS invoice_value,
                                COALESCE((SELECT SUM(abs(e.amount)) FROM voucher_entries e JOIN ledgers x ON x.id = e.ledger_id JOIN ledger_groups g ON g.id = x.group_id
                                           WHERE e.voucher_id = v.id AND g.name = 'Sales Accounts'), 0) AS ledger_taxable,
                                COALESCE((SELECT SUM(abs(e.amount)) FROM voucher_entries e JOIN ledgers x ON x.id = e.ledger_id WHERE e.voucher_id = v.id AND x.name = 'Output CGST'), 0) AS ledger_cgst,
                                COALESCE((SELECT SUM(abs(e.amount)) FROM voucher_entries e JOIN ledgers x ON x.id = e.ledger_id WHERE e.voucher_id = v.id AND x.name = 'Output SGST'), 0) AS ledger_sgst,
                                COALESCE((SELECT SUM(abs(e.amount)) FROM voucher_entries e JOIN ledgers x ON x.id = e.ledger_id WHERE e.voucher_id = v.id AND x.name = 'Output IGST'), 0) AS ledger_igst
                           FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id LEFT JOIN ledgers l ON l.id = v.party_ledger_id
                          WHERE t.base_type = 'Sales' AND v.status = 'active' AND v.voucher_date BETWEEN ?::date AND ?::date
                          ORDER BY v.voucher_date, v.id", [$from, $to]);
        $lines = [];
        foreach (DB::all("SELECT s.voucher_id, s.hsn, s.gst_rate, s.kg, s.taxable, s.cgst, s.sgst, s.igst FROM sales_lines s JOIN vouchers v ON v.id = s.voucher_id
                           WHERE v.status = 'active' AND v.voucher_date BETWEEN ?::date AND ?::date", [$from, $to]) as $l) $lines[(int)$l['voucher_id']][] = $l;
        foreach ($rows as &$r) {
            $gstin = strtoupper(trim((string)$r['gstin']));
            $r['b2b'] = (bool)preg_match('/^\d{2}[A-Z0-9]{13}$/', $gstin);
            $pos = self::stateCode($gstin, $r['state_name'], $home);
            $r['pos'] = $pos . '-' . (self::STATES[$pos] ?? '');
            $r['inter_state'] = $pos !== $home;
            $r['lines'] = $lines[(int)$r['id']] ?? [];
            if (!$r['lines']) { // opening or imported bills without item lines: one line from the ledgers
                $tax = (float)$r['ledger_cgst'] + (float)$r['ledger_sgst'] + (float)$r['ledger_igst'];
                $tx = (float)$r['ledger_taxable'];
                $r['lines'] = [['hsn' => null, 'gst_rate' => $tx > 0 ? round($tax / $tx * 100) : 0, 'kg' => 0, 'taxable' => $tx,
                                'cgst' => $r['ledger_cgst'], 'sgst' => $r['ledger_sgst'], 'igst' => $r['ledger_igst']]];
            }
        }
        return $rows;
    }

    public static function gstr1(string $from, string $to): array
    {
        $inv = self::invoices($from, $to);
        $b2b = []; $b2cs = []; $hsn = []; $nil = ['intra_b2b' => 0.0, 'intra_b2c' => 0.0, 'inter_b2b' => 0.0, 'inter_b2c' => 0.0]; $warn = [];
        foreach ($inv as $v) {
            if ((int)$v['line_count'] === 0) $warn[] = "Invoice {$v['voucher_no']} has no item lines (no HSN); taken from the ledgers.";
            foreach ($v['lines'] as $l) {
                $rate = (float)$l['gst_rate']; $tx = (float)$l['taxable'];
                $tax = ['igst' => (float)$l['igst'], 'cgst' => (float)$l['cgst'], 'sgst' => (float)$l['sgst']];
                if ($rate == 0.0) {
                    $nil[($v['inter_state'] ? 'inter_' : 'intra_') . ($v['b2b'] ? 'b2b' : 'b2c')] += $tx;
                } elseif ($v['b2b']) {
                    $k = $v['id'] . '|' . $rate;
                    $b2b[$k] ??= ['gstin' => strtoupper((string)$v['gstin']), 'party' => $v['party'], 'invoice_no' => $v['voucher_no'], 'invoice_date' => $v['voucher_date'],
                                  'invoice_value' => (float)$v['invoice_value'], 'pos' => $v['pos'], 'rate' => $rate, 'taxable' => 0.0, 'igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0];
                    $b2b[$k]['taxable'] += $tx; foreach ($tax as $t => $a) $b2b[$k][$t] += $a;
                } else {
                    $k = $v['pos'] . '|' . $rate;
                    $b2cs[$k] ??= ['pos' => $v['pos'], 'rate' => $rate, 'type' => $v['inter_state'] ? 'Inter-state' : 'Intra-state', 'taxable' => 0.0, 'igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0];
                    $b2cs[$k]['taxable'] += $tx; foreach ($tax as $t => $a) $b2cs[$k][$t] += $a;
                }
                $hk = ($l['hsn'] ?: 'NO HSN') . '|' . $rate;
                $hsn[$hk] ??= ['hsn' => $l['hsn'] ?: 'NO HSN', 'rate' => $rate, 'uqc' => 'KGS', 'qty' => 0.0, 'taxable' => 0.0, 'igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0];
                $hsn[$hk]['qty'] += (float)$l['kg']; $hsn[$hk]['taxable'] += $tx; foreach ($tax as $t => $a) $hsn[$hk][$t] += $a;
            }
        }
        $docs = DB::one("SELECT MIN(v.voucher_no) FILTER (WHERE v.voucher_no ~ '^[0-9]+$') AS first_no, MAX(v.voucher_no::bigint) FILTER (WHERE v.voucher_no ~ '^[0-9]+$') AS last_no,
                                COUNT(*) AS total, COUNT(*) FILTER (WHERE v.status = 'cancelled') AS cancelled
                           FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                          WHERE t.base_type = 'Sales' AND v.voucher_date BETWEEN ?::date AND ?::date", [$from, $to]);
        $round = fn(array $rows) => array_values(array_map(fn($r) => array_map(fn($x) => is_float($x) ? round($x, 2) : $x, $r), $rows));
        return ['from' => $from, 'to' => $to, 'b2b' => $round($b2b), 'b2cs' => $round($b2cs), 'hsn' => $round($hsn),
                'nil' => array_map(fn($x) => round($x, 2), $nil), 'docs' => $docs, 'warnings' => $warn];
    }

    public static function gstr3b(string $from, string $to): array
    {
        $out = ['taxable' => 0.0, 'igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0];
        $nilOut = 0.0;
        foreach (self::invoices($from, $to) as $v) foreach ($v['lines'] as $l) {
            if ((float)$l['gst_rate'] == 0.0) { $nilOut += (float)$l['taxable']; continue; }
            $out['taxable'] += (float)$l['taxable']; foreach (['igst', 'cgst', 'sgst'] as $t) $out[$t] += (float)$l[$t];
        }
        // Input tax credit: debits to "Input ..." GST ledgers in the period, from any voucher (purchases, expenses).
        $itc = ['igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0];
        foreach (DB::all("SELECT x.name, SUM(e.amount) AS amt FROM voucher_entries e JOIN vouchers v ON v.id = e.voucher_id AND v.status = 'active'
                           JOIN ledgers x ON x.id = e.ledger_id JOIN ledger_groups g ON g.id = x.group_id
                          WHERE g.name = 'Duties & Taxes' AND x.name ILIKE 'Input%' AND v.voucher_date BETWEEN ?::date AND ?::date GROUP BY x.name", [$from, $to]) as $r) {
            foreach (['igst', 'cgst', 'sgst'] as $t) if (stripos($r['name'], $t) !== false) $itc[$t] += (float)$r['amt'];
        }
        // Inward supplies that carried no input tax (pulses at 0 %): exempt / nil inward, split by the supplier's state.
        // Never include bills with explicit bill_tax_amount > 0 in inward_exempt; classify taxable purchases separately.
        $home = (string)DB::value('SELECT state_code FROM company WHERE id = 1') ?: '33';
        $inward = ['intra' => 0.0, 'inter' => 0.0];
        $inwardTaxable = ['intra' => 0.0, 'inter' => 0.0];
        $warnings = [];
        foreach (DB::all("SELECT v.id, v.voucher_no, pl.gstin, pl.state_name, abs(e.amount) AS amt,
                                 COALESCE(ld.bill_tax_amount, 0) AS bill_tax_amount,
                                 COALESCE((SELECT SUM(i.amount) FROM voucher_entries i JOIN ledgers il ON il.id = i.ledger_id
                                            WHERE i.voucher_id = v.id AND il.name ILIKE 'Input%'), 0) AS input_tax
                            FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                            JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = v.party_ledger_id
                            JOIN ledgers pl ON pl.id = v.party_ledger_id
                            LEFT JOIN loads ld ON ld.id = v.load_id
                           WHERE t.base_type = 'Purchase' AND v.status = 'active' AND v.voucher_date BETWEEN ?::date AND ?::date",
            [$from, $to]) as $p) {
            $bucket = self::stateCode($p['gstin'], $p['state_name'], $home) === $home ? 'intra' : 'inter';
            $inputTax = (float)$p['input_tax'];
            $billTax = (float)$p['bill_tax_amount'];
            if ($inputTax > 0 || $billTax > 0) {
                $tax = $inputTax > 0 ? $inputTax : $billTax;
                $inwardTaxable[$bucket] += max(0.0, (float)$p['amt'] - $tax);
                if ($inputTax <= 0 && $billTax > 0) {
                    $warnings[] = "Purchase voucher {$p['voucher_no']} carries tax without an Input GST ledger entry.";
                }
            } else {
                $inward[$bucket] += (float)$p['amt'];
            }
        }
        $pay = [];
        foreach (['igst', 'cgst', 'sgst'] as $t) $pay[$t] = round(max(0, $out[$t] - $itc[$t]), 2);
        $r2 = fn(array $a) => array_map(fn($x) => round($x, 2), $a);
        return ['from' => $from, 'to' => $to, 'outward_taxable' => $r2($out), 'outward_nil_exempt' => round($nilOut, 2), 'itc' => $r2($itc),
                'inward_exempt' => $r2($inward), 'inward_taxable' => $r2($inwardTaxable), 'warnings' => $warnings,
                'tax_payable' => $pay, 'total_payable' => round(array_sum($pay), 2)];
    }
}
