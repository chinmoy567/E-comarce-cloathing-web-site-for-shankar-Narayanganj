<?php

namespace App\Http\Requests\Admin\Orders;

use App\Http\Requests\BaseFormRequest;

/** A single free-text reason (cancellation). The state machine refuses an empty one with REASON_REQUIRED. */
final class ReasonRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by the route's can:<permission>
    }

    public function rules(): array
    {
        return ['reason' => ['nullable', 'string', 'max:500']];
    }
}
