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

    public static function date(mixed $v): ?string
    {
        if ($v === null || $v === '') return null;
        if (is_numeric($v)) return (float)$v > 20000 && (float)$v < 80000
            ? gmdate('Y-m-d', ((int)$v - 25569) * 86400) : null; // Excel serial
        $s = trim((string)$v);
        // Indian statements are day first: 05/12/2026 is 5 December. Never let a US month-first reading through.
        foreach (['d/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y', 'd.m.Y', 'j.n.Y', 'd/m/y', 'j/n/y', 'd-m-y', 'j-n-y', 'Y-m-d', 'Y-m-d H:i:s', 'd M Y', 'j M Y', 'd-M-Y', 'j-M-Y', 'd-M-y', 'd M y'] as $f) {
            $d = \DateTime::createFromFormat('!' . $f, $s);
            if ($d && $d->format($f) === $s) return $d->format('Y-m-d');
        }
        if (preg_match('#^\d{1,4}[/.-]\d{1,2}[/.-]\d{1,4}(?:\s|$)#', $s)) return null;
        $t = strtotime($s);
        return $t ? date('Y-m-d', $t) : null;
    }

    private static function money(mixed $v): float
    {
        if ($v === null || $v === '') return 0.0;
        return is_numeric($v) ? abs((float)$v) : abs((float)preg_replace('/[^0-9.]/', '', (string)$v));
    }

    private static function balance(mixed $v): ?float
    {
        if (!is_scalar($v) || !preg_match('/\d/', (string)$v)) return null;
        $v = trim((string)$v);
        return preg_match('/^-|^\(|-\s*$|dr$/i', $v) ? -self::money($v) : self::money($v);
    }

    /** Keep printed page/row order, including opening and closing balance rows. */
    public static function ocrRows(array $result): array
    {
        $pages = [];
        foreach ((array)($result['pages'] ?? []) as $page) {
            if (!is_array($page) || !is_numeric($page['page'] ?? null) || (int)$page['page'] < 1
                || isset($pages[(int)$page['page']]) || !is_array($page['rows'] ?? null)) continue;
            $pages[(int)$page['page']] = $page['rows'];
        }
        ksort($pages, SORT_NUMERIC);
        $rows = [];
        foreach ($pages as $page => $lines) {
            foreach ($lines as $line) {
                if (!is_array($line)) continue;
                $row = ['page' => $page];
                foreach (array_keys(self::COLS) as $key) {
                    $row[$key] = is_scalar($line[$key] ?? null) ? trim((string)$line[$key]) : '';
                }
                if ($row['date'] !== '') $row['date'] = self::date($row['date']) ?? $row['date'];
                if (implode('', array_intersect_key($row, self::COLS)) !== '') $rows[] = $row;
            }
        }
        return $rows;
    }

    public static function checkRows(array $rows): array
    {
        $lastDate = null;
        foreach ($rows as $row) {
            $date = self::date($row['date'] ?? null);
            if ($date !== null && $lastDate !== null && $date !== $lastDate) {
                return self::checkBalances($date > $lastDate ? $rows : array_reverse($rows, true));
            }
            $lastDate = $date ?? $lastDate;
        }
        // Some statements have only one date. Use the order with fewer balance discrepancies.
        $forward = self::checkBalances($rows);
        $reverse = self::checkBalances(array_reverse($rows, true));
        return count($reverse['issues']) < count($forward['issues']) ? $reverse : $forward;
    }

    private static function checkBalances(array $rows): array
    {
        $issues = [];
        $previous = null;
        $transactions = 0;
        foreach ($rows as $i => $row) {
            $amounts = [];
            foreach (['debit', 'credit', 'balance'] as $key) {
                $raw = trim((string)($row[$key] ?? ''));
                $amounts[$key] = self::balance($raw);
                if ($raw !== '' && !preg_match('/^(?:-|–|—|[+-]?\(?₹?\s*\d[\d,]*(?:\.\d{1,2})?\)?\s*(?:Dr|Cr|-)?)$/iu', $raw)) {
                    $issues[$i][] = 'Check the ' . $key . ' amount.';
                }
            }
            $debit = $amounts['debit'] ?? 0;
            $credit = $amounts['credit'] ?? 0;
            $actual = $amounts['balance'];
            if ($debit || $credit) {
                $transactions++;
                if ($debit && $credit || $debit < 0 || $credit < 0) $issues[$i][] = 'Enter a positive debit or credit for this line.';
                if (!self::date($row['date'] ?? null)) $issues[$i][] = 'Enter the transaction date.';
                if ($actual === null) $issues[$i][] = 'Enter the printed balance so it can be checked.';
            }
            if ($previous !== null && $actual !== null && round($previous + $credit - $debit - $actual, 2) != 0) {
                $issues[$i][] = 'Expected balance ' . number_format($previous + $credit - $debit, 2) . '.';
            }
            $previous = $actual ?? ($previous === null ? null : $previous + $credit - $debit);
        }
        return ['issues' => $issues, 'transactions' => $transactions];
    }

    public static function import(int $bankLedgerId, array $rows, ?int $documentId = null): array
    {
        if (!DB::value("SELECT 1 FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE l.id = ? AND g.name IN ('Bank Accounts','Bank OD A/c')", [$bankLedgerId])) {
            throw new HttpError('Choose a bank ledger', 422);
        }
        if ($documentId !== null) {
            if (!DB::value("SELECT 1 FROM documents WHERE id = ? AND doc_type = 'bank_statement' AND status = 'read'", [$documentId])) {
                throw new HttpError('Read the scanned statement again before importing its lines.', 422);
            }
            $check = self::checkRows($rows);
            if ($check['issues']) throw new HttpError('Fix the highlighted statement rows before importing.', 422, ['extra' => $check]);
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
                        'debit' => $debit, 'credit' => $credit, 'balance' => self::balance($r['balance'] ?? null)];
        }
        if (!$lines) throw new HttpError('No transactions found. The sheet needs Date, Description and Debit/Credit (or Withdrawal/Deposit) columns.', 422);
        return DB::tx(function () use ($bankLedgerId, $lines, $documentId) {
            DB::value("SELECT pg_advisory_xact_lock(hashtext('bank_import'), hashtext(?))", [(string)$bankLedgerId]);
            $dates = array_column($lines, 'line_date');
            $sid = DB::insert('bank_statements', ['bank_ledger_id' => $bankLedgerId, 'period_from' => min($dates), 'period_to' => max($dates),
                'document_id' => $documentId]);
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
            Audit::log('import', 'bank_statement', $sid, null, ['lines' => $added, 'document_id' => $documentId]);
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
        $deals = [];
        foreach (DB::all("SELECT * FROM bank_lines WHERE statement_id = ? AND status IN ('unmatched','suggested') ORDER BY line_date, id FOR UPDATE", [$statementId]) as $l) {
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
            $desc = self::words($l['description']);
            $best = null;
            $scores = [];
            foreach ($parties as $p) {
                if ($amount < 0 && $p['grp'] !== 'Sundry Creditors') continue;
                foreach ([$p['name'], (string)$p['party_name']] as $name) {
                    $parts = explode(' - ', $name, 2);
                    $core = self::words(preg_replace('/\b(traders|trading|impex|mills?|dhall|dal|and|co|pvt|ltd|private|limited)\b/i', '', end($parts)));
                    $score = max(self::nameScore($desc, self::words($name)), self::nameScore($desc, $core));
                    if (!$score) continue;
                    $scores[$p['id']] = max($score, $scores[$p['id']] ?? 0);
                    if (!$best || $score > $best[1]) $best = [$p, $score];
                }
            }
            $kind = $amount > 0 ? 'receipt' : 'payment';
            if ($best && count(array_keys($scores, $best[1], true)) > 1) $best = null;
            $sug = $best ? ['ledger_id' => (int)$best[0]['id'], 'name' => $best[0]['name'], 'kind' => $kind] : ['kind' => $kind];
            if ($amount < 0) {
                $pick = self::suggestDeal($l, -$amount, $parties, $scores, $deals);
                if ($pick) {
                    [$party, $deal] = $pick;
                    $sug = ['ledger_id' => (int)$party['id'], 'name' => $party['name'], 'kind' => $kind, 'po_id' => (int)$deal['id'],
                        'ref_no' => $deal['ref_no'], 'payment_kind' => $deal['settlement_approved'] ? 'final' : 'advance'];
                }
            }
            $hasSuggestion = isset($sug['ledger_id']);
            DB::exec("UPDATE bank_lines SET status = ?, suggestion = ? WHERE id = ?", [$hasSuggestion ? 'suggested' : 'unmatched', json_encode($sug), $l['id']]);
            if ($hasSuggestion) $suggested++;
        }
        return ['matched' => $matched, 'suggested' => $suggested];
    }

    private static function words(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($value)));
    }

    private static function nameScore(string $description, string $name): int
    {
        return strlen($name) >= 4 && str_contains(" $description ", " $name ") ? strlen($name) : 0;
    }

    private static function suggestDeal(array $line, float $amount, array $parties, array $scores, array &$deals): ?array
    {
        $text = $line['description'] . ' ' . $line['ref_no'];
        $transfer = preg_match('/\b(?:RTGS|UTR)\b|\b[A-Z]{4}[A-Z]?\d{10,}\b/i', $text);
        $candidates = [];
        foreach ($parties as $party) {
            $id = (int)$party['id'];
            $nameScore = $scores[$id] ?? 0;
            if ($party['grp'] !== 'Sundry Creditors' || ($scores && !$nameScore) || (!$nameScore && !$transfer)) continue;
            $deals[$id] ??= Settlement::openFor($id);
            foreach ($deals[$id] as $deal) {
                if (round((float)$deal['balance'] - $amount, 2) != 0) continue;
                // The mill's Ref number is stronger evidence than an equal amount alone.
                $ref = preg_quote((string)$deal['ref_no'], '/');
                $refMatch = preg_match('/\b(?:ref|deal)\s*[-:#]?\s*' . $ref . '\b/i', $text);
                $candidates[] = ['score' => $nameScore + ($refMatch ? 1000 : 0), 'party' => $party, 'deal' => $deal];
            }
        }
        usort($candidates, fn($a, $b) => $b['score'] <=> $a['score']);
        $first = $candidates[0] ?? null;
        return $first && $first['score'] !== ($candidates[1]['score'] ?? null) ? [$first['party'], $first['deal']] : null;
    }

    /** Post an open line as a Payment (money out) or Receipt (money in) against the chosen ledger. */
    public static function post(int $lineId, array $in): array
    {
        $ledger = V::int($in, 'ledger_id');
        $ref = V::str($in, 'agst_ref', false, 40);
        $vid = DB::tx(function () use ($lineId, $in, $ledger, $ref) {
            $l = DB::one('SELECT b.*, s.bank_ledger_id FROM bank_lines b JOIN bank_statements s ON s.id = b.statement_id
                           WHERE b.id = ? FOR UPDATE OF b', [$lineId]) ?? throw new HttpError('Bank line not found.', 404);
            if (!in_array($l['status'], ['unmatched', 'suggested'], true)) {
                throw new HttpError('This bank line is already matched or no longer open. Refresh the list.', 409);
            }
            $isReceipt = (float)$l['credit'] > 0;
            $amount = (float)($isReceipt ? $l['credit'] : $l['debit']);
            if (!empty($in['confirm_suggestion'])) {
                $poId = V::int($in, 'po_id');
                $suggestion = json_decode((string)$l['suggestion'], true);
                if ($isReceipt || (int)($suggestion['ledger_id'] ?? 0) !== $ledger || (int)($suggestion['po_id'] ?? 0) !== $poId
                    || !DB::value('SELECT id FROM purchase_orders WHERE id = ? AND party_ledger_id = ? FOR UPDATE', [$poId, $ledger])) {
                    throw new HttpError('The suggested payment changed. Review the bank line before posting.', 409);
                }
                $deal = array_column(Settlement::openFor($ledger), null, 'id')[$poId] ?? null;
                if (!$deal || round($amount - (float)$deal['balance'], 2) != 0
                    || ($in['payment_kind'] ?? null) !== ($deal['settlement_approved'] ? 'final' : 'advance')) {
                    throw new HttpError('The deal balance or approval changed. Review the bank line before posting.', 409);
                }
            }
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
