<?php

namespace App\Http\Requests\Admin\Shipping;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Validator;

/** POST settings/shipping/zones/{zone}/rates: a new rate that supersedes the current one (spec 21). */
final class CreateRateRequest extends BaseFormRequest
{
    use ShippingRateRules;

    public function authorize(): bool
    {
        return true; // gated by can:system.configure on the route
    }

    public function rules(): array
    {
        return $this->rateRules();
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);
        $validator->after(fn (Validator $v) => $this->checkRate($v, $this->all()));
    }

    /** @return array{strategy: string, flat_amount: ?string, free_over_amount: ?string} */
    public function rate(): array
    {
        return $this->rateData($this->validated());
    }
}
