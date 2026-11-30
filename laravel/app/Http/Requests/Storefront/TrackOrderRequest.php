<?php

namespace App\Http\Requests\Storefront;

use App\Http\Requests\BaseFormRequest;

/**
 * POST /track-order (spec 15, 04-courier §4.16): format and length are checked before any database or courier lookup.
 * Public, so authorize() is true; the limiter is `track-order`, separate from the guest lookup's.
 */
final class TrackOrderRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tracking_id' => ['required', 'string', 'min:4', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }

    public function messages(): array
    {
        return ['tracking_id.*' => 'Enter a valid Order ID / Tracking ID.'];
    }
}
