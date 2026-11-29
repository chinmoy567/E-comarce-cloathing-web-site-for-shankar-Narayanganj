<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/**
 * Tap for log channels (11-security-hardening.md §11.9: never log secrets).
 * Replaces the value of any context key that looks like a credential.
 */
class RedactSecrets
{
    public const REDACTED = '[REDACTED]';

    private const SENSITIVE = '/(password|passwd|secret|token|authorization|api[_-]?key|access[_-]?key|cookie|otp)/i';

    public function __invoke(Logger $logger): void
    {
        $logger->getLogger()->pushProcessor(function (LogRecord $record): LogRecord {
            return $record->with(context: self::redact($record->context), extra: self::redact($record->extra));
        });
    }

    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE, $key)) {
                $data[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value);
            }
        }

        return $data;
    }
}
