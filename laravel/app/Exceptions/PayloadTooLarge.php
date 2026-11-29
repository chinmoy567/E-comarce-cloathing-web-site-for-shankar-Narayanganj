<?php

namespace App\Exceptions;

class PayloadTooLarge extends AppException
{
    public function status(): int
    {
        return 413;
    }

    public function errorCode(): string
    {
        return 'PAYLOAD_TOO_LARGE';
    }

    protected static function defaultMessage(): string
    {
        return 'The request is too large.';
    }
}
