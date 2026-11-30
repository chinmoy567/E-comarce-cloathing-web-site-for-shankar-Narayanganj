<?php

namespace App\Http\Requests\Admin\Reports;

use App\Services\Reports\ReportService;
use Illuminate\Validation\Rule;

final class TrendRequest extends ReportRangeRequest
{
    public function rules(): array
    {
        return parent::rules() + ['granularity' => ['sometimes', 'nullable', Rule::in(ReportService::GRANULARITIES)]];
    }

    public function granularity(): string
    {
        return (string) ($this->validated('granularity') ?: 'day');
    }
}
