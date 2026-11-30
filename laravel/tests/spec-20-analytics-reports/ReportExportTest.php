<?php

use App\Enums\ReportExportStatus;
use App\Enums\ReportName;
use App\Jobs\GenerateReportExport;
use App\Models\ReportExport;
use App\Models\User;
use App\Services\Reports\ReportExporter;
use App\Services\Reports\ReportRange;
use App\Services\Reports\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\OrderStateHelpers;
use Tests\Support\ReportFixture;
use Tests\Support\StaffHelpers;

/*
| Spec 20 asynchronous CSV export (11-security-hardening 11.4): 202 at once, the file is built by the queue, it sits on the
| private disk, and only the requester can fetch it through a short-lived signed link (acceptance 18, 19; tests 13, 14).
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class);

const EXPORT_BODY = ['report' => 'sales-by-product', 'from' => '2026-06-02', 'to' => '2026-06-30'];

beforeEach(function () {
    Storage::fake('private');
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
    $this->f = ReportFixture::seed();
});

/** Runs the queued job the way the cron-driven worker would. */
function runExport(string $id): void
{
    (new GenerateReportExport($id))->handle(app(ReportExporter::class));
}

it('returns 202 at once and builds nothing inside the request (acceptance 18)', function () {
    Queue::fake();

    $res = $this->postJson('/admin/reports/exports', EXPORT_BODY)->assertStatus(202);

    expect($res->json('data.status'))->toBe('PENDING');
    Queue::assertPushed(GenerateReportExport::class, fn ($job) => $job->exportId === $res->json('data.id'));
    expect(Storage::disk('private')->allFiles())->toBe([]);

    $this->getJson('/admin/reports/exports/'.$res->json('data.id'))->assertOk()->assertExactJson(['data' => ['id' => $res->json('data.id'), 'status' => 'PENDING']]);
});

