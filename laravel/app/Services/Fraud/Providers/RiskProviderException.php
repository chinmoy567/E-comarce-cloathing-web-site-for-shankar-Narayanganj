<?php

namespace App\Services\Fraud\Providers;

use RuntimeException;

/** A provider call that failed or answered with something unusable. The message is safe to store and log (no key, URL or body). */
final class RiskProviderException extends RuntimeException
{
    /** @param array<string, mixed> $detail */
    public function __construct(string $message, public readonly array $detail = [])
    {
        parent::__construct($message);
    }
}
