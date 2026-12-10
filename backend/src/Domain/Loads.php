<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;
use App\Core\Rules;
use App\Core\V;

/**
 * One lorry of a deal. Documents are read into fields; these checks are plain PHP (never AI):
 * lorry number, 194C declaration, commodity, bill vs proforma, travel time, GPS photo, Theni weight, rate.
 */
final class Loads
{
    public static function create(int $poId, array $in, string $via = 'screen'): array
    {
        $po = DB::one('SELECT * FROM purchase_orders WHERE id = ?', [$poId]) ?? throw new HttpError('Deal not found', 404);
        if (!in_array($po['status'], ['open', 'draft'], true)) throw new HttpError('Deal is ' . $po['status'], 409);
        $vehicle = V::vehicle($in['vehicle_no'] ?? null) ?? throw new HttpError('Lorry number is required', 422);
        return DB::tx(function () use ($poId, $vehicle, $in, $via) {
            $no = (int)DB::value('SELECT COALESCE(MAX(load_no),0)+1 FROM loads WHERE po_id = ?', [$poId]);
            $id = DB::insert('loads', ['po_id' => $poId, 'load_no' => $no, 'vehicle_no' => $vehicle,
                'bags' => V::int($in, 'bags', false), 'origin_net_kg' => V::num($in, 'origin_net_kg', false, 0),
                'theni_net_kg' => V::num($in, 'theni_net_kg', false, 0), 'bill_no' => V::str($in, 'bill_no', false),
                'bill_rate_per_kg' => V::num($in, 'bill_rate_per_kg', false, 0), 'bill_amount' => V::num($in, 'bill_amount', false, 0)]);
            DB::exec('UPDATE purchase_orders SET last_activity_at = now() WHERE id = ?', [$poId]);
            DB::exec('INSERT INTO vehicles (regn_no) VALUES (?) ON CONFLICT DO NOTHING', [$vehicle]);
            Audit::log('create', 'load', $id, null, ['po_id' => $poId, 'vehicle_no' => $vehicle], $via);
            return self::get($id);
        });
    }

    public static function get(int $id): array
    {
        $l = DB::one('SELECT ld.*, p.ref_no, p.rate_per_kg AS po_rate, p.delivery_place, p.party_ledger_id, l.name AS party
                        FROM loads ld JOIN purchase_orders p ON p.id = ld.po_id JOIN ledgers l ON l.id = p.party_ledger_id WHERE ld.id = ?', [$id])
            ?? throw new HttpError('Lorry not found', 404);
        $l['documents'] = DB::all('SELECT id, doc_type, original_name, mime, status, fields, confidence, page_no, created_at FROM documents WHERE load_id = ? ORDER BY id', [$id]);
        foreach ($l['documents'] as &$d) $d['fields'] = $d['fields'] ? json_decode($d['fields'], true) : null;
        $l['checks'] = DB::all('SELECT check_key, found, result, detail FROM cross_checks WHERE load_id = ? ORDER BY id', [$id]);
        foreach ($l['checks'] as &$c) $c['detail'] = $c['detail'] ? json_decode($c['detail'], true) : null;
        $l['exceptions'] = DB::all("SELECT id, kind, amount, status, detail FROM exceptions WHERE load_id = ? ORDER BY id", [$id]);
        return $l;
    }

    /** Fields of the newest read document of each type for this load. */
    private static function docs(int $loadId): array
    {
        $out = [];
        foreach (DB::all("SELECT doc_type, fields FROM documents WHERE load_id = ? AND status = 'read' AND fields IS NOT NULL ORDER BY id", [$loadId]) as $d) {
            $out[$d['doc_type']] = json_decode($d['fields'], true);
        }
        return $out;
    }

    /** Runs every check, fills the load from the documents, decides accept-silently or needs-you. */
    public static function crossCheck(int $loadId): array
    {
        $load = self::get($loadId);
        $docs = self::docs($loadId);
        $v = $load['vehicle_no'];
        $checks = [];
        $norm = fn($s) => $s ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$s)) : null;

