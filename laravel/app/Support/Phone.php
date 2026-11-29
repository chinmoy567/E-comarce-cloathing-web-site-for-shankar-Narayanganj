<?php

namespace App\Support;

use App\Exceptions\ValidationFailed;

/**
 * Bangladesh mobile number normalization (spec 02 assumption 1).
 *
 * The stored form is the 11-digit local number 01[3-9]XXXXXXXX, the same rule as
 * the customers_phone_number_format CHECK. +880... and 880... inputs are reduced
 * to it before any storage or lookup.
 *
 * This is the ONLY phone normalizer in the system. Customer record reuse
 * (§2.9.4), the risk-check cache key (§7.6) and the per-customer coupon limit
 * (§8.8) all depend on two phone strings for one person comparing equal.
 */
final class Phone
{
    /** Mirrors the customers_phone_number_format CHECK. */
    private const CANONICAL = '/^01[3-9][0-9]{8}$/';

    /** Characters people type into phone fields that carry no information. */
    private const SEPARATORS = '/[\s\-().]/';

    /**
     * Accepts +8801XXXXXXXXX, 8801XXXXXXXXX and 01XXXXXXXXX, with or without
     * spaces, dashes, dots or parentheses.
     *
     * @throws ValidationFailed when the input is not a valid Bangladesh mobile number
     */
    public static function normalize(string $input, string $field = 'phone_number'): string
    {
        $digits = (string) preg_replace(self::SEPARATORS, '', $input);

        if (str_starts_with($digits, '+880')) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '880')) {
            $digits = substr($digits, 3);
        }

        // Country-code form written without the trunk zero: 880 1712345678.
        if (strlen($digits) === 10 && str_starts_with($digits, '1')) {
            $digits = '0'.$digits;
        }

        if (preg_match(self::CANONICAL, $digits) !== 1) {
            // The rejected value is never echoed back.
            throw new ValidationFailed('A valid Bangladesh mobile number is required.', [
                ['field' => $field, 'message' => 'Enter a valid Bangladesh mobile number, for example 01712345678.'],
            ]);
        }

        return $digits;
    }

    public static function isValid(string $input): bool
    {
        try {
            self::normalize($input);

            return true;
        } catch (ValidationFailed) {
            return false;
        }
    }
}
