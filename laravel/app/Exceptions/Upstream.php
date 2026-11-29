<?php

namespace App\Exceptions;

class Upstream extends AppException
{
    public function status(): int
    {
        return 502;
    }

    public function errorCode(): string
    {
        return 'UPSTREAM_ERROR';
    }

    protected static function defaultMessage(): string
    {
        return 'An external service is unavailable. Please try again later.';
    }
}
