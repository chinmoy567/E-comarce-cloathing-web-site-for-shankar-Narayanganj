<?php

namespace App\Http\Requests\Admin\Shipping;

use App\Enums\ShippingStrategy;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The rate fields (spec 21): a strategy, the charge, and a threshold that exists if and only if the strategy is
 * FREE_OVER_THRESHOLD (the all-or-nothing database CHECK, mirrored here so the admin sees a field message and not a
 * database error). Used with a prefix ('rate.') when a rate is entered together with a new zone.
 */
trait ShippingRateRules
{
    private const MAX_AMOUNT = '1000000.00';

    /** @return array<string, array<int, mixed>> */
    protected function rateRules(string $prefix = '', bool $required = true): array
    {
        $presence = $required ? ['required'] : ['sometimes', 'nullable'];

        return [
            $prefix.'strategy' => [...$presence, Rule::enum(ShippingStrategy::class)],
            $prefix.'flat_amount' => ['nullable', 'decimal:0,2', 'min:0', 'max:'.self::MAX_AMOUNT, 'required_if:'.$prefix.'strategy,FLAT,FREE_OVER_THRESHOLD'],
            $prefix.'free_over_amount' => ['nullable', 'decimal:0,2', 'min:0', 'max:'.self::MAX_AMOUNT, 'required_if:'.$prefix.'strategy,FREE_OVER_THRESHOLD'],
        ];
    }

    protected function checkRate(Validator $validator, array $rate, string $prefix = ''): void
    {
        $strategy = $rate['strategy'] ?? null;
        if ($strategy === 'FREE' && ! in_array($rate['flat_amount'] ?? null, [null, '', '0', '0.0', '0.00'], true)) {
            $validator->errors()->add($prefix.'flat_amount', 'A free rate has no charge. Leave it empty.');
        }
        if ($strategy !== null && $strategy !== 'FREE_OVER_THRESHOLD' && ($rate['free_over_amount'] ?? null) !== null && $rate['free_over_amount'] !== '') {
            $validator->errors()->add($prefix.'free_over_amount', 'Only a free-over-threshold rate has a threshold.');
        }
    }

    /** @return array{strategy: string, flat_amount: ?string, free_over_amount: ?string} */
    protected function rateData(array $rate): array
    {
        return [
            'strategy' => $rate['strategy'],
            'flat_amount' => $rate['flat_amount'] ?? null,
            'free_over_amount' => $rate['free_over_amount'] ?? null,
        ];
    }
}
