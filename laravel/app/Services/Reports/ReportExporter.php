<?php

namespace App\Services\Reports;

use App\Enums\ReportExportStatus;
use App\Enums\ReportName;
use App\Exceptions\NotFound;
use App\Exceptions\RateLimited;
use App\Jobs\GenerateReportExport;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Asynchronous CSV export (spec 20, 11-security-hardening §11.4). The request only inserts a PENDING row and queues a
 * job; the job builds the file by calling the SAME ReportService methods the screen uses, so a download can never
 * disagree with what was shown. The file goes to the private disk and is released through a short-lived signed link that
 * only the requester's own session can use.
 */
final class ReportExporter
{
    private const PAGE_SIZE = 100;

    public function __construct(private readonly ReportService $reports) {}

    public function create(User $actor, ReportName $report, ReportRange $range): ReportExport
    {
        // A burst of export requests must not flood the queue: an admin may have a few unfinished exports at a time.
        $open = ReportExport::query()->where('requested_by', $actor->id)
            ->whereIn('status', [ReportExportStatus::PENDING->value, ReportExportStatus::PROCESSING->value])->count();
        if ($open >= (int) config('frabrilike.reports.max_open_exports', 3)) {
            throw new RateLimited('You already have exports being prepared. Wait for them to finish, then try again.', [], ['Retry-After' => '60']);
        }

        $export = ReportExport::query()->create([
            'requested_by' => $actor->id,
            'report' => $report,
            'range_from' => $range->from,
            'range_to' => $range->to,
            'status' => ReportExportStatus::PENDING,
        ]);

        GenerateReportExport::dispatch($export->id);

        return $export;
    }

    /** Owner-scoped: a colleague's export is indistinguishable from a missing one. */
    public function findForOwner(string $id, User $owner): ReportExport
    {
        return ReportExport::query()->whereKey($id)->where('requested_by', $owner->id)->first() ?? throw new NotFound('Export not found.');
    }

    /** @return array{id: string, status: string, downloadUrl?: string, expiresAt?: string, errorMessage?: string} */
    public function status(ReportExport $export): array
    {
        if ($export->status === ReportExportStatus::READY && $export->storage_path !== null) {
            $ttl = (int) config('frabrilike.reports.export_url_ttl_seconds', 300);

            return [
                'id' => $export->id,
                'status' => 'READY',
                'downloadUrl' => URL::temporarySignedRoute('admin.reports.exports.download', now()->addSeconds($ttl), ['id' => $export->id]),
                'expiresAt' => now()->addSeconds($ttl)->toIso8601String(),
            ];
        }

        if ($export->status === ReportExportStatus::FAILED) {
            return ['id' => $export->id, 'status' => 'FAILED', 'errorMessage' => $export->error_message ?? 'The export failed.'];
        }

        // PROCESSING is shown as PENDING: to the client both mean "not ready yet".
        return ['id' => $export->id, 'status' => 'PENDING'];
    }

    /** Builds one export. Failures are recorded on the row, never thrown (a retry loop would repeat the same failure). */
    public function process(string $id): void
    {
        // Atomic claim: only one worker can move a row from PENDING to PROCESSING.
        $claimed = ReportExport::query()->whereKey($id)->where('status', ReportExportStatus::PENDING->value)
            ->update(['status' => ReportExportStatus::PROCESSING->value, 'started_at' => now()]);
        if ($claimed === 0) {
            return;
        }

        $export = ReportExport::query()->findOrFail($id);
        try {
            $range = ReportRange::of($export->range_from->toDateString(), $export->range_to->toDateString());
            $csv = $this->toCsv($this->sections($export->report, $range));
            $path = "report-exports/{$export->requested_by}/{$export->id}.csv";
            if (! Storage::disk('private')->put($path, $csv)) {
                throw new \RuntimeException('The private disk refused the write.');
            }
            $export->forceFill(['status' => ReportExportStatus::READY, 'storage_path' => $path, 'completed_at' => now(), 'error_message' => null])->save();
        } catch (Throwable $e) {
            Log::error('Report export failed', ['export' => $id, 'exception' => $e::class, 'message' => $e->getMessage()]);
            $export->forceFill([
                'status' => ReportExportStatus::FAILED,
                'error_message' => 'The export could not be generated. Please try again.',
                'completed_at' => now(),
            ])->save();
        }
    }

    // ---- CSV --------------------------------------------------------------------------------------------------

    /** Strings starting with = + - @ tab or CR are prefixed so a spreadsheet cannot evaluate them as formulas. */
    public static function csvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $s = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        if (is_string($value) && preg_match('/^[=+\-@\t\r]/', $s) === 1) {
            $s = "'".$s;
        }

