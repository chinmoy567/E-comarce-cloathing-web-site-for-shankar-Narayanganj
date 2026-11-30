<?php

namespace App\Exceptions;

/** A well-formed request the server cannot act on (spec 11: an empty cart, an invalid coupon, an incomplete profile). */
class Unprocessable extends AppException
{
    public function status(): int
    {
        return 422;
    }

    public function errorCode(): string
    {
        return 'UNPROCESSABLE';
    }

    protected static function defaultMessage(): string
    {
        return 'The request cannot be processed.';
    }
}
