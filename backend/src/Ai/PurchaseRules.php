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

    public static function stageFor(?string $tool): ?string
    {
        return match ($tool) {
            'draft_purchase_order', 'draft_vendor', 'draft_purchase_revision' => 'order',
            'draft_lorry_arrival' => 'arrival',
            'find_lorry', 'draft_arrival_quality', 'draft_supplier_claim_email', 'draft_evidence_waiver',
            'draft_attach_lorry_documents', 'post_lorry', 'decide_exception' => 'evidence',
            'draft_purchase_payment' => 'payment',
            'draft_purchase_plan' => 'planning',
            'read_data' => 'reporting',
            default => null,
        };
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

    public static function forStage(string $stage): array
    {
        if (!Auth::is('owner') || !in_array($stage, self::STAGES, true)) return [];
        return DB::all('SELECT category, instruction FROM agent_purchase_rules WHERE stage = ? AND enabled ORDER BY id', [$stage]);
    }

    private static function requireOwner(): void
    {
        if (!Auth::is('owner')) throw new HttpError('Ask the owner to manage purchase rules.', 403);
    }
}
