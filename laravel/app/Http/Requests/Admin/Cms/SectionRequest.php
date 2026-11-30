<?php

namespace App\Http\Requests\Admin\Cms;

use App\Enums\CmsStatus;
use App\Enums\SectionType;
use App\Exceptions\ValidationFailed;
use App\Http\Requests\BaseFormRequest;
use App\Rules\StorefrontOrHttpsUrl;
use App\Services\Cms\ContentConfigRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The homepage section form (13-homepage-cms §13.4, §13.13). content_config is validated against the fixed
 * schema of the section type and unknown keys are refused; links go through StorefrontOrHttpsUrl; times are
 * typed in Asia/Dhaka and stored in UTC. The gate is can:cms.manage on the route.
 */
abstract class SectionRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return true; // gated by can:cms.manage on the route
    }

    /** The section type: from the body on create, from the stored section on update. */
    abstract protected function sectionType(): SectionType;

    /** The campaign the section will have once this request is applied. */
    abstract protected function effectiveCampaignId(): ?string;

    /** Create always validates a content_config; an update validates it only when it is sent. */
    abstract protected function validatesConfig(): bool;

    public function rules(): array
    {
        $url = ['nullable', 'string', 'max:2000', new StorefrontOrHttpsUrl];
        $rules = [
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', Rule::enum(CmsStatus::class)],
            'cta_label' => ['sometimes', 'nullable', 'string', 'max:100'],
            'cta_url' => ['sometimes', ...$url],
            'secondary_cta_label' => ['sometimes', 'nullable', 'string', 'max:100'],
            'secondary_cta_url' => ['sometimes', ...$url],
            'desktop_image_url' => ['sometimes', ...$url],
            'mobile_image_url' => ['sometimes', ...$url],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after:starts_at'],
            'campaign_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('campaigns', 'id')],
            'content_config' => ['sometimes', 'array'],
        ];

        return $rules + ($this->validatesConfig() ? ContentConfigRules::for($this->sectionType()) : []);
    }

    public function messages(): array
    {
        return [
            'ends_at.after' => 'The end must be after the start.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            // A button needs both its label and its link (§13.4). An update that sends only one half is checked against the stored other half.
            foreach ([['cta_label', 'cta_url'], ['secondary_cta_label', 'secondary_cta_url']] as [$label, $link]) {
                if (! $this->has($label) && ! $this->has($link)) {
                    continue;
                }
                $hasLabel = filled($this->has($label) ? $this->input($label) : $this->stored($label));
                $hasLink = filled($this->has($link) ? $this->input($link) : $this->stored($link));
                if ($hasLabel && ! $hasLink) {
                    $validator->errors()->add($link, 'Add the link this button goes to.');
                } elseif ($hasLink && ! $hasLabel) {
                    $validator->errors()->add($label, 'Add a label for this link.');
                }
            }

            $config = (array) ($this->input('content_config') ?? $this->currentConfig());
            foreach (ContentConfigRules::crossChecks($this->sectionType(), $config, $this->effectiveCampaignId()) as $field => $message) {
                $validator->errors()->add($field, $message);
            }
        });
    }

    /** A stored column an update falls back to when the request does not send it. */
    protected function stored(string $field): mixed
    {
        return null;
    }

    /** The stored config an update falls back to when it does not send one. @return array<string, mixed> */
    protected function currentConfig(): array
    {
        return [];
    }

    /** §13.13: a bad link answers with its own code (INVALID_URL) on the JSON surface; forms show the field error. */
    protected function failedValidation(ValidatorContract $validator): void
    {
        $bad = array_values(array_intersect(['cta_url', 'secondary_cta_url', 'desktop_image_url', 'mobile_image_url'], array_keys($validator->errors()->messages())));
        if ($this->expectsJson() && $bad !== []) {
            throw ValidationFailed::withCode('INVALID_URL', 'The link is not allowed.', array_map(
                fn ($field) => ['field' => $field, 'message' => $validator->errors()->first($field)], $bad,
            ));
        }

        parent::failedValidation($validator);
    }

    /** @return array<string, mixed> validated data, times converted from Asia/Dhaka to UTC */
    public function sectionData(): array
    {
        $data = $this->validated();
        foreach (['starts_at', 'ends_at'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $data[$field] === null ? null
                    : CarbonImmutable::parse($data[$field], config('site.timezone', 'Asia/Dhaka'))->utc();
            }
        }

        return $data;
    }
}
