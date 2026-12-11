<?php
declare(strict_types=1);

namespace App\Core;

/** Carries a route's JSON reply back to an internal ERP call instead of ending the request. */
final class CapturedResponse extends \RuntimeException
{
    public function __construct(public readonly mixed $data, public readonly int $status)
    {
        parent::__construct('Captured response', $status);
    }
}
