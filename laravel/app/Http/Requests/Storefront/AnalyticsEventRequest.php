<?php

namespace App\Http\Requests\Storefront;

use App\Enums\MetaEvent;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/analytics/event (08-analytics-meta 6.3, 6.4, 10-coupon 8.31). Public and same-origin.
 *
 * eventName excludes Purchase: it is server-initiated only, so a client cannot fire one at submission time. No value
 * field exists: every monetary value is recomputed on the server, and an unknown key (value, price, item_price, a token,
 * an email) is rejected rather than ignored (11-security 11.6). Contents carry ids and integer quantities only.
 */
final class AnalyticsEventRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'eventName' => ['required', 'string', Rule::in(MetaEvent::browserInitiated())],
            'eventId' => ['required', 'uuid'],
            'eventSourceUrl' => ['required', 'string', 'max:2048', 'url:http,https'],
            // present, not required: PageView sends an empty payload, which arrives as an empty array.
            'payload' => ['present', 'array'],
            'payload.contentIds' => ['sometimes', 'array', 'max:50'],
            'payload.contentIds.*' => ['string', 'min:1', 'max:100'],
            'payload.contents' => ['sometimes', 'array', 'max:50'],
            'payload.contents.*.id' => ['required', 'string', 'min:1', 'max:100'],
            'payload.contents.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'payload.searchString' => ['sometimes', 'string', 'max:200'],
            // Meta's own cookies, accepted as a fallback; the server reads the first-party cookies directly.
            'fbp' => ['sometimes', 'string', 'max:256', 'regex:/^fb\.[0-9]\.[0-9]+\.[0-9]+$/'],
            'fbc' => ['sometimes', 'string', 'max:256', 'regex:/^fb\.[0-9]\.[0-9]+\.[A-Za-z0-9_-]+$/'],
        ];
    }
}
