<?php

namespace App\Console\Commands;

use App\Models\MetaEventLog;
use Illuminate\Console\Command;

class PruneMetaEventLog extends Command
{
    protected $signature = 'meta:prune-log {--days=90 : Keep rows newer than this many days}';

    protected $description = 'Delete old non-Purchase Meta event log rows (spec 18). Purchase rows are kept forever for reconciliation against orders.';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $deleted = MetaEventLog::query()
            ->where('event_name', '!=', 'Purchase')
            ->where('sent_at', '<', now()->subDays($days))
            ->delete();

        $this->components->info("Deleted {$deleted} Meta event log row(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
