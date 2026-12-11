<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\V;

/** Owner-created issue reports. The worker credential has access only to this queue. */
final class CorrectionFlow
{
    private const FIELDS = 'id, source, conversation_id, screen, observed, expected, diagnostics, status,
        summary, staging_url, release_id, created_at, updated_at';
    private const LEASE = "interval '35 minutes'";

    /** Read a short microphone clip without adding it to the mill's documents. */
    public static function transcribe(array $file): array
    {
        [$mime, $bytes] = Documents::validateUpload($file);
        if (!str_starts_with($mime, 'audio/') || $bytes > 8 * 1024 * 1024) {
            throw new HttpError('Record a short audio description of the issue, then try again.', 422);
        }
        $result = ModelRouter::call('voice_transcribe', [
            'system' => [['text' => 'Transcribe the spoken software problem in the language and script used by the speaker. Return only the words you heard. Keep field names, screen names and error messages. Do not answer the speaker, infer missing words, or add instructions. If there is no intelligible speech, return an empty transcript.']],
            'messages' => [['role' => 'user', 'parts' => [
                ['audio' => ['path' => $file['tmp_name'], 'bytes' => $bytes, 'mime' => $mime]],
                ['text' => 'Transcribe this issue report.'],
            ]]],
            'max_tokens' => 2048,
        ], ['audio' => true], null, Auth::id());
        $text = trim((string)$result['text']);
        if ($text === '' || ($result['model']['kind'] ?? '') === 'scripted') {
            throw new HttpError('The recording could not be transcribed. Try recording again or type the issue below.', 422);
        }
        return ['text' => mb_substr($text, 0, 4000)];
    }

    public static function list(): array
    {
        $owner = Auth::id();
        $rows = DB::all('SELECT ' . self::FIELDS . " FROM agent_corrections WHERE user_id = ?
            ORDER BY (status = 'needs_input') DESC, id DESC LIMIT 50", [$owner]);
        if (!$rows) return [];
        $notes = self::thread(array_column($rows, 'id'));
        return array_map(fn(array $row) => self::view($row, $notes[$row['id']] ?? []), $rows);
    }

    public static function create(array $in): array
    {
        $owner = Auth::id();
        $requestId = self::uuid($in['request_id'] ?? null);
        $source = V::oneOf($in, 'source', ['chat', 'live_talk'], 'chat');
        $cid = V::int($in, 'conversation_id', false);
        if ($cid !== null && !DB::value('SELECT 1 FROM ai_conversations WHERE id = ? AND user_id = ?', [$cid, $owner])) {
            throw new HttpError('Open one of your own conversations before reporting it.', 404);
        }
        $masker = new Masker(null);
        $observed = self::privateText($masker, V::str($in, 'observed', true, 4000));
        $expected = self::privateText($masker, V::str($in, 'expected', false, 3000));
        $screen = is_string($in['screen'] ?? null) ? $in['screen'] : '/';
        if (!preg_match('~^/[a-z0-9/_-]{0,220}$~iD', $screen) || str_starts_with($screen, '//')) $screen = '/';
        $diag = is_array($in['diagnostics'] ?? null) ? $in['diagnostics'] : [];
        $diagnostics = [];
        foreach (['visible_cards', 'chat_messages'] as $key) {
            if (is_int($diag[$key] ?? null)) $diagnostics[$key] = max(0, min(10_000, $diag[$key]));
        }
        if (in_array($diag['voice_state'] ?? null, ['connecting', 'live', 'saving', 'retry', 'ended'], true)) {
            $diagnostics['voice_state'] = $diag['voice_state'];
        }
        DB::exec('INSERT INTO agent_corrections
            (user_id, request_id, conversation_id, source, screen, observed, expected, diagnostics)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?::jsonb) ON CONFLICT (user_id, request_id) DO NOTHING',
            [$owner, $requestId, $cid, $source, $screen, $observed, $expected, json_encode((object)$diagnostics, JSON_THROW_ON_ERROR)]);
        return self::view(DB::one('SELECT ' . self::FIELDS . ' FROM agent_corrections WHERE user_id = ? AND request_id = ?',
            [$owner, $requestId]) ?? throw new HttpError('Could not save the correction.', 500));
    }

    public static function answer(int $id, array $in): array
    {
        $answer = self::privateText(new Masker(null), V::str($in, 'answer', true, 4000));
        $questionId = V::int($in, 'question_id');
        return DB::tx(function () use ($id, $answer, $questionId) {
            $row = self::ownerRow($id);
            $question = DB::value("SELECT MAX(id) FROM agent_correction_notes WHERE correction_id = ? AND kind = 'question'", [$id]);
            if ($row['status'] !== 'needs_input' || (int)$question !== $questionId) {
                throw new HttpError('This question has changed. Open the latest correction to answer it.', 409);
            }
            DB::insert('agent_correction_notes', ['correction_id' => $id, 'kind' => 'answer', 'body' => $answer]);
            self::requeue($id);
            return self::view(self::ownerRow($id), self::thread([$id])[$id] ?? []);
        });
    }

    public static function retry(int $id): array
    {
        return DB::tx(function () use ($id) {
            if (self::ownerRow($id)['status'] !== 'failed') throw new HttpError('Only a failed correction can be retried.', 409);
            self::requeue($id);
            return self::view(self::ownerRow($id), self::thread([$id])[$id] ?? []);
        });
    }

