<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;
use PDOException;

final class PurchaseDeliverySchedule
{
    private const MAX_PLANS_PER_REQUEST = 100;
    private const MAX_KG = 99999999999.999;

    /** Tool property for the Agent order dialog. Omit any unknown field. */
    public static function planListSchema(): array
    {
        return ['type' => 'array', 'description' => 'Explicitly stated planned lorries, one entry per lorry. Omit unknown fields.',
            'items' => ['type' => 'object', 'properties' => [
                'expected_from' => ['type' => 'string', 'description' => 'Expected date or first day of the window (YYYY-MM-DD).'],
                'expected_to' => ['type' => 'string', 'description' => 'Optional last day of the window (YYYY-MM-DD), inclusive.'],
                'qty_kg' => ['type' => 'number', 'description' => 'Positive planned weight in kg, up to three decimal places, if known.'],
            ]]];
    }

    /** Normalize the optional list before presenting it for approval. Pass the order kg for a new deal. */
    public static function validatePlans(mixed $plans, ?float $orderKg = null): array
    {
        if (!is_array($plans) || !array_is_list($plans) || count($plans) > self::MAX_PLANS_PER_REQUEST) {
            throw new HttpError('Send a list of up to ' . self::MAX_PLANS_PER_REQUEST . ' planned lorries.', 422);
        }
        $rows = array_map(self::fields(...), $plans);
        if ($orderKg !== null && self::plannedGrams($rows) > self::grams($orderKg)) {
            throw new HttpError('Planned weight exceeds the ordered weight.', 422);
        }
        return $rows;
    }

