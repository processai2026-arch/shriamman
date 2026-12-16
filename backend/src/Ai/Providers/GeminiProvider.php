<?php
declare(strict_types=1);

namespace App\Ai\Providers;

/** Google Gemini REST (generateContent) with native function calling, images and audio. */
final class GeminiProvider implements Provider
{
    /** Seconds before giving up and letting the next model in the chain answer. */
    private const TIMEOUT = 60;
    private const CHAT_TIMEOUT = 35;
    private const VOICE_THINKER_TIMEOUT = 20;
    private const AUDIO_TIMEOUT = 150;
    // Base64 expands the bytes by a third. Leave room for the rest of the 20 MB request.
    public const INLINE_AUDIO_BYTES = 14 * 1024 * 1024;
    /** Vertex AI express mode: the same generateContent API on Google Cloud. */
    public const VERTEX_URL = 'https://aiplatform.googleapis.com/v1/publishers/google';

    public function __construct(private string $baseUrl) {}

    /** Google Cloud keys ("AQ." keys from Vertex AI) only work on Vertex AI; AI Studio keys ("AIza", and newer free-tier "AQ." keys on provider 'gemini') use the Gemini API. */
    public static function isVertexKey(string $key): bool
    {
        return str_starts_with($key, 'AQ.');
    }

    public static function timeoutFor(string $task): int
    {
        return match ($task) {
            'voice_transcribe' => self::AUDIO_TIMEOUT,
            'voice_thinker' => self::VOICE_THINKER_TIMEOUT,
            'agent_chat' => self::CHAT_TIMEOUT,
            default => self::TIMEOUT,
        };
    }

    public static function url(string $baseUrl, string $key, string $modelId, bool $preferAiStudio = false): string
    {
        return (!$preferAiStudio && self::isVertexKey($key) ? self::VERTEX_URL : rtrim($baseUrl, '/')) . '/models/' . rawurlencode($modelId) . ':generateContent';
    }

    public function chat(array $model, array $req, string $apiKey): array
    {
        $preferAiStudio = (($model['provider_key'] ?? null) === 'gemini') || !empty($model['is_free_tier']);
        $uploaded = [];
        try {
            foreach ($req['messages'] as &$message) {
                foreach ($message['parts'] as &$part) {
                    if (!isset($part['audio']['path'])) continue;
                    $audio = $part['audio'];
                    if ($audio['bytes'] <= self::INLINE_AUDIO_BYTES) {
                        $part['audio']['b64'] = base64_encode(self::audioBytes($audio['path']));
                        continue;
                    }
                    // Vertex AI has no file upload for API keys: long recordings need an AI Studio key.
                    if (!$preferAiStudio && self::isVertexKey($apiKey)) throw new ProviderError('This Google Cloud key reads recordings up to 14 MB. Use a shorter recording.', 0);
                    $file = $this->uploadAudio($audio, $apiKey);
                    $uploaded[] = $file['name'];
                    $file = $this->waitForAudio($file, $apiKey);
                    $part = ['audio_file' => ['mime' => $audio['mime'], 'uri' => $file['uri']]];
                }
                unset($part);
            }
            unset($message);
            return $this->generate($model, $req, $apiKey);
        } finally {
            foreach ($uploaded as $name) {
                for ($attempt = 0; $attempt < 2; $attempt++) {
                    try {
                        self::fileRequest(rtrim($this->baseUrl, '/') . '/' . $name, 'DELETE', ['x-goog-api-key: ' . $apiKey], 5);
                        break;
                    } catch (ProviderError $e) {
                        if ($e->getCode() === 404) break;
                        if ($attempt === 1) error_log('Gemini could not delete an uploaded audio file.');
                    }
                }
            }
        }
    }

