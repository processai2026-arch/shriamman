<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

final class PurchaseRules
{
    public const STAGES = ['order', 'arrival', 'evidence', 'payment', 'planning', 'reporting'];
    public const CATEGORIES = ['approval', 'question', 'task'];

    /** The purchase step of an agent tool, from Metadata/workflows.json. */
    public static function stageFor(?string $tool): ?string
    {
        return $tool === null ? null : Meta::stage($tool);
    }

    public static function all(): array
    {
        self::requireOwner();
        return DB::all('SELECT id, stage, category, instruction, enabled FROM agent_purchase_rules ORDER BY stage, category, id');
    }

    public static function fields(array $in): array
    {
        $stage = V::oneOf($in, 'stage', self::STAGES);
        $category = V::oneOf($in, 'category', self::CATEGORIES);
        if (!$stage || !$category) throw new HttpError('Choose a purchase step and a rule type.', 422);
        $enabled = $in['enabled'] ?? true;
        if (!is_bool($enabled)) throw new HttpError('Choose whether the rule is active.', 422);
        return ['stage' => $stage, 'category' => $category, 'instruction' => V::str($in, 'instruction', true, 650),
            'enabled' => $enabled];
    }

    public static function save(array $in, ?int $id = null, string $via = 'screen'): array
    {
        self::requireOwner();
        $fields = self::fields($in);
        return DB::tx(function () use ($id, $fields, $via) {
            $before = $id === null ? null : DB::one('SELECT id, stage, category, instruction, enabled FROM agent_purchase_rules WHERE id = ? FOR UPDATE', [$id]);
            if ($id !== null && !$before) throw new HttpError('Rule not found.', 404);
            $row = $fields + ['updated_by' => Auth::id(), 'updated_at' => date('c')];
            if ($id === null) $id = DB::insert('agent_purchase_rules', $row);
            else DB::update('agent_purchase_rules', $id, $row);
            Audit::log($before ? 'update' : 'create', 'agent_purchase_rule', $id, $before, $fields, $via);
            return ['id' => $id] + $fields;
        });
    }

    /** The owner's enabled rules for a step. They guide the agent for everyone who uses it; only the owner manages them. */
    public const MAX_PER_STEP = 15;

    public static function forStage(string $stage): array
    {
        if (!in_array($stage, self::STAGES, true)) return [];
        // A bounded number per turn, so the owner's rules never crowd out the work itself.
        return DB::all('SELECT category, instruction FROM agent_purchase_rules WHERE stage = ? AND enabled ORDER BY id LIMIT ' . self::MAX_PER_STEP, [$stage]);
    }

    private static function requireOwner(): void
    {
        if (!Auth::is('owner')) throw new HttpError('Ask the owner to manage purchase rules.', 403);
    }
}
