<?php

namespace App\Http\Requests;

/**
 * Base for every list endpoint/page (11-security-hardening.md §11.4: pagination is
 * mandatory). page >= 1 (default 1), pageSize 1-100 (default 20).
 * Subclasses add their own filters in filters().
 */
abstract class ListRequest extends BaseFormRequest
{
    public function rules(): array
    {
        $max = (int) config('frabrilike.pagination.max_page_size', 100);

        return array_merge([
            'page' => ['sometimes', 'integer', 'min:1'],
            'pageSize' => ['sometimes', 'integer', 'min:1', "max:{$max}"],
        ], $this->filters());
    }

    /** Extra filter rules for this list. */
    protected function filters(): array
    {
        return [];
    }

    public function page(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function pageSize(): int
    {
        return (int) ($this->validated('pageSize') ?? config('frabrilike.pagination.default_page_size', 20));
    }
}
