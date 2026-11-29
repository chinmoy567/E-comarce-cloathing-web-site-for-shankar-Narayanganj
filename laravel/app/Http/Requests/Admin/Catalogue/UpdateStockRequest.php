<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Http\Requests\BaseFormRequest;

/** Set the stock of a variant (needs inventory.manage). The reason is mandatory and audited. */
final class UpdateStockRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }

    public function rules(): array
    {
        return [
            'stock_quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
