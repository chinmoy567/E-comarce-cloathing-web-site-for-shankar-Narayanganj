<?php

namespace App\Http\Requests\Admin\Shipments;

use App\Http\Requests\BaseFormRequest;

/**
 * POST .../shipment/retry. The only optional field is the person's statement that they checked the courier's merchant
 * panel and found no parcel for this order, needed when the last attempt got no answer (04-courier §4.11).
 */
final class RetryShipmentRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:shipment.retry on the route
    }

    public function rules(): array
    {
        return ['confirmNoExistingParcel' => ['sometimes', 'boolean']];
    }

    public function confirmed(): bool
    {
        return (bool) $this->validated('confirmNoExistingParcel', false);
    }
}
