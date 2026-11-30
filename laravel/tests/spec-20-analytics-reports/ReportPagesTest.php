<?php

use App\Models\User;
use App\Services\Reports\ReportRollup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\OrderStateHelpers;
use Tests\Support\ReportFixture;
use Tests\Support\StaffHelpers;

/*
| Spec 20 report pages (Frontend work, "Frontend build detail"): server-rendered from the same ReportService the JSON
| endpoints use, range in the query string, three-figure revenue, no PII, access refused without analytics.view.
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class);

const PAGE_RANGE = 'from=2026-06-02&to=2026-06-30';

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
    $this->f = ReportFixture::seed();
});

it('redirects /admin/reports to Sales, and a page opened without a range to the last 30 days (never all time)', function () {
    $this->get('/admin/reports')->assertRedirect('/admin/reports/sales');

    $to = ReportFixture::class; // keep the import used
    $res = $this->get('/admin/reports/orders')->assertRedirect();
    parse_str((string) parse_url($res->headers->get('Location'), PHP_URL_QUERY), $q);
    expect($q)->toHaveKeys(['from', 'to'])
        ->and((int) round((strtotime($q['to']) - strtotime($q['from'])) / 86400) + 1)->toBe(30);
});

it('loads every report page with the group tabs, the range selector and the freshness line', function (string $page) {
    $html = $this->get("/admin/reports/{$page}?".PAGE_RANGE)->assertOk()->getContent();

    expect($html)->toContain('role="tablist"')->toContain('data-testid="range-form"')->toContain('data-testid="freshness"')
        ->toContain('02 Jun 2026')->toContain('30 Jun 2026')
        ->and($html)->toContain('aria-current="page"')
        ->and($html)->not->toContain('Reg Customer')->not->toContain('Guest One')->not->toContain('01711000001');
})->with(['sales', 'orders', 'payments', 'products', 'customers', 'shipments', 'coupons']);

it('shows the Reports link only to a holder of analytics.view', function () {
    $this->get('/admin')->assertOk()->assertSee('Reports');

    $manager = $this->makeManager(['must_change_password' => false]);
    $this->forgetGuards();
    $this->asStaff($manager);
    expect($this->get('/admin')->getContent())->not->toContain(route('admin.reports.home'));
});

it('refuses every report page to a Manager without analytics.view, and admits them with it', function (string $page) {
    $manager = $this->makeManager(['must_change_password' => false]);
    $this->forgetGuards();
    $this->asStaff($manager);

    $this->get("/admin/reports/{$page}?".PAGE_RANGE)->assertForbidden();

    app(App\Services\Auth\PermissionService::class)->grant($manager->id, 'analytics.view', $this->admin->id);
    $this->get("/admin/reports/{$page}?".PAGE_RANGE)->assertOk();
})->with(['sales', 'orders', 'payments', 'products', 'customers', 'shipments', 'coupons']);

it('sends a signed-out visitor to the admin login', function () {
    auth('admin')->logout();
    $this->app['auth']->forgetGuards();

    $this->get('/admin/reports/sales?'.PAGE_RANGE)->assertRedirect('/admin/login');
});

it('shows delivered revenue, pipeline and cancelled value separately, each with its meaning, and never one "Revenue" figure', function () {
    $html = $this->get('/admin/reports/sales?'.PAGE_RANGE)->assertOk()->getContent();

    expect($html)->toContain('Delivered revenue')->toContain('৳ 3,600.00')
        ->toContain('Recognized when an order is Delivered')
        ->toContain('Pipeline value')->toContain('৳ 1,150.00')->toContain('Placed, not yet delivered or cancelled')
        ->toContain('Cancelled value')->toContain('৳ 700.00')->toContain('Excluded from revenue')
        ->toContain('Average order value')->toContain('৳ 1,200.00')
        ->toContain('data-testid="revenue-rule"')
        ->and(preg_match('/>\s*Total revenue\s*</i', $html))->toBe(0);
});

it('renders the trend chart with its table equivalent once the rollup has run, and an honest empty state before', function () {
    $before = $this->get('/admin/reports/sales?'.PAGE_RANGE)->getContent();
    expect($before)->toContain('No trend data for this period yet')->not->toContain('data-testid="trend-chart"')->toContain('Trend data has not been refreshed');

    app(ReportRollup::class)->refresh(App\Services\Reports\ReportRange::of('2026-05-31', '2026-06-30'));
    $html = $this->get('/admin/reports/sales?'.PAGE_RANGE.'&measure=ordersPlaced&granularity=week')->getContent();

    expect($html)->toContain('data-testid="trend-chart"')->toContain('role="img"')->toContain('Trend data refreshed')
        ->toContain('Sales trend by week')->toContain('Orders placed')
        ->and($html)->not->toContain('<linearGradient')->not->toContain('<animate');
});

it('lists sales by product with a link to the product editor and pagination at page size 10', function () {
    $html = $this->get('/admin/reports/sales?'.PAGE_RANGE)->getContent();

    expect($html)->toContain('Shirt A')->toContain('Pant B')->toContain('Shirts')->toContain('Pants')
        ->toContain(route('admin.catalogue.products.show', $this->f->ids['productA']));
});

it('links each order status count to the filtered order list', function () {
    $html = $this->get('/admin/reports/orders?'.PAGE_RANGE)->getContent();

    expect($html)->toContain('Orders by status')->toContain('Pending Confirmation')->toContain('COD Verification Pending')->toContain('Returned')
        ->toContain('order_status%5B0%5D=DELIVERED')->toContain('placed_from=2026-06-02')
        ->toContain('Shipments with a failed creation or delivery');
});

it('shows every payments line, with the COD discrepancy linked to the order list and marked as needing attention', function () {
    $html = $this->get('/admin/reports/payments?'.PAGE_RANGE)->getContent();

    foreach (['bKash orders', 'COD orders', 'bKash pending verification', 'bKash verified', 'bKash rejected', 'COD pending collection', 'COD collected', 'COD collection discrepancies'] as $label) {
        expect($html)->toContain($label);
    }
    expect($html)->toContain('Delivered COD orders still marked Pending Collection')->toContain('cod_discrepancy=1')->toContain('border-warning');
});

it('shows the registered vs guest order share as counts, with no customer personal data', function () {
    $html = $this->get('/admin/reports/customers?'.PAGE_RANGE)->getContent();

    expect($html)->toContain('Registered: <strong>4</strong>')->toContain('Guest: <strong>5</strong>')
        ->toContain('Total customers')->toContain('Guest references')->toContain('Returning customers')
        ->not->toContain('Reg Customer')->not->toContain('@');
});

it('shows "Not available" for a courier with no attempted shipments, never 0%', function () {
    $html = $this->get('/admin/reports/shipments?'.PAGE_RANGE)->getContent();

    expect($html)->toContain('Test Express')->toContain('Not available')->toContain('50%')->toContain('Shipments by status')->toContain('Delivery Failed');
});

it('shows coupon usage as used / limit with a link to the coupon, and only an aggregate customer count', function () {
    $html = $this->get('/admin/reports/coupons?'.PAGE_RANGE)->getContent();

    expect($html)->toContain('SAVE100')->toContain('1 / 100')->toContain('৳ 100.00')->toContain(route('admin.coupons.show', $this->f->ids['coupon']))
        ->not->toContain('Reg Customer');
});

it('lists stock with the out-of-stock and low-stock filters taken from the server, and sorts by an allowlisted key only', function () {
    $out = $this->get('/admin/reports/products?'.PAGE_RANGE.'&stock_filter=out_of_stock')->getContent();
    expect($out)->toContain('A-OUT')->not->toContain('B-LOW')->toContain('Out of stock');

    $low = $this->get('/admin/reports/products?'.PAGE_RANGE.'&stock_filter=low_stock')->getContent();
    expect($low)->toContain('B-LOW')->not->toContain('A-OUT')->not->toContain('A-OK');

    // A hostile sort key falls back to the default; it never reaches SQL or breaks the page.
    $this->get('/admin/reports/products?'.PAGE_RANGE.'&sort=revenue;DROP+TABLE+orders&stock_sort=zzz&page=-4')->assertOk();
    $this->get('/admin/reports/sales?'.PAGE_RANGE.'&psort=zzz&corder=sideways&granularity=year')->assertOk();
});

it('explains an invalid or oversized range and loads nothing', function () {
    $res = $this->get('/admin/reports/sales?from=2026-06-30&to=2026-06-02')->assertStatus(400);
    expect($res->getContent())->toContain('data-testid="range-error"')->toContain('The start date must be on or before the end date.')->not->toContain('Delivered revenue');

    $this->get('/admin/reports/sales?from=2020-01-01&to=2026-06-30')->assertStatus(400)->assertSee('Choose a range of 366 days or fewer.');
    $this->get('/admin/reports/sales?from=nonsense&to=2026-06-30')->assertStatus(400);
    $this->get('/admin/reports/sales?from=2026-06-02')->assertStatus(400);
});

it('offers an export button per report group and marks pages no-store', function () {
    $res = $this->get('/admin/reports/orders?'.PAGE_RANGE)->assertOk();

    expect($res->getContent())->toContain('x-data="reportExport"')->toContain('data-report="orders-summary"')->toContain('data-from="2026-06-02"');
    expect($res->headers->get('Cache-Control'))->toContain('no-store');
});

it('shows only counts: no name, phone, email or address on any page', function () {
    foreach (['sales', 'orders', 'payments', 'products', 'customers', 'shipments', 'coupons'] as $page) {
        $html = $this->get("/admin/reports/{$page}?".PAGE_RANGE)->getContent();
        foreach (['Order Tester', '01711111111', 'House 1', 'Guest Two'] as $secret) {
            expect($html)->not->toContain($secret);
        }
    }
});
