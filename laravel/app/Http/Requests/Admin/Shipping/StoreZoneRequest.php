<?php

namespace App\Http\Requests\Admin\Shipping;

use Illuminate\Validation\Validator;

/** POST settings/shipping/zones: a code (fixed after creation), a name, districts and the first rate. */
final class StoreZoneRequest extends ZoneRequest
{
    use ShippingRateRules;

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'min:2', 'max:40', 'regex:/^[A-Z][A-Z0-9_]*$/'],
            ...$this->zoneRules(required: true),
            ...$this->rateRules('rate.', required: true),
        ];
    }

    public function messages(): array
    {
        return parent::messages() + ['code.regex' => 'Use capital letters, digits and underscores, starting with a letter.'];
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);
        $validator->after(fn (Validator $v) => $this->checkRate($v, (array) $this->input('rate'), 'rate.'));
    }

    /** @return array{code: string, name: string, sort_order: int, districts: list<array{district: string, metro_only: bool}>, rate: array} */
    public function zoneData(): array
    {
        $v = $this->validated();

        return [
            'code' => $v['code'],
            'name' => trim($v['name']),
            'sort_order' => (int) ($v['sort_order'] ?? 0),
            'districts' => $this->districtRows(),
            'rate' => $this->rateData($v['rate']),
        ];
    }
}
