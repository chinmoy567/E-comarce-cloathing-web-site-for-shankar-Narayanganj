<?php

namespace App\Exceptions;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Base for every business exception thrown by services (spec 01).
 * The message is client-safe: it is shown to the user as-is, so it must never
 * contain SQL, provider payloads, secrets or internal identifiers.
 */
abstract class AppException extends RuntimeException
{
    /** @param list<array{field: string, message: string}> $details */
    public function __construct(
        string $message = '',
        protected array $details = [],
        protected array $headers = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : static::defaultMessage(), 0, $previous);
    }

    abstract public function status(): int;

    abstract public function errorCode(): string;

    abstract protected static function defaultMessage(): string;

    /** @return list<array{field: string, message: string}> */
    public function details(): array
    {
        return $this->details;
    }

    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * 5xx falls through to Laravel's normal error logging; expected 4xx
     * outcomes are logged at info level so they do not flood the error log.
     */
    public function report(): bool
    {
        if ($this->status() >= 500) {
            return false;
        }

        Log::info('Request rejected', ['code' => $this->errorCode(), 'status' => $this->status()]);

        return true;
    }
}