        // Fill load values from documents where still empty
        $bill = $docs['bill_of_supply'] ?? $docs['tax_invoice'] ?? null;
        $origin = $docs['origin_weighbridge'] ?? null;
        $theni = $docs['theni_weighbridge'] ?? null;
        $lr = $docs['lorry_receipt'] ?? null;
        $fill = array_filter([
            'bill_no' => $load['bill_no'] ?: ($bill['bill_no'] ?? null),
            'bill_date' => $load['bill_date'] ?: ($bill['bill_date'] ?? null),
            'bags' => $load['bags'] ?: ($bill['bags'] ?? $origin['bags'] ?? null),
            'origin_net_kg' => $load['origin_net_kg'] ?: ($origin['net'] ?? $bill['kg'] ?? null),
            'origin_at' => $load['origin_at'] ?: ($origin['at'] ?? null),
            'theni_net_kg' => $load['theni_net_kg'] ?: ($theni['net'] ?? null),
            'theni_at' => $load['theni_at'] ?: ($theni['at'] ?? null),
            'bill_rate_per_kg' => $load['bill_rate_per_kg'] ?: ($bill['rate_per_kg'] ?? null),
            'bill_amount' => $load['bill_amount'] ?: ($bill['amount'] ?? null),
            'freight_amount' => $load['freight_amount'] ?: ($lr['freight'] ?? null),
            'lr_no' => $load['lr_no'] ?: ($lr['lr_no'] ?? null),
            'proforma_no' => $load['proforma_no'] ?: ($docs['proforma']['proforma_no'] ?? null),
        ], fn($x) => $x !== null && $x !== '');
        if ($fill) { DB::update('loads', $loadId, $fill); $load = array_merge($load, $fill); }

        // 1 lorry number on every document
        $seen = []; $other = [];
        foreach ($docs as $type => $f) {
            $n = $norm($f['vehicle_no'] ?? $f['plate'] ?? null);
            if (!$n || $type === 'gps_photo') continue;
            $n === $v ? $seen[] = $type : $other[$type] = $n;
        }
        $checks['lorry_number'] = [$other ? 'mismatch' : ($seen ? 'match' : 'missing'),
            "$v on " . count($seen) . ' documents' . ($other ? ' - different on ' . implode(', ', array_keys($other)) : ''), ['other' => $other]];

        // 2 194C declaration covers this lorry -> no TDS on freight
        $decl = $docs['declaration_194c'] ?? null;
        $declDb = DB::one("SELECT d.pan, d.fy FROM tds_declarations_194c d WHERE ? = ANY(d.vehicles) ORDER BY d.fy DESC LIMIT 1", [$v]);
        $covered = $declDb || ($decl && in_array($v, array_map($norm, $decl['vehicles'] ?? []), true));
        $checks['declaration'] = [$covered ? 'match' : 'missing', $covered ? 'lorry listed - owner = declarant - PAN' : 'no 194C declaration for this lorry',
            ['no_tds_on_freight' => $covered]];

        // 3 commodity
        $names = array_filter([$bill['item'] ?? null, $docs['proforma']['item'] ?? null, $docs['origin_weighbridge']['material'] ?? null]);
        $isUrad = fn($s) => (bool)preg_match('/urad|orid|black\s*mat|ulund|dhall|dal/i', (string)$s);
        $checks['commodity'] = [$names ? (count(array_filter($names, $isUrad)) === count($names) ? 'match' : 'warn') : 'missing', implode(' = ', $names) ?: 'not read'];

        // 4 bill vs proforma (bags, kg)
        $pf = $docs['proforma'] ?? null;
        if ($bill && $pf) {
            $same = (int)($bill['bags'] ?? 0) === (int)($pf['bags'] ?? 0);
            $checks['bill_vs_proforma'] = [$same ? 'match' : 'mismatch', ($bill['bags'] ?? '?') . ' bags - ' . number_format((float)($bill['kg'] ?? 0)) . ' kg'];
        } else {
            $checks['bill_vs_proforma'] = ['missing', $bill ? 'proforma not uploaded' : 'final bill not uploaded'];
        }

        // 5 travel time
        if (!empty($load['origin_at']) && !empty($load['theni_at'])) {
            $h = (strtotime($load['theni_at']) - strtotime($load['origin_at'])) / 3600;
            $checks['travel_time'] = [$h > 4 && $h < 120 ? 'match' : 'warn', sprintf('%s -> %s (%dh)', date('d/m g:i A', strtotime($load['origin_at'])), date('d/m g:i A', strtotime($load['theni_at'])), (int)round($h))];
        } else {
            $checks['travel_time'] = ['missing', 'weighment times not read'];
        }

