<?php
declare(strict_types=1);

namespace App\Ai\Providers;

final class ProviderError extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly ?array $usage = null)
    {
        parent::__construct($message);
    }

    public function isRateLimit(): bool { return $this->status === 429; }
}
