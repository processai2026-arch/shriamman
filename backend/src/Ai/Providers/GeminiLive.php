<?php
declare(strict_types=1);

namespace App\Ai\Providers;

use App\Core\HttpError;

final class GeminiLive
{
    private const HOST = 'https://generativelanguage.googleapis.com';
    public const WS_URL = 'wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1alpha.GenerativeService.BidiGenerateContentConstrained';
    private static ?\Closure $transport = null;

    public static function setTransport(?\Closure $transport): void
    {
        self::$transport = $transport;
    }

    public static function models(string $key): array
    {
        $models = [];
        $pageToken = '';
        do {
            $page = self::request('GET', '/v1beta/models?pageSize=100' . ($pageToken ? '&pageToken=' . rawurlencode($pageToken) : ''), $key);
            foreach ($page['models'] ?? [] as $model) {
                $name = $model['name'] ?? '';
                if (!preg_match('~^models/([\w.-]{1,120})$~D', $name, $match)
                    || !in_array('bidiGenerateContent', $model['supportedGenerationMethods'] ?? [], true)) continue;
                $models[] = ['model_id' => $match[1], 'label' => mb_substr($model['displayName'] ?? $match[1], 0, 80),
                    'context_tokens' => (int)($model['inputTokenLimit'] ?? 128000)];
            }
            $pageToken = (string)($page['nextPageToken'] ?? '');
        } while ($pageToken !== '');
        return $models;
    }

