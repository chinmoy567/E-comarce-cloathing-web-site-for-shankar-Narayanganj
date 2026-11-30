<?php

use App\Enums\ReportExportStatus;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
| Spec 23 §10 / acceptance 19: db:backup produces a non-empty gzip and prunes beyond the retention count
| (the dump binary is faked), the file archive, the off-server copy, the housekeeping clean-up and the schedule.
*/

uses(RefreshDatabase::class);

/** A stand-in for mysqldump: prints a fixed SQL line, ignores its arguments. */
function fakeDump(string $body = '-- fake dump', int $exit = 0): string
{
    $windows = PHP_OS_FAMILY === 'Windows';
    $script = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fake-mysqldump-'.uniqid().($windows ? '.bat' : '.sh');
    file_put_contents($script, $windows ? "@echo off\r\necho {$body}\r\nexit /b {$exit}\r\n" : "#!/bin/sh\necho '{$body}'\nexit {$exit}\n");
    chmod($script, 0755);

    return $script;
}

beforeEach(function () {
    Storage::fake('private');
    Storage::fake('public');
    Storage::fake('offsite');
    config(['frabrilike.backup.disk' => 'private', 'frabrilike.backup.mysqldump_path' => fakeDump()]);
});

it('writes a non-empty gzip dump named by the Dhaka date', function () {
    $this->artisan('db:backup')->assertSuccessful();

    $files = Storage::disk('private')->files('backups');
    expect($files)->toHaveCount(1)->and($files[0])->toMatch('#^backups/frabrilike-\d{8}\.sql\.gz$#');
    expect(gzdecode(Storage::disk('private')->get($files[0])))->toContain('fake dump');
});

it('prunes dumps beyond the retention count and keeps the newest', function () {
    config(['frabrilike.backup.keep_database' => 3]);
    foreach (['20260101', '20260102', '20260103', '20260104', '20260105'] as $d) {
        Storage::disk('private')->put("backups/frabrilike-{$d}.sql.gz", 'x');
    }
    Storage::disk('private')->put('backups/frabrilike-files-20250101.tar.gz', 'x');

    $this->artisan('db:backup')->assertSuccessful();

    $kept = collect(Storage::disk('private')->files('backups'))->map(fn ($f) => basename($f))->sort()->values()->all();
    expect($kept)->toContain('frabrilike-files-20250101.tar.gz')->and($kept)->not->toContain('frabrilike-20260101.sql.gz')
        ->and($kept)->not->toContain('frabrilike-20260102.sql.gz')->and($kept)->toContain('frabrilike-20260105.sql.gz');
    expect(collect($kept)->filter(fn ($f) => ! str_contains($f, 'files'))->count())->toBe(3);
});

it('fails loudly and writes nothing when the dump comes out empty', function () {
    config(['frabrilike.backup.mysqldump_path' => fakeDump('partial', 2)]);

    $this->artisan('db:backup')->assertFailed();
    expect(Storage::disk('private')->files('backups'))->toBe([]);
});

it('copies the dump to the off-server disk when one is configured', function () {
    config(['frabrilike.backup.offsite_disk' => 'offsite']);

    $this->artisan('db:backup')->assertSuccessful();

    expect(Storage::disk('offsite')->allFiles())->toHaveCount(1);
});

it('reports a failed off-server copy but keeps the local dump', function () {
    config(['frabrilike.backup.offsite_disk' => 'nonexistent-disk']);

    $this->artisan('db:backup')->assertFailed();
    expect(Storage::disk('private')->files('backups'))->toHaveCount(1);
});

it('archives public and private files but not the backups folder', function () {
    Storage::disk('public')->put('products/a.webp', 'img');
    Storage::disk('private')->put('payments/proof.webp', 'proof');
    Storage::disk('private')->put('backups/frabrilike-20260101.sql.gz', 'dump');

    $this->artisan('files:backup')->assertSuccessful();

    $archive = collect(Storage::disk('private')->files('backups'))->first(fn ($f) => str_contains($f, 'files-'));
    expect($archive)->not->toBeNull();
    $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'verify-'.uniqid().'.tar.gz';
    file_put_contents($tmp, Storage::disk('private')->get($archive));
    $names = [];
    foreach (new RecursiveIteratorIterator(new PharData($tmp)) as $f) {
        $names[] = str_replace('\\', '/', $f->getPathname());
    }
    @unlink($tmp);
    $joined = implode("\n", $names);
    expect($joined)->toContain('public/products/a.webp')->and($joined)->toContain('private/payments/proof.webp')
        ->and($joined)->not->toContain('frabrilike-20260101.sql.gz');
});

it('deletes expired one-time codes and sessions but keeps live ones', function () {
    $user = User::factory()->create();
    $row = fn (string $id, $expires) => [
        'id' => $id, 'user_id' => $user->id, 'purpose' => 'PASSWORD_RESET', 'destination_hash' => str_repeat('b', 64), 'code_hash' => str_repeat('a', 60),
        'expires_at' => $expires, 'created_at' => now(),
    ];
    DB::table('one_time_codes')->insert($row((string) Str::uuid(), now()->subDays(3)));
    DB::table('sessions')->insert([['id' => 'old', 'payload' => '', 'last_activity' => now()->subDays(2)->getTimestamp()],
        ['id' => 'live', 'payload' => '', 'last_activity' => now()->getTimestamp()]]);
    DB::table('cache')->insert([['key' => 'old', 'value' => 'x', 'expiration' => now()->subHour()->getTimestamp()],
        ['key' => 'live', 'value' => 'x', 'expiration' => now()->addHour()->getTimestamp()]]);

    $this->artisan('housekeeping:prune')->assertSuccessful();

    expect(DB::table('one_time_codes')->count())->toBe(0)
        ->and(DB::table('sessions')->pluck('id')->all())->toBe(['live'])
        ->and(DB::table('cache')->pluck('key')->all())->toBe(['live']);
});

it('builds pending report exports on demand', function () {
    $admin = User::factory()->admin()->create();
    $export = ReportExport::factory()->create(['requested_by' => $admin->id, 'status' => ReportExportStatus::PENDING]);

    $this->artisan('reports:process-exports')->assertSuccessful();

    expect($export->fresh()->status)->toBe(ReportExportStatus::READY);
});

it('runs db:backup at 03:00 Asia/Dhaka and the queue worker every minute', function () {
    $events = collect(app(Schedule::class)->events());
    $backup = $events->first(fn ($e) => str_contains($e->command, 'db:backup'));
    $queue = $events->first(fn ($e) => str_contains($e->command, 'queue:work'));

    expect($backup->timezone)->toBe('Asia/Dhaka')->and($backup->expression)->toBe('0 3 * * *')
        ->and($queue->expression)->toBe('* * * * *')->and($queue->withoutOverlapping)->toBeTrue();
    foreach (['courier:poll', 'shipments:recover-stuck', 'reports:refresh', 'files:backup', 'housekeeping:prune', 'model:prune'] as $cmd) {
        expect($events->contains(fn ($e) => str_contains($e->command, $cmd)))->toBeTrue("missing {$cmd}");
    }
});
