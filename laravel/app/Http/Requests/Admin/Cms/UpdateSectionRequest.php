<?php

namespace App\Http\Requests\Admin\Cms;

use App\Enums\SectionType;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Models\HomepageSection;

/** section_type is chosen once (§13.4): sending it here is refused with its own code, never ignored. */
final class UpdateSectionRequest extends SectionRequest
{
    private ?HomepageSection $existing = null;

    protected function existing(): HomepageSection
    {
        return $this->existing ??= HomepageSection::query()->find($this->route('section')) ?? throw new NotFound('Section not found.');
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('section_type')) {
            throw ValidationFailed::withCode('SECTION_TYPE_IMMUTABLE', 'The section type cannot be changed after the section is created.', [
                ['field' => 'section_type', 'message' => 'The section type cannot be changed after the section is created.'],
            ]);
        }
        $this->existing();
    }

    protected function sectionType(): SectionType
    {
        return $this->existing()->section_type;
    }

    protected function effectiveCampaignId(): ?string
    {
        return $this->has('campaign_id') ? ($this->input('campaign_id') ?: null) : $this->existing()->campaign_id;
    }

    protected function validatesConfig(): bool
    {
        return $this->has('content_config');
    }

    protected function stored(string $field): mixed
    {
        return $this->existing()->{$field};
    }

    protected function currentConfig(): array
    {
        return (array) $this->existing()->content_config;
    }
}
