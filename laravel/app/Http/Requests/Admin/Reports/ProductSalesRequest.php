<?php

namespace App\Http\Requests\Admin\Reports;

use App\Services\Reports\ReportService;
use Illuminate\Validation\Rule;

/** /sales/by-product and /products/performance: range, an allowlisted sort, and pagination (11-security-hardening §11.4, §11.6). */
final class ProductSalesRequest extends ReportRangeRequest
{
    use ReportListParams;

    public function rules(): array
    {
        return parent::rules() + $this->listRules(array_keys(ReportService::SALES_SORTS));
    }

    protected function defaultSort(): string
    {
        return 'unitsSold';
    }

    protected function defaultOrder(): string
    {
        return 'desc';
    }
}
