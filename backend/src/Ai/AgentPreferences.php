<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Core\Rules;
use App\Core\V;

/** The owner's choice of reply language, Live Talk voice and listening (Settings → AI assistant). The options come from Metadata/agent.json. */
final class AgentPreferences
{
    private const LABELS = ['agent_reply_language' => 'Agent reply language', 'live_voice_name' => 'Live Talk voice', 'live_listening' => 'Live Talk listening',
        'live_design' => 'Live Talk design'];

    public static function get(): array
    {
        $agent = Meta::agent();
        return ['reply_language' => Meta::replyLanguage(), 'live_voice' => Meta::liveVoice() ?? '', 'live_listening' => Meta::liveListening()[0],
            'live_design' => Meta::liveDesign(),
            'designs' => array_map(fn($key, $l) => ['value' => $key, 'label' => $l['label'], 'hint' => $l['hint']], array_keys($agent['live_designs']), $agent['live_designs']),
            'languages' => array_map(fn($key, $l) => ['value' => $key, 'label' => $l['label']], array_keys($agent['reply_languages']), $agent['reply_languages']),
            'voices' => $agent['live_voices'],
            'listening' => array_map(fn($key, $l) => ['value' => $key, 'label' => $l['label'], 'hint' => $l['hint']], array_keys($agent['live_listening']), $agent['live_listening'])];
    }

    public static function save(array $in): array
    {
        if (!Auth::is('owner')) throw new HttpError('Ask the owner to change how the agent speaks.', 403);
        $language = V::oneOf($in, 'reply_language', array_keys(Meta::agent()['reply_languages'])) ?? throw new HttpError('Choose a reply language.', 422);
        $voice = $in['live_voice'] ?? '';
        if (!is_string($voice) || ($voice !== '' && !in_array($voice, array_column(Meta::agent()['live_voices'], 'name'), true))) {
            throw new HttpError('Choose one of the listed Live voices, or Google’s default voice.', 422);
        }
        // Older screens do not send the listening profile: keep the saved one.
        $listening = V::oneOf($in, 'live_listening', array_keys(Meta::agent()['live_listening'])) ?? Meta::liveListening()[0];
        $design = V::oneOf($in, 'live_design', array_keys(Meta::agent()['live_designs'])) ?? Meta::liveDesign();
        return DB::tx(function () use ($language, $voice, $listening, $design) {
            $before = ['reply_language' => Meta::replyLanguage(), 'live_voice' => Meta::liveVoice() ?? '', 'live_listening' => Meta::liveListening()[0], 'live_design' => Meta::liveDesign()];
            foreach (['agent_reply_language' => $language, 'live_voice_name' => $voice, 'live_listening' => $listening, 'live_design' => $design] as $key => $value) {
                DB::exec('INSERT INTO rules (key, value, label, updated_by, updated_at) VALUES (?, ?, ?, ?, now())
                    ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now()',
                    [$key, json_encode($value), self::LABELS[$key], Auth::id()]);
            }
            Rules::forget();
            Audit::log('set_agent_preferences', 'rule', null, $before, ['reply_language' => $language, 'live_voice' => $voice, 'live_listening' => $listening, 'live_design' => $design]);
            return self::get();
        });
    }
}
