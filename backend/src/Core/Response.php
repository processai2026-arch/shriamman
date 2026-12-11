<?php
declare(strict_types=1);

namespace App\Core;

final class Response
{
    private static int $capturing = 0;

    /** Runs a route handler for an internal ERP call and returns the JSON it would have sent. */
    public static function capture(callable $handler): array
    {
        self::$capturing++;
        try {
            $handler();
        } catch (CapturedResponse $reply) {
            return ['status' => $reply->status, 'data' => $reply->data];
        } finally {
            self::$capturing--;
        }
        throw new HttpError('The ERP did not answer that request.', 500);
    }

    public static function json(mixed $data, int $status = 200, array $meta = []): never
    {
        if (self::$capturing) throw new CapturedResponse($data, $status);
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => $status < 400, 'data' => $data] + $meta, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        exit;
    }

    public static function error(string $message, int $status = 400, array $extra = []): never
    {
        if (self::$capturing) throw new HttpError($message, $status);
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => $message] + $extra, JSON_UNESCAPED_UNICODE);
        exit;
    }
}
