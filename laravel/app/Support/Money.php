<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Exact money arithmetic. Prices are decimal(12,2) strings; sums are done in whole paisa (integers),
 * never in floats, so 3 x 33.33 is 99.99 and not 99.99000000000001 (spec 09 test 4).
 */
final class Money
{
    /** "33.33" -> 3333. Accepts up to two decimals, as stored. */
    public static function toMinor(string|int|float $amount): int
    {
        $text = is_string($amount) ? trim($amount) : number_format((float) $amount, 2, '.', '');
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $text, $m)) {
            throw new InvalidArgumentException('Not a valid money amount.');
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    /** 3333 -> "33.33" */
    public static function fromMinor(int $minor): string
    {
        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    }
}
