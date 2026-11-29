<?php

namespace App\Exceptions;

class ValidationFailed extends AppException
{
    public function status(): int
    {
        return 400;
    }

    public function errorCode(): string
    {
        return 'VALIDATION_ERROR';
    }

    protected static function defaultMessage(): string
    {
        return 'The given data was invalid.';
    }
}
