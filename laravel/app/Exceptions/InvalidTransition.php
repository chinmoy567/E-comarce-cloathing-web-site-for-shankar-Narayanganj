<?php

namespace App\Exceptions;

class InvalidTransition extends AppException
{
    public function status(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return 'INVALID_TRANSITION';
    }

    protected static function defaultMessage(): string
    {
        return 'This status change is not allowed.';
    }
}