    public static function audioBytes(string $path): string
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') throw new ProviderError('Recording could not be opened. Upload it again.', 0);
        return $bytes;
    }

    private function uploadAudio(array $audio, string $key): array
    {
        $base = rtrim($this->baseUrl, '/');
        $origin = substr($base, 0, (int)strrpos($base, '/'));
        $start = self::fileRequest($origin . '/upload/' . basename($base) . '/files', 'POST', [
            'x-goog-api-key: ' . $key, 'Content-Type: application/json',
            'X-Goog-Upload-Protocol: resumable', 'X-Goog-Upload-Command: start',
            'X-Goog-Upload-Header-Content-Length: ' . $audio['bytes'],
            'X-Goog-Upload-Header-Content-Type: ' . $audio['mime'],
        ], 10, [CURLOPT_POSTFIELDS => '{"file":{"display_name":"ERP call recording"}}']);
        $url = $start['headers']['x-goog-upload-url'] ?? '';
        if (!str_starts_with($url, $origin . '/')) throw new ProviderError('Gemini did not provide an audio upload URL.', 0);
        $stream = @fopen($audio['path'], 'rb');
        if (!$stream) throw new ProviderError('Recording could not be opened. Upload it again.', 0);
        try {
            $response = self::fileRequest($url, 'POST', [
                'Content-Type: ' . $audio['mime'], 'Content-Length: ' . $audio['bytes'],
                'X-Goog-Upload-Offset: 0', 'X-Goog-Upload-Command: upload, finalize',
            ], 60, [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => $audio['bytes']]);
        } finally {
            fclose($stream);
        }
        $file = $response['body']['file'] ?? [];
        if (!preg_match('#^files/[A-Za-z0-9_-]+$#D', $file['name'] ?? '')) {
            throw new ProviderError('Gemini did not return an audio file reference.', 0);
        }
        return $file;
    }

    private function waitForAudio(array $file, string $key): array
    {
        $url = rtrim($this->baseUrl, '/') . '/' . $file['name'];
        $deadline = microtime(true) + 55;
        while (($file['state'] ?? '') === 'PROCESSING' && microtime(true) < $deadline) {
            sleep(2);
            $file = self::fileRequest($url, 'GET', ['x-goog-api-key: ' . $key], 5)['body'];
        }
        if (($file['state'] ?? '') !== 'ACTIVE' || empty($file['uri'])) {
            throw new ProviderError('Gemini could not prepare this recording. Try again or upload a shorter recording.', 0);
        }
        return $file;
    }

    private static function fileRequest(string $url, string $method, array $headers, int $timeout, array $options = []): array
    {
        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, $options + [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) $responseHeaders[strtolower($parts[0])] = trim($parts[1]);
                return strlen($line);
            },
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $status < 200 || $status >= 300) {
            throw new ProviderError($status ? "Gemini Files request failed (HTTP $status)." : 'Gemini Files could not be reached.', $status);
        }
        return ['headers' => $responseHeaders, 'body' => json_decode($raw, true) ?: []];
    }

    private function generate(array $model, array $req, string $apiKey): array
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
        // The task's thinking level (route effort): Gemini 3 and 4 take minimal/low/medium/high; voice Thinker on Flash-Lite
        // uses minimal at low effort to avoid 5-7s of hidden thinking tokens on simple ERP tool dispatch.
        if (in_array($req['effort'] ?? null, ['low', 'medium', 'high'], true) && preg_match('/^gemini-[34]/', $model['model_id'])) {
            $level = (!empty($req['voice_fast']) && $req['effort'] === 'low' && str_contains($model['model_id'], 'flash-lite'))
                ? 'minimal'
                : $req['effort'];
            $body['generationConfig']['thinkingConfig'] = ['thinkingLevel' => $level];
        }

        $preferAiStudio = (($model['provider_key'] ?? null) === 'gemini') || !empty($model['is_free_tier']);
        $url = self::url($this->baseUrl, $apiKey, $model['model_id'], $preferAiStudio);
        $task = (string)($req['task'] ?? '');
        $isAudio = $task === 'voice_transcribe';
        $timeout = min(self::timeoutFor($task), (int)($req['timeout'] ?? PHP_INT_MAX));
        try {
            $res = Http::postJson($url, $body, ['x-goog-api-key: ' . $apiKey], $timeout);
        } catch (ProviderError $e) {
            // An AQ. key from AI Studio configured on any Gemini provider can hit Vertex AI and get 403; retry once on AI Studio.
            if ($e->status === 403 && !$preferAiStudio && self::isVertexKey($apiKey)) {
                $url = self::url($this->baseUrl, $apiKey, $model['model_id'], true);
                $res = Http::postJson($url, $body, ['x-goog-api-key: ' . $apiKey], $timeout);
            } else {
                throw $e;
            }
        }
        $usageOf = static function (array $r): array {
            $u = $r['usageMetadata'] ?? [];
            return [
                'in' => max(0, (int)($u['promptTokenCount'] ?? 0) - (int)($u['cachedContentTokenCount'] ?? 0)),
                'out' => (int)($u['candidatesTokenCount'] ?? 0) + (int)($u['thoughtsTokenCount'] ?? 0),
                'cache_read' => (int)($u['cachedContentTokenCount'] ?? 0),
                'cache_write' => 0,
                'thinking' => (int)($u['thoughtsTokenCount'] ?? 0),
            ];
        };
        $totalUsage = $usageOf($res);
        if ($isAudio && ($res['candidates'][0]['finishReason'] ?? '') === 'MAX_TOKENS') {
            throw new ProviderError('This recording needs more transcript space. Ask the owner to increase the transcription output limit or split the recording.', 0, $totalUsage);
        }
        // Thinking shares the output limit: an answer cut off before any text or tool call gets one retry with room,
        // accumulating token usage across both attempts and failing cleanly if the retry is also empty.
        $empty = fn(array $r) => !array_filter($r['candidates'][0]['content']['parts'] ?? [], fn($p) => (isset($p['text']) && trim((string)$p['text']) !== '' && empty($p['thought'])) || isset($p['functionCall']));
        $retried = false;
        if (($res['candidates'][0]['finishReason'] ?? '') === 'MAX_TOKENS' && $empty($res)) {
            $retried = true;
            $body['generationConfig']['maxOutputTokens'] = min(16384, 2 * (int)$body['generationConfig']['maxOutputTokens']);
            try {
                $res = Http::postJson($url, $body, ['x-goog-api-key: ' . $apiKey], $timeout);
            } catch (ProviderError $retryErr) {
                // Preserve attempt 1 token usage if the retry fails at HTTP/network level.
                throw new ProviderError($retryErr->getMessage(), $retryErr->status, $totalUsage);
            }
            $u2 = $usageOf($res);
            foreach ($totalUsage as $k => $v) $totalUsage[$k] = $v + $u2[$k];
        }
        $finish = $res['candidates'][0]['finishReason'] ?? 'STOP';
        if ($empty($res) && ($retried || !in_array($finish, ['STOP', 'MAX_TOKENS'], true))) {
            throw new ProviderError("Gemini returned no answer ($finish).", 0, $totalUsage);
        }

        $text = ''; $calls = [];
        foreach ($res['candidates'][0]['content']['parts'] ?? [] as $i => $p) {
            if (isset($p['text']) && empty($p['thought'])) $text .= $p['text'];
            if (isset($p['functionCall'])) {
                $calls[] = ['id' => 'g' . $i . '_' . bin2hex(random_bytes(3)), 'name' => $p['functionCall']['name'],
                            'args' => $p['functionCall']['args'] ?? [], 'signature' => $p['thoughtSignature'] ?? null];
            }
        }
        if (trim($text) === '' && !$calls) {
            throw new ProviderError("Gemini returned no answer ($finish).", 0, $totalUsage);
        }
        return ['text' => $text, 'tool_calls' => $calls, 'usage' => $totalUsage];
    }

    private function content(array $m): array
    {
        $parts = [];
        foreach ($m['parts'] as $p) {
            if (isset($p['text'])) $parts[] = ['text' => $p['text']];
            elseif (isset($p['image'])) $parts[] = ['inlineData' => ['mimeType' => $p['image']['mime'], 'data' => $p['image']['b64']]];
            elseif (isset($p['pdf'])) $parts[] = ['inlineData' => ['mimeType' => $p['pdf']['mime'], 'data' => $p['pdf']['b64']]];
            elseif (isset($p['audio'])) $parts[] = ['inlineData' => ['mimeType' => $p['audio']['mime'], 'data' => $p['audio']['b64']]];
            elseif (isset($p['audio_file'])) $parts[] = ['fileData' => ['mimeType' => $p['audio_file']['mime'], 'fileUri' => $p['audio_file']['uri']]];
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
    public static function schema(array $s): array
    {
        unset($s['additionalProperties'], $s['$schema']);
        foreach (['properties'] as $k) if (isset($s[$k])) foreach ($s[$k] as $n => $sub) $s[$k][$n] = self::schema($sub);
        if (isset($s['items'])) $s['items'] = self::schema($s['items']);
        if (isset($s['properties']) && $s['properties'] === []) $s['properties'] = (object)[];
        return $s;
    }
}
