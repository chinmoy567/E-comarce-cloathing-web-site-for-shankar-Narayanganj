<?php

namespace App\Services\Courier\Data;

final readonly class CancelResult
{
    public function __construct(public bool $cancelled, public ?string $reason = null) {}
}
