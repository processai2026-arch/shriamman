<?php
declare(strict_types=1);

namespace App\Ai\Providers;

/** Groq and any OpenAI-compatible endpoint (Kimi or other models added later). */
final class OpenAiCompatProvider implements Provider
{
    /** Seconds before giving up and letting the next model in the chain answer. */
    private const TIMEOUT = 25;

    public function __construct(private string $baseUrl) {}

    public function chat(array $model, array $req, string $apiKey): array
    {
        $messages = [];
        $sys = trim(implode("\n\n", array_column($req['system'] ?? [], 'text')));
        if ($sys !== '') $messages[] = ['role' => 'system', 'content' => $sys];
        foreach ($req['messages'] as $m) {
            $content = []; $calls = [];
            foreach ($m['parts'] as $p) {
                if (isset($p['text'])) $content[] = ['type' => 'text', 'text' => $p['text']];
                elseif (isset($p['image'])) $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $p['image']['mime'] . ';base64,' . $p['image']['b64']]];
                elseif (isset($p['audio'])) {
                    $audio = $p['audio'];
                    $format = match ($audio['mime']) {
                        'audio/mpeg' => 'mp3', 'audio/wav' => 'wav',
                        default => throw new ProviderError('This audio model takes MP3 or WAV. Choose a Gemini audio model for this file.', 0),
                    };
                    $bytes = isset($audio['path']) ? @file_get_contents($audio['path']) : null;
                    if (!isset($audio['b64']) && !$bytes) throw new ProviderError('Recording could not be opened. Upload it again.', 0);
                    $content[] = ['type' => 'input_audio', 'input_audio' => ['data' => $audio['b64'] ?? base64_encode($bytes), 'format' => $format]];
                }
                elseif (isset($p['pdf'])) throw new ProviderError('PDF reading is unavailable for this provider', 400);
                elseif (isset($p['tool_call'])) $calls[] = ['id' => $p['tool_call']['id'], 'type' => 'function',
                    'function' => ['name' => $p['tool_call']['name'], 'arguments' => json_encode($p['tool_call']['args'] ?: new \stdClass())]];
                elseif (isset($p['tool_result'])) $messages[] = ['role' => 'tool', 'tool_call_id' => $p['tool_result']['id'], 'content' => $p['tool_result']['content']];
            }
            if ($calls) { $messages[] = ['role' => 'assistant', 'content' => $content ? $content[0]['text'] : null, 'tool_calls' => $calls]; continue; }
            if ($content) {
                $onlyText = count($content) === 1 && $content[0]['type'] === 'text';
                $messages[] = ['role' => $m['role'], 'content' => $onlyText ? $content[0]['text'] : $content];
            }
        }
        $body = ['model' => $model['model_id'], 'messages' => $messages, 'max_tokens' => $req['max_tokens'] ?? 2048];
        if (!empty($req['tools'])) {
            $body['tools'] = array_map(fn($t) => ['type' => 'function', 'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['schema']]], $req['tools']);
            $body['tool_choice'] = 'auto';
        } elseif (!empty($req['json'])) {
            $body['response_format'] = ['type' => 'json_object'];
        }
        $res = Http::postJson(rtrim($this->baseUrl, '/') . '/chat/completions', $body, ['Authorization: Bearer ' . $apiKey], self::TIMEOUT);
        $msg = $res['choices'][0]['message'] ?? [];
        $calls = [];
        foreach ($msg['tool_calls'] ?? [] as $c) {
            $args = json_decode($c['function']['arguments'] ?? '{}', true);
            $calls[] = ['id' => $c['id'], 'name' => $c['function']['name'], 'args' => is_array($args) ? $args : []];
        }
        $u = $res['usage'] ?? [];
        $cached = (int)($u['prompt_tokens_details']['cached_tokens'] ?? 0);
        return ['text' => (string)($msg['content'] ?? ''), 'tool_calls' => $calls,
                'usage' => ['in' => (int)($u['prompt_tokens'] ?? 0) - $cached, 'out' => (int)($u['completion_tokens'] ?? 0), 'cache_read' => $cached, 'cache_write' => 0]];
    }
}
