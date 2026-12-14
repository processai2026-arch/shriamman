<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\Notify;
use App\Core\HttpError;
use App\Core\V;

/**
 * Bank statement import, review and confirmation. Direct callers can still import with automatic matching.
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

    public static function checkRows(array $rows, bool $requireBalance = true): array
    {
        $rows = array_map(self::normalize(...), $rows);
        $lastDate = null;
        foreach ($rows as $row) {
            $date = self::date($row['date'] ?? null);
            if ($date !== null && $lastDate !== null && $date !== $lastDate) {
                return self::checkBalances($date > $lastDate ? $rows : array_reverse($rows, true), $requireBalance);
            }
            $lastDate = $date ?? $lastDate;
        }
        // Some statements have only one date. Use the order with fewer balance discrepancies.
        $forward = self::checkBalances($rows, $requireBalance);
        $reverse = self::checkBalances(array_reverse($rows, true), $requireBalance);
        return count($reverse['issues']) < count($forward['issues']) ? $reverse : $forward;
    }

    public static function spreadsheetPreview(array $rows): array
    {
        $preview = [];
        foreach ($rows as $raw) {
            $row = self::normalize($raw);
            foreach (array_keys(self::COLS) as $column) $row[$column] = (string)($row[$column] ?? '');
            if ($row['date'] || $row['debit'] || $row['credit']) $preview[] = $row + ['page' => 1];
        }
        return ['rows' => $preview];
    }

    private static function checkBalances(array $rows, bool $requireBalance): array
    {
        $issues = [];
        $previous = null;
        $transactions = 0;
        $categories = [];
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
                if ($requireBalance && $actual === null) $issues[$i][] = 'Enter the printed balance so it can be checked.';
                $category = self::classify((string)($row['description'] ?? ''));
                if ($category !== null) $categories[$i] = $category;
            }
            if ($previous !== null && $actual !== null && round($previous + $credit - $debit - $actual, 2) != 0) {
                $issues[$i][] = 'Expected balance ' . number_format($previous + $credit - $debit, 2) . '.';
            }
            $previous = $actual ?? ($previous === null ? null : $previous + $credit - $debit);
        }
        return ['issues' => $issues, 'transactions' => $transactions] + ($categories ? ['categories' => $categories] : []);
    }

    private static function normalize(array $raw): array
    {
        $norm = [];
        foreach ($raw as $k => $v) $norm[strtolower(trim((string)$k))] = is_string($v) ? trim($v) : $v;
        $row = [];
        foreach (self::COLS as $key => $names) {
            foreach ($names as $name) {
                if (!isset($norm[$name]) || $norm[$name] === '') continue;
                $row[$key] = $norm[$name];
                break;
            }
        }
        return $row;
    }

    /** Narration can support a category for review, but cannot prove the allocation. */
    public static function classify(string $description): ?string
    {
        $matches = self::categories($description);
        return count($matches) === 1 ? $matches[0] : null;
    }

    public static function categories(string $description): array
    {
        $patterns = [
            'Freight' => '/\b(?:freight|lorry hire|truck hire|transport charges|transport costs?)\b/i',
            'TDS' => '/\b(?:tds|194q|194c|tax deducted|tax deduction)\b/i',
            'Cash discount' => '/\b(?:cash disc(?:ount)?|cash cut(?:ting)?|early payment discount)\b/i',
            'Advance' => '/\b(?:advances?|prepayment)\b/i',
            'Petty expense' => '/\b(?:petty cash|petty expenses?|petty costs?|unloading(?: charges)?|hamali)\b/i',
        ];
        return array_keys(array_filter($patterns, fn($pattern) => preg_match($pattern, $description)));
    }

    public static function import(int $bankLedgerId, array $rows, ?int $documentId = null, bool $reviewOnly = false, ?string $sourceName = null): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Ask accounts to import bank statements.', 403);
        if (!DB::value("SELECT 1 FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id WHERE l.id = ? AND l.is_active AND g.name IN ('Bank Accounts','Bank OD A/c')", [$bankLedgerId])) {
            throw new HttpError('Choose a bank ledger', 422);
        }
        $check = self::checkRows($rows, $documentId !== null);
        if ($check['issues']) throw new HttpError('Fix the highlighted statement rows before importing.', 422, ['extra' => $check]);
        $lines = [];
        foreach ($rows as $raw) {
            $r = self::normalize((array)$raw);
            $d = self::date($r['date'] ?? null);
            $debit = self::money($r['debit'] ?? 0); $credit = self::money($r['credit'] ?? 0);
            if (!$d || ($debit == 0 && $credit == 0)) continue; // headers, opening balance rows, blank lines
            $page = filter_var($raw['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 32767]]);
            $lines[] = ['source_page' => $documentId && $page ? $page : null, 'line_date' => $d, 'description' => mb_substr((string)($r['description'] ?? ''), 0, 500) ?: '-', 'ref_no' => isset($r['ref']) ? mb_substr((string)$r['ref'], 0, 60) : null,
                        'debit' => $debit, 'credit' => $credit, 'balance' => self::balance($r['balance'] ?? null)];
        }
        if (!$lines) throw new HttpError('No transactions found. The sheet needs Date, Description and Debit/Credit (or Withdrawal/Deposit) columns.', 422);
        return DB::tx(function () use ($bankLedgerId, $lines, $documentId, $reviewOnly, $sourceName) {
            self::lockBank($bankLedgerId);
            $scan = $documentId === null ? null : BankPurchaseReview::scan($documentId, true);
            if ($documentId !== null && !$scan) throw new HttpError('Read the scanned statement again before importing its lines.', 422);
            $pages = $scan ? array_column(json_decode($scan['fields'] ?? 'null', true)['rows'] ?? [], 'page') : [];
            if ($pages && array_diff(array_filter(array_column($lines, 'source_page')), $pages)) {
                throw new HttpError('A statement row refers to a page outside the scanned evidence. Review the scan again.', 422);
            }
            $dates = array_column($lines, 'line_date');
            $sid = DB::insert('bank_statements', ['bank_ledger_id' => $bankLedgerId, 'period_from' => min($dates), 'period_to' => max($dates),
                'document_id' => $documentId, 'review_required' => $reviewOnly, 'source_fingerprint' => $scan['fingerprint'] ?? null,
                'source_name' => mb_substr($scan['original_name'] ?? (string)$sourceName, 0, 200) ?: null]);
            $added = 0;
            foreach ($lines as $line) {
                $references = BankPurchaseReview::references($line);
                if (!$line['ref_no'] && count($references) === 1) $line['ref_no'] = $references[0];
                $ref = strtoupper(trim((string)$line['ref_no']));
                $dup = DB::value("SELECT 1 FROM bank_lines b JOIN bank_statements s ON s.id = b.statement_id
                    WHERE s.bank_ledger_id = ? AND b.debit = ? AND b.credit = ?
                      AND ((b.line_date = ? AND ((? <> '' AND upper(trim(b.ref_no)) = ?) OR
                          (b.description = ? AND (coalesce(b.ref_no, '') = '' OR ? = ''))))
                        OR (? AND b.line_date BETWEEN ?::date - 3 AND ?::date + 3 AND upper(trim(b.ref_no)) = ?))
                    LIMIT 1", [$bankLedgerId, $line['debit'], $line['credit'], $line['line_date'], $ref, $ref,
                    $line['description'], $ref, preg_match('/^[A-Z]{4}[A-Z0-9]*\d{6,}$/', $ref) ? 'true' : 'false',
                    $line['line_date'], $line['line_date'], $ref]);
                if ($dup) continue;
                DB::insert('bank_lines', $line + ['statement_id' => $sid]);
                $added++;
            }
            $m = self::autoMatch($sid, $reviewOnly);
            foreach (self::pendingAllocations($sid) as $line) {
                if (DB::exec('UPDATE bank_lines SET prompted_at = now() WHERE id = ? AND prompted_at IS NULL', [$line['bank_line_id']])) {
                    Notify::send('bank_allocation_needed', 'Allocate supplier payment', $line['prompt'], 'warn', $line['link']);
                }
            }
            Audit::log('import', 'bank_statement', $sid, null, ['lines' => $added, 'document_id' => $documentId, 'review_required' => $reviewOnly]);
            return ['statement_id' => $sid, 'lines' => $added, 'skipped_duplicates' => count($lines) - $added] + $m;
        });
    }

    /** Suggestions are choices, never authority to create a voucher. */
    public static function pendingAllocations(?int $statementId = null): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Ask accounts to review supplier payments.', 403);
        $rows = DB::all("SELECT b.id AS bank_line_id, s.bank_ledger_id, b.line_date, b.debit AS amount,
                b.suggestion, b.prompted_at FROM bank_lines b JOIN bank_statements s ON s.id = b.statement_id
            WHERE b.status IN ('suggested','unmatched') AND b.debit > 0 AND b.voucher_id IS NULL
              AND b.suggestion->>'ledger_id' IS NOT NULL AND b.suggestion->'voucher' IS NULL
              AND (?::bigint IS NULL OR b.statement_id = ?) ORDER BY b.line_date, b.id", [$statementId, $statementId]);
        foreach ($rows as &$row) {
            $suggestion = json_decode($row['suggestion'], true);
            unset($row['suggestion']);
            $row['supplier'] = $suggestion['name'];
            $row['party_ledger_id'] = $suggestion['ledger_id'];
            $row['candidate_pos'] = $suggestion['candidate_pos'] ?? [];
            $row['link'] = "/bank?bank={$row['bank_ledger_id']}&line={$row['bank_line_id']}";
            $row['prompt'] = $row['supplier'] . ' received ' . Fmt::rupees((float)$row['amount'])
                . " on {$row['line_date']} (bank line #{$row['bank_line_id']}). Which PO / tranche is this payment for?";
        }
        return $rows;
    }

    /** Distinguish reconciling one transfer from actually clearing an order or supplier balance. */
    private static function tally(int $voucherId, bool $exactMatch = false): array
    {
        $party = DB::one("SELECT l.id, l.name, p.id AS po_id, p.ref_no FROM vouchers v
            JOIN voucher_entries e ON e.voucher_id = v.id JOIN ledgers l ON l.id = e.ledger_id
            JOIN ledger_groups g ON g.id = l.group_id AND g.name = 'Sundry Creditors'
            LEFT JOIN purchase_orders p ON p.id = v.po_id AND p.party_ledger_id = l.id
            WHERE v.id = ? AND v.status = 'active' GROUP BY l.id, p.id
            HAVING sum(e.amount) <> 0", [$voucherId]);
        if (!$party) return [];
        $po = $party['po_id'];
        $position = Settlement::supplierPosition((int)$party['id']);
        $orderClear = $po && abs((float)DB::value("SELECT sum(e.amount) FROM voucher_entries e
            JOIN vouchers v ON v.id = e.voucher_id WHERE v.po_id = ? AND e.ledger_id = ? AND v.status = 'active'",
            [$po, $party['id']])) < 1;
        $name = $party['name'];
        if ($orderClear || $position['tallied']) {
            $scope = $orderClear ? 'order' : 'supplier';
            if ($orderClear) $name .= " Ref {$party['ref_no']}";
            $message = "$name is now tallied (₹0 balance).";
        } elseif ($exactMatch) {
            $scope = 'bank_line';
            $message = "$name payment tallied with the posted voucher (₹0 difference). " . $position['summary'];
        } else {
            return [];
        }
        Notify::send('bank_supplier_tallied', 'Supplier payment tallied', $message, 'info', "/vouchers/$voucherId");
        return ['tallied' => true, 'tallied_message' => $message, 'tallied_scope' => $scope];
    }

    public static function autoMatch(int $statementId, bool $reviewOnly = false): array
    {
        return DB::tx(function () use ($statementId, $reviewOnly) {
            $statement = DB::one('SELECT * FROM bank_statements WHERE id = ?', [$statementId]);
            if (!$statement) throw new HttpError('Bank statement not found.', 404);
            $bank = (int)$statement['bank_ledger_id'];
            self::lockBank($bank);
            $reviewOnly = $reviewOnly || (bool)DB::value('SELECT review_required FROM bank_statements WHERE id = ?', [$statementId]);
            if ($reviewOnly && !$statement['review_required']) DB::update('bank_statements', $statementId, ['review_required' => true]);
            if (!Auth::seesMoney()) throw new HttpError('Ask accounts to reconcile bank statements.', 403);
            $tallies = [];
            $matched = 0;
            $suggested = 0;
            $parties = self::parties();
            $deals = [];
            foreach (DB::all("SELECT * FROM bank_lines WHERE statement_id = ? AND status IN ('unmatched','suggested')
                ORDER BY line_date, id FOR UPDATE", [$statementId]) as $line) {
                $scores = self::partyScores($line, $parties);
                $matches = BankPurchaseReview::vouchers($line, $bank, $scores, !$reviewOnly);
                $suggestion = self::suggestion($line, $parties, $scores, $matches, $deals, $reviewOnly);
                $pick = $matches['recommended'];
                $exact = BankPurchaseReview::exactSupplierPayment($line, $matches, $scores);
                // Legacy imports may also match non-supplier entries. Never guess between supplier vouchers.
                $legacy = !$reviewOnly && !$scores && count($matches['vouchers']) === 1 && !$matches['blocked'];
                if ($pick && ($exact || $legacy)) {
                    BankPurchaseReview::lockVoucher($pick);
                    $current = BankPurchaseReview::vouchers($line, $bank, $scores, !$reviewOnly);
                    $safe = ($current['recommended']['fingerprint'] ?? null) === $pick['fingerprint']
                        && count($current['vouchers']) === 1 && !$current['blocked']
                        && BankPurchaseReview::source($line + $statement, true)['available'];
                    try {
                        BankPurchaseReview::assertDates($bank, $line['line_date'], $pick['voucher_date']);
                    } catch (HttpError) {
                        $safe = false; // Retain the imported line for investigation in a locked period.
                    }
                    if ($safe) {
                        $after = ['status' => 'matched', 'voucher_id' => $pick['id'], 'suggestion' => null,
                            'review_ledger_id' => $pick['ledger_id'], 'review_po_id' => $pick['po_id'],
                            'category' => count($pick['categories']) === 1 ? $pick['categories'][0] : null];
                        DB::update('bank_lines', (int)$line['id'], $after);
                        Audit::log('match', 'bank_line', (int)$line['id'], $line, $after, 'auto');
                        $tally = self::tally($pick['id'], $exact);
                        if ($tally) $tallies[] = $tally;
                        $matched++;
                        continue;
                    }
                }
                $hasSuggestion = isset($suggestion['ledger_id']) || isset($suggestion['voucher']);
                DB::update('bank_lines', (int)$line['id'], ['status' => $hasSuggestion ? 'suggested' : 'unmatched', 'suggestion' => $suggestion]);
                if ($hasSuggestion) $suggested++;
            }
            return ['matched' => $matched, 'suggested' => $suggested, 'tallies' => $tallies] + ($tallies[0] ?? []);
        });
    }

    private static function lockBank(int $bank): void
    {
        DB::value("SELECT pg_advisory_xact_lock(hashtext('bank_import'), hashtext(?))", [(string)$bank]);
    }

    private static function parties(): array
    {
        return DB::all("SELECT l.id, l.name, l.party_name, g.name AS grp FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
            WHERE l.is_active AND g.name IN ('Sundry Creditors','Sundry Debtors') ORDER BY l.id");
    }

    private static function partyScores(array $line, array $parties): array
    {
        $description = self::words($line['description']);
        $scores = [];
        foreach ($parties as $party) {
            if ((float)$line['debit'] > 0 && $party['grp'] !== 'Sundry Creditors') continue;
            foreach ([$party['name'], (string)$party['party_name']] as $name) {
                $parts = explode(' - ', $name, 2);
                $core = self::words(preg_replace('/\b(traders|trading|impex|mills?|dhall|dal|and|co|pvt|ltd|private|limited)\b/i', '', end($parts)));
                $score = max(self::nameScore($description, self::words($name)), self::nameScore($description, $core));
                if ($score) $scores[$party['id']] = max($score, $scores[$party['id']] ?? 0);
            }
        }
        arsort($scores);
        return $scores;
    }

    private static function suggestion(array $line, array $parties, array $scores, array $matches, array &$deals, bool $reviewOnly): array
    {
        $isPayment = (float)$line['debit'] > 0;
        $suggestion = ['kind' => $isPayment ? 'payment' : 'receipt'];
        $categories = self::categories($line['description']);
        if (count($categories) === 1) {
            $suggestion += ['category' => $categories[0], 'evidence' => ['Category from statement narration']];
        }
        if ($isPayment) {
            foreach (array_keys($scores) as $partyId) {
                $deals[$partyId] ??= Settlement::openFor($partyId);
                foreach ($deals[$partyId] as $deal) {
                    $suggestion['candidate_pos'][] = ['party_ledger_id' => $partyId, 'po_id' => $deal['id'],
                        'ref_no' => $deal['ref_no'], 'qty_kg' => $deal['qty_kg'], 'balance' => $deal['balance'],
                        'settlement_approved' => $deal['settlement_approved']];
                }
            }
        }
        if ($matches['recommended']) {
            $voucher = $matches['recommended'];
            $suggestion['voucher'] = array_intersect_key($voucher, array_flip(['id', 'voucher_no', 'voucher_type', 'voucher_date', 'party', 'ref_no', 'categories', 'evidence']));
            return $suggestion;
        }
        $best = array_key_first($scores);
        if ($best && count(array_keys($scores, $scores[$best], true)) === 1) {
            $party = array_column($parties, null, 'id')[$best];
            $suggestion += ['ledger_id' => (int)$best, 'name' => $party['name']];
            $suggestion['evidence'][] = 'Counterparty name in the statement narration';
        }
        if ($isPayment && (!$categories || $categories === ['Advance']) && !$matches['vouchers'] && !$matches['blocked']) {
            $pick = self::suggestDeal($line, (float)$line['debit'], $parties, $scores, $deals, $reviewOnly);
            if ($pick) {
                [$party, $deal, $evidence, $paymentKind] = $pick;
                $suggestion = array_replace($suggestion, ['ledger_id' => (int)$party['id'], 'name' => $party['name'], 'po_id' => (int)$deal['id'],
                    'ref_no' => $deal['ref_no'], 'payment_kind' => $paymentKind,
                    'evidence' => array_values(array_unique([...($suggestion['evidence'] ?? []), ...$evidence]))]);
            }
        }
        if ($matches['vouchers'] || $matches['blocked'] || count($categories) > 1 || count(BankPurchaseReview::dealRefs($line)) > 1
            || (count($scores) > 1 && !isset($suggestion['po_id']))) {
            $suggestion['review'] = 'Check the statement and supporting records before allocating this line.';
        }
        return $suggestion;
    }

    private static function words(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($value)));
    }

    private static function nameScore(string $description, string $name): int
    {
        return strlen($name) >= 4 && str_contains(" $description ", " $name ") ? strlen($name) : 0;
    }

    private static function suggestDeal(array $line, float $amount, array $parties, array $scores, array &$deals, bool $reviewOnly): ?array
    {
        $refs = BankPurchaseReview::dealRefs($line);
        if (count($refs) > 1 || ($reviewOnly && !$refs && count($scores) > 1)) return null;
        $transfer = preg_match('/\b(?:RTGS|UTR)\b/i', $line['description']) || BankPurchaseReview::references($line);
        $advance = self::classify($line['description']) === 'Advance';
        $candidates = [];
        foreach ($parties as $party) {
            $id = (int)$party['id'];
            $nameScore = $scores[$id] ?? 0;
            if ($party['grp'] !== 'Sundry Creditors' || ($scores && !$nameScore)
                || (!$nameScore && !$refs && ($reviewOnly || !$transfer))) continue;
            $deals[$id] ??= Settlement::openFor($id);
            foreach ($deals[$id] as $deal) {
                $refMatch = in_array((int)$deal['ref_no'], $refs, true);
                if ($refs && !$refMatch) continue;
                $sameBalance = round((float)$deal['balance'] - $amount, 2) === 0.0;
                $kind = $advance || !$deal['settlement_approved'] ? 'advance' : 'final';
                $eligibleAdvance = $advance && $refMatch && $amount <= (float)$deal['advance_available'];
                if (!$sameBalance && !$eligibleAdvance) continue;
                $evidence = [];
                if ($refMatch) $evidence[] = "Purchase Ref {$deal['ref_no']} in the statement";
                if ($nameScore) $evidence[] = 'Counterparty name in the statement narration';
                $evidence[] = $sameBalance ? 'Amount equals the current booked deal balance' : 'Amount is within the remaining advance availability';
                $candidates[] = ['score' => $nameScore + ($refMatch ? 1000 : 0), 'party' => $party, 'deal' => $deal,
                    'evidence' => $evidence, 'kind' => $kind];
            }
        }
        usort($candidates, fn($a, $b) => $b['score'] <=> $a['score']);
        $first = $candidates[0] ?? null;
        return $first && $first['score'] !== ($candidates[1]['score'] ?? null)
            ? [$first['party'], $first['deal'], $first['evidence'], $first['kind']] : null;
    }

    private static function openLine(int $id, bool $lock = false): array
    {
        $sql = 'SELECT b.*, s.bank_ledger_id, s.document_id, s.review_required, s.source_name, s.source_fingerprint
            FROM bank_lines b JOIN bank_statements s ON s.id = b.statement_id WHERE b.id = ?';
        if ($lock) {
            $bank = DB::value('SELECT s.bank_ledger_id FROM bank_lines b JOIN bank_statements s ON s.id = b.statement_id WHERE b.id = ?', [$id]);
            if (!$bank) throw new HttpError('Bank line not found.', 404);
            self::lockBank((int)$bank);
            if (!DB::value("SELECT 1 FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                WHERE l.id = ? AND l.is_active AND g.name IN ('Bank Accounts','Bank OD A/c') FOR SHARE OF l", [$bank])) {
                throw new HttpError('The statement bank ledger is unavailable. Check the bank account with accounts.', 409);
            }
        }
        $line = DB::one($sql . ($lock ? ' FOR UPDATE OF b' : ''), [$id]) ?? throw new HttpError('Bank line not found.', 404);
        if (!in_array($line['status'], ['unmatched', 'suggested'], true)) throw new HttpError('This bank line is already matched or no longer open. Refresh the list.', 409);
        return $line;
    }

    private static function reviewState(array $line, bool $lockSource = false): array
    {
        $parties = self::parties();
        $scores = self::partyScores($line, $parties);
        $bank = (int)$line['bank_ledger_id'];
        $matches = BankPurchaseReview::vouchers($line, $bank, $scores);
        $source = BankPurchaseReview::source($line, $lockSource);
        $deals = [];
        $suggestion = self::suggestion($line, $parties, $scores, $matches, $deals, true);
        $categories = self::categories($line['description']);
        $reason = null;
        if (!$source['available']) {
            $reason = 'The original statement source has changed or is unavailable. Ask accounts to check the imported line.';
        } elseif ($matches['vouchers'] || $matches['blocked']) {
            $reason = 'Review the existing voucher evidence before entering another transaction.';
        } elseif (count($categories) > 1 || array_intersect($categories, ['TDS', 'Cash discount', 'Freight'])) {
            $reason = 'Check the supporting records and enter the verified voucher in Accounts if required.';
        }
        $refs = BankPurchaseReview::dealRefs($line);
        $purchasePosting = $source['available'] && !$matches['vouchers'] && !$matches['blocked']
            ? PurchaseBankPosting::options($line, $categories, $refs) : null;
        $state = ['source' => $source, 'suggestion' => $suggestion, 'candidates' => $matches['vouchers'],
            'recommended_voucher_id' => $matches['recommended']['id'] ?? null,
            'accounting_evidence' => BankPurchaseReview::accountingEvidence($line), 'categories' => $categories,
            'deal_refs' => $refs, 'can_post' => $reason === null, 'posting_message' => $reason,
            'purchase_posting' => $purchasePosting];
        $state['review_token'] = BankPurchaseReview::fingerprint([$line, $state]);
        return $state;
    }

    public static function review(int $lineId): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Ask the owner or accounts staff to review this bank line.', 403);
        $line = self::openLine($lineId);
        $state = self::reviewState($line);
        unset($state['source']['fingerprint']);
        foreach ($state['candidates'] as &$voucher) {
            unset($voucher['fingerprint'], $voucher['document']['fingerprint']);
        }
        return $state;
    }

    private static function assertReview(array $state, array $in): void
    {
        if (!$state['source']['available']) throw new HttpError($state['posting_message'], 409);
        $token = V::str($in, 'review_token', true, 64);
        if (!hash_equals($state['review_token'], $token)) {
            throw new HttpError('The bank line or its supporting records changed. Refresh the review before confirming.', 409);
        }
    }

    /** Reconcile a posted voucher or keep an investigation note on the open line. */
    public static function resolveReview(int $lineId, array $in): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Ask the owner or accounts staff to review this bank line.', 403);
        $action = V::oneOf($in, 'action', ['match', 'investigate']);
        if (!$action) throw new HttpError('Choose whether to match the voucher or keep the line for investigation.', 422);
        $voucherId = $action === 'match' ? V::int($in, 'voucher_id') : null;
        $note = V::str($in, 'note', $action === 'investigate', 500);
        return DB::tx(function () use ($lineId, $in, $action, $voucherId, $note) {
            $line = self::openLine($lineId, true);
            $bank = (int)$line['bank_ledger_id'];
            $state = self::reviewState($line, true);
            self::assertReview($state, $in);
            $voucher = null;
            if ($voucherId !== null) {
                $voucher = array_column($state['candidates'], null, 'id')[$voucherId] ?? null;
                if (!$voucher || $voucher['evidence_missing'] || $voucher['reference_conflict'] || $voucher['document_conflict']) {
                    throw new HttpError('Choose an available posted voucher with matching references and current evidence.', 409);
                }
                BankPurchaseReview::lockVoucher($voucher);
                $state = self::reviewState($line, true);
                self::assertReview($state, $in);
                BankPurchaseReview::assertDates($bank, $line['line_date'], $voucher['voucher_date']);
            } else {
                BankPurchaseReview::assertDates($bank, $line['line_date']);
            }
            $links = BankPurchaseReview::links($in + [
                'po_id' => $voucher['po_id'] ?? null,
                'counterparty_ledger_id' => $voucher['ledger_id'] ?? null,
                'category' => count($voucher['categories'] ?? []) === 1 ? $voucher['categories'][0] : null,
            ]);
            if ($links['review_ledger_id'] === $bank) throw new HttpError('Choose a counterparty ledger separate from this bank ledger.', 422);
            if ($voucher) {
                if ($links['review_ledger_id'] && !in_array($links['review_ledger_id'], array_column($voucher['counterparties'], 'id'), true)) {
                    throw new HttpError('Choose a counterparty ledger on the posted voucher.', 422);
                }
                if ($voucher['po_id'] && $links['review_po_id'] && $voucher['po_id'] !== $links['review_po_id']) {
                    throw new HttpError('The posted voucher already belongs to a different purchase deal.', 422);
                }
                if (array_intersect($state['categories'], ['TDS', 'Cash discount', 'Freight'])
                    && !array_intersect($state['categories'], $voucher['categories'])) {
                    throw new HttpError('Check the category against the posted voucher and its ledgers before matching.', 422);
                }
                if ($links['category'] && $links['category'] !== 'Other' && !in_array($links['category'], $voucher['categories'], true)) {
                    throw new HttpError('Choose a category supported by the posted voucher or its ledgers.', 422);
                }
                if ($voucher['deal_conflict'] && !Auth::is('owner')) {
                    throw new HttpError('Ask the owner to review the different purchase Ref before matching.', 403);
                }
                if (!$note && ($state['recommended_voucher_id'] !== $voucherId || $links['review_po_id'] !== $voucher['po_id'])) {
                    throw new HttpError('Record why this voucher and purchase deal belong to the statement line.', 422);
                }
            }
            $after = $links + ['status' => $voucher ? 'matched' : $line['status'], 'voucher_id' => $voucherId,
                'review_record' => self::reviewRecord($action, $state, $note, $voucher)];
            DB::update('bank_lines', $lineId, $after);
            Audit::log($action === 'match' ? 'match' : 'investigate', 'bank_line', $lineId, $line, $after);
            return ['status' => $after['status'], 'voucher_id' => $voucherId] + ($voucherId ? self::tally($voucherId) : []);
        });
    }

    private static function reviewRecord(string $action, array $state, ?string $note, ?array $voucher = null): array
    {
        return ['action' => $action, 'by' => Auth::id(), 'at' => date(DATE_ATOM), 'note' => $note,
            'source' => $state['source'], 'evidence' => $voucher['evidence'] ?? $state['suggestion']['evidence'] ?? [],
            'voucher_document' => $voucher['document'] ?? null, 'voucher_fingerprint' => $voucher['fingerprint'] ?? null];
    }

    /** Record a new transfer only after review and explicit selection of the ledger and allocation. */
    public static function post(int $lineId, array $in, bool $requireReview = false): array
    {
        if (!Auth::seesMoney()) throw new HttpError('Ask the owner or accounts staff to record this bank line.', 403);
        $in = PurchaseBankPosting::allocation($in);
        $guided = ($in['confirm_purchase_post'] ?? false) === true;
        $ledger = V::int($in, 'ledger_id', !$guided);
        $ref = V::str($in, 'agst_ref', false, 40);
        return DB::tx(function () use ($lineId, $in, $ledger, $ref, $requireReview, $guided) {
            $line = self::openLine($lineId, true);
            $bank = (int)$line['bank_ledger_id'];
            $isReceipt = (float)$line['credit'] > 0;
            $amount = (float)($isReceipt ? $line['credit'] : $line['debit']);
            BankPurchaseReview::assertDates($bank, $line['line_date']);
            $poId = V::int($in, 'po_id', false);
            $override = V::str($in, 'override_reason', false);
            $references = BankPurchaseReview::references($line);
            $transferRef = $references[0] ?? trim((string)$line['ref_no']);
            sort($references);
            foreach ($references as $reference) {
                DB::value("SELECT pg_advisory_xact_lock(hashtext('purchase_payment_reference'), hashtext(?))", [$bank . '|' . strtolower($reference)]);
            }
            if ($poId !== null) DB::value('SELECT id FROM purchase_orders WHERE id = ? FOR UPDATE', [$poId]);
            $state = self::reviewState($line, true);
            $review = $requireReview || $line['review_required'] || isset($in['review_token']);
            if ($review) self::assertReview($state, $in);
            $allocation = PurchaseBankPosting::tranche($in, $poId, $isReceipt);
            if ($allocation && ($guided || (!empty($state['suggestion']['ledger_id']) && $state['suggestion']['ledger_id'] !== $ledger))) {
                throw new HttpError('Choose the supplier identified on the statement for this allocation.', 422);
            }
            if ($guided) {
                if (!$review) self::assertReview($state, $in);
                $posted = PurchaseBankPosting::post($line, $state, $in, $transferRef);
                $after = $posted + ['status' => 'matched', 'review_record' => self::reviewRecord('post', $state, $in['note'])];
                DB::update('bank_lines', $lineId, $after);
                Audit::log('bank purchase posting', 'bank_line', $lineId, ['status' => $line['status']], $after);
                return ['voucher_id' => $posted['voucher_id']] + self::tally($posted['voucher_id']);
            }
            if (!$state['can_post']) throw new HttpError($state['posting_message'], 409);
            if (!empty($in['confirm_suggestion'])) {
                $suggestion = $review ? $state['suggestion'] : json_decode((string)$line['suggestion'], true);
                $deal = array_column(Settlement::openFor($ledger), null, 'id')[$poId] ?? null;
                $advance = $state['categories'] === ['Advance'] && $deal && $amount <= (float)$deal['advance_available'];
                $currentKind = $advance || empty($deal['settlement_approved']) ? 'advance' : 'final';
                if ($isReceipt || !$deal || (int)($suggestion['ledger_id'] ?? 0) !== $ledger || (int)($suggestion['po_id'] ?? 0) !== $poId
                    || ($in['payment_kind'] ?? null) !== $currentKind
                    || (!$advance && round($amount - (float)$deal['balance'], 2) != 0)) {
                    throw new HttpError('The suggested payment or deal balance changed. Review the bank line before posting.', 409);
                }
            }
            $category = V::oneOf($in, 'category', BankPurchaseReview::CATEGORIES);
            if ($review && $category === null) throw new HttpError('Choose a category before posting this line.', 422);
            if (in_array($category, ['TDS', 'Cash discount', 'Freight'], true)) {
                throw new HttpError('Enter the verified voucher in Accounts, then match it to the statement line.', 422);
            }
            $counterparty = DB::one('SELECT l.name, g.name AS group_name FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
                WHERE l.id = ? AND l.is_active FOR SHARE OF l', [$ledger]);
            if (!$counterparty || in_array($counterparty['group_name'], ['Bank Accounts', 'Bank OD A/c', 'Cash-in-Hand'], true)) {
                throw new HttpError('Choose a counterparty ledger. Enter verified transfers between cash and bank accounts as Contra vouchers.', 422);
            }
            if ($review && array_intersect(self::categories($counterparty['name']), ['TDS', 'Cash discount', 'Freight'])) {
                throw new HttpError('Enter the verified voucher against this ledger in Accounts, then match it to the statement line.', 422);
            }
            if ($category === 'Petty expense' && ($isReceipt || !in_array($counterparty['group_name'], ['Direct Expenses', 'Indirect Expenses'], true))) {
                throw new HttpError('Choose an expense ledger for the petty expense withdrawal.', 422);
            }
            if (($category === 'Advance' || $state['categories'] === ['Advance']) && ($in['payment_kind'] ?? null) !== 'advance') {
                throw new HttpError('Select the purchase deal and mark this transfer as an advance.', 422);
            }
            $poRef = $poId ? (int)DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$poId]) : null;
            $differentRef = $state['deal_refs'] && $state['deal_refs'] !== [$poRef];
            $suggestedPo = $state['suggestion']['po_id'] ?? null;
            if (($differentRef || ($suggestedPo && $suggestedPo !== $poId)) && (!Auth::is('owner') || !$override)) {
                throw new HttpError('The proposed purchase allocation differs from the selected deal. Ask the owner to enter the allocation reason.', 422);
            }
            $narr = $references ? "Payment reference $transferRef" : trim($transferRef . ' ' . $line['description']);
            if (!empty($allocation['tranche_kg'])) {
                $kg = rtrim(rtrim(number_format($allocation['tranche_kg'], 3), '0'), '.');
                $narr = "$kg kg tranche · $narr";
            }
            if (!empty($allocation['allocation_note'])) $narr .= ' · ' . $allocation['allocation_note'];
            $kind = $ref ? 'agst' : (($in['payment_kind'] ?? '') === 'advance' && !$isReceipt ? 'advance' : 'on_account');
            $vid = Settlement::postTransfer(
                ['type' => $isReceipt ? 'Receipt' : 'Payment', 'date' => $line['line_date'], 'party_ledger_id' => $ledger,
                    'narration' => mb_substr($narr, 0, 300), 'created_by' => Auth::id(),
                    'via' => ($in['via'] ?? '') === 'agent' ? 'agent' : 'screen', 'tranche_kg' => $allocation['tranche_kg'] ?? null],
                $isReceipt ? [[$bank, $amount], [$ledger, -$amount, $kind, $ref]]
                           : [[$ledger, $amount, $kind, $ref], [$bank, -$amount]], $in);
            $after = $allocation + ['status' => 'matched', 'voucher_id' => $vid, 'category' => $category,
                'review_ledger_id' => $ledger, 'review_po_id' => $poId, 'review_record' => self::reviewRecord('post', $state, $override)];
            DB::update('bank_lines', $lineId, $after);
            Audit::log('post', 'bank_line', $lineId, $line, $after, ($in['via'] ?? '') === 'agent' ? 'agent' : 'screen');
            return ['voucher_id' => $vid] + self::tally($vid);
        });
    }

    public static function lines(?int $bankLedgerId): array
    {
        return DB::all("SELECT b.*, s.bank_ledger_id, s.document_id, s.source_name, s.review_required,
                            v.voucher_no, v.status AS voucher_status, t.name AS voucher_type, pl.name AS voucher_party,
                            rl.name AS review_ledger, rp.ref_no AS review_ref_no
                          FROM bank_lines b JOIN bank_statements s ON s.id = b.statement_id
                          LEFT JOIN vouchers v ON v.id = b.voucher_id LEFT JOIN voucher_types t ON t.id = v.voucher_type_id
                          LEFT JOIN ledgers pl ON pl.id = v.party_ledger_id LEFT JOIN ledgers rl ON rl.id = b.review_ledger_id
                          LEFT JOIN purchase_orders rp ON rp.id = b.review_po_id
                         WHERE (?::bigint IS NULL OR s.bank_ledger_id = ?::bigint) ORDER BY b.line_date DESC, b.id DESC LIMIT 1000", [$bankLedgerId, $bankLedgerId]);
    }
}
