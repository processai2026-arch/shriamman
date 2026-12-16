<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\NameMatch;
use App\Core\V;
use App\Domain\Ledgers;

/**
 * Finds the purchase order a person means, for every workflow and tool that needs one: by Ref, by supplier (exact, a
 * learned name, or one that sounds alike), by commodity and grade, or by free text such as "Mach Impex FAQ". It also
 * remembers the order a conversation is working on. A match made by sound is marked fuzzy: show it, never assume it.
 */
final class PurchaseOrderResolver
{
    /** Orders whose terms can still change. */
    public const UNSETTLED = ['draft', 'open', 'complete'];
    /** Orders a supplier payment or credit can be booked against. */
    public const PAYABLE = ['open', 'complete'];

    /** Words around an order that say nothing about which one ("rate" and "read" are how "urad" is often misheard). */
    private const NOISE = ['order', 'orders', 'purchase', 'purchases', 'po', 'pos', 'ref', 'number', 'no', 'deal', 'deals', 'the', 'that', 'this',
        'and', 'of', 'for', 'from', 'with', 'in', 'on', 'to', 'la', 'ku', 'oda', 'supplier', 'vendor', 'party', 'company', 'item', 'raw',
        'read', 'rate', 'ton', 'tons', 'kg', 'kgs', 'bag', 'bags'];

    /**
     * Purchase orders matching every criterion given, newest first; all of them when none is given.
     *
     * Criteria: po_id, ref_no, vendor (or party), commodity, grade, query (free text), qty_kg (narrows several matches to
     * the order of that size), words (what the user said, to tell similar items apart), allow_id (a bare number that is no
     * Ref may be a record id).
     *
     * @return array<int, array{id: int, ref_no: int, status: string, qty_kg: float, assigned_kg: float, remaining_kg: float,
     *     rate_input: ?float, rate_unit: string, rate_per_kg: float, delivery_place: ?string, party_ledger_id: int,
     *     party: string, party_name: ?string, item_id: int, item: string, commodity: ?string, grade: ?string,
     *     pack_kg: ?float, label: string, fuzzy: bool, matched_by: string}>
     */
    public static function find(array $criteria, array $statuses = ['open'], int $limit = 20): array
    {
        $id = V::int($criteria, 'po_id', false);
        $ref = V::int($criteria, 'ref_no', false);
        $vendor = V::str($criteria, 'vendor', false, 150) ?? V::str($criteria, 'party', false, 150);
        $commodity = V::str($criteria, 'commodity', false, 120);
        $grade = V::str($criteria, 'grade', false, 120);
        $query = V::str($criteria, 'query', false);
        $qty = V::num($criteria, 'qty_kg', false);
        $matchedBy = $id !== null || $ref !== null ? 'ref' : 'all';
        $fuzzy = false;
        $where = [];
        $args = [];

        if ($query !== null && $id === null && $ref === null) {
            $ref = self::parseRefFromChoice($query) ?? self::refInside($query);
            if ($ref !== null) {
                $matchedBy = 'ref';
                // "Ref 22" is always a Ref. A bare 22 (or "PO 22") may be the record id, when the caller allows it.
                if (!empty($criteria['allow_id']) && !preg_match('/\bref\b/iu', $query)
                    && !DB::value('SELECT 1 FROM purchase_orders WHERE ref_no = ? AND status = ANY(?::text[])', [$ref, DB::arr($statuses)])) {
                    [$id, $ref] = [$ref, null];
                }
            } else {
                $text = self::matchText($query, $statuses);
                if ($text === null) return [];
                $qty ??= $text['qty_kg'];
                $ref = $text['ref_no'];
                $fuzzy = $text['fuzzy'];
                $matchedBy = $text['matched_by'];
                if ($text['pairs'] !== null) {
                    $where[] = 'EXISTS (SELECT 1 FROM unnest(?::bigint[], ?::bigint[]) AS m(party, item)
                        WHERE m.party = p.party_ledger_id AND m.item = p.item_id)';
                    array_push($args, DB::arr(array_column($text['pairs'], 'party_ledger_id')), DB::arr(array_column($text['pairs'], 'item_id')));
                }
            }
        }
        if ($vendor !== null) {
            [$parties, $bySound] = self::suppliers($vendor, $statuses);
            if (!$parties) {
                // Not a supplier at all: the words may describe the order instead ("FAQ urad", "Mach Impex FAQ").
                return $id === null && $ref === null && $query === null
                    ? self::find(['query' => $vendor] + array_diff_key($criteria, ['vendor' => true, 'party' => true]), $statuses, $limit) : [];
            }
            $where[] = 'p.party_ledger_id = ANY(?::bigint[])';
            $args[] = DB::arr($parties);
            if ($id === null && $ref === null) [$fuzzy, $matchedBy] = [$fuzzy || $bySound, 'vendor'];
        }
        if ($commodity !== null || $grade !== null) {
            $items = PurchaseConversation::matchRawItems($commodity, $grade, (string)($criteria['words'] ?? ''));
            if (!$items) return [];
            $where[] = 'p.item_id = ANY(?::bigint[])';
            $args[] = DB::arr(array_column($items, 'id'));
            if ($matchedBy === 'all') $matchedBy = 'commodity';
        }
        if ($id !== null) { $where[] = 'p.id = ?'; $args[] = $id; }
        if ($ref !== null) { $where[] = 'p.ref_no = ?'; $args[] = $ref; }

