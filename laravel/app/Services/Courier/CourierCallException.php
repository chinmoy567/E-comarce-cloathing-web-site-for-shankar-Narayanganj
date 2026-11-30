<?php

namespace App\Services\Courier;

use RuntimeException;

/**
 * A provider call failed. The message is already sanitized and safe to show in the Order Panel (never a credential,
 * a raw body or a stack trace, 04-courier §4.11).
 *
 * outcome says what the failure tells us about the parcel:
 *  - NOT_CREATED: the courier definitely made no parcel (refused locally, never sent, or a 4xx answer).
 *  - UNKNOWN: no definite answer (timeout, dropped connection, 5xx, malformed success). The parcel MAY exist.
 */
final class CourierCallException extends RuntimeException
{
    public const NOT_CREATED = 'NOT_CREATED';

    public const UNKNOWN = 'UNKNOWN';

    public readonly string $outcome;

    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        ?string $outcome = null,
        public readonly bool $unrecognizedStatus = false,
    ) {
        parent::__construct($message);
        $this->outcome = $outcome ?? ($httpStatus !== null && $httpStatus >= 400 && $httpStatus < 500 ? self::NOT_CREATED : self::UNKNOWN);
    }

    public function outcomeIsUnknown(): bool
    {
        return $this->outcome === self::UNKNOWN;
    }
}
