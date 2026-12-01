<?php

use App\Services\LegacyImport\LegacyImporter;
use App\Services\LegacyImport\LegacyTables;
use App\Services\LegacyImport\LegacyVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Spec23\Fixtures\ExportFixture;

require_once __DIR__.'/Fixtures/ExportFixture.php';

/*
| Spec 23 §5.4 / tests required #11: legacy:verify passes on a clean import, and a changed row,
| a missing row, a wrong money sum, a missing file and a bad checksum each make it fail.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/legacy-verify-'.bin2hex(random_bytes(6));
    $this->ids = ExportFixture::build($this->dir);
    config(['legacy.meta_token_encryption_key' => ExportFixture::LEGACY_KEY]);
    Storage::fake('public');
    Storage::fake('local');
    (new LegacyImporter)->run($this->dir);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

/** @return array<string, array{ok: bool, notes: list<string>}> keyed by check name */
function verify(string $dir, array $options = []): array
{
    $results = [];
    foreach ((new LegacyVerifier(...$options))->run($dir) as $result) {
        $results[$result['name']] = $result;
    }

    return $results;
}

function failedChecks(array $results): array
{
    return array_keys(array_filter($results, fn ($r) => ! $r['ok']));
}

it('passes every check on a clean import', function () {
    $results = verify($this->dir);

    expect(failedChecks($results))->toBe([])
        ->and($results)->toHaveCount(10);
});

it('fails when a row was changed after the import', function () {
    DB::table('orders')->where('id', $this->ids['order'])->update(['internal_note' => 'edited later']);

    $results = verify($this->dir);

    expect(failedChecks($results))->toBe(['Spot checks match the CSV source'])
        ->and(implode(' ', $results['Spot checks match the CSV source']['notes']))->toContain('orders row 1')->toContain('internal_note');
});

it('fails when a row is missing', function () {
    Schema::disableForeignKeyConstraints();
    DB::table('order_items')->delete();
    Schema::enableForeignKeyConstraints();

    $results = verify($this->dir);

    expect(failedChecks($results))->toContain('Row counts match the manifest')
        ->and($results['Row counts match the manifest']['notes'])->toContain('order_items: MySQL has 0 rows, the manifest says 1');
});

it('fails when a money sum is off by one paisa', function () {
    DB::table('orders')->where('id', $this->ids['order'])->update(['shipping_amount' => '60.01', 'total_amount' => '960.01']);

    $results = verify($this->dir);

    expect(failedChecks($results))->toContain('Money totals match to the paisa')
        ->and(implode(' ', $results['Money totals match to the paisa']['notes']))->toContain('orders.total_amount');
});

it('fails when a stored file is missing, has another size, or another checksum', function () {
    $object = DB::table('storage_objects')->where('bucket', 'public')->first();

    Storage::disk('public')->delete($object->object_path);
    expect(failedChecks(verify($this->dir)))->toBe(['Stored files exist with the recorded size and SHA-256', 'Every product image resolves to a stored file']);

    Storage::disk('public')->put($object->object_path, 'x');
    expect(verify($this->dir)['Stored files exist with the recorded size and SHA-256']['notes'][0])->toContain('size is not');

    Storage::disk('public')->put($object->object_path, str_repeat('z', $object->byte_size));
    expect(verify($this->dir)['Stored files exist with the recorded size and SHA-256']['notes'][0])->toContain('SHA-256 differs');
});

it('skips the file checks with --skip-files', function () {
    Storage::disk('public')->deleteDirectory('products');

    expect(failedChecks(verify($this->dir, ['withFiles' => false])))->toBe([]);
});

it('fails when a coupon usage_count disagrees with its usage rows, unless the owner approved it', function () {
    DB::table('coupons')->update(['usage_count' => 5]);

    expect(failedChecks(verify($this->dir)))->toContain('Coupon usage_count equals its usage rows')
        ->and(failedChecks(verify($this->dir, ['approveUsageCountDifferences' => true])))->not->toContain('Coupon usage_count equals its usage rows');
});

it('accepts an order with no shipment row (the app treats it as NOT_CREATED) but says so', function () {
    DB::table('shipments')->delete();

    $result = verify($this->dir);

    expect(failedChecks($result))->not->toContain('No order has more than one shipment row')
        ->and($result['No order has more than one shipment row']['notes'][0])->toContain('NOT_CREATED');
});

it('fails when a secret differs from the legacy token', function () {
    DB::table('meta_pixels')->update(['access_token_ciphertext' => Crypt::encryptString('another-token')]);

    expect(verify($this->dir)['Spot checks match the CSV source']['notes'][0])->toContain('access_token_ciphertext');
});

it('warns, but does not fail, when the legacy key is not set so tokens cannot be compared', function () {
    config(['legacy.meta_token_encryption_key' => null]);

    $result = verify($this->dir)['Spot checks match the CSV source'];

    expect($result['ok'])->toBeTrue()
        ->and($result['notes'])->toContain('meta_pixels tokens were not compared: META_TOKEN_ENCRYPTION_KEY is not set');
});

it('runs from the command line: exit code 0 when clean, 1 when a check fails', function () {
    $this->artisan('legacy:verify', ['path' => $this->dir, '--seed' => 1])->assertExitCode(0);

    DB::table('orders')->where('id', $this->ids['order'])->update(['internal_note' => 'edited later']);

    $this->artisan('legacy:verify', ['path' => $this->dir])->assertExitCode(1);
    $this->artisan('legacy:verify', ['path' => $this->dir.'-missing'])->assertExitCode(1);
});

it('imports from the command line and tells the operator what to do next', function () {
    Schema::disableForeignKeyConstraints();
    foreach (LegacyTables::mustBeEmpty() as $table) {
        DB::table($table)->delete();
    }
    Schema::enableForeignKeyConstraints();

    $this->artisan('legacy:import', ['path' => $this->dir])
        ->expectsOutputToContain('legacy:verify')
        ->assertExitCode(0);

    $this->artisan('legacy:import', ['path' => $this->dir])
        ->expectsOutputToContain('not empty')
        ->assertExitCode(1);
});
