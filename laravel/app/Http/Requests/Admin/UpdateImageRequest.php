<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\BaseFormRequest;

/** Alt text of one product image. Empty clears it (a decorative image). */
final class UpdateImageRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:product.image.manage on the route
    }

    public function rules(): array
    {
        return [
            'alt_text' => ['present', 'nullable', 'string', 'max:255'],
        ];
    }
}
