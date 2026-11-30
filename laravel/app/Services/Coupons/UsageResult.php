<?php

namespace App\Services\Coupons;

/** The outcome of CouponService::recordCouponUsage(). A failure means the caller must roll its order back. */
final class UsageResult
{
    public const USAGE_LIMIT_REACHED = 'USAGE_LIMIT_REACHED';

    public const PER_CUSTOMER_LIMIT_REACHED = 'PER_CUSTOMER_LIMIT_REACHED';

    private function __construct(public readonly bool $ok, public readonly ?string $reason = null) {}

    public static function ok(): self
    {
        return new self(true);
    }

    public static function failed(string $reason): self
    {
        return new self(false, $reason);
    }

    /** The customer-facing message for a failure (§8.22). */
    public function message(): ?string
    {
        return match ($this->reason) {
            self::USAGE_LIMIT_REACHED => CouponValidator::MSG_LIMIT_REACHED,
            self::PER_CUSTOMER_LIMIT_REACHED => CouponValidator::MSG_ALREADY_USED,
            default => null,
        };
    }
}
