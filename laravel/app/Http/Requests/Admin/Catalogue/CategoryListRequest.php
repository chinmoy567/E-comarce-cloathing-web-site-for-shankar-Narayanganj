<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Http\Requests\ListRequest;

/** Page and pageSize of the category tree. */
final class CategoryListRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }
}
