<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GET /api/health. Reports only "ok"/"unavailable"; never versions, env values or
 * connection details. PHP has no long-running process, so uptimeSeconds is the
 * time since this release (APP_RELEASE) first served a health check.
 */
class HealthService
{
    /** @return array{status: string, uptimeSeconds: int, database: string} */
    public function check(): array
    {
        $databaseOk = $this->databaseOk();

        return [
            'status' => 'ok',
            'uptimeSeconds' => $databaseOk ? $this->uptimeSeconds() : 0,
            'database' => $databaseOk ? 'ok' : 'unavailable',
        ];
    }

    private function databaseOk(): bool
    {
        try {
            DB::select('SELECT 1');

            return true;
        } catch (Throwable $e) {
            Log::warning('Health check: database unavailable', ['exception' => $e::class]);

            return false;
        }
    }

    private function uptimeSeconds(): int
    {
        try {
            $key = 'health.release_started_at.'.config('frabrilike.release');
            $startedAt = (int) Cache::rememberForever($key, fn () => time());

            return max(0, time() - $startedAt);
        } catch (Throwable) {
            return 0;
        }
    }
}
