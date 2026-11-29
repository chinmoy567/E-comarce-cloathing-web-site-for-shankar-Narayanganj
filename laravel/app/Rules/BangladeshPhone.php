<?php

namespace App\Rules;

use App\Support\Phone;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A Bangladesh mobile number in any accepted form (Phone::normalize is the single normalizer). */
final class BangladeshPhone implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Phone::isValid($value)) {
            $fail('Enter a valid Bangladesh mobile number, for example 01712345678.');
        }
    }
}