    /**
     * Mints a one-use token locked to this setup. $durable adds context compression, so a call can run past Google's
     * 15-minute audio limit, and session resumption, so a dropped connection continues with $resumeHandle.
     * $listening (agent.json live_listening) sets how Google decides the user has finished speaking; "manual" turns
     * Google's detection off so the browser marks each turn (hold to talk). $toolBehavior controls function
     * declaration behavior: true/'BLOCKING' declares BLOCKING, 'NON_BLOCKING' declares NON_BLOCKING, and false/'' omits it.
     */
    public static function mint(string $key, string $model, string $instruction, array $tools, int $now, int $seconds = 900,
        bool $durable = false, ?string $resumeHandle = null, ?string $voice = null, ?array $listening = null, bool|string $toolBehavior = false): string
    {
        $setup = self::setup($model, $instruction, $tools, $listening, $toolBehavior);
        $mask = 'model,generationConfig.responseModalities,inputAudioTranscription,outputAudioTranscription,systemInstruction,tools';
        if ($listening !== null) $mask .= ',realtimeInputConfig';
        if ($voice !== null) {
            $setup['generationConfig']['speechConfig'] = ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $voice]]];
            $mask .= ',generationConfig.speechConfig';
        }
        if ($durable) {
            // Bounded cost and memory on a long call: past 25k tokens, older turns go and about 12k are kept.
            $setup['contextWindowCompression'] = ['triggerTokens' => 25000, 'slidingWindow' => ['targetTokens' => 12000]];
            $setup['sessionResumption'] = $resumeHandle !== null ? ['handle' => $resumeHandle] : (object)[];
            $mask .= ',contextWindowCompression,sessionResumption';
        }
        // REST takes the WebSocket setup and field mask directly. The SDK calls these liveConnectConstraints.
        $res = self::request('POST', '/v1alpha/auth_tokens', $key, [
            'uses' => 1, 'newSessionExpireTime' => gmdate('Y-m-d\TH:i:s\Z', $now + 60),
            'expireTime' => gmdate('Y-m-d\TH:i:s\Z', $now + $seconds),
            'bidiGenerateContentSetup' => $setup,
            'fieldMask' => $mask,
        ]);
        $token = $res['name'] ?? '';
        if (!is_string($token) || !str_starts_with($token, 'auth_tokens/') || str_contains($token, $key)) {
            throw new HttpError('Google did not issue a Live voice token. Check the Gemini connection in AI settings.', 502);
        }
        return $token;
    }

    /**
     * What a failed Google call means for the user: a refused key, a missing model, a used-up limit, a refused setup
     * (the caller then tries a simpler one) or Google not answering.
     * @return array{0: string, 1: string, 2: int} class, message, HTTP status for the browser
     */
    public static function classify(int $status, string $code = '', bool $network = false): array
    {
        return match (true) {
            $network || $status === 0 => ['network', 'Could not reach Google for Live voice. Check the server connection and try again.', 503],
            $status === 401 || $status === 403 || $code === 'PERMISSION_DENIED' || $code === 'UNAUTHENTICATED'
                => ['key refused', 'Google refused the Gemini key for Live voice. Check the key in Settings under AI assistant.', 424],
            $status === 404 || $code === 'NOT_FOUND' => ['model not found', 'Google does not offer the chosen Live voice model to this key. Choose another model in Settings under AI assistant.', 424],
            $status === 429 || $code === 'RESOURCE_EXHAUSTED' => ['limit reached', 'Google’s Live voice limit for this key is used up for now. Try again in a minute, or use chat.', 429],
            $status === 400 || $code === 'INVALID_ARGUMENT' || $code === 'FAILED_PRECONDITION' => ['setup refused', 'Google refused the Live voice setup for this model. Choose another model in Settings under AI assistant.', 502],
            default => ['not answering', 'Google’s Live voice service is not answering. Try again shortly, or use chat.', 503],
        };
    }

    /** The locked setup for one Live call. */
    public static function setup(string $model, string $instruction, array $tools, ?array $listening = null, bool|string $toolBehavior = false): array
    {
        $behavior = self::resolveToolBehavior($toolBehavior);
        $setup = [
            'model' => 'models/' . $model,
            'generationConfig' => ['responseModalities' => ['AUDIO']],
            'inputAudioTranscription' => (object)[],
            'outputAudioTranscription' => (object)[],
            'systemInstruction' => ['parts' => [['text' => $instruction]]],
            'tools' => $tools ? [['functionDeclarations' => array_map(fn($tool) => [
                'name' => $tool['name'], 'description' => $tool['description'], 'parameters' => GeminiProvider::schema($tool['schema']),
            ] + ($behavior !== null ? ['behavior' => $behavior] : []), $tools)]] : [],
        ];
        if ($listening !== null) {
            $setup['realtimeInputConfig'] = ['automaticActivityDetection' => !empty($listening['manual']) ? ['disabled' => true] : [
                'disabled' => false,
                'startOfSpeechSensitivity' => $listening['start'],
                'endOfSpeechSensitivity' => $listening['end'],
                'prefixPaddingMs' => (int)$listening['prefix_ms'],
                'silenceDurationMs' => (int)$listening['silence_ms'],
            ]];
        }
        return $setup;
    }

    private static function resolveToolBehavior(bool|string $toolBehavior): ?string
    {
        return match ($toolBehavior) {
            true, 'BLOCKING' => 'BLOCKING',
            'NON_BLOCKING' => 'NON_BLOCKING',
            default => null,
        };
    }

    private static function request(string $method, string $path, string $key, ?array $body = null): array
    {
        $headers = ['x-goog-api-key: ' . $key, 'Content-Type: application/json'];
        if (self::$transport !== null) return (self::$transport)($method, self::HOST . $path, $headers, $body);
        $ch = curl_init(self::HOST . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_HTTPHEADER => $headers]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $network = curl_errno($ch);
        curl_close($ch);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            // Provider bodies or curl diagnostics can echo request credentials: only the status and Google's error code
            // (for example RESOURCE_EXHAUSTED) are logged.
            $code = is_array($data) && is_string($data['error']['status'] ?? null) ? preg_replace('/[^A-Z_]/', '', $data['error']['status']) : '';
            [$class, $message, $http] = self::classify($status, $code, $network !== 0);
            error_log("[live voice] Google $class (HTTP $status" . ($code !== '' ? " $code" : '') . ')');
            throw new HttpError($message, $http);
        }
        return $data;
    }
}
