<?php

namespace App\Http\Requests\Admin\Catalogue;

use App\Http\Requests\ListRequest;

/** Page and pageSize of the attribute list. */
final class AttributeListRequest extends ListRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:<permission> on the route
    }
}
