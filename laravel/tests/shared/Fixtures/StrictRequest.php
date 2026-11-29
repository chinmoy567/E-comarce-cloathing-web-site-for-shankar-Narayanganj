<?php

namespace Tests\shared\Fixtures;

use App\Http\Requests\BaseFormRequest;

class StrictRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'a' => 'required|string',
            'items' => 'sometimes|array',
            'items.*.id' => 'required_with:items|integer',
            'meta' => 'sometimes|array',
        ];
    }
}
