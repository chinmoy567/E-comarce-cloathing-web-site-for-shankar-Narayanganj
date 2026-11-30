<?php

namespace App\Http\Requests\Storefront;

use App\Http\Requests\BaseFormRequest;

/**
 * POST /api/orders/{orderNumber}/payment-submission (spec 11). The phone number is the proof of ownership for a
 * caller with no session; at least one of Transaction ID and screenshot is required (03-payment-order 3.1).
 */
final class PaymentSubmissionRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phone_number' => ['required', 'string', 'max:30'],
            'transaction_id' => ['nullable', 'required_without:screenshot', 'string', 'max:64', 'regex:/^[A-Za-z0-9]{6,64}$/'],
            // The type and content are checked again from the file's bytes by the storage service.
            'screenshot' => ['nullable', 'required_without:transaction_id', 'file', 'max:5120'],
        ];
    }

    public function messages(): array
    {
        return [
            'transaction_id.regex' => 'Enter the Transaction ID exactly as shown in your bKash message (letters and numbers only).',
            'transaction_id.required_without' => 'Enter the Transaction ID or upload a screenshot.',
            'screenshot.required_without' => 'Enter the Transaction ID or upload a screenshot.',
        ];
    }
}
