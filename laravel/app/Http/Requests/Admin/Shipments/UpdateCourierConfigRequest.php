<?php

namespace App\Http\Requests\Admin\Shipments;

use App\Http\Requests\BaseFormRequest;
use Closure;

/**
 * PATCH /admin/courier-config/{code}. Credentials are never accepted here: `config` only takes keys the adapter declares
 * in its schema, which holds no secrets (§4.8, §5.5, §11.9). The keys are checked in the service against that schema.
 */
final class UpdateCourierConfigRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:courier.manage on the route
    }

    public function rules(): array
    {
        return [
            'isEnabled' => ['sometimes', 'boolean'],
            'displayOrder' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'trackingUrlTemplate' => ['sometimes', 'nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value === null || $value === '') {
                    return;
                }
                if (! str_starts_with((string) $value, 'https://')) {
                    $fail('The tracking link must start with https://.');
                } elseif (substr_count((string) $value, '{trackingId}') !== 1) {
                    $fail('The tracking link must contain exactly one {trackingId} placeholder.');
                }
            }],
            'config' => ['sometimes', 'array'],
            'config.*' => ['nullable'],
        ];
    }

    protected function after(): array
    {
        return [
            function ($validator): void {
                if ($this->except(['_token', '_method']) === []) {
                    $validator->errors()->add('isEnabled', 'At least one field is required.');
                }
            },
        ];
    }

    /** @return array<string, mixed> only the fields that were sent, with an empty tracking link stored as NULL */
    public function changes(): array
    {
        $data = $this->validated();
        if (array_key_exists('trackingUrlTemplate', $data) && trim((string) $data['trackingUrlTemplate']) === '') {
            $data['trackingUrlTemplate'] = null;
        }

        return $data;
    }
}
