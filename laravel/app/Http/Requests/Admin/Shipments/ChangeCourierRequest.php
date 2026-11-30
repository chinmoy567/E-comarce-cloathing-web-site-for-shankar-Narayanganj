<?php

namespace App\Http\Requests\Admin\Shipments;

use App\Http\Requests\BaseFormRequest;

/** POST .../shipment/change-courier: a different courier after a failed creation. */
final class ChangeCourierRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:shipment.courier.change and can:courier.select on the route
    }

    public function rules(): array
    {
        return [
            'courierCode' => ['required', 'string', 'regex:/^[A-Z][A-Z0-9_]{1,31}$/'],
            'confirmNoExistingParcel' => ['sometimes', 'boolean'],
        ];
    }

    public function confirmed(): bool
    {
        return (bool) $this->validated('confirmNoExistingParcel', false);
    }
}
