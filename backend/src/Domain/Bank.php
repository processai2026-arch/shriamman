<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

/**
 * Bank statement import and matching. Lines are matched to vouchers already in the books (same amount on the
 * bank ledger within three days; a UTR found in the narration wins). What is left gets a suggested party from the
 * description, and the accountant posts it as a Payment or Receipt in one click.
 */
final class Bank
{
    private const COLS = [
        'date' => ['date', 'txn date', 'transaction date', 'value date', 'tran date', 'posting date'],
        'description' => ['description', 'narration', 'particulars', 'remarks', 'transaction remarks', 'details'],
        'ref' => ['ref', 'ref no', 'ref no.', 'reference', 'chq/ref no', 'chq / ref no.', 'cheque no', 'utr', 'utr no', 'chq no'],
        'debit' => ['debit', 'withdrawal', 'withdrawals', 'withdrawal amt', 'withdrawal amount', 'dr', 'debit amount', 'withdrawal (dr)'],
        'credit' => ['credit', 'deposit', 'deposits', 'deposit amt', 'deposit amount', 'cr', 'credit amount', 'deposit (cr)'],
        'balance' => ['balance', 'closing balance', 'running balance', 'balance amt'],
    ];

    private static function date(mixed $v): ?string
    {
        if ($v === null || $v === '') return null;
        if (is_numeric($v) && (float)$v > 20000 && (float)$v < 80000) return date('Y-m-d', (int)(((float)$v - 25569) * 86400)); // Excel serial
        $s = trim((string)$v);
        // Indian statements are day first: 05/12/2026 is 5 December. Never let a US month-first reading through.
        foreach (['d/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y', 'd.m.Y', 'j.n.Y', 'd/m/y', 'j/n/y', 'd-m-y', 'j-n-y', 'Y-m-d', 'Y-m-d H:i:s', 'd M Y', 'j M Y', 'd-M-Y', 'j-M-Y', 'd-M-y', 'd M y'] as $f) {
            $d = \DateTime::createFromFormat('!' . $f, $s);
            if ($d && $d->format($f) === $s) return $d->format('Y-m-d');
        }
        if (preg_match('#^\d{1,2}[/.-]\d{1,2}[/.-]\d{2,4}$#', $s)) return null;
        $t = strtotime($s);
        return $t ? date('Y-m-d', $t) : null;
    }

    private static function money(mixed $v): float
    {
        if ($v === null || $v === '') return 0.0;
        return is_numeric($v) ? abs((float)$v) : abs((float)preg_replace('/[^0-9.]/', '', (string)$v));
    }

