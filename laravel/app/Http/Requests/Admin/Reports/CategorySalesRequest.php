<?php

namespace App\Http\Requests\Admin\Reports;

use App\Services\Reports\ReportService;

final class CategorySalesRequest extends ReportRangeRequest
{
    use ReportListParams;

    public function rules(): array
    {
        return parent::rules() + $this->listRules(array_keys(ReportService::CATEGORY_SORTS));
    }

    protected function defaultSort(): string
    {
        return 'revenue';
    }

    protected function defaultOrder(): string
    {
        return 'desc';
    }
}
