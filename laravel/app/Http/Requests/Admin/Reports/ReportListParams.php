<?php

namespace App\Http\Requests\Admin\Reports;

use Illuminate\Validation\Rule;

/** page, pageSize, sort and order for a list-shaped report. A sort key outside the allowlist is a 400, never SQL. */
trait ReportListParams
{
    /**
     * @param  list<string>  $sorts
     * @return array<string, array<int, mixed>>
     */
    protected function listRules(array $sorts): array
    {
        $max = (int) config('frabrilike.pagination.max_page_size', 100);

        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'pageSize' => ['sometimes', 'integer', 'min:1', "max:{$max}"],
            'sort' => ['sometimes', 'nullable', Rule::in($sorts)],
            'order' => ['sometimes', 'nullable', Rule::in(['asc', 'desc'])],
        ];
    }

    abstract protected function defaultSort(): string;

    abstract protected function defaultOrder(): string;

    public function sort(): string
    {
        return (string) ($this->validated('sort') ?: $this->defaultSort());
    }

    public function order(): string
    {
        return (string) ($this->validated('order') ?: $this->defaultOrder());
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
