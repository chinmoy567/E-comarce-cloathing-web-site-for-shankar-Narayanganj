<?php

namespace App\Http\Requests\Customer;

use App\Enums\AreaUnitType;
use App\Enums\WardUnitType;
use App\Http\Requests\BaseFormRequest;
use App\Models\GeoDistrict;
use App\Models\GeoDivision;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** 02-customer 2.2: the delivery address. Upazila/Thana and Union/Ward are one field each plus a type. */
final class UpdateAddressRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'division' => ['required', 'string', 'max:100'],
            'district' => ['required', 'string', 'max:100'],
            'area_unit_type' => ['required', Rule::enum(AreaUnitType::class)],
            'area_unit_name' => ['required', 'string', 'max:150'],
            'ward_unit_type' => ['required', Rule::enum(WardUnitType::class)],
            'ward_unit_name' => ['required', 'string', 'max:150'],
            'detailed_address' => ['required', 'string', 'max:500'],
            'postal_code' => ['nullable', 'string', 'max:20'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        // The division must exist and the district must belong to it (official BBS list).
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->hasAny(['division', 'district'])) {
                return;
            }
            $division = GeoDivision::query()->where('name', $this->input('division'))->first();
            if ($division === null) {
                $validator->errors()->add('division', 'Choose a division from the list.');

                return;
            }
            if (! GeoDistrict::query()->where('division_id', $division->id)->where('name', $this->input('district'))->exists()) {
                $validator->errors()->add('district', 'Choose a district that belongs to the division.');
            }
        });
    }
}
