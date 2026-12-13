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
     * Google's detection off so the browser marks each turn (hold to talk). $blocking declares every tool BLOCKING:
     * the model waits for the ERP's answer before it speaks about it.
     */
    public static function mint(string $key, string $model, string $instruction, array $tools, int $now, int $seconds = 900,
        bool $durable = false, ?string $resumeHandle = null, ?string $voice = null, ?array $listening = null, bool $blocking = false): string
    {
        $setup = self::setup($model, $instruction, $tools, $listening, $blocking);
        $mask = 'model,generationConfig.responseModalities,inputAudioTranscription,outputAudioTranscription,systemInstruction,tools';
        if ($listening !== null) $mask .= ',realtimeInputConfig';
        if ($voice !== null) {
            $setup['generationConfig']['speechConfig'] = ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $voice]]];
            $mask .= ',generationConfig.speechConfig';
        }
        if ($durable) {
            $setup['contextWindowCompression'] = ['slidingWindow' => (object)[]];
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

    /** The locked setup for one Live call. */
    public static function setup(string $model, string $instruction, array $tools, ?array $listening = null, bool $blocking = false): array
    {
        $setup = [
            'model' => 'models/' . $model,
            'generationConfig' => ['responseModalities' => ['AUDIO']],
            'inputAudioTranscription' => (object)[],
            'outputAudioTranscription' => (object)[],
            'systemInstruction' => ['parts' => [['text' => $instruction]]],
            'tools' => $tools ? [['functionDeclarations' => array_map(fn($tool) => [
                'name' => $tool['name'], 'description' => $tool['description'], 'parameters' => GeminiProvider::schema($tool['schema']),
            ] + ($blocking ? ['behavior' => 'BLOCKING'] : []), $tools)]] : [],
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
        curl_close($ch);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            // Provider errors or curl diagnostics can echo request credentials. Do not send or log them.
            throw new HttpError('Google could not answer. Check the Gemini key and Live voice model in AI settings, then try again.', 502);
        }
        return $data;
    }
}
