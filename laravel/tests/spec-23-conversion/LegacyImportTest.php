<?php

use App\Models\MetaPixel;
use App\Services\LegacyImport\ExportReader;
use App\Services\LegacyImport\ImportException;
use App\Services\LegacyImport\LegacyImporter;
use App\Services\LegacyImport\LegacySecretBox;
use App\Services\LegacyImport\LegacyTables;
use App\Services\LegacyImport\LegacyValues;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Spec23\Fixtures\ExportFixture;

require_once __DIR__.'/Fixtures/ExportFixture.php';

/*
| Spec 23 §5.3 / tests required #8, #9, #10: legacy:import. The export is a small fake one
| built from the factories (Fixtures/ExportFixture.php) and written in the legacy format.
| The files that touch the schema (DDL) are not run here: an ALTER would end the
| RefreshDatabase transaction, so --drop-total-check is only tested up to its refusal.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/legacy-export-'.bin2hex(random_bytes(6));
    $this->ids = ExportFixture::build($this->dir);
    config(['legacy.meta_token_encryption_key' => ExportFixture::LEGACY_KEY]);
    Storage::fake('public');
    Storage::fake('local');
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

function importFixture(string $dir, array $options = []): array
{
    return (new LegacyImporter)->run($dir, ...$options);
}

it('imports every table and the row counts equal the manifest', function () {
    $result = importFixture($this->dir);
    $manifest = (new ExportReader($this->dir))->manifest()['tables'];

    foreach ($manifest as $table => $info) {
        expect(DB::table($table)->count())->toBe($info['rows'], $table)
            ->and($result['tables'][$table])->toBe($info['rows'], $table);
    }

    expect(DB::table('orders')->count())->toBe(1)
        ->and($result['files'])->toBe(2);
});

it('keeps ids as exported and lets MySQL compute the generated columns', function () {
    importFixture($this->dir);

    expect(DB::table('orders')->where('id', $this->ids['order'])->exists())->toBeTrue()
        ->and(DB::table('product_images')->whereNotNull('primary_product_id')->count())->toBe(1)
        ->and(DB::table('coupons')->value('code_normalized'))->toBe(strtoupper(DB::table('coupons')->value('code')))
        ->and((int) DB::table('shipments')->value('status_sequence'))->toBe(0);
});

it('sets self and staff references in a second pass', function () {
    importFixture($this->dir);

    expect(DB::table('users')->where('id', $this->ids['manager'])->value('created_by'))->toBe($this->ids['admin'])
        ->and(DB::table('categories')->whereNotNull('parent_id')->count())->toBe(1);
});

it('replaces the seeded zones and geography instead of merging them', function () {
    importFixture($this->dir);

    expect(DB::table('shipping_zones')->count())->toBe(3)
        ->and(DB::table('geo_divisions')->pluck('name')->all())->toBe(['Fixture Division']);
});

it('lets legacy customers keep their password: $2b$ becomes $2y$ (test #8)', function () {
    importFixture($this->dir);

    $stored = DB::table('users')->where('id', $this->ids['manager'])->value('password_hash');

    expect($stored)->toStartWith('$2y$10$wlTJV4fhyr5DLxEti')
        ->and(Hash::check(ExportFixture::LEGACY_PASSWORD, $stored))->toBeTrue()
        ->and(Hash::check('not-the-password', $stored))->toBeFalse();
});

it('re-encrypts the Meta token: decrypts with the legacy key, stored sealed with APP_KEY (test #9)', function () {
    expect((new LegacySecretBox(ExportFixture::LEGACY_KEY))->decrypt(ExportFixture::LEGACY_SEALED, 'meta_pixels:'.ExportFixture::PIXEL_ID))
        ->toBe(ExportFixture::LEGACY_TOKEN);

    importFixture($this->dir);

    $raw = DB::table('meta_pixels')->value('access_token_ciphertext');

    expect($raw)->not->toStartWith('v1:')->not->toContain(ExportFixture::LEGACY_TOKEN)
        ->and(Crypt::decryptString($raw))->toBe(ExportFixture::LEGACY_TOKEN)
        ->and(MetaPixel::query()->first()->access_token_ciphertext)->toBe(ExportFixture::LEGACY_TOKEN);
});

it('refuses a legacy secret sealed for another row or opened with another key', function () {
    $box = new LegacySecretBox(ExportFixture::LEGACY_KEY);

    expect(fn () => $box->decrypt(ExportFixture::LEGACY_SEALED, 'meta_pixels:'.ExportFixture::uuid()))->toThrow(ImportException::class)
        ->and(fn () => (new LegacySecretBox(base64_encode(str_repeat('x', 32))))->decrypt(ExportFixture::LEGACY_SEALED, 'meta_pixels:'.ExportFixture::PIXEL_ID))->toThrow(ImportException::class)
        ->and(fn () => new LegacySecretBox('short'))->toThrow(ImportException::class);
});

it('stops when a Meta token needs the legacy key and it is not set', function () {
    config(['legacy.meta_token_encryption_key' => null]);

    expect(fn () => importFixture($this->dir))->toThrow(ImportException::class, 'META_TOKEN_ENCRYPTION_KEY');
    expect(DB::table('users')->count())->toBe(0);
});

it('maps storage buckets to disk labels and copies the files to the same paths', function () {
    importFixture($this->dir);

    expect(DB::table('storage_objects')->orderBy('bucket')->pluck('bucket')->all())->toBe(['private', 'public']);

    foreach (DB::table('storage_objects')->get() as $object) {
        $disk = Storage::disk(config('legacy.disks')[$object->bucket]);
        expect($disk->exists($object->object_path))->toBeTrue()
            ->and(hash('sha256', $disk->get($object->object_path)))->toBe($object->checksum_sha256);
    }
});

it('imports rows only with --skip-files', function () {
    $result = importFixture($this->dir, ['withFiles' => false]);

    expect($result['files'])->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('imports the fixture twice into fresh databases with the same counts, and refuses a non-empty one (test #10)', function () {
    $first = importFixture($this->dir);

    expect(fn () => importFixture($this->dir))->toThrow(ImportException::class, 'not empty');

    Schema::disableForeignKeyConstraints();
    foreach (LegacyTables::mustBeEmpty() as $table) {
        DB::table($table)->delete();
    }
    Schema::enableForeignKeyConstraints();

    expect(importFixture($this->dir)['tables'])->toBe($first['tables']);
});

it('writes nothing when a later table is bad: the whole import is one transaction', function () {
    file_put_contents($this->dir.'/orders.csv', str_replace('COD', 'XXX', file_get_contents($this->dir.'/orders.csv')));

    expect(fn () => importFixture($this->dir))->toThrow(QueryException::class);
    expect(DB::table('users')->count())->toBe(0)
        ->and(DB::table('customers')->count())->toBe(0);
});

it('refuses an export whose CSV has a different row count than the manifest', function () {
    $manifest = json_decode(file_get_contents($this->dir.'/manifest.json'), true);
    $manifest['tables']['orders']['rows'] = 2;
    file_put_contents($this->dir.'/manifest.json', json_encode($manifest));

    expect(fn () => importFixture($this->dir))->toThrow(ImportException::class, 'orders.csv has 1 rows but the manifest says 2');
});

it('refuses a CSV column the MySQL table does not have', function () {
    $csv = file_get_contents($this->dir.'/customers.csv');
    file_put_contents($this->dir.'/customers.csv', preg_replace('/^id,/', 'id,nickname,', $csv, 1));

    expect(fn () => importFixture($this->dir))->toThrow(ImportException::class, 'nickname');
});

it('refuses an export that is missing a table or the manifest', function () {
    unlink($this->dir.'/orders.csv');
    expect(fn () => importFixture($this->dir))->toThrow(ImportException::class, 'orders.csv is missing');

    unlink($this->dir.'/manifest.json');
    expect(fn () => importFixture($this->dir))->toThrow(ImportException::class, 'manifest.json');
});

it('reads a manifest written by Windows PowerShell with a UTF-8 BOM', function () {
    $file = $this->dir.'/manifest.json';
    file_put_contents($file, "\xEF\xBB\xBF".file_get_contents($file));

    expect((new ExportReader($this->dir))->manifest())->toHaveKey('tables');
});

it('refuses invalid JSON in a json column', function () {
    $header = (new ExportReader($this->dir))->header('audit_logs');
    $row = array_fill_keys($header, '\N');
    $row = array_merge($row, ['id' => ExportFixture::uuid(), 'entity_type' => 'x', 'action' => 'a', 'actor_type' => 'USER', 'new_value' => '{broken', 'created_at' => '2026-01-01 00:00:00.000000']);

    $handle = fopen($this->dir.'/audit_logs.csv', 'ab');
    fputcsv($handle, array_values($row), ',', '"', '');
    fclose($handle);

    $manifest = json_decode(file_get_contents($this->dir.'/manifest.json'), true);
    $manifest['tables']['audit_logs']['rows']++;
    file_put_contents($this->dir.'/manifest.json', json_encode($manifest));

    expect(fn () => importFixture($this->dir))->toThrow(ImportException::class, 'not valid JSON');
});

it('refuses stored files that are missing or whose checksum differs', function () {
    $file = glob($this->dir.'/files/product-images/products/*.webp')[0];
    file_put_contents($file, 'tampered');

    expect(fn () => importFixture($this->dir))->toThrow(ImportException::class, 'size or checksum differs');

    unlink($file);
    expect(fn () => importFixture($this->dir))->toThrow(ImportException::class, 'missing file');
});

it('lists orders that break total = subtotal - discount + shipping and stops unless told to drop the CHECK', function () {
    // The fixture order is consistent; make the exported row inconsistent (as a legacy NOT VALID row could be).
    $csv = file_get_contents($this->dir.'/orders.csv');
    file_put_contents($this->dir.'/orders.csv', str_replace('960.00', '961.00', $csv));

    expect(fn () => importFixture($this->dir))->toThrow(ImportException::class, '--drop-total-check');
});

it('converts values mechanically (spec 23 §5.3)', function () {
    expect(LegacyValues::passwordHash('$2b$10$abc'))->toBe('$2y$10$abc')
        ->and(LegacyValues::passwordHash('$2a$10$abc'))->toBe('$2y$10$abc')
        ->and(LegacyValues::passwordHash('$2y$10$abc'))->toBe('$2y$10$abc')
        ->and(LegacyValues::boolean('t'))->toBe('1')
        ->and(LegacyValues::boolean('false'))->toBe('0')
        ->and(LegacyValues::timestamp('2026-01-02 03:04:05.12'))->toBe('2026-01-02 03:04:05.120000')
        ->and(LegacyValues::timestamp('2026-01-02T03:04:05'))->toBe('2026-01-02 03:04:05.000000');
});

it('stores a UTC timestamp and reads it back unchanged (test #12, import side)', function () {
    importFixture($this->dir);

    $csv = array_map('str_getcsv', file($this->dir.'/orders.csv', FILE_IGNORE_NEW_LINES));
    $created = $csv[1][array_search('created_at', $csv[0], true)];

    expect(DB::table('orders')->value('created_at'))->toBe($created);
});
