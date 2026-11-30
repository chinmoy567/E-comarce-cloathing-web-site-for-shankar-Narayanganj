<?php

use App\Enums\CmsStatus;
use App\Models\Campaign;
use App\Models\HomepageSection;
use App\Services\Cms\Visibility;
use Carbon\CarbonImmutable;

/*
| Spec 17 tests required #1 (13-homepage-cms §13.7a, §13.10): one test per case of the server-evaluated schedule, with the
| computed label asserted next to visibility. Port of the legacy visibility.unit.test.ts. Pure: no database.
*/

function at(string $when): CarbonImmutable
{
    return CarbonImmutable::parse($when, 'UTC');
}

function sectionWith(CmsStatus $status, ?string $starts = null, ?string $ends = null): HomepageSection
{
    return new HomepageSection(['status' => $status, 'starts_at' => $starts ? at($starts) : null, 'ends_at' => $ends ? at($ends) : null]);
}

$now = at('2026-12-10 12:00:00');

it('never shows a DRAFT, whatever its dates', function () use ($now) {
    expect(Visibility::compute(sectionWith(CmsStatus::DRAFT, '2026-12-01 00:00:00', '2026-12-31 00:00:00'), $now))
        ->toBe(['visible' => false, 'displayStatus' => 'DRAFT']);
});

it('never shows a DISABLED section, even inside its window (it overrides the schedule)', function () use ($now) {
    expect(Visibility::compute(sectionWith(CmsStatus::DISABLED, '2026-12-01 00:00:00', '2026-12-31 00:00:00'), $now))
        ->toBe(['visible' => false, 'displayStatus' => 'DISABLED']);
});

it('labels an ACTIVE section before starts_at as SCHEDULED and hidden', function () use ($now) {
    expect(Visibility::compute(sectionWith(CmsStatus::ACTIVE, '2026-12-20 00:00:00'), $now))
        ->toBe(['visible' => false, 'displayStatus' => 'SCHEDULED']);
});

it('labels an ACTIVE section after ends_at as EXPIRED and hidden', function () use ($now) {
    expect(Visibility::compute(sectionWith(CmsStatus::ACTIVE, null, '2026-12-05 00:00:00'), $now))
        ->toBe(['visible' => false, 'displayStatus' => 'EXPIRED']);
});

it('shows an ACTIVE section inside its window, and one with no window at all', function () use ($now) {
    expect(Visibility::compute(sectionWith(CmsStatus::ACTIVE, '2026-12-01 00:00:00', '2026-12-31 00:00:00'), $now))
        ->toBe(['visible' => true, 'displayStatus' => 'ACTIVE']);
    expect(Visibility::compute(sectionWith(CmsStatus::ACTIVE), $now))->toBe(['visible' => true, 'displayStatus' => 'ACTIVE']);
});

it('treats the boundaries as inside the window (now equal to starts_at or ends_at)', function () use ($now) {
    expect(Visibility::compute(sectionWith(CmsStatus::ACTIVE, '2026-12-10 12:00:00'), $now)['visible'])->toBeTrue();
    expect(Visibility::compute(sectionWith(CmsStatus::ACTIVE, null, '2026-12-10 12:00:00'), $now)['visible'])->toBeTrue();
});

it('computes a campaign exactly like a section', function () use ($now) {
    $campaign = fn (CmsStatus $s, ?string $a = null, ?string $b = null) => new Campaign(['status' => $s, 'starts_at' => $a ? at($a) : null, 'ends_at' => $b ? at($b) : null]);

    expect(Visibility::compute($campaign(CmsStatus::ACTIVE, '2026-12-20 00:00:00'), $now)['displayStatus'])->toBe('SCHEDULED')
        ->and(Visibility::compute($campaign(CmsStatus::ACTIVE, null, '2026-12-01 00:00:00'), $now)['displayStatus'])->toBe('EXPIRED')
        ->and(Visibility::compute($campaign(CmsStatus::DISABLED), $now)['displayStatus'])->toBe('DISABLED')
        ->and(Visibility::compute($campaign(CmsStatus::ACTIVE), $now)['visible'])->toBeTrue();
});

it('hides a section whose campaign is not visible, in every non-visible state, and shows it when both are live', function () use ($now) {
    $section = new HomepageSection(['status' => CmsStatus::ACTIVE, 'campaign_id' => 'c1']);
    $make = fn (CmsStatus $s, ?string $a = null, ?string $b = null) => new Campaign(['status' => $s, 'starts_at' => $a ? at($a) : null, 'ends_at' => $b ? at($b) : null]);

    expect(Visibility::forSection($section, $make(CmsStatus::DRAFT), $now))->toBe(['visible' => false, 'displayStatus' => 'DRAFT'])
        ->and(Visibility::forSection($section, $make(CmsStatus::DISABLED), $now)['visible'])->toBeFalse()
        ->and(Visibility::forSection($section, $make(CmsStatus::ACTIVE, '2026-12-20 00:00:00'), $now)['displayStatus'])->toBe('SCHEDULED')
        ->and(Visibility::forSection($section, $make(CmsStatus::ACTIVE, null, '2026-12-01 00:00:00'), $now)['displayStatus'])->toBe('EXPIRED')
        ->and(Visibility::forSection($section, $make(CmsStatus::ACTIVE), $now)['visible'])->toBeTrue();
});
