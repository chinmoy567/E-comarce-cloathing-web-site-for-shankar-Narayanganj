<?php

namespace App\Http\Requests\Storefront;

use App\Http\Requests\BaseFormRequest;

/** Add a product to the wishlist, named by its public slug (the safe projection carries no product id). */
final class WishlistItemRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // behind auth:customer on the route
    }

    public function rules(): array
    {
        return [
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9-]+$/'],
        ];
    }
}
