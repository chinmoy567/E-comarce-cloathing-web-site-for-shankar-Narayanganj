<?php

namespace App\Console\Commands;

use App\Services\Courier\CourierStatusSync;
use Illuminate\Console\Command;

/**
 * Spec 15, 04-courier §4.6: asks each active parcel's courier for its current status, in a bounded batch so one run
 * finishes well inside a cron cycle and PHP's time limit. Scheduled every fifteen minutes; never a request-path job.
 */
class PollCourierStatuses extends Command
{
    protected $signature = 'courier:poll {--limit= : The most parcels to examine in one run}';

    protected $description = 'Poll couriers for the current status of active shipments.';

    public function handle(CourierStatusSync $sync): int
    {
        $limit = max(1, (int) ($this->option('limit') ?: config('frabrilike.courier.poll_batch_size')));
        $s = $sync->poll($limit);
        $this->components->info("Examined {$s['examined']} parcel(s), {$s['calls']} courier call(s), {$s['applied']} status change(s) applied.");

        return self::SUCCESS;
    }
}
