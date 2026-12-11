<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

final class Ledgers
{
    private const ADDRESS_MAX = 500;
    private const STATE_NAME_MAX = 120;

    /** Find active parties independently of orders, vouchers and balances. */
    public static function findParties(string $kind, ?string $name = null): array
    {
        $where = match ($kind) {
            'supplier' => "g.name = 'Sundry Creditors' AND NOT l.is_broker",
            'customer' => "g.name = 'Sundry Debtors'",
            'broker' => 'l.is_broker',
            default => throw new HttpError('Choose a supplier, customer or broker.', 422),
        };
        $rows = DB::all("SELECT l.id, l.name, l.party_name, l.place FROM ledgers l JOIN ledger_groups g ON g.id = l.group_id
            WHERE l.is_active AND $where ORDER BY l.name");
        if ($name === null) return $rows;
        $key = self::nameKey($name);
        if ($key === '') return [];

        $exact = array_values(array_filter($rows, fn($row) => mb_strtolower($row['name']) === mb_strtolower(trim($name))));
        if ($exact) return $exact;
        $named = array_values(array_filter($rows, fn($row) => in_array($key,
            [self::nameKey($row['name']), self::nameKey($row['party_name'] ?? '')], true)));
        if ($named) return $named;
        if (mb_strlen($key) < 3) return [];
        return array_values(array_filter($rows, fn($row) => str_contains(' ' . self::nameKey($row['name']) . ' ', " $key ")));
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
