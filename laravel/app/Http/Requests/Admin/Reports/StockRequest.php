<?php

namespace App\Http\Requests\Admin\Reports;

use App\Http\Requests\BaseFormRequest;
use App\Services\Reports\ReportService;
use Illuminate\Validation\Rule;

/** /products/stock: a point-in-time view of live inventory, so it takes no date range. */
final class StockRequest extends BaseFormRequest
{
    use ReportListParams;

    public function authorize(): bool
    {
        return true; // gated by can:analytics.view on the route group
    }

    public function rules(): array
    {
        return ['filter' => ['sometimes', 'nullable', Rule::in(ReportService::STOCK_FILTERS)]] + $this->listRules(array_keys(ReportService::STOCK_SORTS));
    }

    public function filter(): string
    {
        return (string) ($this->validated('filter') ?: 'all');
    }

    protected function defaultSort(): string
    {
        return 'stockQuantity';
    }

    protected function defaultOrder(): string
    {
        return 'asc';
    }
}
