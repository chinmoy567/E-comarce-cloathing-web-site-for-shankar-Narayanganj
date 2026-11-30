<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Reports\CategorySalesRequest;
use App\Http\Requests\Admin\Reports\CreateExportRequest;
use App\Http\Requests\Admin\Reports\ProductSalesRequest;
use App\Http\Requests\Admin\Reports\ReportRangeRequest;
use App\Http\Requests\Admin\Reports\StockRequest;
use App\Http\Requests\Admin\Reports\TrendRequest;
use App\Services\Reports\ReportExporter;
use App\Services\Reports\ReportService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The report endpoints (spec 20). All are read-only and sit under can:analytics.view (06-rbac §5.18, Assigned for a
 * Manager). Each takes a required, bounded range (ReportRangeRequest); list-shaped reports are paginated. The
 * Blade pages in ReportPageController call the same ReportService methods, so the screen and the JSON never differ.
 */
final class ReportController extends Controller
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly ReportExporter $exports,
    ) {}

    public function config(): JsonResponse
    {
        return ApiResponse::ok($this->reports->config());
    }

    public function salesSummary(ReportRangeRequest $request): JsonResponse
    {
        return ApiResponse::ok($this->reports->salesSummary($request->range()));
    }

    public function salesTrend(TrendRequest $request): JsonResponse
    {
        return ApiResponse::ok($this->reports->salesTrend($request->range(), $request->granularity()));
    }

    public function salesByProduct(ProductSalesRequest $request): JsonResponse
    {
        return $this->list($this->reports->salesByProduct($request->range(), $request->sort(), $request->order(), $request->page(), $request->pageSize()));
    }

    public function salesByCategory(CategorySalesRequest $request): JsonResponse
    {
        return $this->list($this->reports->salesByCategory($request->range(), $request->sort(), $request->order(), $request->page(), $request->pageSize()));
    }

    public function ordersSummary(ReportRangeRequest $request): JsonResponse
    {
        return ApiResponse::ok($this->reports->ordersSummary($request->range()));
    }

    public function paymentsSummary(ReportRangeRequest $request): JsonResponse
    {
        return ApiResponse::ok($this->reports->paymentsSummary($request->range()));
    }

    public function productsPerformance(ProductSalesRequest $request): JsonResponse
    {
        return $this->list($this->reports->productsPerformance($request->range(), $request->sort(), $request->order(), $request->page(), $request->pageSize()));
    }

    public function productsStock(StockRequest $request): JsonResponse
    {
        return $this->list($this->reports->productsStock($request->filter(), $request->sort(), $request->order(), $request->page(), $request->pageSize()));
    }

    public function customersSummary(ReportRangeRequest $request): JsonResponse
    {
        return ApiResponse::ok($this->reports->customersSummary($request->range()));
    }

    public function shipmentsSummary(ReportRangeRequest $request): JsonResponse
    {
        return ApiResponse::ok($this->reports->shipmentsSummary($request->range()));
    }

    public function couponsSummary(ReportRangeRequest $request): JsonResponse
    {
        return ApiResponse::ok($this->reports->couponsSummary($request->range()));
    }

    /** POST /exports: 202 at once; the queue builds the file (11-security-hardening §11.4). */
    public function createExport(CreateExportRequest $request): JsonResponse
    {
        $export = $this->exports->create($request->user('admin'), $request->report(), $request->range());

        return ApiResponse::ok(['id' => $export->id, 'status' => 'PENDING'], 202);
    }

    /** GET /exports/{id}: owner-scoped (a colleague's id is a 404); a fresh signed link on every READY read. */
    public function showExport(Request $request, string $id): JsonResponse
    {
        return ApiResponse::ok($this->exports->status($this->exports->findForOwner($id, $request->user('admin'))));
    }

    /** The signed, expiring link target. The route also needs the requester's own admin session. */
    public function downloadExport(Request $request, string $id): StreamedResponse
    {
        $export = $this->exports->findForOwner($id, $request->user('admin'));
        abort_unless($export->storage_path !== null && Storage::disk('private')->exists($export->storage_path), 404);

        $name = sprintf('frabrilike-%s-%s-to-%s.csv', $export->report->value, $export->range_from->toDateString(), $export->range_to->toDateString());

        return Storage::disk('private')->download($export->storage_path, $name, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function list(array $report): JsonResponse
    {
        return new JsonResponse($report);
    }
}
