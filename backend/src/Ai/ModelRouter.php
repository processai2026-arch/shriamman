<?php
declare(strict_types=1);

namespace App\Ai;

use App\Ai\Providers\AnthropicProvider;
use App\Ai\Providers\GeminiProvider;
use App\Ai\Providers\OpenAiCompatProvider;
use App\Ai\Providers\Provider;
use App\Ai\Providers\ProviderError;
use App\Ai\Providers\ScriptedProvider;
use App\Core\DB;
use App\Core\Fmt;
use App\Core\HttpError;

/**
 * Task -> model routing from the ai_routes table. No model is named in code: the owner changes models on the
 * AI models screen. Tries the chain in order; skips models in cooldown (429), without a key, missing a needed
 * capability, or paid while the wallet is empty. Logs every call and charges the wallet.
 */
final class ModelRouter
{
    /** Seconds a second model may take when the first failed and a person is waiting. */
    private const FALLBACK_TIMEOUT = 15;

    /** True when the given routing task exists in ai_routes. */
    public static function hasRoute(string $task): bool
    {
        return DB::value('SELECT 1 FROM ai_routes WHERE task = ?', [$task]) !== null;
    }

    /** @param array $need e.g. ['vision' => true] */
    public static function call(string $task, array $req, array $need = [], ?int $conversationId = null, ?int $userId = null, bool $privateDocument = false, ?string $liveSessionId = null): array
    {
        $privacy = DocumentPrivacy::forTask($task, $req);
        $longAudio = !empty($req['long_audio']);
        $route = DB::one('SELECT * FROM ai_routes WHERE task = ?', [$task]) ?? throw new HttpError("No AI route for $task", 500);
        $ids = array_map('intval', explode(',', trim($route['model_ids'], '{}')));
        // An eval pinned to one model: only that model answers, so a pass rate is that model's, never a fallback's.
        if (!empty($req['pin_model'])) {
            $ids = [(int)(DB::value('SELECT id FROM ai_models WHERE model_id = ? AND is_active', [$req['pin_model']])
                ?? throw new HttpError("No active model {$req['pin_model']}.", 422))];
        }
        $req['task'] = $task;
        $req['max_tokens'] ??= (int)$route['max_tokens'];
        $req['effort'] ??= $route['effort'] ?? null;
        $errors = [];
        $failed = false;
        $acceptanceNeeded = false;
        $canTakeLongAudio = false;
        $walletOk = Wallet::canSpend();

        foreach ($ids as $mid) {
            $m = DB::one('SELECT m.*, p.key AS provider_key, p.kind, p.base_url, p.api_keys_enc, p.is_active AS provider_active
                            FROM ai_models m JOIN ai_providers p ON p.id = m.provider_id WHERE m.id = ?', [$mid]);
            if (!$m || !$m['is_active'] || !$m['provider_active']) continue;
            if ($privateDocument && ($m['is_free_tier'] || $m['kind'] === 'scripted')) continue;
            foreach ($need as $cap => $want) if ($want && empty($m[$cap]) ) { $errors[] = "{$m['label']}: no $cap"; continue 2; }
            if (!empty($need['audio']) && $m['kind'] === 'anthropic') continue;
            if ($privacy && $privacy['mode'] === 'paid' && !self::isPaidModel($m)) continue;
            if ($longAudio && $m['kind'] !== 'gemini') continue;
            if ($acceptanceNeeded && $m['kind'] === 'scripted') continue;
            $cooldownReason = DB::value('SELECT reason FROM ai_cooldowns WHERE model_id = ? AND until_at > now()', [$mid]);
            if ($cooldownReason !== null && $cooldownReason !== false) {
                $why = $cooldownReason === 'too slow' ? 'timeout' : ($cooldownReason ?: 'rate limit');
                $errors[] = "{$m['label']}: resting after $why";
                $failed = true;
                continue;
            }
            $paid = (float)$m['in_usd'] > 0 || (float)$m['out_usd'] > 0;
            if ($paid && !$walletOk) { $errors[] = "{$m['label']}: wallet empty"; continue; }
            $keys = self::keys($m);
            if ($m['kind'] !== 'scripted' && !$keys) { $errors[] = "{$m['label']}: no API key"; continue; }
            if ($longAudio) $canTakeLongAudio = true;
            if ($privacy && !$privacy['accepted_at'] && $m['kind'] !== 'scripted') {
                $acceptanceNeeded = true;
                continue;
            }

            if ($m['kind'] === 'scripted') {
                $req['fallback_notes'] = $errors;
                // A real model was tried and failed (not just unconfigured): the built-in model is standing in for it.
                $req['models_failed'] = $failed;
            }
            $lastError = null;
            // Someone is waiting on this reply: once one model has failed, the next gets a short wait, not another full one.
            if ($failed && in_array($task, ['agent_chat', 'voice_thinker'], true)) $req['timeout'] = self::FALLBACK_TIMEOUT;
            foreach ($m['kind'] === 'scripted' ? [''] : $keys as $key) {
                $reserved = 0.0;
                if ($paid) {
                    $estUsd = (max(1000, (int)($req['max_tokens'] ?? 2048)) * (float)$m['out_usd'] + 4000 * (float)$m['in_usd']) / 1_000_000;
                    $estInr = max(0.05, min(5.0, $estUsd * 100.0));
                    $reserved = Wallet::reserve($estInr);
                    if ($reserved <= 0.0) {
                        $errors[] = "{$m['label']}: wallet empty";
                        break;
                    }
                }
                $t0 = microtime(true);
                try {
                    try {
                        $res = self::provider($m)->chat($m, $req, $key);
                    } catch (ProviderError $busy) {
                        // Google's "high demand" (503) and other brief server errors usually clear within seconds: try once more.
                        // Interactive agent_chat / voice_thinker skip retrying 504 gateway timeouts so they fail over swiftly to the next model.
                        $retryStatuses = in_array($task, ['agent_chat', 'voice_thinker'], true) ? [500, 502, 503] : [500, 502, 503, 504];
                        if (!in_array($busy->status, $retryStatuses, true)) throw $busy;
                        usleep(1500000);
                        $res = self::provider($m)->chat($m, $req, $key);
                    }
                    $ms = (int)((microtime(true) - $t0) * 1000);
                    $cost = Wallet::costUsd($m, $res['usage']);
                    $callId = DB::insert('ai_model_calls', ['task' => $task, 'model_id' => $mid, 'conversation_id' => $conversationId, 'user_id' => $userId,
                        'live_session_id' => $liveSessionId,
                        'input_tokens' => $res['usage']['in'], 'output_tokens' => $res['usage']['out'], 'cache_read_tokens' => $res['usage']['cache_read'],
                        'cache_write_tokens' => $res['usage']['cache_write'], 'cost_usd' => $cost, 'ms' => $ms, 'ok' => true,
                        'thinking_tokens' => $res['usage']['thinking'] ?? null, 'tools_sent' => count($req['tools'] ?? []), 'hop' => $req['hop'] ?? null]);
                    if ($reserved > 0.0) { Wallet::release($reserved); $reserved = 0.0; }
                    $res['charge_inr'] = Wallet::charge($callId, $cost, "$task - {$m['label']}");
                    $res['model'] = ['id' => $mid, 'label' => $m['label'], 'kind' => $m['kind'], 'context_tokens' => (int)$m['context_tokens']];
                    $res['fallback_notes'] = $errors;
                    return $res;
                } catch (ProviderError $e) {
                    if ($reserved > 0.0) { Wallet::release($reserved); $reserved = 0.0; }
                    $u = $e->usage;
                    $failCost = $u ? Wallet::costUsd($m, $u) : 0.0;
                    $failCallId = DB::insert('ai_model_calls', ['task' => $task, 'model_id' => $mid, 'conversation_id' => $conversationId, 'user_id' => $userId,
                        'live_session_id' => $liveSessionId,
                        'input_tokens' => $u['in'] ?? 0, 'output_tokens' => $u['out'] ?? 0, 'cache_read_tokens' => $u['cache_read'] ?? 0,
                        'cache_write_tokens' => $u['cache_write'] ?? 0, 'cost_usd' => $failCost,
                        'thinking_tokens' => $u['thinking'] ?? null,
                        'ms' => (int)((microtime(true) - $t0) * 1000), 'ok' => false, 'error' => mb_substr($e->getMessage(), 0, 500)]);
                    if ($failCost > 0.0) {
                        Wallet::charge($failCallId, $failCost, "$task (failed) - {$m['label']}");
                    }
                    $errors[] = "{$m['label']}: " . mb_substr($e->getMessage(), 0, 120);
                    $lastError = $e;
                    $failed = true;
                    if ($e->isRateLimit()) continue; // next key, same model
                    break; // other errors: next model
                } finally {
                    if ($reserved > 0.0) Wallet::release($reserved);
                }
            }
            if ($lastError !== null) {
                $msg = $lastError->getMessage();
                $slow = in_array($lastError->status, [408, 504], true)
                    || stripos($msg, 'timed out') !== false
                    || stripos($msg, 'timeout') !== false;
                if ($lastError->isRateLimit() || $slow) {
                    // Rate-limited or too slow: rest this model so the next requests go straight to the next one.
                    DB::exec('INSERT INTO ai_cooldowns (model_id, until_at, reason) VALUES (?, now() + make_interval(secs => ?), ?) ON CONFLICT (model_id) DO UPDATE SET until_at = EXCLUDED.until_at, reason = EXCLUDED.reason',
                        [$mid, $slow ? 300 : 60, $slow ? 'too slow' : 'rate limit']);
                }
            }
        }
        if ($acceptanceNeeded) throw new HttpError('Ask the owner to accept document sharing in Settings under AI assistant, or enter the figures by hand.', 422);
        if ($longAudio) {
            $message = $canTakeLongAudio
                ? 'The Gemini audio route could not transcribe this long recording. Check the selected model or try a shorter recording.'
                : 'No available model can transcribe this long recording. Ask the owner to connect and route a Gemini audio model allowed by the document settings.';
            throw new HttpError($message, 503);
        }
        if ($privacy && $privacy['mode'] === 'paid') {
            throw new HttpError('No paid model could read this file. Check the AI route and wallet in Settings, or enter the figures by hand.', 503);
        }
        throw new HttpError('No AI model could answer right now. ' . implode(' | ', array_slice($errors, -4)), 503, ['ai_errors' => $errors]);
    }

    public static function hasPaidKey(): bool
    {
        $paidGemini = DB::one("SELECT key AS provider_key, api_keys_enc FROM ai_providers WHERE key = 'gemini_paid' AND is_active");
        if ($paidGemini && self::keys($paidGemini)) return true;
        $models = DB::all("SELECT DISTINCT p.key AS provider_key, p.kind, p.api_keys_enc, m.is_free_tier, m.in_usd, m.out_usd
            FROM ai_providers p JOIN ai_models m ON m.provider_id = p.id
            WHERE p.is_active AND m.is_active AND p.kind <> 'scripted' AND NOT m.is_free_tier");
        foreach ($models as $model) {
            if (self::isPaidModel($model) && self::keys($model)) return true;
        }
        return false;
    }

    private static function isPaidModel(array $model): bool
    {
        return $model['kind'] !== 'scripted' && !$model['is_free_tier']
            && ($model['kind'] !== 'gemini' || $model['provider_key'] === 'gemini_paid')
            && ((float)$model['in_usd'] > 0 || (float)$model['out_usd'] > 0);
    }

    private static function provider(array $m): Provider
    {
        return match ($m['kind']) {
            'gemini' => new GeminiProvider($m['base_url'] ?: 'https://generativelanguage.googleapis.com/v1beta'),
            'openai_compat' => new OpenAiCompatProvider((string)$m['base_url']),
            'anthropic' => new AnthropicProvider(),
            default => new ScriptedProvider(),
        };
    }

    /** Keys saved (encrypted) on the AI models screen; a dev machine may use env GEMINI_API_KEY etc. */
    public static function keys(array $m): array
    {
        $keys = json_decode(Fmt::decrypt($m['api_keys_enc']) ?? '[]', true) ?: [];
        $env = env(strtoupper($m['provider_key']) . '_API_KEY');
        if ($env) $keys[] = $env;
        return array_values(array_unique(array_filter($keys)));
    }

    public static function liveModel(): ?array
    {
        return DB::one("SELECT m.*, p.key AS provider_key, p.api_keys_enc FROM ai_routes r
            JOIN ai_models m ON m.id = r.model_ids[1] JOIN ai_providers p ON p.id = m.provider_id
            WHERE r.task = 'voice_live' AND m.is_active AND m.audio AND p.is_active AND p.kind = 'gemini'");
    }

    /**
     * Settings → AI: "Test" sends one short message to the provider's first working model with each saved
     * key and says whether it answered. Nothing is charged to the wallet for this.
     */
    public static function test(string $providerKey): array
    {
        $models = DB::all('SELECT m.*, p.key AS provider_key, p.kind, p.base_url, p.api_keys_enc FROM ai_models m JOIN ai_providers p ON p.id = m.provider_id
                            WHERE p.key = ? AND m.is_active ORDER BY m.is_free_tier DESC, m.in_usd, m.id', [$providerKey]);
        if (!$models) throw new HttpError('This provider has no models yet', 422);
        $keys = self::keys($models[0]);
        if (!$keys && $models[0]['kind'] !== 'scripted') return ['ok' => false, 'message' => 'No key saved yet'];
        $req = ['system' => [['text' => 'Reply with the single word OK.', 'cache' => false]], 'messages' => [['role' => 'user', 'parts' => [['text' => 'Say OK']]]],
                'tools' => [], 'max_tokens' => 16, 'task' => 'test'];
        $last = '';
        foreach ($models as $m) {
            foreach ($m['kind'] === 'scripted' ? [''] : $keys as $n => $key) {
                $t0 = microtime(true);
                try {
                    self::provider($m)->chat($m, $req, $key);
                    return ['ok' => true, 'model' => $m['label'], 'ms' => (int)((microtime(true) - $t0) * 1000), 'keys' => count($keys), 'key_no' => $n + 1];
                } catch (ProviderError $e) {
                    $last = "{$m['label']}: " . mb_substr($e->getMessage(), 0, 160);
                }
            }
        }
        return ['ok' => false, 'message' => $last ?: 'No answer'];
    }
}