        return preg_match('/[",\r\n]/', $s) === 1 ? '"'.str_replace('"', '""', $s).'"' : $s;
    }

    /** @param list<array{headers: list<string>, rows: list<list<mixed>>}> $sections */
    public static function toCsv(array $sections): string
    {
        $blocks = [];
        foreach ($sections as $section) {
            $lines = [];
            foreach ([$section['headers'], ...$section['rows']] as $row) {
                $lines[] = implode(',', array_map([self::class, 'csvCell'], $row));
            }
            $blocks[] = implode("\r\n", $lines);
        }

        return implode("\r\n\r\n", $blocks)."\r\n";
    }

    /** @return list<array{headers: list<string>, rows: list<list<mixed>>}> */
    public function sections(ReportName $report, ReportRange $range): array
    {
        return match ($report) {
            ReportName::SALES_SUMMARY => [$this->keyValue($this->reports->salesSummary($range))],
            ReportName::SALES_TREND => [$this->table($this->reports->salesTrend($range, 'day')['points'], [
                'day', 'ordersPlaced', 'ordersConfirmed', 'ordersDelivered', 'ordersCancelled', 'ordersReturned',
                'grossSubtotal', 'totalDiscount', 'totalShipping', 'netRevenue', 'bkashOrders', 'codOrders', 'couponOrders',
            ])],
            ReportName::SALES_BY_PRODUCT, ReportName::PRODUCTS_PERFORMANCE => [$this->table(
                $this->allPages(fn (int $p) => $this->reports->salesByProduct($range, 'unitsSold', 'desc', $p, self::PAGE_SIZE)),
                ['productId', 'productName', 'unitsSold', 'revenue', 'orderCount'],
            )],
            ReportName::SALES_BY_CATEGORY => [$this->table(
                $this->allPages(fn (int $p) => $this->reports->salesByCategory($range, 'revenue', 'desc', $p, self::PAGE_SIZE)),
                ['categoryId', 'categoryName', 'unitsSold', 'revenue'],
            )],
            ReportName::PRODUCTS_STOCK => [$this->table(
                $this->allPages(fn (int $p) => $this->reports->productsStock('all', 'stockQuantity', 'asc', $p, self::PAGE_SIZE)),
                ['productId', 'productName', 'variantId', 'variantLabel', 'sku', 'stockQuantity', 'lowStockThreshold', 'stockState'],
            )],
            ReportName::ORDERS_SUMMARY => (function () use ($range) {
                $o = $this->reports->ordersSummary($range);

                return [
                    ['headers' => ['orderStatus', 'count'], 'rows' => $this->pairs($o['byStatus'])],
                    ['headers' => ['paymentMethod', 'count'], 'rows' => $this->pairs($o['byPaymentMethod'])],
                    ['headers' => ['metric', 'value'], 'rows' => [['failedShipments', $o['failedShipments']]]],
                ];
            })(),
            ReportName::PAYMENTS_SUMMARY => [$this->keyValue($this->reports->paymentsSummary($range))],
            ReportName::CUSTOMERS_SUMMARY => [$this->keyValue($this->reports->customersSummary($range))],
            ReportName::SHIPMENTS_SUMMARY => (function () use ($range) {
                $s = $this->reports->shipmentsSummary($range);

                return [
                    $this->table($s['byCourier'], ['courierCode', 'courierName', 'total', 'delivered', 'failedDelivery', 'returned', 'creationFailed', 'deliverySuccessRatePercent']),
                    ['headers' => ['shipmentStatus', 'count'], 'rows' => $this->pairs($s['byStatus'])],
                ];
            })(),
            ReportName::COUPONS_SUMMARY => (function () use ($range) {
                $c = $this->reports->couponsSummary($range);

                return [
                    $this->keyValue($c),
                    $this->table($c['topCoupons'], ['couponId', 'code', 'usageCount', 'usageLimit', 'totalDiscount', 'distinctCustomers']),
                ];
            })(),
        };
    }

    /** Scalar entries of a report, minus its range and meta. */
    private function keyValue(array $report): array
    {
        $rows = [];
        foreach ($report as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $rows[] = [$key, $value];
            }
        }

        return ['headers' => ['metric', 'value'], 'rows' => $rows];
    }

    /** @param list<string> $columns */
    private function table(array $rows, array $columns): array
    {
        return [
            'headers' => $columns,
            'rows' => array_map(fn (array $row) => array_map(fn (string $c) => $row[$c] ?? null, $columns), $rows),
        ];
    }

    private function pairs(array $map): array
    {
        return array_map(fn ($k, $v) => [$k, $v], array_keys($map), array_values($map));
    }

    /** Walks a paginated report page by page up to REPORT_EXPORT_MAX_ROWS. */
    private function allPages(callable $load): array
    {
        $cap = (int) config('frabrilike.reports.export_max_rows', 50000);
        $out = [];
        for ($page = 1; ; $page++) {
            $report = $load($page);
            array_push($out, ...$report['data']);
            if ($page >= $report['pagination']['totalPages'] || count($out) >= $cap) {
                break;
            }
        }

        return array_slice($out, 0, $cap);
    }
}
