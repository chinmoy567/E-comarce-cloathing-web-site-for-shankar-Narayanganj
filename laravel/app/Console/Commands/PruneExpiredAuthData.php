<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneExpiredAuthData extends Command
{
    protected $signature = 'housekeeping:prune';

    protected $description = 'Delete expired one-time codes, email-verification tokens, sessions and cache rows (spec 23 §10). Run daily.';

    public function handle(): int
    {
        $now = now();
        // Keep expired code rows a day so support can still see why a code failed.
        $cutoff = $now->copy()->subDay();

        $rows = [
            'one-time codes' => DB::table('one_time_codes')->where('expires_at', '<', $cutoff)->delete(),
            'email-verification tokens' => DB::table('email_verification_tokens')->where('expires_at', '<', $cutoff)->delete(),
            'sessions' => DB::table(config('session.table', 'sessions'))
                ->where('last_activity', '<', $now->copy()->subMinutes((int) config('session.lifetime'))->getTimestamp())->delete(),
            'cache entries' => DB::table(config('cache.stores.database.table', 'cache'))->where('expiration', '<', $now->getTimestamp())->delete(),
            'cache locks' => DB::table(config('cache.stores.database.lock_table') ?: 'cache_locks')->where('expiration', '<', $now->getTimestamp())->delete(),
        ];
        foreach ($rows as $what => $n) {
            $this->components->info("Deleted {$n} expired {$what}.");
        }

        return self::SUCCESS;
    }
}
