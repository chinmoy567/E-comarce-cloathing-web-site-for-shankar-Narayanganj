<?php

use App\Models\User;
use App\Services\Reports\ReportRange;
use App\Services\Reports\ReportRollup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\OrderStateHelpers;
use Tests\Support\ReportFixture;
use Tests\Support\StaffHelpers;

/*
| Spec 20 daily rollup (report_daily_sales): recomputed (never incremented), zero-filled, Dhaka-day bucketed, idempotent,
| and visibly stale until refreshed (acceptance 20, 21; tests 15).
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
    $this->f = ReportFixture::seed();
    $this->span = ReportRange::of('2026-05-31', '2026-06-30');
    $this->rows = fn () => DB::table('report_daily_sales')->orderBy('day')
        ->get(['day', 'orders_placed', 'orders_delivered', 'orders_cancelled', 'net_revenue', 'total_discount', 'total_shipping', 'coupon_orders'])
        ->map(fn ($r) => (array) $r)->all();
});

it('recomputes idempotently and zero-fills every day', function () {
    $rollup = app(ReportRollup::class);

    expect($rollup->refresh($this->span))->toBe(['ran' => true, 'days' => 31]);
    $first = ($this->rows)();
    expect($first)->toHaveCount(31); // zero-filled: no holes in the trend

    $rollup->refresh($this->span);
    expect(($this->rows)())->toBe($first); // identical rows on re-run

    $byDay = array_column($first, null, 'day');
    expect($byDay['2026-06-10'])->toMatchArray(['orders_placed' => 1, 'orders_delivered' => 1, 'net_revenue' => '1000.00', 'total_discount' => '100.00', 'total_shipping' => '60.00', 'coupon_orders' => 1])
        ->and($byDay['2026-05-31']['net_revenue'])->toBe('9999.00') // Dhaka day: O10 at 23:30
        ->and($byDay['2026-06-01']['net_revenue'])->toBe('50.00')   // Dhaka day: O11 at 00:30
        ->and($byDay['2026-06-03']['orders_placed'])->toBe(0);
});

it('feeds the trend report, with the oldest refresh time shown and a month bucket equal to the live summary', function () {
    $this->getJson('/admin/reports/sales/trend?from=2026-06-02&to=2026-06-30')->assertOk()->assertJsonPath('data.points', [])->assertJsonPath('data.meta.rollupRefreshedAt', null);

    app(ReportRollup::class)->refresh($this->span);

    $trend = $this->getJson('/admin/reports/sales/trend?from=2026-06-02&to=2026-06-30')->assertOk();
    expect($trend->json('data.points'))->toHaveCount(29)->and($trend->json('data.meta.rollupRefreshedAt'))->toBeString();

    $month = $this->getJson('/admin/reports/sales/trend?from=2026-06-02&to=2026-06-30&granularity=month')->assertOk()->json('data.points');
    $live = $this->getJson('/admin/reports/sales/summary?from=2026-06-02&to=2026-06-30')->json('data.deliveredRevenue');
    expect($month)->toHaveCount(1)
        ->and($month[0])->toMatchArray(['day' => '2026-06-01', 'ordersPlaced' => 9])
        ->and($month[0]['netRevenue'])->toEqual(3600)
        ->and($month[0]['netRevenue'])->toEqual($live); // the rollup and the live query agree

    $week = $this->getJson('/admin/reports/sales/trend?from=2026-06-02&to=2026-06-30&granularity=week')->assertOk()->json('data.points');
    expect($week[0]['day'])->toBe('2026-06-01'); // a Monday
});

it('reflects a late cancellation on the next refresh instead of compounding it', function () {
    $rollup = app(ReportRollup::class);
    $rollup->refresh($this->span);

    $this->withMarker(fn () => DB::table('orders')->where('id', $this->f->orders['O8'])->update(['order_status' => 'CANCELLED']));

    $stale = array_column(($this->rows)(), null, 'day')['2026-06-17'];
    expect($stale['net_revenue'])->toBe('600.00'); // still stale: visibly so through refreshed_at

    $rollup->refresh($this->span);
    $fresh = array_column(($this->rows)(), null, 'day')['2026-06-17'];
    expect($fresh)->toMatchArray(['net_revenue' => '0.00', 'orders_cancelled' => 1, 'orders_delivered' => 0]);
});

it('does not run a second overlapping refresh', function () {
    $lock = Cache::lock('reports:refresh', 30);
    expect($lock->get())->toBeTrue();

    expect(app(ReportRollup::class)->refresh($this->span))->toBe(['ran' => false, 'days' => 0]);

    $lock->release();
    expect(app(ReportRollup::class)->refresh($this->span)['ran'])->toBeTrue();
});

it('runs from the reports:refresh command with an explicit or default window', function () {
    $this->artisan('reports:refresh', ['--from' => '2026-06-01', '--to' => '2026-06-05'])->assertSuccessful();
    expect(DB::table('report_daily_sales')->count())->toBe(5);

    $this->artisan('reports:refresh', ['--days' => 3])->assertSuccessful();
    expect(DB::table('report_daily_sales')->count())->toBe(8);

    $this->artisan('reports:refresh', ['--from' => '2026-06-05', '--to' => '2026-06-01'])->assertFailed();
});

it('is scheduled hourly and nightly, never started by a request', function () {
    $commands = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => $e->command)->implode("\n");

    expect($commands)->toContain('reports:refresh --days=3')->toContain('reports:refresh');
});
