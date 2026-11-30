<?php

namespace App\Console\Commands;

use App\Services\Reports\ReportRange;
use App\Services\Reports\ReportRollup;
use Illuminate\Console\Command;

class RefreshReportRollups extends Command
{
    protected $signature = 'reports:refresh
        {--days= : Recompute this many recent Asia/Dhaka days (default REPORT_REFRESH_WINDOW_DAYS)}
        {--from= : First day to recompute (YYYY-MM-DD); needs --to}
        {--to= : Last day to recompute (YYYY-MM-DD)}';

    protected $description = 'Recompute the daily sales rollup that feeds the sales trend report (spec 20). Idempotent. Run hourly by the scheduler.';

    public function handle(ReportRollup $rollup): int
    {
        if ($this->option('from') !== null || $this->option('to') !== null) {
            [$range, $error] = ReportRange::check(['from' => $this->option('from'), 'to' => $this->option('to')]);
            if ($range === null) {
                $this->components->error($error['message']);

                return self::INVALID;
            }
        } else {
            $days = $this->option('days') !== null ? max(1, min(ReportRange::maxDays(), (int) $this->option('days'))) : null;
            $range = ReportRollup::defaultRange($days);
        }

        $result = $rollup->refresh($range);
        $result['ran']
            ? $this->components->info("Recomputed {$result['days']} day(s), {$range->from} to {$range->to}.")
            : $this->components->warn('Another refresh is already running; skipped.');

        return self::SUCCESS;
    }
}
