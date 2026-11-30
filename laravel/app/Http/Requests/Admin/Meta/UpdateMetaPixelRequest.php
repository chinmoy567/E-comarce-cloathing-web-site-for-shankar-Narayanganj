<?php

namespace App\Http\Requests\Admin\Meta;

/**
 * PATCH /admin/settings/meta-tracking/{pixel}. Every field is optional; leaving accessToken out (or empty) keeps the
 * saved token.
 */
final class UpdateMetaPixelRequest extends StoreMetaPixelRequest
{
    public function rules(): array
    {
        return [
            'label' => ['sometimes', 'string', 'max:80'],
            'pixelId' => ['sometimes', 'string', 'regex:/^[0-9]{8,20}$/'],
            'accessToken' => ['sometimes', 'nullable', 'string', 'min:30', 'max:1024', 'regex:/^[A-Za-z0-9_|-]+$/'],
            'testEventCode' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'isEnabled' => ['sometimes', 'boolean'],
        ];
    }
}
