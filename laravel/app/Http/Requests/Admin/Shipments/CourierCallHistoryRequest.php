<?php

namespace App\Http\Requests\Admin\Shipments;

use App\Http\Requests\ListRequest;

/** GET .../shipment/requests: the paginated courier call history. */
final class CourierCallHistoryRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:shipment.view on the route
    }
}
