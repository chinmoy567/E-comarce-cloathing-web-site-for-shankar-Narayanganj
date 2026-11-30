<?php

namespace App\Http\Requests\Admin\Coupons;

use App\Enums\CustomerEligibility;
use App\Enums\DiscountType;
use App\Http\Requests\BaseFormRequest;
use App\Services\Coupons\CouponValidator;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The coupon form (10-coupon §8.3). Staff type start and end times in Asia/Dhaka; they are stored in UTC.
 * There is no product/category field (§8.12: nothing that silently does nothing) and SPECIFIC_CUSTOMER is not
 * accepted: it has no way to name the customer yet. Both are rejected as unknown or invalid input.
 */
abstract class CouponRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'discount_type' => ['required', Rule::enum(DiscountType::class)],
            'discount_value' => ['required', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'minimum_order_amount' => ['nullable', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'maximum_discount_amount' => ['nullable', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'starts_at' => ['required', 'date'],
            'expires_at' => ['required', 'date', 'after:starts_at'],
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'customer_eligibility' => ['required', Rule::in([CustomerEligibility::ALL_CUSTOMERS->value, CustomerEligibility::REGISTERED_CUSTOMERS_ONLY->value])],
        ];
    }

    public function messages(): array
    {
        return [
            'code.regex' => 'Use letters, numbers, dashes and underscores only.',
            'expires_at.after' => 'The end must be after the start.',
        ];
    }

    /** §8.4a: the code is trimmed and uppercased before it is validated; blank optional fields become null. */
    protected function prepareForValidation(): void
    {
        $merge = [];
        if (is_string($this->input('code'))) {
            $merge['code'] = CouponValidator::normalize($this->input('code'));
        }
        foreach (['description', 'minimum_order_amount', 'maximum_discount_amount', 'usage_limit', 'per_customer_limit'] as $field) {
            if ($this->input($field) === '') {
                $merge[$field] = null;
            }
        }
        $this->merge($merge);
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        $validator->after(function (Validator $validator) {
            $type = $this->input('discount_type');
            $value = $this->input('discount_value');
            if ($type === DiscountType::PERCENTAGE->value && is_numeric($value) && (float) $value > 100) {
                $validator->errors()->add('discount_value', 'A percentage cannot be more than 100.');
            }
            // §8.4b: a maximum applies only to a percentage coupon, and is rejected on a fixed amount.
            if ($type === DiscountType::FIXED_AMOUNT->value && $this->filled('maximum_discount_amount')) {
                $validator->errors()->add('maximum_discount_amount', 'A maximum discount applies only to percentage coupons.');
            }
        });
    }

    /** The validated data with the times converted from Asia/Dhaka to UTC. */
    public function couponData(): array
    {
        $data = $this->validated();
        foreach (['starts_at', 'expires_at'] as $field) {
            $data[$field] = CarbonImmutable::parse($data[$field], config('site.timezone', 'Asia/Dhaka'))->utc();
        }

        return $data;
    }
}
