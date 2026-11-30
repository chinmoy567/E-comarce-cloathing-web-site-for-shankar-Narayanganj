<?php

namespace App\Services\Meta;

/**
 * One place a server event is sent: a pixel and its own token. `error` is set when a saved token cannot be decrypted
 * (key changed); that destination is recorded as FAILED and the others still receive the event.
 */
final readonly class MetaTarget
{
    public function __construct(
        public string $pixelId,
        public ?string $accessToken,
        public ?string $testEventCode = null,
        public ?string $error = null,
    ) {}
}