        // 6 GPS unloading photo: same plate, taken after the lorry left origin
        $gps = $docs['gps_photo'] ?? null;
        if ($gps) {
            $plate = $norm($gps['plate'] ?? null);
            $at = !empty($gps['at']) ? strtotime($gps['at']) : null;
            $before = $at && !empty($load['origin_at']) && $at < strtotime($load['origin_at']);
            $ok = $plate === $v && !$before;
            $why = $plate !== $v ? "photo shows $plate" : ($before ? 'photo taken before the lorry left origin' : 'plate and time match');
            $checks['gps_photo'] = [$ok ? 'match' : 'mismatch', ($plate ?: '?') . ' - ' . ($gps['place'] ?? '') . ($at ? ' ' . date('d/m g:i A', $at) : ''), ['why' => $why]];
        } else {
            $checks['gps_photo'] = ['missing', 'GPS unloading photo not uploaded'];
        }

        // 7 Theni weight vs origin
        $short = null;
        if (!empty($load['origin_net_kg']) && !empty($load['theni_net_kg'])) {
            $short = (float)$load['origin_net_kg'] - (float)$load['theni_net_kg'];
            $tolKg = max(Rules::num('weight_shortage_tolerance_kg', 50), (float)$load['origin_net_kg'] * Rules::num('weight_shortage_tolerance_pct', 0.5) / 100);
            $res = $short <= 0 ? 'match' : ($short <= $tolKg ? 'warn' : 'mismatch');
            $checks['theni_weight'] = [$res, number_format((float)$load['theni_net_kg']) . ' vs ' . number_format((float)$load['origin_net_kg']) . ' kg' . ($short > 0 ? " - {$short} kg short" : ($short < 0 ? ' - ' . abs($short) . ' kg excess' : '')),
                ['short_kg' => $short, 'tolerance_kg' => $tolKg]];
        } else {
            $checks['theni_weight'] = ['missing', 'Theni weighbridge slip not read'];
        }

        // 8 rate: bill vs agreed
        if (!empty($load['bill_rate_per_kg'])) {
            $diff = round((float)$load['bill_rate_per_kg'] - (float)$load['po_rate'], 4);
            $res = abs($diff) <= Rules::num('rate_tolerance_per_kg', 0) ? 'match' : 'mismatch';
            $checks['rate'] = [$res, '₹' . $load['bill_rate_per_kg'] . '/kg billed vs ₹' . (float)$load['po_rate'] . ' agreed', ['diff_per_kg' => $diff]];
        }

