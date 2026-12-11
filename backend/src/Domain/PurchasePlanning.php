<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

final class PurchasePlanning
{
    public static function fields(array $in): array
    {
        $disposition = V::oneOf($in, 'disposition', ['production', 'storage']);
        if ($disposition === null) throw new HttpError('Choose production or storage for this load.', 422);
        return ['disposition' => $disposition, 'planned_on' => V::date($in, 'planned_on', false),
            'notes' => V::str($in, 'notes', false, 700)];
    }

    public static function save(int $id, array $in, string $via = 'screen'): array
    {
        self::allow();
        $fields = self::fields($in);
        return DB::tx(function () use ($id, $fields, $via) {
            self::lock($id);
            $before = DB::one('SELECT * FROM purchase_load_plans WHERE load_id = ?', [$id]);
            $after = DB::one('INSERT INTO purchase_load_plans (load_id, disposition, planned_on, notes, updated_by)
                VALUES (?, ?, ?, ?, ?) ON CONFLICT (load_id) DO UPDATE SET disposition = EXCLUDED.disposition,
                planned_on = EXCLUDED.planned_on, notes = EXCLUDED.notes, completed_at = NULL,
                updated_at = now(), updated_by = EXCLUDED.updated_by RETURNING *',
                [$id, $fields['disposition'], $fields['planned_on'], $fields['notes'], Auth::id()]);
            Audit::log('material plan', 'load', $id, $before, $after, $via);
            return $after;
        });
    }

    public static function complete(int $id): array
    {
        self::allow();
        return DB::tx(function () use ($id) {
            self::lock($id);
            $before = DB::one('SELECT * FROM purchase_load_plans WHERE load_id = ?', [$id]) ?? throw new HttpError('Plan this load first.', 404);
            if ($before['completed_at']) return $before;
            $after = DB::one('UPDATE purchase_load_plans SET completed_at = now(), updated_at = now(), updated_by = ?
                WHERE load_id = ? RETURNING *', [Auth::id(), $id]);
            Audit::log('complete material plan', 'load', $id, $before, $after);
            return $after;
        });
    }

    private static function lock(int $id): void
    {
        $load = DB::one('SELECT status FROM loads WHERE id = ? FOR UPDATE', [$id]);
        if (!$load) throw new HttpError('Lorry not found.', 404);
        if ($load['status'] === 'rejected') throw new HttpError('Choose a load still active on a purchase order.', 409);
    }

    private static function allow(): void
    {
        if (!Auth::is('manager', 'accountant', 'mill', 'store')) throw new HttpError('You cannot plan this load.', 403);
    }
}
