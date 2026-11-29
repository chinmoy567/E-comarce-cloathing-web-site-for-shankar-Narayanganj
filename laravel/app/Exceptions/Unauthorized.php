<?php

namespace App\Exceptions;

class Unauthorized extends AppException
{
    public function status(): int
    {
        return 401;
    }

    public function errorCode(): string
    {
        return 'UNAUTHORIZED';
    }

    protected static function defaultMessage(): string
    {
        return 'Authentication required.';
    }
}
