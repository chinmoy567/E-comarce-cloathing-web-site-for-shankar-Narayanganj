<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The one password policy (11-security-hardening §11.7): at least
 * PASSWORD_MIN_LENGTH characters (default 12), with a letter and a digit.
 * Used by the seeder, the reset command, Manager creation and password change.
 */
final class StrongPassword implements ValidationRule
{
    public static function passes(mixed $value): bool
    {
        return is_string($value)
            && mb_strlen($value) >= (int) config('frabrilike.password.min_length', 12)
            && preg_match('/\p{L}/u', $value) === 1
            && preg_match('/\d/', $value) === 1;
    }

    public static function message(): string
    {
        $min = (int) config('frabrilike.password.min_length', 12);

        return "The password must be at least {$min} characters and contain a letter and a number.";
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::passes($value)) {
            $fail(self::message());
        }
    }
}
