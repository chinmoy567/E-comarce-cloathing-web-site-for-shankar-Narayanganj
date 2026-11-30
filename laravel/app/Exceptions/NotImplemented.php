<?php

namespace App\Exceptions;

/** A capability the request needs is not installed yet (for example no courier cancellation port, spec 12). */
class NotImplemented extends AppException
{
    public function status(): int
    {
        return 501;
    }

    public function errorCode(): string
    {
        return 'NOT_IMPLEMENTED';
    }

    protected static function defaultMessage(): string
    {
        return 'This action is not available yet.';
    }
}
