<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

final class DocumentPrivacy
{
    private const KEY = 'document_ai_privacy';
    private const MODES = ['paid', 'any', 'off'];

    public static function settings(): array
    {
        $saved = json_decode((string)DB::value('SELECT value FROM rules WHERE key = ?', [self::KEY]), true) ?: [];
        $mode = $saved['mode'] ?? (ModelRouter::hasPaidKey() ? 'paid' : 'any');
        $acceptedBy = $saved['accepted_by'] ?? null;
        return ['mode' => $mode, 'automatic' => !isset($saved['mode']), 'accepted_at' => $saved['accepted_at'] ?? null,
            'accepted_by' => $acceptedBy,
            'accepted_name' => $acceptedBy ? DB::value('SELECT name FROM users WHERE id = ?', [$acceptedBy]) : null];
    }

    public static function save(array $in): array
    {
        if (!Auth::is()) throw new HttpError('Ask the owner to change how documents are read.', 403);
        $mode = V::oneOf($in, 'mode', self::MODES);
        return DB::tx(function () use ($in, $mode) {
            $old = json_decode((string)DB::value('SELECT value FROM rules WHERE key = ? FOR UPDATE', [self::KEY]), true) ?: [];
            $new = $mode === null ? $old : ['mode' => $mode] + $old;
            if (($in['accept'] ?? false) === true) {
                $new['accepted_by'] = Auth::id();
                $new['accepted_at'] = date('c');
            }
            DB::exec('UPDATE rules SET value = ?, updated_by = ?, updated_at = now() WHERE key = ?',
                [json_encode($new), Auth::id(), self::KEY]);
            Audit::log('update', 'document_privacy', null, $old, $new);
            return self::settings();
        });
    }

    public static function forTask(string $task, array $req): ?array
    {
        if (!in_array($task, ['ocr_document', 'voice_transcribe'], true)) return null;
        $settings = self::settings();
        if ($settings['mode'] === 'off') throw new HttpError('Reading documents with AI is off. Enter the figures by hand.', 422);
        if ($settings['mode'] === 'paid' && !empty($req['bank_page']) && empty($req['owner_send_once'])) {
            throw new HttpError('Ask the owner to choose “Send this one” for this bank document, or enter the figures by hand.', 422);
        }
        return $settings;
    }
}
