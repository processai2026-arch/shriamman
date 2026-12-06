<?php
declare(strict_types=1);

namespace App\Core;

final class Audit
{
    public static function log(string $action, string $entity, ?int $id, ?array $before = null, ?array $after = null, string $via = 'screen', ?string $note = null): void
    {
        $uid = null;
        try { $uid = Auth::id(); } catch (\Throwable) {}
        if ($uid === null && $action === 'login' && $entity === 'user') $uid = $id; // signing in: the user is the record
        DB::insert('audit_log', [
            'user_id' => $uid, 'via' => $via, 'action' => $action, 'entity' => $entity, 'entity_id' => $id,
            'before' => $before, 'after' => $after, 'note' => $note,
        ]);
    }
}
