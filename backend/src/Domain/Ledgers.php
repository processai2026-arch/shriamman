<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\NameMatch;
use App\Core\HttpError;
use App\Core\V;

final class Ledgers
{
    private const ADDRESS_MAX = 500;
    private const STATE_NAME_MAX = 120;

    /** Find active parties independently of orders, vouchers and balances. */
    public static function findParties(string $kind, ?string $name = null): array
    {
        $rows = self::parties($kind);
        if ($name === null) return $rows;
        $key = self::nameKey($name);
        if ($key === '') return [];

        // Exact canonical/legal party name always takes strict priority over learned aliases.
        $exact = array_values(array_filter($rows, fn($row) => mb_strtolower(trim($row['name'])) === mb_strtolower(trim($name))));
        if ($exact) return $exact;
        $named = array_values(array_filter($rows, fn($row) => in_array($key,
            [self::nameKey($row['name']), self::nameKey($row['party_name'] ?? '')], true)));
        if ($named) return $named;
        $aliased = self::aliased($rows, $name);
        if ($aliased) return $aliased;
        if (mb_strlen($key) < 3) return [];
        return array_values(array_filter($rows, fn($row) => str_contains(' ' . self::nameKey($row['name']) . ' ', " $key ")));
    }

    /**
     * "Did you mean" candidates for a name that matched nothing exactly: up to three parties whose names sound alike
     * (NameMatch), best first, each with its score. Never used to pick a party without asking.
     */
    public static function candidates(string $kind, string $name): array
    {
        return self::similar(self::parties($kind), $name);
    }

    /** Candidates among ledgers of these groups (the ERP actions' name lookups). */
    public static function candidatesIn(array $groups, string $name): array
    {
        $rows = DB::all('SELECT l.id, l.name, l.party_name, l.place FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
            WHERE l.is_active AND g.name = ANY(?::text[]) ORDER BY l.name', [DB::arr($groups)]);
        return self::similar(self::aliased($rows, $name) ?: $rows, $name);
    }

    /** Remember the name the user said for the party they picked from an explicit candidate prompt. */
    public static function learnAlias(int $ledgerId, string $said, string $source = 'did_you_mean'): void
    {
        $key = NameMatch::key($said);
        $ledger = DB::one('SELECT name, party_name FROM ledgers WHERE id = ?', [$ledgerId]);
        if ($key === '' || !$ledger || in_array($key, [NameMatch::key($ledger['name']), NameMatch::key($ledger['party_name'] ?? '')], true)) return;
        $aliasText = mb_substr(trim($said), 0, 120);
        $row = DB::one('INSERT INTO ledger_aliases (ledger_id, alias, alias_key, source, created_by, deleted_at)
            VALUES (?, ?, ?, ?, ?, NULL)
            ON CONFLICT (ledger_id, alias_key) DO UPDATE
            SET alias = EXCLUDED.alias,
                source = EXCLUDED.source,
                created_by = COALESCE(EXCLUDED.created_by, ledger_aliases.created_by),
                deleted_at = NULL
            WHERE ledger_aliases.deleted_at IS NOT NULL
            RETURNING id',
            [$ledgerId, $aliasText, $key, $source, Auth::id()]);
        if ($row) {
            Audit::log('learn_alias', 'ledger', $ledgerId, null, ['alias' => $aliasText, 'source' => $source], 'agent');
        }
    }

    /** Active learned aliases, optionally filtered to one ledger. */
    public static function aliases(?int $ledgerId = null): array
    {
        return $ledgerId === null
            ? DB::all('SELECT a.id, a.ledger_id, l.name AS ledger_name, a.alias, a.source, a.created_by, a.created_at
                FROM ledger_aliases a JOIN ledgers l ON l.id = a.ledger_id WHERE a.deleted_at IS NULL ORDER BY a.id DESC')
            : DB::all('SELECT id, ledger_id, alias, source, created_by, created_at
                FROM ledger_aliases WHERE ledger_id = ? AND deleted_at IS NULL ORDER BY id DESC', [$ledgerId]);
    }

    /** Soft-delete (undo) a learned alias so it stops resolving without erasing audit history. */
    public static function deleteAlias(int $aliasId): bool
    {
        $row = DB::one('UPDATE ledger_aliases SET deleted_at = clock_timestamp() WHERE id = ? AND deleted_at IS NULL RETURNING id, ledger_id, alias', [$aliasId]);
        if (!$row) return false;
        Audit::log('delete_alias', 'ledger', (int)$row['ledger_id'], ['alias' => $row['alias']], null, 'agent');
        return true;
    }

    private static function parties(string $kind): array
    {
        $where = match ($kind) {
            'supplier' => "g.name = 'Sundry Creditors' AND NOT l.is_broker",
            'customer' => "g.name = 'Sundry Debtors'",
            'broker' => 'l.is_broker',
            default => throw new HttpError('Choose a supplier, customer or broker.', 422),
        };
        return DB::all("SELECT l.id, l.name, l.party_name, l.place FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
            WHERE l.is_active AND $where ORDER BY l.name");
    }

    private static function aliased(array $rows, string $name): array
    {
        $key = NameMatch::key($name);
        if ($key === '' || !$rows) return [];
        $ids = array_map('intval', array_column(DB::all('SELECT DISTINCT ledger_id FROM ledger_aliases WHERE alias_key = ? AND deleted_at IS NULL', [$key]), 'ledger_id'));
        return array_values(array_filter($rows, fn($row) => in_array((int)$row['id'], $ids, true)));
    }

    private static function similar(array $rows, string $name): array
    {
        $scored = [];
        foreach ($rows as $row) {
            $score = max(NameMatch::score($name, $row['name']), NameMatch::score($name, (string)($row['party_name'] ?? '')));
            if ($score >= 0.35) $scored[] = $row + ['match' => round($score, 2)];
        }
        usort($scored, fn($a, $b) => $b['match'] <=> $a['match']);
        $best = $scored[0]['match'] ?? 0;
        return array_slice(array_values(array_filter($scored, fn($r) => $r['match'] >= $best - 0.15)), 0, 3);
    }

    private static function nameKey(string $name): string
    {
        return trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($name)));
    }

    public static function create(array $in, string $via = 'screen'): array
    {
        $name = V::str($in, 'name', true, 120);
        $group = DB::value('SELECT id FROM ledger_groups WHERE name = ?', [V::str($in, 'group', true)]) ?? throw new HttpError('Unknown group', 422);
        [$place, $party] = str_contains($name, ' - ') ? array_map('trim', explode(' - ', $name, 2)) : [null, $name];
        $id = DB::insert('ledgers', ['name' => $name, 'group_id' => $group, 'place' => $place, 'party_name' => $party, 'gstin' => V::str($in, 'gstin', false, 15),
            'pan' => V::str($in, 'pan', false, 10), 'phone' => V::str($in, 'phone', false, 20), 'email' => V::str($in, 'email', false),
            ...self::postalFields($in),
            'is_broker' => !empty($in['is_broker']), 'opening_balance' => V::num($in, 'opening_balance', false) ?? 0]);
        Audit::log('create', 'ledger', $id, null, $in, $via);
        return DB::one('SELECT * FROM ledgers WHERE id = ?', [$id]);
    }

    public static function postalFields(array $in): array
    {
        foreach (['address', 'state_name'] as $key) {
            if (isset($in[$key]) && !is_string($in[$key])) throw new HttpError("$key must be text", 422);
        }
        return ['address' => V::str($in, 'address', false, self::ADDRESS_MAX),
            'state_name' => V::str($in, 'state_name', false, self::STATE_NAME_MAX)];
    }
}
