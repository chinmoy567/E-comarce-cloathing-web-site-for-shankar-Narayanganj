<?php

namespace App\Exceptions;

class Internal extends AppException
{
    public function status(): int
    {
        return 500;
    }

    public function errorCode(): string
    {
        return 'INTERNAL_ERROR';
    }

    protected static function defaultMessage(): string
    {
        return 'An unexpected error occurred.';
    }
}
