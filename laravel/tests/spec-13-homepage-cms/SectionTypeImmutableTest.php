<?php

use App\Enums\SectionType;
use App\Models\HomepageSection;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 23 tests required #6 (model half; the Form Request half comes with the
| CMS admin in Step 20). Port of the schema part of legacy
| spec-13-homepage-cms/homepageSections.sectionTypeImmutable.test.ts: the
| PostgreSQL trigger is replaced by HomepageSection's updating guard (§4.4).
*/

uses(RefreshDatabase::class);

it('refuses to change section_type after creation', function () {
    $section = HomepageSection::factory()->create(['section_type' => SectionType::HERO]);

    $section->section_type = SectionType::PROMO_BANNER;

    expect(fn () => $section->save())->toThrow(LogicException::class, 'section_type is immutable');
    expect($section->fresh()->section_type)->toBe(SectionType::HERO);
});

it('refuses it through mass update on the model too', function () {
    $section = HomepageSection::factory()->create(['section_type' => SectionType::HERO]);

    expect(fn () => $section->update(['section_type' => SectionType::CUSTOM_CONTENT]))->toThrow(LogicException::class);
});

it('allows every other edit, including re-saving the same type', function () {
    $section = HomepageSection::factory()->create(['section_type' => SectionType::HERO, 'title' => 'Old']);

    $section->update(['title' => 'New', 'section_type' => SectionType::HERO]);

    expect($section->fresh()->title)->toBe('New');
});