        $rows = DB::all('SELECT p.id, p.ref_no, p.status, p.qty_kg, p.rate_input, p.rate_unit, p.rate_per_kg, p.delivery_place,
                p.party_ledger_id, l.name AS party, l.party_name, p.item_id, i.name AS item, i.commodity, i.grade, i.pack_kg,
                COALESCE((SELECT SUM(COALESCE(NULLIF(ld.origin_net_kg, 0), ld.theni_net_kg)) FROM loads ld
                    WHERE ld.po_id = p.id AND ld.status <> \'rejected\'), 0) AS assigned_kg
            FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id JOIN stock_items i ON i.id = p.item_id
            WHERE p.status = ANY(?::text[])' . implode('', array_map(fn($w) => " AND $w", $where)) . '
            ORDER BY p.id DESC LIMIT ' . max(1, $limit), [DB::arr($statuses), ...$args]);
        $rows = array_map(fn($r) => self::row($r, $fuzzy, $matchedBy), $rows);
        if ($qty !== null && count($rows) > 1) {
            $sized = array_values(array_filter($rows, fn($r) => abs($r['qty_kg'] - $qty) < 0.5 || abs($r['remaining_kg'] - $qty) < 0.5));
            if ($sized) return $sized;
        }
        return $rows;
    }

    private static function row(array $r, bool $fuzzy, string $matchedBy): array
    {
        $number = fn($v) => $v === null ? null : (float)$v;
        $qty = (float)$r['qty_kg'];
        $assigned = round((float)$r['assigned_kg'], 3);
        $row = ['id' => (int)$r['id'], 'ref_no' => (int)$r['ref_no'], 'status' => $r['status'], 'qty_kg' => $qty,
            'assigned_kg' => $assigned, 'remaining_kg' => max(0.0, round($qty - $assigned, 3)),
            'rate_input' => $number($r['rate_input']), 'rate_unit' => $r['rate_unit'], 'rate_per_kg' => (float)$r['rate_per_kg'],
            'delivery_place' => $r['delivery_place'], 'party_ledger_id' => (int)$r['party_ledger_id'], 'party' => $r['party'],
            'party_name' => $r['party_name'], 'item_id' => (int)$r['item_id'], 'item' => $r['item'], 'commodity' => $r['commodity'],
            'grade' => $r['grade'], 'pack_kg' => $number($r['pack_kg'])];
        return $row + ['label' => self::choiceLabel($row), 'fuzzy' => $fuzzy, 'matched_by' => $matchedBy];
    }

    // ── Words on cards and choices ───────────────────────────────────────────

    /** "Ref 3796 · Chennai - Mach Impex · FAQ Normal Urad · 120 t", with what is left once lorries are assigned. */
    public static function choiceLabel(array $po): string
    {
        $qty = (float)$po['qty_kg'];
        $left = (float)($po['remaining_kg'] ?? $qty);
        return "Ref {$po['ref_no']} · {$po['party']} · {$po['item']} · " . PurchaseConversation::weight($qty)
            . ((float)($po['assigned_kg'] ?? 0) > 0 && $left < $qty ? ' (' . PurchaseConversation::weight($left) . ' left)' : '');
    }

    /** The Ref when the whole reply is one: a choice from choiceLabel(), "Ref 3796", "PO #3796" or "3796". */
    public static function parseRefFromChoice(string $text): ?int
    {
        return preg_match('/^\s*(?:(?:purchase\s+)?(?:ref|po|order)\s*(?:no\.?|number)?\s*[:.\-]?\s*)?#?\s*(\d{1,9})\s*(?:·.*|[.!]?\s*)$/isu', $text, $m)
            ? (int)$m[1] : null;
    }

    /** A Ref named inside a longer phrase ("Mach Impex ref 3796"); "PO 120 ton" is a quantity, not a Ref. */
    private static function refInside(string $text): ?int
    {
        $units = Meta::alternation(array_merge(...array_values(Meta::glossary()['units']['quantity'])));
        return preg_match('/(?<![\pL\pN])(?:ref|po)\s*(?:no\.?|number)?\s*[#:.\-]*\s*(\d{1,9})(?!\d|[.,]\d|\s*(?:' . $units . ')(?![\pL\pN]))/iu', $text, $m)
            ? (int)$m[1] : null;
    }

    /** The rows that identify an order on a confirmation card, then $extra. Rates only for roles that see money. */
    public static function confirmLines(array $po, array $extra = []): array
    {
        $lines = [['Supplier', $po['party']], ['Ref', (string)$po['ref_no']], ['Commodity', $po['item']],
            ['Order quantity', PurchaseConversation::weight((float)$po['qty_kg'])]];
        if ((float)($po['assigned_kg'] ?? 0) > 0) $lines[] = ['Remaining', PurchaseConversation::weight((float)$po['remaining_kg'])];
        if (Auth::seesMoney()) {
            $lines[] = ['Rate', $po['rate_input'] === null ? Fmt::inr((float)$po['rate_per_kg'], 2) . ' / kg'
                : Fmt::inr((float)$po['rate_input'], 2) . " / {$po['rate_unit']}"];
        }
        return [...$lines, ...$extra];
    }

    // ── The order a conversation is working on ───────────────────────────────

    /** The order this conversation last confirmed, while it is still in one of these statuses. */
    public static function selected(int $cid, array $statuses = ['open']): ?array
    {
        if ($cid <= 0) return null;
        $state = PurchaseConversation::state($cid);
        $criteria = isset($state['selected_po_id']) ? ['po_id' => (int)$state['selected_po_id']]
            : (isset($state['last_po_ref']) ? ['ref_no' => (int)$state['last_po_ref']] : null);
        return $criteria === null ? null : (self::find($criteria, $statuses, 1)[0] ?? null);
    }

    /** Keeps the order as the one this conversation is working on; open drafts are left as they are. */
    public static function remember(int $cid, int $poId): void
    {
        if ($cid <= 0) return;
        $ref = DB::value('SELECT ref_no FROM purchase_orders WHERE id = ?', [$poId]);
        if ($ref !== null) PurchaseConversation::rememberSelectedPo($cid, $poId, (int)$ref);
    }

    // ── Matching ─────────────────────────────────────────────────────────────

    /** @return array{0: int[], 1: bool} supplier ledger ids, and whether they only sound like the name */
    private static function suppliers(string $name, array $statuses): array
    {
        $ids = fn(array $rows) => array_values(array_unique(array_map('intval', array_column($rows, 'id'))));
        if ($exact = Ledgers::findParties('supplier', $name)) return [$ids($exact), false];
        $name = trim($name);
        if (mb_strlen($name) < 3) return [[], false];
        // Only suppliers with an order in question can be meant, so a looser likeness is safe here.
        $scope = DB::all('SELECT DISTINCT l.id, l.name, l.party_name FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id
            WHERE p.status = ANY(?::text[])', [DB::arr($statuses)]);
        $part = array_filter($scope, fn($r) => mb_stripos("{$r['name']} {$r['party_name']}", $name) !== false);
        if ($part) return [$ids($part), false];
        $said = implode(' ', array_diff(self::tokens($name), self::NOISE)) ?: $name;
        $near = array_intersect($ids(Ledgers::candidates('supplier', $said)), $ids($scope));
        if ($near) return [array_values($near), true];
        $scores = [];
        foreach ($scope as $r) {
            $score = max(NameMatch::misheard($said, $r['name']), NameMatch::misheard($said, (string)$r['party_name']));
            if ($score >= 0.55) $scores[(int)$r['id']] = $score;
        }
        arsort($scores);
        $best = $scores ? max($scores) : 0;
        return [array_slice(array_keys(array_filter($scores, fn($s) => $s >= $best - 0.1)), 0, 3), true];
    }

    /**
     * Free text against the suppliers and items that have orders: every word must fit one or the other. When none fits,
     * the words that are not a commodity or grade are read as a misheard supplier name.
     * @return array{pairs: ?array, ref_no: ?int, qty_kg: ?float, fuzzy: bool, matched_by: string}|null null when nothing fits
     */
    private static function matchText(string $query, array $statuses): ?array
    {
        $pairs = array_map(function ($r) {
            $r['party_text'] = implode(' ', self::tokens("{$r['party']} {$r['party_name']}"));
            $r['item_text'] = self::itemText("{$r['item']} {$r['commodity']} {$r['grade']}");
            return $r;
        }, DB::all('SELECT DISTINCT p.party_ledger_id, l.name AS party, l.party_name, p.item_id, i.name AS item, i.commodity, i.grade
            FROM purchase_orders p JOIN ledgers l ON l.id = p.party_ledger_id JOIN stock_items i ON i.id = p.item_id
            WHERE p.status = ANY(?::text[])', [DB::arr($statuses)]));
        $out = ['pairs' => null, 'ref_no' => null, 'qty_kg' => null, 'fuzzy' => false, 'matched_by' => 'text'];

        // "120 ton" narrows by size, unless it is how an item is named ("50kgs Faq Orid").
        $units = Meta::alternation(array_merge(...array_values(Meta::glossary()['units']['quantity'])));
        $text = preg_replace_callback('/(?<![\pL\pN.,])([\d,]+(?:\.\d+)?)\s*(' . $units . ')(?![\pL\pM\pN])/iu', function ($m) use (&$out, $pairs) {
            $joined = mb_strtolower($m[1] . $m[2]);
            if (array_filter($pairs, fn($p) => str_contains(str_replace(' ', '', $p['item_text']), $joined))) return " $joined ";
            $out['qty_kg'] ??= Drafts::quantityKg(['qty_input' => str_replace(',', '', $m[1]), 'qty_unit' => Drafts::unit($m[2])]);
            return ' ';
        }, $query);
        $tokens = array_values(array_diff(preg_split('/ /', self::itemText((string)$text), -1, PREG_SPLIT_NO_EMPTY), self::NOISE));
        if (!$tokens) {
            // Only "the purchase order" or a size: every order fits, so nothing was really identified.
            return ['fuzzy' => $out['qty_kg'] === null, 'matched_by' => 'all'] + $out;
        }
        $inParty = fn(string $t, array $p) => self::has($p['party_text'], $t);
        $inItem = fn(string $t, array $p) => self::has($p['item_text'], $t);
        foreach ($tokens as $i => $t) {
            if (ctype_digit($t) && !array_filter($pairs, fn($p) => $inParty($t, $p) || $inItem($t, $p))
                && DB::value('SELECT 1 FROM purchase_orders WHERE ref_no::text = ?', [$t])) {
                $out['ref_no'] = (int)$t;
                $out['matched_by'] = 'ref';
                unset($tokens[$i]);
            }
        }
        $fits = fn(array $words, callable $in) => array_values(array_filter($pairs,
            fn($p) => !array_filter($words, fn($t) => !$in($t, $p))));
        if ($strict = $fits($tokens, fn($t, $p) => $inParty($t, $p) || $inItem($t, $p))) return ['pairs' => $strict] + $out;

        $itemWords = array_flip([...array_keys(Meta::glossary()['commodities']), ...array_map('mb_strtolower', Meta::words('grades')),
            ...array_merge([], ...array_map(fn($p) => explode(' ', $p['item_text']), $pairs))]);
        $aboutItem = array_filter($tokens, fn($t) => isset($itemWords[$t]));
        $name = implode(' ', array_diff($tokens, $aboutItem));
        if ($name === '') return null;
        [$parties, $bySound] = self::suppliers($name, $statuses);
        $heard = array_values(array_filter($fits($aboutItem, $inItem), fn($p) => in_array((int)$p['party_ledger_id'], $parties, true)));
        return $heard ? ['pairs' => $heard, 'fuzzy' => $bySound, 'matched_by' => $out['matched_by']] + $out : null;
    }

    /** Words of an item or a query, with every spelling of a commodity written the same way ("Orid", "உளுந்து" → "urad"). */
    private static function itemText(string $text): string
    {
        $text = mb_strtolower($text);
        foreach (Meta::glossary()['commodities'] as $canonical => $names) {
            $text = preg_replace('/(?<![\pL\pM\pN])(?:' . Meta::alternation($names) . ')(?![\pL\pM\pN])/u', " $canonical ", $text);
        }
        return implode(' ', self::tokens($text));
    }

    /** @return string[] lower-case words of letters and digits */
    private static function tokens(string $text): array
    {
        return preg_split('/[^\pL\pM\pN]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** A word of the text, or for three letters and more the part of one that was typed. */
    private static function has(string $text, string $token): bool
    {
        return mb_strlen($token) >= 3 ? str_contains($text, $token) : in_array($token, explode(' ', $text), true);
    }
}
