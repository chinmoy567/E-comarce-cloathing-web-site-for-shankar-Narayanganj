<?php

namespace App\Http\Requests\Admin\Cms;

use App\Http\Requests\BaseFormRequest;

/** The complete ordered list of section ids (§13.12): one request, never one per row. */
final class ReorderSectionsRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // can:cms.manage on the route
    }

    public function rules(): array
    {
        return [
            'section_ids' => ['required', 'array', 'min:1', 'max:100'],
            'section_ids.*' => ['required', 'uuid', 'distinct'],
        ];
    }

    /** @return list<string> */
    public function sectionIds(): array
    {
        return array_values($this->validated('section_ids'));
    }
}
