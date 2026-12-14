<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\DB;
use App\Core\HttpError;
use App\Core\Rules;
use App\Core\V;

/** Read posted bank movements and their supporting records before the operator confirms a link. */
final class BankPurchaseReview
{
    public const CATEGORIES = ['Freight', 'TDS', 'Cash discount', 'Advance', 'Petty expense', 'Other'];

    public static function scan(int $id, bool $lock = false): ?array
    {
        $doc = DB::one("SELECT id, original_name, source, sha256, fields::text FROM documents
            WHERE id = ? AND doc_type = 'bank_statement' AND status = 'read' AND evidence_superseded_at IS NULL"
            . ($lock ? ' FOR SHARE' : ''), [$id]);
        if ($doc) $doc['fingerprint'] = self::fingerprint($doc);
        return $doc;
    }

    public static function source(array $line, bool $lock = false): array
    {
        $id = $line['document_id'] === null ? null : (int)$line['document_id'];
        $scan = $id === null ? null : self::scan($id, $lock);
        $available = $id === null || ($scan && (!$line['source_fingerprint'] || $scan['fingerprint'] === $line['source_fingerprint']));
        return [
            'statement_id' => (int)$line['statement_id'],
            'kind' => $id === null ? 'spreadsheet' : 'scan',
            'name' => $line['source_name'] ?? $scan['original_name'] ?? null,
            'document_id' => $id,
            'page' => $line['source_page'] === null ? null : (int)$line['source_page'],
            'available' => (bool)$available,
            'fingerprint' => $scan['fingerprint'] ?? null,
        ];
    }

    public static function assertDates(int $bank, string ...$dates): void
    {
        $start = DB::value('SELECT books_from FROM company WHERE id = 1 FOR SHARE');
        // Hold the calendar stable through confirmation, including a lock newly inserted for this date.
        DB::exec('LOCK TABLE bank_reconciliation_locks IN SHARE MODE');
        foreach (array_unique($dates) as $date) {
            if ($start && $date < $start) throw new HttpError("The books start on $start. Review the backdated bank line with accounts.", 409);
            $lock = DB::value("SELECT granularity FROM bank_reconciliation_locks WHERE bank_ledger_id = ? AND
                ((granularity = 'day' AND lock_date = ?::date) OR
                 (granularity = 'month' AND lock_date = date_trunc('month', ?::date::timestamp)::date)) LIMIT 1",
                [$bank, $date, $date]);
            if ($lock) throw new HttpError("The bank reconciliation $lock containing $date is locked.", 409);
        }
    }

    /** Match a complete cheque number or UTR, including the reference prefix. */
    public static function references(array $line): array
    {
        $description = $line['description'];
        $labelled = self::labelledReferences($description);
        preg_match_all('/\b[A-Z]{4}[A-Z0-9]*[0-9]{6,}\b/i', $description, $utr);
        $ref = strtoupper(trim((string)$line['ref_no']));
        return array_values(array_unique([...self::validReferences([$ref]), ...$labelled, ...self::validReferences($utr[0])]));
    }

    private static function labelledReferences(string $text): array
    {
        preg_match_all('~\b(?:UTR|(?:payment|bank|transaction) reference|RTGS|NEFT|IMPS|UPI|cheque(?: no)?)\s*[-:/#]?\s*([A-Z0-9][A-Z0-9/-]{5,59})~i',
            $text, $matches);
        return self::validReferences($matches[1]);
    }

    private static function validReferences(array $references): array
    {
        $references = array_filter($references, fn($r) => preg_match('/^[A-Z0-9][A-Z0-9\/-]{5,59}$/i', $r)
            && preg_match('/[1-9]/', $r));
        return array_values(array_unique(array_map('strtoupper', $references)));
    }

    public static function hasToken(string $text, string $token): bool
    {
        return (bool)preg_match('/(?<![A-Z0-9])' . preg_quote($token, '/') . '(?![A-Z0-9])/i', $text);
    }

    public static function dealRefs(array $line): array
    {
        preg_match_all('/\b(?:ref|deal|po)\s*[-:#]?\s*(\d+)\b/i', $line['description'] . ' ' . $line['ref_no'], $matches);
        return array_values(array_unique(array_map('intval', $matches[1])));
    }

    public static function amount(array $line): string
    {
        return (float)$line['credit'] > 0 ? (string)$line['credit'] : '-' . $line['debit'];
    }

