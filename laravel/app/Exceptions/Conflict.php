<?php

namespace App\Exceptions;

class Conflict extends AppException
{
    public function status(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return 'CONFLICT';
    }

    protected static function defaultMessage(): string
    {
        return 'The request conflicts with the current state of the resource.';
    }
}
