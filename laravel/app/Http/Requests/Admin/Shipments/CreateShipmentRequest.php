<?php

namespace App\Http\Requests\Admin\Shipments;

use App\Http\Requests\BaseFormRequest;

/** POST .../shipment: the chosen courier code, nothing else (the amounts and address come from the order). */
final class CreateShipmentRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:shipment.create and can:courier.select on the route
    }

    public function rules(): array
    {
        // Couriers are registry rows, not an enum (§4.9): the service checks the code exists and is enabled.
        return ['courierCode' => ['required', 'string', 'regex:/^[A-Z][A-Z0-9_]{1,31}$/']];
    }
}