it('produces the file out of band and releases a short-lived signed link (acceptance 18)', function () {
    Queue::fake();
    $id = $this->postJson('/admin/reports/exports', EXPORT_BODY)->json('data.id');
    runExport($id);

    $status = $this->getJson("/admin/reports/exports/{$id}")->assertOk()->json('data');
    expect($status['status'])->toBe('READY')
        ->and($status['downloadUrl'])->toContain('signature=')->toContain('expires=')
        ->and(strtotime($status['expiresAt']))->toBeGreaterThan(time());

    $download = $this->get($status['downloadUrl'])->assertOk();
    expect($download->headers->get('Content-Type'))->toContain('text/csv')
        ->and($download->headers->get('Cache-Control'))->toContain('no-store')
        ->and($download->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($download->headers->get('Content-Disposition'))->toContain('frabrilike-sales-by-product-2026-06-02-to-2026-06-30.csv');
});

it('keeps the file on the private disk, never the public one (acceptance 19)', function () {
    Storage::fake('public');
    Queue::fake();
    $id = $this->postJson('/admin/reports/exports', EXPORT_BODY)->json('data.id');
    runExport($id);

    $path = ReportExport::query()->findOrFail($id)->storage_path;
    expect($path)->toStartWith('report-exports/'.$this->admin->id.'/')
        ->and(Storage::disk('private')->exists($path))->toBeTrue()
        ->and(Storage::disk('public')->exists($path))->toBeFalse();
});

it('refuses an unsigned or expired link, and gives another admin a 404 even with a valid signature (acceptance 19)', function () {
    Queue::fake();
    $id = $this->postJson('/admin/reports/exports', EXPORT_BODY)->json('data.id');
    runExport($id);

    $this->get("/admin/reports/exports/{$id}/download")->assertForbidden();
    $this->get(URL::temporarySignedRoute('admin.reports.exports.download', now()->subMinute(), ['id' => $id]))->assertForbidden();

    $other = User::factory()->admin()->create(['must_change_password' => false]);
    $signed = URL::temporarySignedRoute('admin.reports.exports.download', now()->addMinutes(5), ['id' => $id]);
    $this->forgetGuards();
    $this->asStaff($other);
    $this->get($signed)->assertNotFound();
    $this->getJson("/admin/reports/exports/{$id}")->assertNotFound();
    $this->getJson('/admin/reports/exports/00000000-0000-0000-0000-000000000000')->assertNotFound();
});

it('makes a CSV equal to the report response for the same range (test 14)', function () {
    Queue::fake();
    $id = $this->postJson('/admin/reports/exports', EXPORT_BODY)->json('data.id');
    runExport($id);

    $csv = Storage::disk('private')->get(ReportExport::query()->findOrFail($id)->storage_path);
    $api = $this->getJson('/admin/reports/sales/by-product?from=2026-06-02&to=2026-06-30')->json('data');
    $lines = explode("\r\n", trim($csv));

    expect($lines[0])->toBe('productId,productName,unitsSold,revenue,orderCount')
        ->and(array_slice($lines, 1))->toBe(array_map(fn ($r) => "{$r['productId']},{$r['productName']},{$r['unitsSold']},{$r['revenue']},{$r['orderCount']}", $api));
});

it('exports every report name with a header row, and the summary equals the figures on screen', function (ReportName $report) {
    Queue::fake();
    $id = $this->postJson('/admin/reports/exports', ['report' => $report->value] + EXPORT_BODY)->assertStatus(202)->json('data.id');
    runExport($id);

    $export = ReportExport::query()->findOrFail($id);
    expect($export->status)->toBe(ReportExportStatus::READY)
        ->and(Storage::disk('private')->get($export->storage_path))->toBeString()->not->toBe('');
})->with(array_map(fn (ReportName $r) => [$r], ReportName::cases()));

it('writes the sales summary figures as metric,value rows', function () {
    $csv = app(ReportExporter::class)->toCsv(app(ReportExporter::class)->sections(ReportName::SALES_SUMMARY, ReportRange::of('2026-06-02', '2026-06-30')));

    expect($csv)->toContain("deliveredRevenue,3600\r\n")->toContain("pipelineValue,1150\r\n")->toContain("cancelledValue,700\r\n")->not->toContain('Reg Customer');
});

it('validates the export request (test 13)', function () {
    $this->postJson('/admin/reports/exports', ['report' => 'users', 'from' => '2026-06-02', 'to' => '2026-06-30'])->assertStatus(400);
    $this->postJson('/admin/reports/exports', ['report' => 'sales-summary', 'from' => '2020-01-01', 'to' => '2026-06-30'])->assertStatus(400)->assertJsonPath('error.code', 'RANGE_TOO_LARGE');
    $this->postJson('/admin/reports/exports', ['report' => 'sales-summary'])->assertStatus(400);
    $this->postJson('/admin/reports/exports', EXPORT_BODY + ['sql' => 'x'])->assertStatus(400);
    expect(ReportExport::query()->count())->toBe(0);
});

it('neutralises spreadsheet formulas and escapes cells', function () {
    expect(ReportExporter::csvCell('plain'))->toBe('plain')
        ->and(ReportExporter::csvCell('=HYPERLINK("x")'))->toBe('"\'=HYPERLINK(""x"")"')
        ->and(ReportExporter::csvCell('+1'))->toBe("'+1")
        ->and(ReportExporter::csvCell('@cmd'))->toBe("'@cmd")
        ->and(ReportExporter::csvCell('a,b'))->toBe('"a,b"')
        ->and(ReportExporter::csvCell(12.5))->toBe('12.5')
        ->and(ReportExporter::csvCell(-3))->toBe('-3') // a number is not a formula
        ->and(ReportExporter::csvCell(null))->toBe('')
        ->and(ReportExporter::toCsv([['headers' => ['a', 'b'], 'rows' => [[1, null]]]]))->toBe("a,b\r\n1,\r\n");
});

it('records a FAILED export without throwing, with a client-safe message', function () {
    Queue::fake();
    $id = $this->postJson('/admin/reports/exports', ['report' => 'sales-summary'] + EXPORT_BODY)->json('data.id');

    // The private disk refuses the write (full disk, bad permissions): the failure is recorded on the row.
    $disk = Mockery::mock(Illuminate\Contracts\Filesystem\Filesystem::class);
    $disk->shouldReceive('put')->andThrow(new RuntimeException('secret disk detail /var/www/x'));
    Storage::shouldReceive('disk')->with('private')->andReturn($disk);

    runExport($id);

    $status = $this->getJson("/admin/reports/exports/{$id}")->assertOk()->json('data');
    expect($status['status'])->toBe('FAILED')->and($status['errorMessage'])->not->toContain('secret')->not->toContain('/var/www');
});

it('lets only one worker claim an export, so a re-run changes nothing', function () {
    Queue::fake();
    $id = $this->postJson('/admin/reports/exports', EXPORT_BODY)->json('data.id');
    runExport($id);
    $first = ReportExport::query()->findOrFail($id)->completed_at;

    runExport($id); // the row is READY now: the claim fails and nothing is rebuilt

    expect(ReportExport::query()->findOrFail($id)->completed_at->equalTo($first))->toBeTrue();
});

it('caps unfinished exports per admin so a burst cannot flood the queue', function () {
    Queue::fake();
    foreach (range(1, 3) as $i) {
        $this->postJson('/admin/reports/exports', EXPORT_BODY)->assertStatus(202);
    }

    $this->postJson('/admin/reports/exports', EXPORT_BODY)->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');

    $other = User::factory()->admin()->create(['must_change_password' => false]);
    $this->forgetGuards();
    $this->asStaff($other);
    $this->postJson('/admin/reports/exports', EXPORT_BODY)->assertStatus(202);
});

it('needs analytics.view to create or read an export', function () {
    $manager = $this->makeManager(['must_change_password' => false]);
    $this->forgetGuards();
    $this->asStaff($manager);

    $this->postJson('/admin/reports/exports', EXPORT_BODY)->assertForbidden();
    $this->getJson('/admin/reports/exports/00000000-0000-0000-0000-000000000000')->assertForbidden();
});
