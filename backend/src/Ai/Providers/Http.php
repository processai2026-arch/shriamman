<?php
declare(strict_types=1);

namespace App\Ai\Providers;

/** Small JSON-over-HTTPS client for providers without an official PHP SDK. */
final class Http
{
    private static ?\Closure $transport = null;

    /** Tests only: answer provider calls without the network. */
    public static function setTransport(?\Closure $transport): void
    {
        self::$transport = $transport;
    }

    public static function postJson(string $url, array $body, array $headers, int $timeout = 60): array
    {
        if (self::$transport !== null) return (self::$transport)($url, $body, $headers);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) throw new ProviderError('Network error: ' . $err, 0);
        $json = json_decode((string)$raw, true);
        if ($status >= 400) {
            $msg = is_array($json) ? ($json['error']['message'] ?? json_encode($json['error'] ?? $json)) : substr((string)$raw, 0, 300);
            throw new ProviderError("HTTP $status: $msg", $status);
        }
        if (!is_array($json)) throw new ProviderError('Provider sent a non-JSON answer', $status);
        return $json;
    }
}