    public static function import(int $bankLedgerId, array $rows): array
    {
        if (!DB::value("SELECT 1 FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE l.id = ? AND g.name IN ('Bank Accounts','Bank OD A/c')", [$bankLedgerId])) {
            throw new HttpError('Choose a bank ledger', 422);
        }
        $lines = [];
        foreach ($rows as $raw) {
            $norm = [];
            foreach ((array)$raw as $k => $v) $norm[strtolower(trim((string)$k))] = is_string($v) ? trim($v) : $v;
            $r = [];
            foreach (self::COLS as $key => $names) foreach ($names as $n) if (isset($norm[$n]) && $norm[$n] !== '') { $r[$key] = $norm[$n]; break; }
            $d = self::date($r['date'] ?? null);
            $debit = self::money($r['debit'] ?? 0); $credit = self::money($r['credit'] ?? 0);
            if (!$d || ($debit == 0 && $credit == 0)) continue; // headers, opening balance rows, blank lines
            $lines[] = ['line_date' => $d, 'description' => mb_substr((string)($r['description'] ?? ''), 0, 500) ?: '-', 'ref_no' => isset($r['ref']) ? mb_substr((string)$r['ref'], 0, 60) : null,
                        'debit' => $debit, 'credit' => $credit, 'balance' => isset($r['balance']) ? self::money($r['balance']) : null];
        }
        if (!$lines) throw new HttpError('No transactions found. The sheet needs Date, Description and Debit/Credit (or Withdrawal/Deposit) columns.', 422);
        return DB::tx(function () use ($bankLedgerId, $lines) {
            $dates = array_column($lines, 'line_date');
            $sid = DB::insert('bank_statements', ['bank_ledger_id' => $bankLedgerId, 'period_from' => min($dates), 'period_to' => max($dates)]);
            $added = 0;
            foreach ($lines as $l) {
                // the same transaction already imported from an earlier, overlapping statement of this bank is skipped
                $dup = DB::value('SELECT 1 FROM bank_lines b JOIN bank_statements s ON s.id = b.statement_id WHERE s.bank_ledger_id = ? AND b.line_date = ? AND b.debit = ? AND b.credit = ?
                                   AND COALESCE(b.ref_no, \'\') = COALESCE(?, \'\') AND b.description = ?', [$bankLedgerId, $l['line_date'], $l['debit'], $l['credit'], $l['ref_no'], $l['description']]);
                if ($dup) continue;
                DB::insert('bank_lines', $l + ['statement_id' => $sid]);
                $added++;
            }
            $m = self::autoMatch($sid);
            Audit::log('import', 'bank_statement', $sid, null, ['lines' => $added]);
            return ['statement_id' => $sid, 'lines' => $added, 'skipped_duplicates' => count($lines) - $added] + $m;
        });
    }

    /** Match each open line to one voucher on this bank ledger; suggest a party for the rest. */
    public static function autoMatch(int $statementId): array
    {
        $bank = (int)DB::value('SELECT bank_ledger_id FROM bank_statements WHERE id = ?', [$statementId]);
        $matched = 0; $suggested = 0;
        $parties = DB::all("SELECT l.id, l.name, l.party_name, g.name AS grp FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                             WHERE l.is_active AND g.name IN ('Sundry Creditors','Sundry Debtors')");
        foreach (DB::all("SELECT * FROM bank_lines WHERE statement_id = ? AND status IN ('unmatched','suggested') ORDER BY line_date, id", [$statementId]) as $l) {
            $amount = round((float)$l['credit'] - (float)$l['debit'], 2); // deposit = bank Dr (+)
            $cands = DB::all("SELECT v.id, v.narration, v.voucher_date FROM voucher_entries e JOIN vouchers v ON v.id = e.voucher_id AND v.status = 'active'
                               WHERE e.ledger_id = ? AND e.amount = ? AND v.voucher_date BETWEEN ?::date - 3 AND ?::date + 3
                                 AND NOT EXISTS (SELECT 1 FROM bank_lines b WHERE b.voucher_id = v.id)
                               ORDER BY abs(v.voucher_date - ?::date), v.id", [$bank, $amount, $l['line_date'], $l['line_date'], $l['line_date']]);
            if ($cands) {
                $pick = $cands[0];
                preg_match_all('/\d{6,}/', $l['description'] . ' ' . $l['ref_no'], $utr);
                foreach ($cands as $c) foreach ($utr[0] as $u) if (str_contains((string)$c['narration'], $u)) { $pick = $c; break 2; }
                DB::exec("UPDATE bank_lines SET status = 'matched', voucher_id = ?, suggestion = NULL WHERE id = ?", [$pick['id'], $l['id']]);
                $matched++;
                continue;
            }
            // Suggest the party whose name appears in the description (longest name first).
            $desc = strtolower($l['description']);
            $best = null;
            foreach ($parties as $p) {
                foreach (array_filter([strtolower((string)$p['party_name']), strtolower($p['name'])]) as $n) {
                    $core = trim(preg_replace('/\b(traders|trading|impex|mills?|dhall|dal|and|co|pvt|ltd|private|limited|&)\b/', '', $n));
                    if (strlen($core) >= 4 && str_contains($desc, $core) && (!$best || strlen($core) > $best[1])) $best = [$p, strlen($core)];
                }
            }
            $kind = $amount > 0 ? 'receipt' : 'payment';
            $sug = $best ? ['ledger_id' => (int)$best[0]['id'], 'name' => $best[0]['name'], 'kind' => $kind] : ['kind' => $kind];
            DB::exec("UPDATE bank_lines SET status = ?, suggestion = ? WHERE id = ?", [$best ? 'suggested' : 'unmatched', json_encode($sug), $l['id']]);
            if ($best) $suggested++;
        }
        return ['matched' => $matched, 'suggested' => $suggested];
    }

    /** Post an open line as a Payment (money out) or Receipt (money in) against the chosen ledger. */
    public static function post(int $lineId, array $in): array
    {
        $ledger = V::int($in, 'ledger_id');
        $ref = V::str($in, 'agst_ref', false, 40);
        $vid = DB::tx(function () use ($lineId, $in, $ledger, $ref) {
            $l = DB::one('SELECT b.*, s.bank_ledger_id FROM bank_lines b JOIN bank_statements s ON s.id = b.statement_id
                           WHERE b.id = ? FOR UPDATE OF b', [$lineId]) ?? throw new HttpError('Bank line not found.', 404);
            if ($l['status'] === 'matched') throw new HttpError('This bank line is already matched. Choose a different line.', 409);
            $isReceipt = (float)$l['credit'] > 0;
            $amount = (float)($isReceipt ? $l['credit'] : $l['debit']);
            $narr = trim(($l['ref_no'] ? $l['ref_no'] . ' ' : '') . $l['description']);
            $kind = $ref ? 'agst' : (($in['payment_kind'] ?? '') === 'advance' && !$isReceipt ? 'advance' : 'on_account');
            $vid = Settlement::postTransfer(
                ['type' => $isReceipt ? 'Receipt' : 'Payment', 'date' => $l['line_date'], 'party_ledger_id' => $ledger,
                    'narration' => mb_substr($narr, 0, 300), 'created_by' => Auth::id()],
                $isReceipt ? [[(int)$l['bank_ledger_id'], $amount], [$ledger, -$amount, $kind, $ref]]
                           : [[$ledger, $amount, $kind, $ref], [(int)$l['bank_ledger_id'], -$amount]], $in);
            DB::exec("UPDATE bank_lines SET status = 'matched', voucher_id = ? WHERE id = ?", [$vid, $lineId]);
            Audit::log('post', 'bank_line', $lineId, ['status' => $l['status']], ['status' => 'matched', 'voucher_id' => $vid]);
            return $vid;
        });
        return ['voucher_id' => $vid];
    }

    public static function lines(?int $bankLedgerId): array
    {
        return DB::all("SELECT b.*, s.bank_ledger_id, v.voucher_no, t.name AS voucher_type, pl.name AS voucher_party
                          FROM bank_lines b JOIN bank_statements s ON s.id = b.statement_id
                          LEFT JOIN vouchers v ON v.id = b.voucher_id LEFT JOIN voucher_types t ON t.id = v.voucher_type_id LEFT JOIN ledgers pl ON pl.id = v.party_ledger_id
                         WHERE (?::bigint IS NULL OR s.bank_ledger_id = ?::bigint) ORDER BY b.line_date DESC, b.id DESC LIMIT 1000", [$bankLedgerId, $bankLedgerId]);
    }
}
