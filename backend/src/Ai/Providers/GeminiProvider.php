<?php
declare(strict_types=1);

namespace App\Ai\Providers;

/** Google Gemini REST (generateContent) with native function calling, images and audio. */
final class GeminiProvider implements Provider
{
    /** Seconds before giving up and letting the next model in the chain answer. */
    private const TIMEOUT = 25;

    public function __construct(private string $baseUrl) {}

    public function chat(array $model, array $req, string $apiKey): array
    {
        $body = [
            'contents' => array_map([$this, 'content'], $req['messages']),
            'generationConfig' => ['maxOutputTokens' => $req['max_tokens'] ?? 2048],
        ];
        $sys = trim(implode("\n\n", array_column($req['system'] ?? [], 'text')));
        if ($sys !== '') $body['systemInstruction'] = ['parts' => [['text' => $sys]]];
        if (!empty($req['tools'])) {
            $body['tools'] = [['functionDeclarations' => array_map(fn($t) => [
                'name' => $t['name'], 'description' => $t['description'], 'parameters' => self::schema($t['schema']),
            ], $req['tools'])]];
        }
        if (!empty($req['json']) && empty($req['tools'])) $body['generationConfig']['responseMimeType'] = 'application/json';

        $url = rtrim($this->baseUrl, '/') . '/models/' . rawurlencode($model['model_id']) . ':generateContent';
        $res = Http::postJson($url, $body, ['x-goog-api-key: ' . $apiKey], self::TIMEOUT);

        $text = ''; $calls = [];
        foreach ($res['candidates'][0]['content']['parts'] ?? [] as $i => $p) {
            if (isset($p['text']) && empty($p['thought'])) $text .= $p['text'];
            if (isset($p['functionCall'])) {
                $calls[] = ['id' => 'g' . $i . '_' . bin2hex(random_bytes(3)), 'name' => $p['functionCall']['name'],
                            'args' => $p['functionCall']['args'] ?? [], 'signature' => $p['thoughtSignature'] ?? null];
            }
        }
        $u = $res['usageMetadata'] ?? [];
        return ['text' => $text, 'tool_calls' => $calls, 'usage' => [
            'in' => (int)($u['promptTokenCount'] ?? 0) - (int)($u['cachedContentTokenCount'] ?? 0),
            'out' => (int)($u['candidatesTokenCount'] ?? 0) + (int)($u['thoughtsTokenCount'] ?? 0),
            'cache_read' => (int)($u['cachedContentTokenCount'] ?? 0), 'cache_write' => 0]];
    }

    private function content(array $m): array
    {
        $parts = [];
        foreach ($m['parts'] as $p) {
            if (isset($p['text'])) $parts[] = ['text' => $p['text']];
            elseif (isset($p['image'])) $parts[] = ['inlineData' => ['mimeType' => $p['image']['mime'], 'data' => $p['image']['b64']]];
            elseif (isset($p['pdf'])) $parts[] = ['inlineData' => ['mimeType' => $p['pdf']['mime'], 'data' => $p['pdf']['b64']]];
            elseif (isset($p['audio'])) $parts[] = ['inlineData' => ['mimeType' => $p['audio']['mime'], 'data' => $p['audio']['b64']]];
            elseif (isset($p['tool_call'])) {
                $fc = ['functionCall' => ['name' => $p['tool_call']['name'], 'args' => (object)($p['tool_call']['args'] ?: [])]];
                if (!empty($p['tool_call']['signature'])) $fc['thoughtSignature'] = $p['tool_call']['signature'];
                $parts[] = $fc;
            } elseif (isset($p['tool_result'])) {
                $parts[] = ['functionResponse' => ['name' => $p['tool_result']['name'], 'response' => ['content' => $p['tool_result']['content']]]];
            }
        }
        $role = $m['role'] === 'assistant' ? 'model' : 'user';
        return ['role' => $role, 'parts' => $parts ?: [['text' => '.']]];
    }

    /** Gemini accepts an OpenAPI subset: drop keys it rejects. */
    private static function schema(array $s): array
    {
        unset($s['additionalProperties'], $s['$schema']);
        foreach (['properties'] as $k) if (isset($s[$k])) foreach ($s[$k] as $n => $sub) $s[$k][$n] = self::schema($sub);
        if (isset($s['items'])) $s['items'] = self::schema($s['items']);
        if (isset($s['properties']) && $s['properties'] === []) $s['properties'] = (object)[];
        return $s;
    }
}
