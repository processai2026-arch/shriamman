<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Rules;
use App\Core\V;

/** The owner's choice of reply language and Live Talk voice (Settings → AI assistant). The options come from Metadata/agent.json. */
final class AgentPreferences
{
    public static function get(): array
    {
        $agent = Meta::agent();
        return ['reply_language' => Meta::replyLanguage(), 'live_voice' => Meta::liveVoice() ?? '',
            'languages' => array_map(fn($key, $l) => ['value' => $key, 'label' => $l['label']], array_keys($agent['reply_languages']), $agent['reply_languages']),
            'voices' => $agent['live_voices']];
    }

    public static function save(array $in): array
    {
        if (!Auth::is('owner')) throw new HttpError('Ask the owner to change how the agent speaks.', 403);
        $language = V::oneOf($in, 'reply_language', array_keys(Meta::agent()['reply_languages'])) ?? throw new HttpError('Choose a reply language.', 422);
        $voice = $in['live_voice'] ?? '';
        if (!is_string($voice) || ($voice !== '' && !in_array($voice, array_column(Meta::agent()['live_voices'], 'name'), true))) {
            throw new HttpError('Choose one of the listed Live voices, or Google’s default voice.', 422);
        }
        return DB::tx(function () use ($language, $voice) {
            $before = ['reply_language' => Meta::replyLanguage(), 'live_voice' => Meta::liveVoice() ?? ''];
            foreach (['agent_reply_language' => $language, 'live_voice_name' => $voice] as $key => $value) {
                DB::exec('UPDATE rules SET value = ?, updated_by = ?, updated_at = now() WHERE key = ?', [json_encode($value), Auth::id(), $key]);
            }
            Rules::forget();
            Audit::log('set_agent_preferences', 'rule', null, $before, ['reply_language' => $language, 'live_voice' => $voice]);
            return self::get();
        });
    }
}
