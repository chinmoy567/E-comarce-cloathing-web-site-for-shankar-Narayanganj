<?php

use App\Enums\CmsStatus;
use App\Models\HomepageSection;
use Database\Seeders\HomepageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/* Spec 17 assumption 7: the first homepage is ordinary section data, seeded once and never over what the client built. */

uses(RefreshDatabase::class);

it('seeds a published hero, category grid and featured list on an empty site', function () {
    $this->seed(HomepageSeeder::class);

    $rows = HomepageSection::query()->orderBy('display_order')->get();

    expect($rows->pluck('section_type.value')->all())->toBe(['HERO', 'CATEGORY_GRID', 'PRODUCT_CAROUSEL'])
        ->and($rows->every(fn ($s) => $s->status === CmsStatus::ACTIVE))->toBeTrue();
    $this->get('/')->assertOk()->assertSee('Welcome to Frabrilike');
});

it('does nothing when any section already exists, so it can be run twice', function () {
    HomepageSection::factory()->create(['title' => 'Mine']);

    $this->seed(HomepageSeeder::class);
    $this->seed(HomepageSeeder::class);

    expect(HomepageSection::query()->count())->toBe(1);
});
