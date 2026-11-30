<?php

namespace App\Services\Cms;

use App\Models\Campaign;
use App\Models\HomepageSection;
use Carbon\CarbonImmutable;

/** The JSON shapes of the admin CMS endpoints (spec 17). Internal creator ids stay out of the response. */
final class CmsPresenter
{
    /** @return array<string, mixed> */
    public static function section(HomepageSection $s, CarbonImmutable $now): array
    {
        $state = Visibility::forSection($s, $s->campaign, $now);

        return [
            'id' => $s->id,
            'sectionType' => $s->section_type->value,
            'title' => $s->title,
            'subtitle' => $s->subtitle,
            'displayOrder' => $s->display_order,
            'status' => $s->status->value,
            'displayStatus' => $state['displayStatus'],
            'ctaLabel' => $s->cta_label,
            'ctaUrl' => $s->cta_url,
            'secondaryCtaLabel' => $s->secondary_cta_label,
            'secondaryCtaUrl' => $s->secondary_cta_url,
            'desktopImageUrl' => $s->desktop_image_url,
            'mobileImageUrl' => $s->mobile_image_url,
            'startsAt' => $s->starts_at?->toIso8601String(),
            'endsAt' => $s->ends_at?->toIso8601String(),
            'campaignId' => $s->campaign_id,
            'contentConfig' => $s->content_config ?? [],
            'createdAt' => $s->created_at?->toIso8601String(),
            'updatedAt' => $s->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function campaign(Campaign $c, CarbonImmutable $now): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'slug' => $c->slug,
            'description' => $c->description,
            'startsAt' => $c->starts_at?->toIso8601String(),
            'endsAt' => $c->ends_at?->toIso8601String(),
            'status' => $c->status->value,
            'displayStatus' => Visibility::compute($c, $now)['displayStatus'],
            'heroContent' => $c->hero_content,
            'visualTheme' => $c->visual_theme,
            'sections' => $c->relationLoaded('sections')
                ? $c->sections->map(fn ($s) => ['id' => $s->id, 'title' => $s->title])->values()->all()
                : [],
            'createdAt' => $c->created_at?->toIso8601String(),
            'updatedAt' => $c->updated_at?->toIso8601String(),
        ];
    }
}