    public static function options(int $dealId): array
    {
        self::allow();
        $deal = self::deal($dealId);
        $editable = self::editable($deal);
        $plans = DB::all('SELECT s.*, l.load_no AS actual_load_no, l.vehicle_no AS actual_vehicle_no
            FROM purchase_delivery_schedule s LEFT JOIN loads l ON l.id = s.actual_load_id
            WHERE s.po_id = ? ORDER BY s.expected_from NULLS LAST, COALESCE(s.expected_to, s.expected_from), s.plan_no', [$dealId]);
        $loads = $editable ? DB::all("SELECT l.id, l.load_no, l.vehicle_no, l.status, l.theni_net_kg, l.theni_at
            FROM loads l WHERE l.po_id = ? AND l.status <> 'rejected'
            AND NOT EXISTS (SELECT 1 FROM purchase_delivery_schedule s WHERE s.actual_load_id = l.id)
            ORDER BY l.load_no", [$dealId]) : [];
        return ['deal_id' => $dealId, 'deal_status' => $deal['status'], 'can_edit' => $editable,
            'can_dismiss' => $editable && Auth::is(), 'plans' => $plans, 'available_loads' => $loads];
    }

    /** Append only the explicitly supplied plans. Use inside the order confirmation transaction. */
    public static function addPlans(int $dealId, mixed $plans, string $via = 'screen'): array
    {
        self::allow();
        $rows = self::validatePlans($plans);
        return DB::tx(function () use ($dealId, $rows, $via) {
            $deal = self::deal($dealId, true);
            self::requireEditable($deal);
            if (!$rows) return [];
            self::checkCapacity($deal, self::plannedGrams($rows));
            $number = (int)DB::value('SELECT COALESCE(MAX(plan_no), 0) FROM purchase_delivery_schedule WHERE po_id = ?', [$dealId]);
            $user = Auth::id();
            $saved = [];
            foreach ($rows as $row) {
                $id = DB::insert('purchase_delivery_schedule', $row + ['po_id' => $dealId, 'plan_no' => ++$number,
                    'created_by' => $user, 'updated_by' => $user]);
                $plan = self::plan($dealId, $id);
                Audit::log('plan delivery', 'purchase_order', $dealId, null, $plan, $via);
                $saved[] = $plan;
            }
            return $saved;
        });
    }

    /** Replace the dates and planned kg on an unresolved plan. */
    public static function edit(int $dealId, int $planId, array $in, string $via = 'screen'): array
    {
        self::allow();
        $row = self::fields($in);
        return DB::tx(function () use ($dealId, $planId, $row, $via) {
            $deal = self::deal($dealId, true);
            self::requireEditable($deal);
            $before = self::plan($dealId, $planId);
            self::requirePlanned($before);
            $delta = self::grams($row['qty_kg']) - self::grams($before['qty_kg']);
            if ($delta === 0 && $row['expected_from'] === $before['expected_from'] && $row['expected_to'] === $before['expected_to']) {
                return $before;
            }
            self::checkCapacity($deal, $delta);
            $after = DB::one('UPDATE purchase_delivery_schedule
                SET expected_from = ?, expected_to = ?, qty_kg = ?, updated_by = ?, updated_at = now() WHERE id = ? RETURNING *',
                [$row['expected_from'], $row['expected_to'], $row['qty_kg'], Auth::id(), $planId]);
            Audit::log('edit delivery plan', 'purchase_order', $dealId, $before, $after, $via);
            return $after;
        });
    }

    /** The user confirms that an existing lorry fulfilled this plan. */
    public static function link(int $dealId, int $planId, array $in, string $via = 'screen'): array
    {
        self::allow();
        $id = $in['actual_load_id'] ?? null;
        $loadId = (is_int($id) || is_string($id)) ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if (!$loadId || ($in['confirmed'] ?? false) !== true) {
            throw new HttpError('Choose an actual lorry and explicitly confirm the arrival link.', 422);
        }
        try {
            return DB::tx(function () use ($dealId, $planId, $loadId, $via) {
                $deal = self::deal($dealId, true);
                $before = self::plan($dealId, $planId);
                if ($before['status'] === 'linked' && (int)$before['actual_load_id'] === $loadId) return $before;
                self::requireEditable($deal);
                self::requirePlanned($before);

                // Posting can hold the lorry before locking the deal. Retry instead of waiting in that order.
                $load = DB::one('SELECT status, vehicle_no FROM loads WHERE po_id = ? AND id = ? FOR SHARE NOWAIT', [$dealId, $loadId]);
                if (!$load || $load['status'] === 'rejected') {
                    throw new HttpError('Choose an active actual lorry on this deal.', 422);
                }
                if (DB::value('SELECT 1 FROM purchase_delivery_schedule WHERE actual_load_id = ?', [$loadId])) {
                    throw new HttpError('This actual lorry is already linked to a delivery plan.', 409);
                }
                $after = self::resolve($planId, 'linked', $loadId, null);
                Audit::log('link planned delivery', 'purchase_order', $dealId, $before,
                    $after + ['actual_vehicle_no' => $load['vehicle_no']], $via);
                return $after;
            });
        } catch (PDOException $error) {
            if ($error->getCode() === '55P03') throw new HttpError('This lorry is being updated. Retry the arrival link.', 409);
            throw $error;
        }
    }

    public static function dismiss(int $dealId, int $planId, array $in, string $via = 'screen'): array
    {
        if (!Auth::is()) throw new HttpError('Only the owner can waive or cancel a planned delivery.', 403);
        $status = V::oneOf($in, 'status', ['waived', 'cancelled']) ?? throw new HttpError('Choose waive or cancel.', 422);
        if (!is_string($in['reason'] ?? null) || preg_match('/\S/u', $in['reason']) !== 1) {
            throw new HttpError('Enter a reason for the decision.', 422);
        }
        $reason = V::str($in, 'reason', true, 500);
        return DB::tx(function () use ($dealId, $planId, $status, $reason, $via) {
            $deal = self::deal($dealId, true);
            $before = self::plan($dealId, $planId);
            if ($before['status'] === $status && $before['reason'] === $reason) return $before;
            self::requireEditable($deal);
            self::requirePlanned($before);
            $after = self::resolve($planId, $status, null, $reason);
            $action = $status === 'waived' ? 'waive planned delivery' : 'cancel planned delivery';
            Audit::log($action, 'purchase_order', $dealId, $before, $after, $via, $reason);
            return $after;
        });
    }

    /** Read-only input to the purchase checklist and its daily summary. */
    public static function dueTasks(string $day = ''): array
    {
        $day = self::dateField(['day' => $day], 'day') ?? date('Y-m-d');
        $rows = DB::all("SELECT s.id, s.po_id, s.plan_no, s.expected_from, COALESCE(s.expected_to, s.expected_from) AS last_day,
            s.expected_to, s.qty_kg, p.ref_no
            FROM purchase_delivery_schedule s JOIN purchase_orders p ON p.id = s.po_id
            WHERE s.status = 'planned' AND s.expected_from IS NOT NULL AND p.status IN ('open', 'complete')
            ORDER BY s.expected_from, last_day, s.po_id, s.plan_no");
        return array_map(static function (array $row) use ($day): array {
            $from = $row['expected_from'];
            $last = $row['last_day'];
            $timing = $last < $day ? 'missed' : ($from <= $day ? 'due' : 'upcoming');
            $label = match ($timing) { 'missed' => 'Delivery missed', 'due' => 'Delivery due', 'upcoming' => 'Delivery expected' };
            $dates = $from === $last ? $from : "$from to $last";
            $weight = $row['qty_kg'] === null ? '' : ' · ' . number_format((float)$row['qty_kg'], 3) . ' kg';
            return ['ref_no' => (int)$row['ref_no'], 'kind' => 'arrival', 'plan_id' => (int)$row['id'], 'deal_id' => (int)$row['po_id'],
                'plan_no' => (int)$row['plan_no'], 'expected_from' => $from, 'expected_to' => $row['expected_to'],
                'timing' => $timing, 'due' => $timing !== 'upcoming',
                'detail' => "$label for planned lorry {$row['plan_no']} · $dates$weight",
                'link' => "/purchase/deals/{$row['po_id']}?tab=delivery"];
        }, $rows);
    }

    private static function fields(mixed $in): array
    {
        if (!is_array($in) || array_diff(array_keys($in), ['expected_from', 'expected_to', 'qty_kg'])) {
            throw new HttpError('Each planned lorry accepts expected dates and weight in kg.', 422);
        }
        $from = self::dateField($in, 'expected_from');
        $to = self::dateField($in, 'expected_to');
        if ($to !== null && ($from === null || $to < $from)) {
            throw new HttpError('Enter a start date and choose an end date on or after the start.', 422);
        }
        $value = $in['qty_kg'] ?? null;
        if (is_string($value) && ($value = trim($value)) !== '' && !preg_match('/^(?:\d+(?:\.\d{0,3})?|\.\d{1,3})$/D', $value)) {
            throw new HttpError('Enter a positive planned weight in kg with up to three decimal places.', 422);
        }
        $kg = V::num(['qty_kg' => $value], 'qty_kg', false, 0.001);
        if ($kg !== null && (!is_finite($kg) || $kg > self::MAX_KG || round($kg, 3) !== $kg)) {
            throw new HttpError('Enter a positive planned weight in kg with up to three decimal places.', 422);
        }
        return ['expected_from' => $from, 'expected_to' => $to, 'qty_kg' => $kg];
    }

    private static function dateField(array $in, string $key): ?string
    {
        $value = $in[$key] ?? null;
        if ($value !== null && (!is_string($value) || str_starts_with(trim($value), '0000-'))) {
            throw new HttpError("$key must be a date (YYYY-MM-DD)", 422);
        }
        return V::date($in, $key, false);
    }

    private static function grams(mixed $kg): int
    {
        return (int)round((float)$kg * 1000);
    }

    private static function plannedGrams(array $rows): int
    {
        return array_sum(array_map(fn(array $row) => self::grams($row['qty_kg']), $rows));
    }

    private static function checkCapacity(array $deal, int $addedGrams): void
    {
        if ($addedGrams <= 0) return;
        // An unlinked actual may be the same lorry as an open plan. Only confirmed links replace forecast weight.
        $scheduled = DB::value("SELECT COALESCE(SUM(CASE
            WHEN s.status = 'planned' THEN s.qty_kg
            WHEN s.status = 'linked' AND l.status <> 'rejected' THEN COALESCE(l.origin_net_kg, l.theni_net_kg, s.qty_kg)
            END), 0) FROM purchase_delivery_schedule s LEFT JOIN loads l ON l.id = s.actual_load_id WHERE s.po_id = ?", [$deal['id']]);
        if (self::grams($scheduled) + $addedGrams > self::grams($deal['qty_kg'])) {
            throw new HttpError('Planned weight plus linked lorry weight exceeds the ordered weight.', 422);
        }
    }

    private static function allow(): void
    {
        if (!Auth::seesMoney()) throw new HttpError('You cannot manage the delivery schedule.', 403);
    }

    private static function deal(int $id, bool $lock = false): array
    {
        return DB::one('SELECT id, status, qty_kg FROM purchase_orders WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id])
            ?? throw new HttpError('Deal not found.', 404);
    }

    private static function editable(array $deal): bool
    {
        return in_array($deal['status'], ['draft', 'open', 'complete'], true);
    }

    private static function requireEditable(array $deal): void
    {
        if (!self::editable($deal)) throw new HttpError('This deal is closed and its delivery schedule cannot change.', 409);
    }

    private static function plan(int $dealId, int $planId): array
    {
        return DB::one('SELECT * FROM purchase_delivery_schedule WHERE po_id = ? AND id = ?', [$dealId, $planId])
            ?? throw new HttpError('Delivery plan not found on this deal.', 404);
    }

    private static function requirePlanned(array $plan): void
    {
        if ($plan['status'] !== 'planned') throw new HttpError('This planned delivery is already resolved.', 409);
    }

    private static function resolve(int $id, string $status, ?int $loadId, ?string $reason): array
    {
        return DB::one('UPDATE purchase_delivery_schedule SET status = ?, actual_load_id = ?, reason = ?, updated_by = ?,
            updated_at = now() WHERE id = ? RETURNING *', [$status, $loadId, $reason, Auth::id(), $id]);
    }
}
