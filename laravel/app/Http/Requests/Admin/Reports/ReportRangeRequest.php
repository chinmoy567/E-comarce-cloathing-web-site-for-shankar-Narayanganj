<?php

namespace App\Http\Requests\Admin\Reports;

use App\Exceptions\ValidationFailed;
use App\Http\Requests\BaseFormRequest;
use App\Services\Reports\ReportRange;
use Illuminate\Validation\Validator;

/**
 * The shared range contract of every report (spec 20): `from` and `to` are REQUIRED (nothing defaults to "all time",
 * which would be an unbounded scan), from <= to, and the span is capped at REPORT_MAX_RANGE_DAYS (RANGE_TOO_LARGE).
 * Unknown query keys are rejected (RejectsUnknownFields), so a report takes exactly what it declares.
 */
class ReportRangeRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:analytics.view on the route group
    }

    public function rules(): array
    {
        return ['from' => ['required', 'string', 'max:10'], 'to' => ['required', 'string', 'max:10']];
    }

    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            [$range, $error] = ReportRange::check($this->only(['from', 'to']));
            if ($range === null) {
                throw ValidationFailed::withCode($error['code'], $error['message'], [['field' => $error['field'], 'message' => $error['message']]]);
            }
        }];
    }

    public function range(): ReportRange
    {
        return ReportRange::of((string) $this->validated('from'), (string) $this->validated('to'));
    }
}
