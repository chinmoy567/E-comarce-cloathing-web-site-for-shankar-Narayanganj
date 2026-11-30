<?php

namespace App\Http\Requests\Admin\Cms;

use App\Enums\SectionType;
use Illuminate\Validation\Rule;

final class StoreSectionRequest extends SectionRequest
{
    protected function sectionType(): SectionType
    {
        return SectionType::tryFrom((string) $this->input('section_type')) ?? SectionType::HERO;
    }

    protected function effectiveCampaignId(): ?string
    {
        return $this->input('campaign_id') ?: null;
    }

    protected function validatesConfig(): bool
    {
        return SectionType::tryFrom((string) $this->input('section_type')) !== null;
    }

    public function rules(): array
    {
        return ['section_type' => ['required', Rule::enum(SectionType::class)]] + parent::rules();
    }
}
