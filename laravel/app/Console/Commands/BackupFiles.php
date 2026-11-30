<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupService;
use Illuminate\Console\Command;
use Throwable;

class BackupFiles extends Command
{
    protected $signature = 'files:backup';

    protected $description = 'Archive the public and private storage (product images, payment proofs) with retention and an off-server copy (spec 23 §10).';

    public function handle(BackupService $backups): int
    {
        try {
            $path = $backups->archiveFiles();
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        $this->components->info("File archive written to {$path}.");
        $backups->prune('frabrilike-files-', (int) config('frabrilike.backup.keep_files'));

        if (config('frabrilike.backup.offsite_disk') && ! $backups->copyOffsite($path)) {
            $this->components->error('The off-server copy FAILED. The local archive is kept.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
