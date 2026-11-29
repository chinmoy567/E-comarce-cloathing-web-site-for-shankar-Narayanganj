<?php

namespace App\Exceptions;

class NotFound extends AppException
{
    public function status(): int
    {
        return 404;
    }

    public function errorCode(): string
    {
        return 'NOT_FOUND';
    }

    protected static function defaultMessage(): string
    {
        return 'The requested resource was not found.';
    }
}
