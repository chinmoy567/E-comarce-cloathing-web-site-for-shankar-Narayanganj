<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\BaseFormRequest;

/** The complete ordered list of a product's image ids (never a delta). */
final class ReorderImagesRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:product.image.manage on the route
    }

    public function rules(): array
    {
        return [
            'image_ids' => ['required', 'array', 'min:1', 'max:50'],
            'image_ids.*' => ['required', 'uuid'],
        ];
    }

    /** @return list<string> */
    public function imageIds(): array
    {
        return array_values($this->validated('image_ids'));
    }
}