    /** Nearby exact bank entries, or older entries with a whole transaction reference. */
    public static function vouchers(array $line, int $bank, array $partyScores, bool $legacy = false): array
    {
        $amount = self::amount($line);
        $refs = self::references($line);
        if ($legacy) {
            preg_match_all('/\b\d{6,}\b/', $line['description'], $numbers);
            $refs = array_values(array_unique([...$refs, ...$numbers[0]]));
        }
        $dealRefs = self::dealRefs($line);
        $rows = DB::all("SELECT v.id, v.voucher_no, v.voucher_date, v.narration, v.status, v.payment_kind,
                v.party_ledger_id, pl.name AS party, p.id AS po_id, p.ref_no,
                t.name AS voucher_type, t.base_type, abs(v.voucher_date - ?::date) AS days,
                pe.document_id, d.original_name AS evidence_name, d.sha256 AS evidence_hash, d.fields::text AS evidence_fields,
                d.confidence AS evidence_confidence,
                f.id AS freight_id, f.lr_no, f.vehicle_no, f.amount AS freight_amount,
                EXISTS (SELECT 1 FROM bank_lines b WHERE b.voucher_id = v.id AND b.id <> ?) AS used,
                (SELECT jsonb_agg(jsonb_build_object('id', l.id, 'name', l.name, 'group', g.name,
                       'amount', x.amount, 'kind', x.bill_ref_kind, 'ref', x.bill_ref_no) ORDER BY x.id)
                   FROM voucher_entries x JOIN ledgers l ON l.id = x.ledger_id JOIN ledger_groups g ON g.id = l.group_id
                   WHERE x.voucher_id = v.id AND x.ledger_id <> ?) AS entries,
                (SELECT count(*) FROM voucher_entries x WHERE x.voucher_id = v.id AND x.ledger_id = ?) AS bank_entries,
                EXISTS (SELECT 1 FROM voucher_entries x WHERE x.voucher_id = v.id AND x.ledger_id = ? AND x.amount = ?) AS exact_amount
            FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
            LEFT JOIN ledgers pl ON pl.id = v.party_ledger_id
            LEFT JOIN LATERAL (SELECT fb.* FROM freight_bookings fb WHERE fb.voucher_id = v.id AND fb.status = 'active' ORDER BY fb.id LIMIT 1) f ON true
            LEFT JOIN loads l ON l.id = v.load_id
            LEFT JOIN purchase_orders p ON p.id = COALESCE(v.po_id, f.po_id, l.po_id)
            LEFT JOIN purchase_payment_evidence pe ON pe.voucher_id = v.id AND pe.active
            LEFT JOIN documents d ON d.id = pe.document_id AND d.doc_type = 'supplier_payment_voucher'
                AND d.status = 'read' AND d.evidence_superseded_at IS NULL
            WHERE EXISTS (SELECT 1 FROM voucher_entries e WHERE e.voucher_id = v.id AND e.ledger_id = ?)
              AND ((v.voucher_date BETWEEN ?::date - 3 AND ?::date + 3
                    AND EXISTS (SELECT 1 FROM voucher_entries x WHERE x.voucher_id = v.id AND x.ledger_id = ? AND x.amount = ?))
                OR EXISTS (
                  SELECT 1 FROM unnest(?::text[]) AS r(ref)
                  WHERE strpos(upper(COALESCE(v.narration, '')), r.ref) > 0 OR upper(v.voucher_no) = r.ref))
            ORDER BY days, v.id", [$line['line_date'], $line['id'], $bank, $bank, $bank, $amount, $bank,
                $line['line_date'], $line['line_date'], $bank, $amount, DB::arr($refs)]);
        $categories = Bank::categories($line['description']);
        $reviewable = [];
        $blocked = false;
        foreach ($rows as $row) {
            $reference = current(array_filter($refs, fn($ref) => self::hasToken((string)$row['narration'], $ref)
                || strcasecmp($row['voucher_no'], $ref) === 0)) ?: null;
            if ((!$row['exact_amount'] || $row['days'] > 3) && !$reference) continue;
            $knownReferences = self::labelledReferences((string)$row['narration']);
            $referenceConflict = $refs && $knownReferences && !$reference;
            $typed = in_array($row['base_type'], [(float)$amount > 0 ? 'Receipt' : 'Payment', 'Contra'], true);
            if ($row['status'] === 'cancelled') continue;
            if ($row['used'] || $row['status'] !== 'active' || !$typed || !$row['exact_amount'] || (int)$row['bank_entries'] !== 1) {
                $blocked = $blocked || (bool)$reference || (int)$row['days'] === 0 || ($row['used'] && !$refs);
                continue;
            }
            $entries = json_decode($row['entries'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $counterparties = [];
            $voucherCategories = Bank::categories($row['voucher_type']);
            foreach ($entries as $entry) {
                if ((float)$entry['amount'] * (float)$amount >= 0) continue;
                $counterparties[$entry['id']] = ['id' => (int)$entry['id'], 'name' => $entry['name']];
                $voucherCategories = [...$voucherCategories, ...Bank::categories($entry['name'])];
                if ($entry['kind'] === 'advance') $voucherCategories[] = 'Advance';
            }
            if ($row['freight_id']) $voucherCategories[] = 'Freight';
            if ($row['payment_kind'] === 'advance') $voucherCategories[] = 'Advance';
            $voucherCategories = array_values(array_unique($voucherCategories));
            $partyId = $row['party_ledger_id'] ? (int)$row['party_ledger_id'] : null;
            if ($partyId) $counterparties[$partyId] = ['id' => $partyId, 'name' => $row['party']];
            $named = array_intersect_key($counterparties, $partyScores);
            $namedParty = count($named) === 1 ? reset($named) : null;
            $ledgerId = $partyId ?? $namedParty['id'] ?? (count($counterparties) === 1 ? (int)array_key_first($counterparties) : null);
            $deal = $row['ref_no'] && in_array((int)$row['ref_no'], $dealRefs, true);
            $dealConflict = $row['ref_no'] && $dealRefs && !$deal;
            $lr = $row['lr_no'] && self::hasToken($line['description'] . ' ' . $line['ref_no'], $row['lr_no']);
            $category = count($categories) === 1 && in_array($categories[0], $voucherCategories, true);
            $compatible = !$categories || $category;
            $doc = $row['evidence_hash'] ? ['id' => (int)$row['document_id'], 'name' => $row['evidence_name'],
                'fingerprint' => self::fingerprint([$row['evidence_hash'], $row['evidence_fields']])] : null;
            $fields = $doc ? json_decode($row['evidence_fields'] ?? 'null', true) : null;
            $minConfidence = $doc && $row['evidence_confidence'] !== null ? Rules::num('ocr_min_confidence', 0.7) : 1;
            $documentReference = $fields['reference'] ?? null;
            $documentRefMatches = is_scalar($documentReference) && in_array(strtoupper(trim((string)$documentReference)), $refs, true);
            $documentConflict = (float)$row['evidence_confidence'] >= $minConfidence
                && (float)($fields['_field_confidence']['amount'] ?? 1) >= $minConfidence
                && is_numeric($fields['amount'] ?? null) && round(abs((float)$amount) - (float)$fields['amount'], 2) !== 0.0;
            $basis = ['Same bank ledger, amount and direction'];
            if ($reference) $basis[] = "Transaction reference $reference";
            if ($referenceConflict) $basis[] = 'The recorded transfer reference differs from the statement';
            if ($namedParty) $basis[] = "Counterparty {$namedParty['name']}";
            if ($deal) $basis[] = "Purchase Ref {$row['ref_no']}";
            if ($dealConflict) $basis[] = "The posted voucher names a different purchase Ref {$row['ref_no']}";
            if ($lr) $basis[] = "Freight booking for LR {$row['lr_no']}";
            if ($voucherCategories) $basis[] = 'Posted voucher or ledger · ' . implode(', ', $voucherCategories);
            if ($doc) $basis[] = $documentRefMatches ? 'The linked supplier payment document contains the statement reference'
                : 'Linked supplier payment voucher document';
            if ($documentConflict) $basis[] = 'The supplier payment document records a different amount';
            $reviewable[] = [
                'id' => (int)$row['id'], 'voucher_no' => $row['voucher_no'], 'voucher_type' => $row['voucher_type'],
                'days' => $row['days'], 'voucher_date' => $row['voucher_date'], 'amount' => abs((float)$amount), 'party' => $row['party'] ?? ($counterparties[$ledgerId]['name'] ?? null),
                'counterparties' => array_values($counterparties), 'ledger_id' => $ledgerId,
                'po_id' => $row['po_id'] ? (int)$row['po_id'] : null, 'ref_no' => $row['ref_no'] ? (int)$row['ref_no'] : null,
                'categories' => $voucherCategories, 'evidence' => $basis, 'document' => $doc,
                'score' => ($reference || $documentRefMatches ? 100 : 0) + ($deal ? 20 : 0) + ($lr ? 20 : 0) + ($namedParty ? 10 : 0) + ($category ? 5 : 0),
                'compatible' => $compatible, 'reference' => $reference,
                'reference_conflict' => (bool)$referenceConflict, 'deal_conflict' => (bool)$dealConflict,
                'document_conflict' => $documentConflict,
                'fingerprint' => self::fingerprint([$row, $entries]),
                'evidence_missing' => $row['document_id'] !== null && $doc === null,
            ];
        }
        usort($reviewable, fn($a, $b) => $b['score'] <=> $a['score']);
        $first = $reviewable[0] ?? null;
        $pick = $first && !$first['evidence_missing'] && !$first['reference_conflict'] && !$first['deal_conflict']
            && !$first['document_conflict'] && $first['compatible']
            && (!$blocked || $first['reference']) && ($legacy || !$partyScores || $first['score'] > 0)
            && (!isset($reviewable[1]) || $first['score'] > $reviewable[1]['score']) ? $first : null;
        return ['vouchers' => $reviewable, 'recommended' => $pick, 'blocked' => $blocked];
    }

    /** Only a unique, unlinked supplier payment with independent identity evidence can skip manual review. */
    public static function exactSupplierPayment(array $line, array $matches, array $scores): bool
    {
        $pick = $matches['recommended'];
        if (!$pick || $matches['blocked'] || count($matches['vouchers']) !== 1 || $line['debit'] <= 0
            || $line['review_record'] || $line['last_voucher_id'] || $pick['document'] || count($pick['counterparties']) !== 1
            || count(self::dealRefs($line)) > 1 || count(self::references($line)) > 1
            || ($scores && (count($scores) !== 1 || !isset($scores[$pick['ledger_id']])))
            || (!$scores && !$pick['reference']) || abs((int)$pick['days']) > 3) return false;
        return (bool)DB::value("SELECT 1 FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
            WHERE l.id = ? AND g.name = 'Sundry Creditors' AND l.is_active", [$pick['ledger_id']]);
    }

    public static function accountingEvidence(array $line): array
    {
        $refs = self::dealRefs($line);
        $categories = array_intersect(Bank::categories($line['description']), ['TDS', 'Cash discount', 'Freight']);
        if (!$refs || !$categories) return [];
        $rows = DB::all("SELECT v.id, v.voucher_no, t.name AS voucher_type, v.voucher_date, p.ref_no, l.name AS ledger,
                v.narration, e.amount
            FROM vouchers v JOIN voucher_types t ON t.id = v.voucher_type_id
            JOIN purchase_orders p ON p.id = v.po_id JOIN voucher_entries e ON e.voucher_id = v.id
            JOIN ledgers l ON l.id = e.ledger_id
            WHERE v.status = 'active' AND t.base_type = 'Journal' AND p.ref_no = ANY(?::int[])
              AND abs(e.amount) = ? AND NOT EXISTS (
                SELECT 1 FROM voucher_entries x JOIN ledgers y ON y.id = x.ledger_id JOIN ledger_groups g ON g.id = y.group_id
                WHERE x.voucher_id = v.id AND g.name IN ('Bank Accounts','Bank OD A/c'))
            ORDER BY v.id, e.id", [DB::arr($refs), ltrim(self::amount($line), '-')]);
        $evidence = [];
        foreach ($rows as $row) {
            $matches = array_values(array_intersect($categories, Bank::categories($row['ledger'] . ' ' . $row['narration'])));
            if ($matches) $evidence[$row['id']] = $row + ['categories' => $matches];
        }
        return array_values($evidence);
    }

    public static function lockVoucher(array $voucher): void
    {
        DB::value('SELECT id FROM vouchers WHERE id = ? FOR UPDATE', [$voucher['id']]);
        DB::all('SELECT id FROM voucher_entries WHERE voucher_id = ? FOR SHARE', [$voucher['id']]);
        DB::all('SELECT id FROM freight_bookings WHERE voucher_id = ? FOR SHARE', [$voucher['id']]);
        if ($voucher['document']) {
            DB::value('SELECT document_id FROM purchase_payment_evidence WHERE voucher_id = ? AND active FOR SHARE', [$voucher['id']]);
            DB::value('SELECT id FROM documents WHERE id = ? FOR SHARE', [$voucher['document']['id']]);
        }
    }

    public static function links(array $in): array
    {
        $po = V::int($in, 'po_id', false);
        $ledger = V::int($in, 'counterparty_ledger_id', false);
        if ($po !== null && !DB::value("SELECT id FROM purchase_orders WHERE id = ? AND status <> 'cancelled' FOR SHARE", [$po])) {
            throw new HttpError('Choose a current purchase deal.', 422);
        }
        if ($ledger !== null && !DB::value('SELECT id FROM ledgers WHERE id = ? AND is_active FOR SHARE', [$ledger])) {
            throw new HttpError('Choose an active counterparty ledger.', 422);
        }
        return ['review_po_id' => $po, 'review_ledger_id' => $ledger,
            'category' => V::oneOf($in, 'category', self::CATEGORIES)];
    }

    public static function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
