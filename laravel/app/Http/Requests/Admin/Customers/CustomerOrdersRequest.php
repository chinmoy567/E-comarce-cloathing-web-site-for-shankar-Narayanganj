<?php

namespace App\Http\Requests\Admin\Customers;

use App\Http\Requests\ListRequest;

/** Paging of one customer's order history. */
final class CustomerOrdersRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:customer.view on the route
    }
}
