<?php

namespace App\Console\Commands;

use App\Enums\ReportExportStatus;
use App\Models\ReportExport;
use App\Services\Reports\ReportExporter;
use Illuminate\Console\Command;

class ProcessReportExports extends Command
{
    protected $signature = 'reports:process-exports';

    protected $description = 'Build every PENDING report export now (spec 23 §10). The queue normally does this; this is for manual runs.';

    public function handle(ReportExporter $exporter): int
    {
        $ids = ReportExport::query()->where('status', ReportExportStatus::PENDING->value)->orderBy('created_at')->pluck('id');
        foreach ($ids as $id) {
            $exporter->process($id);
        }
        $this->components->info("Processed {$ids->count()} pending export(s).");

        return self::SUCCESS;
    }
}
