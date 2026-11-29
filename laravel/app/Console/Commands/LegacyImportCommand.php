<?php

namespace App\Console\Commands;

use App\Services\LegacyImport\ImportException;
use App\Services\LegacyImport\LegacyImporter;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

class LegacyImportCommand extends Command
{
    protected $signature = 'legacy:import
        {path : The export folder written by scripts/legacy-export (manifest.json, one CSV per table, files/)}
        {--skip-files : Import the rows only, without copying stored files}
        {--drop-total-check : Drop orders_total_composition_check when some exported orders break it (spec 23 §4.3)}';

    protected $description = 'Import a Supabase export into this MySQL database (spec 23 §5.3). Reads only the export.';

    public function handle(): int
    {
        $path = (string) $this->argument('path');

        $this->components->info('Importing '.$path.' into database "'.config('database.connections.mysql.database').'"');

        try {
            $result = (new LegacyImporter(fn (string $line) => $this->line($line)))->run(
                $path,
                withFiles: ! $this->option('skip-files'),
                dropTotalCheck: (bool) $this->option('drop-total-check'),
            );
        } catch (ImportException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } catch (QueryException $e) {
            // The SQL error is shown without the bound values: they are real customer data.
            $this->components->error('The database refused a row: '.($e->errorInfo[2] ?? 'unknown error').' Nothing was imported.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->components->info(array_sum($result['tables']).' rows in '.count($result['tables']).' tables, '.$result['files'].' files copied.');
        $this->line('Next: php artisan legacy:verify '.$path);

        return self::SUCCESS;
    }
}
