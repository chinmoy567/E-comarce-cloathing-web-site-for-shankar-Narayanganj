<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** The per-request correlation id shared by logs, the X-Request-Id header and error bodies. */
final class RequestId
{
    public const ATTRIBUTE = 'request_id';

    public const HEADER = 'X-Request-Id';

    public static function for(Request $request): string
    {
        $id = $request->attributes->get(self::ATTRIBUTE);
        if (! is_string($id) || $id === '') {
            // Always server-generated; a client-supplied id is never trusted.
            $id = (string) Str::uuid();
            $request->attributes->set(self::ATTRIBUTE, $id);
        }

        return $id;
    }
}