    public static function claim(): ?array
    {
        self::requireWorker();
        return DB::tx(function () {
            DB::value("SELECT pg_advisory_xact_lock(hashtext('agent_corrections_claim'))");
            DB::exec("UPDATE agent_corrections SET status = 'failed', summary = 'The staging worker stopped before finishing.',
                lease_token = NULL, lease_until = NULL, updated_at = now()
                WHERE status = 'working' AND lease_until < now() AND attempts >= 3");
            if (DB::value("SELECT id FROM agent_corrections WHERE status = 'working' AND lease_until >= now() LIMIT 1")) return null;
            $row = DB::one('SELECT ' . self::FIELDS . " FROM agent_corrections WHERE status = 'queued'
                OR (status = 'working' AND lease_until < now()) ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED");
            if (!$row) return null;
            $lease = DB::value("UPDATE agent_corrections SET status = 'working', attempts = attempts + 1,
                summary = NULL, lease_token = gen_random_uuid(), lease_until = now() + " . self::LEASE . ',
                updated_at = now() WHERE id = ? RETURNING lease_token', [$row['id']]);
            // The worker needs workflow metadata and the redacted report, never a conversation ID or full transcript.
            unset($row['conversation_id']);
            $row['status'] = 'working';
            return self::view($row, self::thread([$row['id']])[$row['id']] ?? []) + ['lease_token' => $lease];
        });
    }

    public static function renew(int $id, array $in): void
    {
        self::requireWorker();
        $token = self::uuid($in['lease_token'] ?? null);
        if (!DB::exec("UPDATE agent_corrections SET lease_until = now() + " . self::LEASE . "
            WHERE id = ? AND status = 'working' AND lease_token = ? AND lease_until >= now()", [$id, $token])) {
            throw new HttpError('This correction is no longer claimed by this worker.', 409);
        }
    }

    public static function finish(int $id, array $in): void
    {
        self::requireWorker();
        $token = self::uuid($in['lease_token'] ?? null);
        $status = V::oneOf($in, 'status', ['staged', 'needs_input', 'failed']);
        if (!$status) throw new HttpError('Choose a correction outcome.', 422);
        $masker = new Masker(null);
        $summary = self::privateText($masker, V::str($in, 'summary', $status !== 'needs_input', 1800));
        $fields = ['status' => $status, 'summary' => $summary, 'lease_token' => null, 'lease_until' => null];
        $question = $status === 'needs_input' ? self::privateText($masker, V::str($in, 'question', true, 1800)) : null;
        if ($status === 'staged') {
            $url = rtrim(V::str($in, 'staging_url', true, 220), '/');
            $configured = rtrim((string)env('CORRECTION_STAGING_URL', ''), '/');
            if ($configured === '' || !hash_equals($configured, $url) || !self::stagingUrl($url)) {
                throw new HttpError('The staging address does not match the configured correction site.', 422);
            }
            $release = V::str($in, 'release_id', true, 40);
            if (!preg_match('/^[a-f0-9]{7,40}$/D', $release)) throw new HttpError('Use the staging release commit ID.', 422);
            $fields += ['staging_url' => $url, 'release_id' => $release];
        }
        DB::tx(function () use ($id, $token, $fields, $question) {
            if (!DB::value("SELECT id FROM agent_corrections WHERE id = ? AND status = 'working'
                AND lease_token = ? AND lease_until >= now() FOR UPDATE", [$id, $token])) {
                throw new HttpError('This correction is no longer claimed by this worker.', 409);
            }
            if ($question !== null) {
                DB::insert('agent_correction_notes', ['correction_id' => $id, 'kind' => 'question', 'body' => $question]);
            }
            DB::update('agent_corrections', $id, $fields + ['updated_at' => date('c')]);
        });
    }

    private static function ownerRow(int $id): array
    {
        return DB::one('SELECT ' . self::FIELDS . ' FROM agent_corrections WHERE id = ? AND user_id = ? FOR UPDATE', [$id, Auth::id()])
            ?? throw new HttpError('Correction not found.', 404);
    }

    private static function thread(array $ids): array
    {
        $notes = [];
        foreach (DB::all('SELECT id, correction_id, kind, body, created_at FROM agent_correction_notes
            WHERE correction_id = ANY(?::bigint[]) ORDER BY id', [DB::arr($ids)]) as $note) {
            $notes[$note['correction_id']][] = $note;
        }
        return $notes;
    }

    private static function view(array $row, array $notes = []): array
    {
        $row['diagnostics'] = json_decode($row['diagnostics'], true, 512, JSON_THROW_ON_ERROR);
        return $row + ['notes' => $notes];
    }

    private static function requeue(int $id): void
    {
        DB::exec("UPDATE agent_corrections SET status = 'queued', summary = NULL, attempts = 0, updated_at = now() WHERE id = ?", [$id]);
    }

    private static function uuid(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $value)) {
            throw new HttpError('The correction identifier is invalid. Try again.', 422);
        }
        return $value;
    }

    private static function requireWorker(): void
    {
        $expected = (string)env('CORRECTION_WORKER_TOKEN', '');
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (strlen($expected) < 32) throw new HttpError('The correction worker is not configured.', 503);
        if (!preg_match('/^Bearer (\S+)$/D', $header, $parts) || !hash_equals($expected, $parts[1])) {
            throw new HttpError('The correction worker credential is invalid.', 401);
        }
    }

    private static function privateText(Masker $masker, ?string $text): ?string
    {
        if ($text === null) return null;
        $text = preg_replace('/(?:\b(?:password|api[_ -]?key|secret|access[_ -]?token)\s*[:=]\s*|\bbearer\s+)\S+/i',
            '[credential removed]', $text);
        return $masker->mask($text);
    }

    private static function stagingUrl(string $url): bool
    {
        $p = parse_url($url);
        if (!$p || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
            || !in_array($p['path'] ?? '', ['', '/'], true)) return false;
        $host = rtrim(strtolower($p['host'] ?? ''), '.');
        return $host !== '' && $host !== 'amman.kynetropo.com'
            && (($p['scheme'] ?? '') === 'https' || (($p['scheme'] ?? '') === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)));
    }
}
