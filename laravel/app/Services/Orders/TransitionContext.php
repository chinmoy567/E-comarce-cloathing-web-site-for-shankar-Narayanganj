<?php

namespace App\Services\Orders;

use App\Models\User;

/** Who is asking for a status change, and why. USER = signed-in staff, SYSTEM = courier sync / scheduler, CUSTOMER = the order's owner. */
final readonly class TransitionContext
{
    public const USER = 'USER';

    public const SYSTEM = 'SYSTEM';

    public const CUSTOMER = 'CUSTOMER';

    /** @param array<string, mixed> $relatedEvent for example ['courier' => 'PATHAO', 'error' => '...'] */
    private function __construct(
        public ?User $actor,
        public string $actorType,
        public ?string $reason = null,
        public array $relatedEvent = [],
    ) {}

    /** @param array<string, mixed> $relatedEvent */
    public static function user(User $actor, ?string $reason = null, array $relatedEvent = []): self
    {
        return new self($actor, self::USER, self::clean($reason), $relatedEvent);
    }

    /** @param array<string, mixed> $relatedEvent */
    public static function system(?string $reason = null, array $relatedEvent = []): self
    {
        return new self(null, self::SYSTEM, self::clean($reason), $relatedEvent);
    }

    /** @param array<string, mixed> $relatedEvent */
    public static function customer(?string $reason = null, array $relatedEvent = []): self
    {
        return new self(null, self::CUSTOMER, self::clean($reason), $relatedEvent);
    }

    private static function clean(?string $reason): ?string
    {
        $reason = $reason === null ? null : trim($reason);

        return $reason === '' ? null : $reason;
    }
}
