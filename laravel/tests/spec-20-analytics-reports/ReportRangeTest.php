<?php

use App\Services\Reports\ReportRange;
use App\Services\Reports\ReportRollup;

/*
| Spec 20 shared range contract (pure: no database). Ported from reports.unit.test.ts.
*/

it('counts range days inclusively', function () {
    expect(ReportRange::of('2026-06-01', '2026-06-01')->days())->toBe(1)
        ->and(ReportRange::of('2026-06-01', '2026-06-30')->days())->toBe(30);
});

it('requires from and to, and enforces from <= to and the span cap', function () {
    expect(ReportRange::check([])[0])->toBeNull()
        ->and(ReportRange::check(['from' => '2026-06-01'])[0])->toBeNull()
        ->and(ReportRange::check(['from' => '2026-06-02', 'to' => '2026-06-01'])[0])->toBeNull()
        ->and(ReportRange::check(['from' => '2026-06-01', 'to' => '2026-06-30'])[0])->toBeInstanceOf(ReportRange::class);

    [, $error] = ReportRange::check(['from' => '2025-01-01', 'to' => '2026-06-30']);
    expect($error['code'])->toBe('RANGE_TOO_LARGE')->and($error['message'])->toBe('Choose a range of 366 days or fewer.');
});

it('rejects impossible calendar dates and non-ISO formats', function () {
    expect(ReportRange::check(['from' => '2026-02-30', 'to' => '2026-03-01'])[0])->toBeNull()
        ->and(ReportRange::check(['from' => '06/02/2026', 'to' => '2026-06-30'])[0])->toBeNull()
        ->and(ReportRange::check(['from' => '2026-6-2', 'to' => '2026-06-30'])[0])->toBeNull();
});

it('turns Dhaka calendar days into the exact UTC window (UTC+6, no daylight saving)', function () {
    $r = ReportRange::of('2026-06-02', '2026-06-30');

    expect($r->startUtc()->format('Y-m-d H:i:s'))->toBe('2026-06-01 18:00:00')
        ->and($r->endUtc()->format('Y-m-d H:i:s'))->toBe('2026-06-30 18:00:00');
});

it('defaults the rollup window to 35 Dhaka days ending today', function () {
    expect(ReportRollup::defaultRange()->days())->toBe(35);
});

it('offers Dhaka presets', function () {
    $presets = ReportRange::presets();

    expect(array_keys($presets))->toBe(['Today', '7 days', '30 days', 'This month'])
        ->and($presets['Today']->days())->toBe(1)
        ->and($presets['7 days']->days())->toBe(7)
        ->and($presets['30 days']->days())->toBe(30)
        ->and($presets['Today']->to)->toBe(ReportRange::today());
});
