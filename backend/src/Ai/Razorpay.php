<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\HttpError;
use Closure;

/** JSON over HTTPS with Razorpay Basic authentication. */
final class Razorpay
{
    public function __construct(private readonly ?Closure $transport = null) {}

    public function createLink(array $keys, array $body): array
    {
        return $this->request('POST', '/payment_links', $keys, $body);
    }

    public function fetchLink(array $keys, string $id): array
    {
        return $this->request('GET', '/payment_links/' . rawurlencode($id), $keys);
    }

    private function request(string $method, string $path, array $keys, ?array $body = null): array
    {
        $url = 'https://api.razorpay.com/v1' . $path;
        if ($this->transport !== null) return ($this->transport)($method, $url, $keys['key_id'], $keys['key_secret'], $body);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $keys['key_id'] . ':' . $keys['key_secret'],
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        try {
            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        } finally {
            curl_close($ch);
        }
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            throw new HttpError('Razorpay could not complete the request. Check your wallet and try again.', 502);
        }
        return $data;
    }
}
