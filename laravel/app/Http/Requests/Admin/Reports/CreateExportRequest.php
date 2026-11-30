<?php

namespace App\Http\Requests\Admin\Reports;

use App\Enums\ReportName;
use Illuminate\Validation\Rule;

final class CreateExportRequest extends ReportRangeRequest
{
    public function rules(): array
    {
        return parent::rules() + ['report' => ['required', 'string', Rule::enum(ReportName::class)]];
    }

    public function report(): ReportName
    {
        return ReportName::from((string) $this->validated('report'));
    }
}
