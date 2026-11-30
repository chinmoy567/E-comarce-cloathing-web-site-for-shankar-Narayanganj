<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupService;
use Illuminate\Console\Command;
use Throwable;

class BackupDatabase extends Command
{
    protected $signature = 'db:backup';

    protected $description = 'Dump the database to a gzip in storage/app/private/backups, prune old dumps and copy it off the server (spec 23 §10).';

    public function handle(BackupService $backups): int
    {
        try {
            $path = $backups->dumpDatabase();
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        $this->components->info("Database dump written to {$path}.");

        $pruned = $backups->prune('frabrilike-', (int) config('frabrilike.backup.keep_database'));
        $this->components->info("Pruned {$pruned} old dump(s).");

        if (! config('frabrilike.backup.offsite_disk')) {
            $this->components->warn('No BACKUP_OFFSITE_DISK is configured: this dump exists only on the server.');

            return self::SUCCESS;
        }
        if (! $backups->copyOffsite($path)) {
            $this->components->error('The off-server copy FAILED. The local dump is kept.');

            return self::FAILURE;
        }
        $this->components->info('Copied off the server.');

        return self::SUCCESS;
    }
}
