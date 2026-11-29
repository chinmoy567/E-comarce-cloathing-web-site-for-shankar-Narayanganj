<?php

namespace Database\Factories;

use App\Enums\ReportExportStatus;
use App\Enums\ReportName;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ReportExport> */
class ReportExportFactory extends Factory
{
    protected $model = ReportExport::class;

    public function definition(): array
    {
        return [
            'requested_by' => User::factory(),
            'report' => ReportName::SALES_SUMMARY,
            'range_from' => now()->subWeek()->toDateString(),
            'range_to' => now()->toDateString(),
            'status' => ReportExportStatus::PENDING,
        ];
    }
}
