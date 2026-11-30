<?php

namespace App\Jobs;

use App\Services\Reports\ReportExporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Builds one report CSV on the database queue (spec 20, 11-security-hardening 11.4). The cron-driven queue:work run picks
 * it up within a minute. It never retries: ReportExporter records a failure on the export row, and a retry would only
 * repeat it. The job carries only the export id, never report data.
 */
final class GenerateReportExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 50;

    public function __construct(public string $exportId) {}

    public function handle(ReportExporter $exporter): void
    {
        $exporter->process($this->exportId);
    }
}
