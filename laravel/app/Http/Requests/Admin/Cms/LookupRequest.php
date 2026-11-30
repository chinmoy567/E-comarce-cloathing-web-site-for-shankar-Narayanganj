<?php

namespace App\Http\Requests\Admin\Cms;

use App\Http\Requests\ListRequest;

/** Paginated picker lookups (spec 17 contract); a free-text q for products. */
final class LookupRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // can:cms.manage on the route
    }

    protected function filters(): array
    {
        return ['q' => ['sometimes', 'nullable', 'string', 'max:100']];
    }
}
