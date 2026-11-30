<?php

namespace App\Http\Requests\Admin\Orders;

use App\Http\Requests\BaseFormRequest;
use App\Services\Orders\AdminOrderService;
use Illuminate\Validation\Rule;

/** 03-payment-order 3.4 / 5.21.2: a rejection carries a reason code and always free text. The state machine enforces the text. */
final class RejectPaymentRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:payment.reject on the route
    }

    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:500'],
            'reasonCode' => ['nullable', Rule::in(array_keys(AdminOrderService::REJECTION_REASONS))],
        ];
    }
}
