<?php

namespace App\Http\Requests\Admin\Orders;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/** 5.21.3: resolve a delivered COD order whose cash was never collected. */
final class CodCollectionRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:order.update on the route
    }

    public function rules(): array
    {
        return [
            'outcome' => ['required', Rule::in(['COLLECTED', 'NOT_RECOVERABLE'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
