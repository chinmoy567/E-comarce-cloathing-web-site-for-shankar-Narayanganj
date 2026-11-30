<?php

namespace App\Http\Requests\Admin\Cms;

use App\Enums\CmsStatus;
use App\Exceptions\ValidationFailed;
use App\Http\Requests\BaseFormRequest;
use App\Rules\StorefrontOrHttpsUrl;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Validation\Rule;

/**
 * The campaign form (13-homepage-cms §13.7). hero_content and visual_theme have fixed, typed shapes: an accent
 * from a bounded set and a banner treatment, never raw CSS or script (§13.13).
 */
abstract class CampaignRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:cms.manage on the route
    }

    /** The campaign being edited, or null on create. */
    protected function ignoreId(): ?string
    {
        return null;
    }

    public function rules(): array
    {
        $url = ['sometimes', 'nullable', 'string', 'max:2000', new StorefrontOrHttpsUrl];
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:150'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('campaigns', 'slug')->ignore($this->ignoreId())],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after:starts_at'],
            'status' => ['sometimes', Rule::enum(CmsStatus::class)],
            'hero_content' => ['sometimes', 'nullable', 'array'],
            'hero_content.title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'hero_content.subtitle' => ['sometimes', 'nullable', 'string', 'max:200'],
            'hero_content.ctaLabel' => ['sometimes', 'nullable', 'string', 'max:100'],
            'hero_content.ctaUrl' => $url,
            'hero_content.desktopImageUrl' => $url,
            'hero_content.mobileImageUrl' => $url,
            'visual_theme' => ['sometimes', 'nullable', 'array'],
            'visual_theme.accent' => ['sometimes', 'nullable', Rule::in(['PRIMARY', 'DARK', 'ACCENT'])],
            'visual_theme.treatment' => ['sometimes', 'nullable', Rule::in(['PLAIN', 'BORDERED'])],
        ];
    }

    public function messages(): array
    {
        return ['ends_at.after' => 'The end must be after the start.'];
    }

    protected function failedValidation(ValidatorContract $validator): void
    {
        $bad = array_values(array_filter(array_keys($validator->errors()->messages()), fn ($f) => str_ends_with($f, 'Url')));
        if ($this->expectsJson() && $bad !== []) {
            throw ValidationFailed::withCode('INVALID_URL', 'The link is not allowed.', array_map(
                fn ($field) => ['field' => $field, 'message' => $validator->errors()->first($field)], $bad,
            ));
        }

        parent::failedValidation($validator);
    }

    /** @return array<string, mixed> times converted from Asia/Dhaka to UTC; empty theme/hero parts dropped */
    public function campaignData(): array
    {
        $data = $this->validated();
        foreach (['starts_at', 'ends_at'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $data[$field] === null ? null
                    : CarbonImmutable::parse($data[$field], config('site.timezone', 'Asia/Dhaka'))->utc();
            }
        }
        foreach (['hero_content', 'visual_theme'] as $field) {
            if (array_key_exists($field, $data)) {
                $clean = array_filter((array) $data[$field], fn ($v) => $v !== null && $v !== '');
                $data[$field] = $clean === [] ? null : $clean;
            }
        }

        return $data;
    }
}