        return DB::tx(function () use ($loadId, $load, $checks, $short) {
            DB::exec('DELETE FROM cross_checks WHERE load_id = ?', [$loadId]);
            foreach ($checks as $k => $c) {
                DB::insert('cross_checks', ['load_id' => $loadId, 'check_key' => $k, 'result' => $c[0], 'found' => $c[1], 'detail' => $c[2] ?? null]);
            }
            // exceptions for the owner (Yes / No / Alter)
            DB::exec("DELETE FROM exceptions WHERE load_id = ? AND status = 'open'", [$loadId]);
            $rate = (float)($load['bill_rate_per_kg'] ?: $load['po_rate']);
            if (($checks['theni_weight'][0] ?? '') === 'mismatch' || (($checks['theni_weight'][0] ?? '') === 'warn' && $short > 0)) {
                DB::insert('exceptions', ['po_id' => $load['po_id'], 'load_id' => $loadId, 'kind' => 'weight_shortage',
                    'amount' => round($short * $rate, 2), 'detail' => ['short_kg' => $short, 'rate' => $rate]]);
            }
            if (($checks['rate'][0] ?? '') === 'mismatch') {
                $d = $checks['rate'][2]['diff_per_kg'];
                DB::insert('exceptions', ['po_id' => $load['po_id'], 'load_id' => $loadId, 'kind' => 'rate_difference',
                    'amount' => round($d * (float)($load['origin_net_kg'] ?? 0), 2), 'detail' => ['diff_per_kg' => $d, 'billed' => (float)$load['bill_rate_per_kg'], 'agreed' => (float)$load['po_rate']]]);
            }
            if (in_array($checks['gps_photo'][0], ['mismatch', 'missing'], true)) {
                DB::insert('exceptions', ['po_id' => $load['po_id'], 'load_id' => $loadId, 'kind' => 'gps_missing', 'detail' => $checks['gps_photo'][2] ?? ['why' => 'missing']]);
            }
            $bad = array_filter($checks, fn($c) => in_array($c[0], ['mismatch'], true));
            $missingCore = array_filter(['bill_vs_proforma', 'theni_weight'], fn($k) => ($checks[$k][0] ?? 'missing') === 'missing');
            $status = $bad || $missingCore ? 'needs_you' : 'accepted';
            if ($status === 'accepted' && !Rules::get('auto_accept_when_all_match', true)) $status = 'needs_you';
            DB::exec('UPDATE loads SET status = ?, accepted_by = ? WHERE id = ? AND status NOT IN (\'posted\',\'rejected\')',
                [$status, $status === 'accepted' ? 'auto' : null, $loadId]);
            DB::exec('UPDATE purchase_orders SET last_activity_at = now() WHERE id = ?', [$load['po_id']]);
            if ($status === 'needs_you' && ($load['status'] ?? '') !== 'needs_you') {
                $why = implode(', ', array_map(fn($k) => str_replace('_', ' ', $k), array_keys($bad))) ?: 'documents missing';
                \App\Core\Notify::send('needs_you', 'Lorry ' . ($load['vehicle_no'] ?? '') . ' needs you', "Checks that did not match: $why. Open the lorry to decide Yes, No or Alter.", 'warn', "/purchase/lorries/$loadId");
            }
            return self::get($loadId);
        });
    }

    /** Accept a load as the owner (Yes), optionally applying Alter values, then post it into the books. */
    public static function post(int $loadId, string $via = 'screen'): array
    {
        $l = self::get($loadId);
        if ($l['status'] === 'posted') throw new HttpError('This lorry is already posted', 409);
        foreach (['bill_amount', 'origin_net_kg', 'theni_net_kg', 'bill_rate_per_kg'] as $k) {
            if (empty($l[$k])) throw new HttpError('Cannot post yet: ' . str_replace('_', ' ', $k) . ' is missing', 422);
        }
        $po = DB::one('SELECT * FROM purchase_orders WHERE id = ?', [$l['po_id']]);
        $party = (int)$po['party_ledger_id'];
        $date = $l['bill_date'] ?: date('Y-m-d');
        return DB::tx(function () use ($l, $po, $party, $date, $loadId, $via) {
            $purchaseLedger = Books::ledgerId('Purchase - ' . DB::value('SELECT commodity FROM stock_items WHERE id = ?', [$po['item_id']]), 'Purchase Accounts');
            $godown = (int)DB::value("SELECT id FROM godowns WHERE name = 'Raw store'");
            $amount = round((float)$l['bill_amount'], 2);
            $vid = Books::post(
                ['type' => 'GST PURCHASE', 'date' => $date, 'party_ledger_id' => $party, 'po_id' => $po['id'], 'load_id' => $loadId,
                 'supplier_inv_no' => $l['bill_no'], 'supplier_inv_date' => $l['bill_date'], 'created_by' => Auth::id(),
                 'narration' => "Ref {$po['ref_no']} - Load {$l['load_no']} - {$l['vehicle_no']}"],
                [[$purchaseLedger, $amount], [$party, -$amount, 'new', $l['bill_no']]],
                [[(int)$po['item_id'], $godown, 'raw', 1, (float)$l['bags'], (float)$l['theni_net_kg'], (float)$l['bill_rate_per_kg'], $amount]],
                $via
            );
            $tds = self::tds194q($party, $vid, $amount, $date, $l['bill_no']);
            if (!empty($l['freight_amount'])) {
                self::bookFreight($po, $l, $vid, $via);
            }
            DB::exec("UPDATE loads SET status = 'posted', godown_id = ? WHERE id = ?", [$godown, $loadId]);
            DB::exec("UPDATE exceptions SET status = 'yes', decided_by = ?, decided_at = now() WHERE load_id = ? AND status = 'open' AND kind = 'gps_missing'", [Auth::id(), $loadId]);
            foreach (DB::all("SELECT id FROM exceptions WHERE load_id = ? AND status IN ('yes','alter') AND voucher_id IS NULL", [$loadId]) as $e) {
                self::bookRecovery((int)$e['id'], $via);
            }
            self::maybeComplete((int)$po['id']);
            return ['voucher_id' => $vid, 'tds' => $tds] + self::get($loadId);
        });
    }

    /**
     * Debit Note for a recovery the owner agreed to: Dr party against the bill, Cr purchase. Only for a posted
     * lorry (the bill must be in the books first); a decision taken earlier is booked when the lorry is posted.
     */
    public static function bookRecovery(int $exceptionId, string $via = 'screen', ?float $approvedAmount = null): ?int
    {
        return DB::tx(function () use ($exceptionId, $via, $approvedAmount) {
            $ex = DB::one('SELECT * FROM exceptions WHERE id = ? FOR UPDATE', [$exceptionId]);
            if (!$ex || !in_array($ex['status'], ['yes', 'alter'], true) || !in_array($ex['kind'], ['weight_shortage', 'rate_difference', 'quality'], true)) return null;
            if ($ex['voucher_id'] && DB::value('SELECT status FROM vouchers WHERE id = ?', [$ex['voucher_id']]) === 'active') return null;
            $amount = round($approvedAmount ?? (float)$ex['amount'], 2);
            if ($amount <= 0) return null;
            $load = $ex['load_id'] ? DB::one('SELECT * FROM loads WHERE id = ?', [$ex['load_id']]) : null;
            if ($load && $load['status'] !== 'posted') return null;
            if (!$load && ($approvedAmount === null || !$ex['po_id'])) return null;
            $po = DB::one('SELECT * FROM purchase_orders WHERE id = ?', [$load['po_id'] ?? $ex['po_id']]);
            if (!DB::value("SELECT 1 FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                            WHERE v.po_id = ? AND v.status = 'active' AND t.base_type = 'Purchase'
                              AND (?::bigint IS NULL OR v.load_id = ?) LIMIT 1", [$po['id'], $load['id'] ?? null, $load['id'] ?? null])) return null;
            $d = json_decode((string)$ex['detail'], true) ?: [];
            $what = match ($ex['kind']) {
                'weight_shortage' => 'Weight shortage',
                'rate_difference' => 'Rate difference',
                default => $d['reason_label'] ?? 'Quality deduction',
            };
            $bill = $load['bill_no'] ?? null;
            $lorry = $load ? " - {$load['vehicle_no']}" : '';
            $purchase = Books::ledgerId('Purchase - ' . DB::value('SELECT commodity FROM stock_items WHERE id = ?', [$po['item_id']]), 'Purchase Accounts');
            $party = (int)$po['party_ledger_id'];
            $vid = Books::post(['type' => 'Debit Note', 'date' => date('Y-m-d'), 'party_ledger_id' => $party, 'po_id' => $po['id'],
                'load_id' => $load['id'] ?? null, 'supplier_inv_no' => $bill, 'supplier_inv_date' => $load['bill_date'] ?? null,
                'narration' => "$what$lorry - Ref {$po['ref_no']}" . ($ex['status'] === 'alter' ? ' (altered)' : ''), 'created_by' => Auth::id()],
                [[$party, $amount, $bill ? 'agst' : null, $bill], [$purchase, -$amount]], [], $via);
            DB::update('exceptions', $exceptionId, ['voucher_id' => $vid]);
            Claims::event($exceptionId, 'recovery_booked', null, ['voucher_id' => $ex['voucher_id']], ['voucher_id' => $vid, 'amount' => $amount]);
            return $vid;
        });
    }

    /** 194Q: 0.1 % on purchase value above ₹50 L per PAN per financial year. */
    public static function tds194q(int $party, int $voucherId, float $amount, string $date, ?string $billNo): ?array
    {
        $pan = DB::value('SELECT pan FROM ledgers WHERE id = ?', [$party]);
        $fy = Books::fy($date);
        $threshold = Rules::num('tds_194q_threshold', 5000000);
        $ids = $pan ? array_column(DB::all('SELECT id FROM ledgers WHERE pan = ?', [$pan]), 'id') : [$party];
        $in = implode(',', array_map('intval', $ids));
        [$fyStart, $fyEnd] = [substr($fy, 0, 4) . '-04-01', ((int)substr($fy, 0, 4) + 1) . '-03-31'];
        $cum = (float)DB::value("SELECT COALESCE(SUM(-e.amount),0) FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
                                   JOIN voucher_entries e ON e.voucher_id = v.id AND e.ledger_id = v.party_ledger_id
                                  WHERE t.base_type = 'Purchase' AND v.status = 'active' AND v.party_ledger_id IN ($in)
                                    AND v.voucher_date BETWEEN ? AND ?", [$fyStart, $fyEnd]);
        $before = $cum - $amount;
        if ($cum <= $threshold) return null;
        $base = $before >= $threshold ? $amount : $cum - $threshold;
        $rate = Rules::num('tds_194q_rate', 0.1);
        $tds = round($base * $rate / 100, 0);
        if ($tds <= 0) return null;
        $tdsLedger = Books::ledgerId('TDS Payable (194Q)', 'Duties & Taxes');
        $jid = Books::post(['type' => 'Journal', 'date' => $date, 'party_ledger_id' => $party, 'po_id' => DB::value('SELECT po_id FROM vouchers WHERE id = ?', [$voucherId]),
                            'narration' => "TDS 194Q {$rate}% For Bill Number $billNo"],
            [[$party, $tds, 'agst', $billNo], [$tdsLedger, -$tds]], [], 'auto');
        DB::insert('tds_entries', ['section' => '194Q', 'fy' => $fy, 'party_ledger_id' => $party, 'pan' => $pan, 'voucher_id' => $jid,
            'base_amount' => $base, 'rate_pct' => $rate, 'tds_amount' => $tds]);
        return ['journal_id' => $jid, 'base' => $base, 'tds' => $tds];
    }

    /** Freight is booked once per lorry per deal (database-enforced). Spot delivery = our cost; Theni delivery = recover from supplier. */
    public static function bookFreight(array $po, array $l, ?int $voucherId, string $via): int
    {
        $amount = (float)$l['freight_amount'];
        $paidBy = $po['delivery_place'] === 'spot' ? 'mill_cost' : 'mill_for_supplier';
        $freightPayable = Books::ledgerId('Lorry Freight Payable', 'Current Liabilities');
        $debit = $paidBy === 'mill_cost' ? Books::ledgerId('Lorry Freight Inward', 'Direct Expenses') : (int)$po['party_ledger_id'];
        $jid = Books::post(['type' => 'Journal', 'date' => $l['bill_date'] ?: date('Y-m-d'), 'po_id' => $po['id'], 'load_id' => $l['id'],
                            'narration' => "Freight LR {$l['lr_no']} - {$l['vehicle_no']} - Ref {$po['ref_no']}"],
            [[$debit, $amount], [$freightPayable, -$amount]], [], $via);
        try {
            DB::insert('freight_bookings', ['voucher_id' => $jid, 'po_id' => $po['id'], 'load_id' => $l['id'], 'vehicle_no' => $l['vehicle_no'],
                'lr_no' => $l['lr_no'], 'amount' => $amount, 'paid_by' => $paidBy]);
        } catch (\PDOException $e) {
            throw new HttpError(DB::friendly($e) ?? 'Freight could not be booked', 409);
        }
        return $jid;
    }

    public static function maybeComplete(int $poId): void
    {
        $p = DB::one('SELECT p.qty_kg, pg.billed_kg FROM purchase_orders p JOIN po_progress pg ON pg.po_id = p.id WHERE p.id = ?', [$poId]);
        $open = (int)DB::value("SELECT COUNT(*) FROM loads WHERE po_id = ? AND status NOT IN ('posted','rejected')", [$poId]);
        if ($p && (float)$p['billed_kg'] >= (float)$p['qty_kg'] * 0.98 && $open === 0) {
            DB::exec("UPDATE purchase_orders SET status = 'complete' WHERE id = ? AND status = 'open'", [$poId]);
        }
    }

    /** Yes / No / Alter on an exception (FR-2.2). Alter = new values, e.g. split a shortage 50/50. */
    public static function decide(int $exceptionId, string $decision, ?array $alter, ?string $note): array
    {
        if (!in_array($decision, ['yes', 'no', 'alter'], true)) throw new HttpError('Choose Yes, No or Alter.', 422);
        return DB::tx(function () use ($exceptionId, $decision, $alter, $note) {
            $ex = Claims::lock($exceptionId);
            if (!in_array($ex['status'], ['open', 'deferred'], true)) throw new HttpError('Reopen this claim before deciding it again.', 409);
            $amount = $decision === 'alter' ? Settlement::money($alter ?? [], 'amount') : $ex['amount'];
            DB::update('exceptions', $exceptionId, ['status' => $decision, 'decided_by' => Auth::id(), 'decided_at' => date('c'),
                'decision_note' => $note, 'alter_values' => $alter ?: null, 'amount' => $amount, 'follow_up_on' => null, 'follow_up_note' => null]);
            Claims::event($exceptionId, 'decide', $note, $ex, DB::one('SELECT * FROM exceptions WHERE id = ?', [$exceptionId]));
            self::bookRecovery($exceptionId);
            return DB::one('SELECT * FROM exceptions WHERE id = ?', [$exceptionId]);
        });
    }
}
