<?php

namespace App\Http\Requests\Admin\Meta;

use App\Http\Requests\BaseFormRequest;

/**
 * POST /admin/settings/meta-tracking. Gated by can:system.configure on the route. Formats mirror the meta_pixels CHECK
 * constraints, so a bad value is a clear message here instead of a database error. The token is accepted on write only
 * and is never echoed back, flashed or logged.
 */
class StoreMetaPixelRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:80'],
            // Meta Pixel / dataset ids are numeric (currently 15 to 16 digits).
            'pixelId' => ['required', 'string', 'regex:/^[0-9]{8,20}$/'],
            // CAPI access tokens are long opaque strings without spaces (system-user tokens start with "EAA").
            'accessToken' => ['required', 'string', 'min:30', 'max:1024', 'regex:/^[A-Za-z0-9_|-]+$/'],
            'testEventCode' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'isEnabled' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'pixelId.regex' => 'Enter the numeric Pixel ID (8 to 20 digits) from Meta Events Manager.',
            'accessToken.min' => 'This does not look like a Conversions API access token.',
            'accessToken.regex' => 'The token must not contain spaces or symbols. Copy it again from Events Manager.',
            'testEventCode.regex' => 'Use letters and numbers only, for example TEST12345.',
        ];
    }

    /** The token must never travel back to the form after a failed validation. */
    protected $dontFlash = ['accessToken'];
}
