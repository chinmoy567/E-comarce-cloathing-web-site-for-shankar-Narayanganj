<?php

namespace App\Exceptions;

class RateLimited extends AppException
{
    public function status(): int
    {
        return 429;
    }

    public function errorCode(): string
    {
        return 'RATE_LIMITED';
    }

    protected static function defaultMessage(): string
    {
        return 'Too many requests. Please try again later.';
    }
}
