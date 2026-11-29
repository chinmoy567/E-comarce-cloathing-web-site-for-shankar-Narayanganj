<?php

namespace App\Console\Commands;

use App\Services\LegacyImport\ImportException;
use App\Services\LegacyImport\LegacyVerifier;
use Illuminate\Console\Command;

class LegacyVerifyCommand extends Command
{
    protected $signature = 'legacy:verify
        {path : The export folder the database was loaded from}
        {--skip-files : Do not check stored files (use when the import ran with --skip-files)}
        {--approve-usage-count-differences : Accept coupons whose usage_count differs from their usage rows (the owner approved the difference)}
        {--seed= : Seed for the random sample, to repeat a run}';

    protected $description = 'Compare this MySQL database with the export it was loaded from (spec 23 §5.4).';

    public function handle(): int
    {
        try {
            $results = (new LegacyVerifier(
                withFiles: ! $this->option('skip-files'),
                approveUsageCountDifferences: (bool) $this->option('approve-usage-count-differences'),
                seed: $this->option('seed') !== null ? (int) $this->option('seed') : null,
            ))->run((string) $this->argument('path'));
        } catch (ImportException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($results as $result) {
            $result['ok'] ? $this->components->twoColumnDetail($result['name'], '<fg=green>PASS</>')
                : $this->components->twoColumnDetail($result['name'], '<fg=red>FAIL</>');

            foreach ($result['notes'] as $note) {
                $this->line('    '.$note);
            }

            $failed += $result['ok'] ? 0 : 1;
        }

        $this->newLine();

        if ($failed > 0) {
            $this->components->error("{$failed} check(s) failed. Do not cut over.");

            return self::FAILURE;
        }

        $this->components->info('All data checks passed.');
        $this->line('Still to do by hand on staging (spec 23 §5.4 step 6): the functional smoke test.');

        return self::SUCCESS;
    }
}
