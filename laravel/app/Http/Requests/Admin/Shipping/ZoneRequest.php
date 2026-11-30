<?php

namespace App\Http\Requests\Admin\Shipping;

use App\Http\Requests\BaseFormRequest;

/**
 * The zone fields shared by create and update (spec 21): a name, a display order and the full list of districts. A
 * district row with no name is an empty form row and is dropped before validation, so clearing a name removes that
 * district from the zone.
 */
abstract class ZoneRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:system.configure on the route
    }

    protected function zoneRules(bool $required): array
    {
        $presence = $required ? ['required'] : ['sometimes'];

        return [
            'name' => [...$presence, 'string', 'max:80'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'districts' => ['sometimes', 'array', 'max:200'],
            'districts.*.district' => ['required', 'string', 'max:100'],
            'districts.*.metro_only' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $districts = $this->input('districts');
        if (is_array($districts)) {
            $this->merge(['districts' => array_values(array_filter($districts, fn ($row) => ! is_array($row) || trim((string) ($row['district'] ?? '')) !== ''))]);
        }
        if ($this->has('sort_order') && $this->input('sort_order') === null) {
            $this->request->remove('sort_order');
        }
    }

    public function messages(): array
    {
        return [
            'districts.*.district.required' => 'Enter a district name.',
            'districts.max' => 'A zone can have at most 200 districts.',
        ];
    }

    /** @return list<array{district: string, metro_only: bool}> */
    protected function districtRows(): array
    {
        return array_map(
            fn (array $row) => ['district' => trim($row['district']), 'metro_only' => (bool) ($row['metro_only'] ?? false)],
            $this->validated('districts', []),
        );
    }
}
