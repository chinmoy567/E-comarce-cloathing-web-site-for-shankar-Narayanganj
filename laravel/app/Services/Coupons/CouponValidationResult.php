<?php

namespace App\Services\Coupons;

use App\Enums\DiscountType;

/** Either a valid coupon with its money, or one of the 10-coupon §8.22 messages. Money values are decimal strings. */
final class CouponValidationResult
{
    private function __construct(
        public readonly bool $valid,
        public readonly string $message,
        public readonly ?string $couponId = null,
        public readonly ?string $code = null,
        public readonly ?DiscountType $discountType = null,
        public readonly ?string $discountValue = null,
        public readonly ?string $eligibleSubtotal = null,
        public readonly ?string $discountAmount = null,
    ) {}

    public static function invalid(string $message): self
    {
        return new self(false, $message);
    }

    public static function valid(string $couponId, string $code, DiscountType $type, string $value, string $eligibleSubtotal, string $discountAmount): self
    {
        return new self(true, 'Coupon applied successfully. You saved ৳'.CouponCalculator::display($discountAmount).'.', $couponId, $code, $type, $value, $eligibleSubtotal, $discountAmount);
    }

    /** The §8.18a response body. */
    public function toResponse(): array
    {
        if (! $this->valid) {
            return ['valid' => false, 'message' => $this->message];
        }

        return [
            'valid' => true,
            'couponCode' => $this->code,
            'discountType' => $this->discountType === DiscountType::PERCENTAGE ? 'percentage' : 'fixed_amount',
            'discountAmount' => $this->discountAmount,
            'eligibleSubtotal' => $this->eligibleSubtotal,
            'message' => $this->message,
        ];
    }
}
