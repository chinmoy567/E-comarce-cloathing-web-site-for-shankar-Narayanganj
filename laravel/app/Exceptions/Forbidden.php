<?php

namespace App\Exceptions;

class Forbidden extends AppException
{
    public function status(): int
    {
        return 403;
    }

    public function errorCode(): string
    {
        return 'FORBIDDEN';
    }

    protected static function defaultMessage(): string
    {
        return 'You do not have permission to perform this action.';
    }
}
