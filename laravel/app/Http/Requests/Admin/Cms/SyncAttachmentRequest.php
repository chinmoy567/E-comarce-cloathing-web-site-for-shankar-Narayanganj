<?php

namespace App\Http\Requests\Admin\Cms;

use App\Http\Requests\BaseFormRequest;

/** A full ordered list of product ids or category ids; an empty or missing list clears the attachment. */
final class SyncAttachmentRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // can:cms.manage on the route
    }

    public function rules(): array
    {
        return [
            'product_ids' => ['sometimes', 'nullable', 'array', 'max:200'],
            'product_ids.*' => ['required', 'uuid', 'distinct'],
            'category_ids' => ['sometimes', 'nullable', 'array', 'max:200'],
            'category_ids.*' => ['required', 'uuid', 'distinct'],
        ];
    }

    /** @return list<string> */
    public function ids(string $key): array
    {
        return array_values((array) ($this->validated($key) ?? []));
    }
}
