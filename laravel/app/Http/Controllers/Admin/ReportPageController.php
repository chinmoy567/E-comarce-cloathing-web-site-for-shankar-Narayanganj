<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ReportName;
use App\Http\Controllers\Controller;
use App\Services\Reports\ReportRange;
use App\Services\Reports\ReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The report pages (spec 20 Frontend). Server-rendered from ReportService (the same methods the JSON endpoints call), so
 * the page never computes a figure itself. The range lives in the query string (?from=&to=), and a page opened without
 * one is redirected to the last 30 days: no page ever defaults to "all time" (11-security-hardening §11.4).
 * can:analytics.view is on the route group; a 403 shows the access page.
 */
final class ReportPageController extends Controller
{
    private const DEFAULT_DAYS = 30;

    private const PAGE_SIZE = 10;

    /** The trend chart's selectable measures; the table beneath lists every field. */
    public const TREND_MEASURES = ['netRevenue' => 'Delivered revenue', 'ordersPlaced' => 'Orders placed', 'ordersDelivered' => 'Orders delivered', 'totalDiscount' => 'Discount given'];

    public function __construct(private readonly ReportService $reports) {}

    public function sales(Request $request): View|RedirectResponse|Response
    {
        return $this->page($request, 'sales', ReportName::SALES_SUMMARY, function (ReportRange $range) use ($request) {
            $granularity = $this->pick($request->query('granularity'), ReportService::GRANULARITIES, 'day');
            $productSort = $this->pick($request->query('psort'), array_keys(ReportService::SALES_SORTS), 'unitsSold');
            $productOrder = $this->pick($request->query('porder'), ['asc', 'desc'], 'desc');
            $categorySort = $this->pick($request->query('csort'), array_keys(ReportService::CATEGORY_SORTS), 'revenue');
            $categoryOrder = $this->pick($request->query('corder'), ['asc', 'desc'], 'desc');

            $products = $this->reports->salesByProduct($range, $productSort, $productOrder, $this->pageNumber($request, 'product_page'), self::PAGE_SIZE);
            $categories = $this->reports->salesByCategory($range, $categorySort, $categoryOrder, $this->pageNumber($request, 'category_page'), self::PAGE_SIZE);

            return [
                'summary' => $this->reports->salesSummary($range),
                'trend' => $this->reports->salesTrend($range, $granularity),
                'granularity' => $granularity,
                'measure' => $this->pick($request->query('measure'), array_keys(self::TREND_MEASURES), 'netRevenue'),
                'measures' => self::TREND_MEASURES,
                'products' => $products,
                'productPager' => $this->reports->paginator($products, 'product_page'),
                'productSort' => [$productSort, $productOrder],
                'categories' => $categories,
                'categoryPager' => $this->reports->paginator($categories, 'category_page'),
                'categorySort' => [$categorySort, $categoryOrder],
            ];
        }, showGranularity: true);
    }

    public function orders(Request $request): View|RedirectResponse|Response
    {
        return $this->page($request, 'orders', ReportName::ORDERS_SUMMARY, fn (ReportRange $range) => ['orders' => $this->reports->ordersSummary($range)]);
    }

    public function payments(Request $request): View|RedirectResponse|Response
    {
        return $this->page($request, 'payments', ReportName::PAYMENTS_SUMMARY, fn (ReportRange $range) => ['payments' => $this->reports->paymentsSummary($range)]);
    }

    public function products(Request $request): View|RedirectResponse|Response
    {
        return $this->page($request, 'products', ReportName::PRODUCTS_PERFORMANCE, function (ReportRange $range) use ($request) {
            $sort = $this->pick($request->query('sort'), array_keys(ReportService::SALES_SORTS), 'unitsSold');
            $order = $this->pick($request->query('order'), ['asc', 'desc'], 'desc');
            $filter = $this->pick($request->query('stock_filter'), ReportService::STOCK_FILTERS, 'all');
            $stockSort = $this->pick($request->query('stock_sort'), array_keys(ReportService::STOCK_SORTS), 'stockQuantity');
            $stockOrder = $this->pick($request->query('stock_order'), ['asc', 'desc'], 'asc');

            $performance = $this->reports->productsPerformance($range, $sort, $order, $this->pageNumber($request, 'page'), self::PAGE_SIZE);
            $stock = $this->reports->productsStock($filter, $stockSort, $stockOrder, $this->pageNumber($request, 'stock_page'), 20);

            return [
                'performance' => $performance,
                'performancePager' => $this->reports->paginator($performance, 'page'),
                'performanceSort' => [$sort, $order],
                'stock' => $stock,
                'stockPager' => $this->reports->paginator($stock, 'stock_page'),
                'stockFilter' => $filter,
                'stockSort' => [$stockSort, $stockOrder],
            ];
        });
    }

    public function customers(Request $request): View|RedirectResponse|Response
    {
        return $this->page($request, 'customers', ReportName::CUSTOMERS_SUMMARY, fn (ReportRange $range) => ['customers' => $this->reports->customersSummary($range)]);
    }

    public function shipments(Request $request): View|RedirectResponse|Response
    {
        return $this->page($request, 'shipments', ReportName::SHIPMENTS_SUMMARY, fn (ReportRange $range) => ['shipments' => $this->reports->shipmentsSummary($range)]);
    }

    public function coupons(Request $request): View|RedirectResponse|Response
    {
        return $this->page($request, 'coupons', ReportName::COUPONS_SUMMARY, fn (ReportRange $range) => ['coupons' => $this->reports->couponsSummary($range)]);
    }

    /**
     * @param  callable(ReportRange): array<string, mixed>  $build
     */
    private function page(Request $request, string $tab, ReportName $exportReport, callable $build, bool $showGranularity = false): View|RedirectResponse|Response
    {
        if ($request->query('from') === null && $request->query('to') === null) {
            return redirect()->route("admin.reports.{$tab}", array_merge($request->query(), ReportRange::lastDays(self::DEFAULT_DAYS)->toArray()));
        }

        [$range, $error] = ReportRange::check(['from' => $request->query('from'), 'to' => $request->query('to')]);

        $shared = [
            'tab' => $tab,
            'exportReport' => $exportReport,
            'showGranularity' => $showGranularity,
            'presets' => ReportRange::presets(),
            'maxRangeDays' => ReportRange::maxDays(),
        ];

        if ($range === null) {
            // The range is wrong, so nothing is queried: the page explains and the selector lets the person fix it.
            return response()->view('admin.reports.invalid', $shared + [
                'range' => ReportRange::lastDays(self::DEFAULT_DAYS),
                'rangeError' => $error['message'],
                'granularity' => 'day',
            ], 400);
        }

        return view("admin.reports.{$tab}", $shared + ['range' => $range, 'rangeError' => null, 'granularity' => $this->pick($request->query('granularity'), ReportService::GRANULARITIES, 'day')] + $build($range));
    }

    /** A query value restricted to an allowlist; anything else falls back to the default (it never reaches SQL). */
    private function pick(mixed $value, array $allowed, string $default): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $default;
    }

    private function pageNumber(Request $request, string $name): int
    {
        return max(1, min(100000, (int) $request->query($name, 1)));
    }
}
