<?php

namespace App\Http\Requests\Admin\Shipments;

use App\Http\Requests\BaseFormRequest;

/** POST .../shipment/link: the consignment id exactly as the courier shows it. The service re-checks the format. */
final class LinkParcelRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:shipment.retry on the route
    }

    public function rules(): array
    {
        return ['courierOrderId' => ['required', 'string', 'min:4', 'max:64']];
    }
}
