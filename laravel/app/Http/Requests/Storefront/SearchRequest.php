<?php

namespace App\Http\Requests\Storefront;

/** /search?q= (spec 07): 2-100 characters; the term is only ever bound as a LIKE parameter and echoed escaped. */
class SearchRequest extends ProductListRequest
{
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'between:2,100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'page_size' => ['nullable', 'integer', 'between:1,'.self::MAX_PAGE_SIZE],
        ];
    }

    public function messages(): array
    {
        return [
            'q.required' => 'Enter between 2 and 100 characters to search.',
            'q.between' => 'Enter between 2 and 100 characters to search.',
        ];
    }

    public function term(): string
    {
        return (string) $this->validated('q');
    }
}
