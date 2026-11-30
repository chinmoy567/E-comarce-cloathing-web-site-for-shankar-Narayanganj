<?php

namespace App\Http\Requests\Admin\Shipping;

use App\Http\Requests\ListRequest;

/** Page and page size of the shipping lists (unmatched districts, a zone's rate history). */
final class ShippingListRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:system.configure on the route
    }
}
