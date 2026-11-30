<?php

namespace App\Services\Courier\Adapters;

use App\Services\Courier\CourierCallException;

/** Bangladesh mobile to 01XXXXXXXXX, shared by every adapter (both providers need exactly eleven digits starting 01). */
final class CourierPhone
{
    public static function normalize(string $raw): string
    {
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        $local = str_starts_with($digits, '880') ? '0'.substr($digits, 3) : $digits;

        if (! preg_match('/^01[3-9]\d{8}$/', $local)) {
            // Refused locally, so no parcel can exist.
            throw new CourierCallException('The recipient phone number is not a valid Bangladesh mobile number.', null, CourierCallException::NOT_CREATED);
        }

        return $local;
    }
}
