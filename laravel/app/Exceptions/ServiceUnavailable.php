<?php

namespace App\Exceptions;

/** The service cannot answer because something it needs is not configured (for example the shipping rate table). */
class ServiceUnavailable extends AppException
{
    public function status(): int
    {
        return 503;
    }

    public function errorCode(): string
    {
        return 'SERVICE_UNAVAILABLE';
    }

    protected static function defaultMessage(): string
    {
        return 'The service is temporarily unavailable. Please try again shortly.';
    }
}
