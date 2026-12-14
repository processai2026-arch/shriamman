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
        $action = V::oneOf($in, 'action', ['production', 'storage', 'immediate', 'wait']);
        $disposition = V::oneOf($in, 'disposition', ['production', 'storage']);
        $mode = V::oneOf($in, 'mode', ['immediate', 'wait', 'storage']);
        $waitDays = V::int($in, 'wait_days', false, 1, 90);
        $plannedOn = V::date($in, 'planned_on', false);
        $notes = V::str($in, 'notes', false, 700);

        if ($action === 'immediate' || $mode === 'immediate') {
            $mode = 'immediate';
            $disposition = 'production';
            $waitDays = null;
            $plannedOn ??= date('Y-m-d');
        } elseif ($action === 'wait' || $mode === 'wait' || ($waitDays !== null && $disposition !== 'storage')) {
            $mode = 'wait';
            $disposition = 'production';
            if ($waitDays === null && $plannedOn !== null) {
                $diff = (int)round((strtotime($plannedOn) - strtotime(date('Y-m-d'))) / 86400);
                $waitDays = max(1, min(90, $diff));
            }
            if ($waitDays === null) {
                throw new HttpError('Specify how many days to wait before milling reminder.', 422);
            }
            $plannedOn ??= date('Y-m-d', strtotime("+{$waitDays} days"));
        } else {
            $disposition ??= $action;
            if ($disposition === null) {
                throw new HttpError('Choose production or storage for this load.', 422);
            }
            if ($disposition === 'storage') {
                $mode = 'storage';
                $waitDays = null;
            } else {
                $mode = null;
                $waitDays = null;
            }
        }
        return [
            'disposition' => $disposition,
            'mode' => $mode,
            'wait_days' => $waitDays,
            'planned_on' => $plannedOn,
            'notes' => $notes,
        ];
    }

    public static function save(int $id, array $in, string $via = 'screen'): array
    {
        self::allow();
        $fields = self::fields($in);
        return DB::tx(function () use ($id, $fields, $via) {
            self::lock($id);
            $before = DB::one('SELECT * FROM purchase_load_plans WHERE load_id = ?', [$id]);
            $after = DB::one(
                "INSERT INTO purchase_load_plans (load_id, disposition, mode, wait_days, planned_on, remind_at, reminded_at, milling_batch_id, notes, updated_by)
                 VALUES (?, ?, ?, ?, ?, CASE WHEN ? = 'wait' THEN clock_timestamp() + make_interval(days => ?::int) ELSE NULL END, NULL, NULL, ?, ?)
                 ON CONFLICT (load_id) DO UPDATE SET
                   disposition = EXCLUDED.disposition,
                   mode = EXCLUDED.mode,
                   wait_days = EXCLUDED.wait_days,
                   planned_on = EXCLUDED.planned_on,
                   remind_at = EXCLUDED.remind_at,
                   reminded_at = NULL,
                   milling_batch_id = NULL,
                   notes = EXCLUDED.notes,
                   completed_at = NULL,
                   updated_at = now(),
                   updated_by = EXCLUDED.updated_by
                 RETURNING *",
                [$id, $fields['disposition'], $fields['mode'], $fields['wait_days'], $fields['planned_on'],
                    $fields['mode'], $fields['wait_days'] ?? 0, $fields['notes'], Auth::id()]
            );
            Audit::log('material plan', 'load', $id, $before, $after, $via);
            $after['noted_message'] = match ($fields['mode']) {
                'immediate' => 'Noted — marked for immediate milling.',
                'wait' => 'Noted — reminder set in ' . ($fields['wait_days'] === 1 ? '1 day' : "{$fields['wait_days']} days") . " ({$fields['planned_on']}).",
                'storage' => 'Noted — holding in storage' . ($fields['planned_on'] ? " (review on {$fields['planned_on']})." : '.'),
                default => 'Material plan saved.',
            };
            if ($fields['mode'] === 'immediate') {
                $lot = DB::one('SELECT rl.load_id, rl.godown_id, rl.kg_left, ld.vehicle_no, i.name AS item, g.name AS godown
                    FROM raw_lots rl JOIN loads ld ON ld.id = rl.load_id JOIN stock_items i ON i.id = rl.item_id
                    JOIN godowns g ON g.id = rl.godown_id WHERE rl.load_id = ?', [$id]);
                $after['suggested_milling'] = $lot && (float)$lot['kg_left'] > 0
                    ? [
                        'load_id' => $id,
                        'plan_id' => $id,
                        'godown_id' => (int)$lot['godown_id'],
                        'godown' => $lot['godown'],
                        'item' => $lot['item'],
                        'vehicle_no' => $lot['vehicle_no'],
                        'input_kg' => round((float)$lot['kg_left'], 3),
                        'batch_ready' => true,
                    ]
                    : [
                        'load_id' => $id,
                        'plan_id' => $id,
                        'batch_ready' => false,
                        'reason' => 'Post the lorry checks first to make this raw lot available for milling.',
                    ];
            }
            return $after;
        });
    }

    /** Push a material wait reminder out by N days cleanly (1..30 days). */
    public static function snooze(int $id, int $days = 1, string $via = 'screen'): array
    {
        self::allow();
        $days = max(1, min(30, $days));
        return DB::tx(function () use ($id, $days, $via) {
            self::lock($id);
            $before = DB::one('SELECT * FROM purchase_load_plans WHERE load_id = ? FOR UPDATE', [$id])
                ?? throw new HttpError('Plan this load first.', 404);
            if (!empty($before['milling_batch_id']) || !empty($before['completed_at'])) {
                throw new HttpError('Processing plan is already completed.', 409);
            }
            $after = DB::one(
                "UPDATE purchase_load_plans SET disposition = 'production', mode = 'wait', wait_days = ?,
                    planned_on = CURRENT_DATE + ?::int,
                    remind_at = clock_timestamp() + make_interval(days => ?::int),
                    reminded_at = NULL, updated_at = now(), updated_by = ?
                 WHERE load_id = ? RETURNING *",
                [$days, $days, $days, Auth::id(), $id]
            );
            Audit::log('snooze material plan', 'load', $id, $before, $after, $via);
            $after['noted_message'] = 'Reminder snoozed by ' . ($days === 1 ? '1 day' : "{$days} days") . " ({$after['planned_on']}).";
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
