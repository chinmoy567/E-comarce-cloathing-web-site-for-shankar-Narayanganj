<?php

use App\Exceptions\Upstream;
use App\Exceptions\ValidationFailed;
use App\Models\StorageObject;
use App\Models\User;
use App\Services\Storage\StorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImageHelpers;

/*
| Spec 06 tests 1, 4, 5, 11 and acceptance 16, 20 at the service level (the same StorageService spec 11
| uses for payment screenshots): paths, the private disk, failures, and no orphans.
*/

uses(RefreshDatabase::class, ImageHelpers::class);

beforeEach(function () {
    $this->fakeDisks();
    $this->storage = app(StorageService::class);
});

describe('paths (test 5)', function () {
    it('never lets the client filename shape the stored path', function (string $clientName) {
        $object = $this->storage->storeImage($this->upload($clientName, $this->jpegBytes()), 'public', 'product', 'p-1', null);

        expect($object->object_path)->toMatch('#^product/p-1/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.webp$#')
            ->and(Storage::disk('public')->exists($object->object_path))->toBeTrue();
    })->with([
        'traversal' => ['../../../etc/passwd.jpg'],
        'backslashes' => ['..\\..\\boot.jpg'],
        'null byte' => ["evil.php\0.jpg"],
        'script name' => ['shell.php.jpg'],
        'spaces and unicode' => ['ছবি final (1).jpg'],
    ]);

    it('neutralises an owner id that is not a plain id', function () {
        $object = $this->storage->storeImage($this->jpegUpload(), 'public', 'product', '../../escape', null);

        expect($object->object_path)->toStartWith('product/unassigned/')->and($object->owner_entity_id)->toBe('../../escape');
    });

    it('refuses an unknown disk or owner type', function () {
        expect(fn () => $this->storage->storeImage($this->jpegUpload(), 'local', 'product', 'p', null))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $this->storage->storeImage($this->jpegUpload(), 'public', 'invoice', 'p', null))->toThrow(InvalidArgumentException::class);
    });
});

describe('the private disk (spec 11 reuses this)', function () {
    it('stores a re-encoded, metadata-free WebP under a server-made path with no extra sizes', function () {
        $object = $this->storage->storeImage($this->upload('proof.jpg', $this->jpegWithExif('secret-gps-note', 3000, 1000)), 'private', 'payment', 'order-9', null);

        $bytes = Storage::disk('private')->get($object->object_path);
        [$w, $h] = getimagesizefromstring($bytes);
        expect($object->bucket)->toBe('private')->and($object->visibility->value)->toBe('PRIVATE')
            ->and($object->uploaded_by)->toBeNull()
            ->and($object->object_path)->toMatch('#^payment/order-9/[0-9a-f-]{36}\.webp$#')
            ->and(max($w, $h))->toBe(2000)
            ->and($bytes)->not->toContain('secret-gps-note')
            ->and(Storage::disk('private')->allFiles())->toHaveCount(1)
            ->and(Storage::disk('public')->allFiles())->toBe([]);
    });

    it('rejects a script named like an image and stores nothing', function () {
        expect(fn () => $this->storage->storeImage($this->upload('shot.png', '<?php echo 1;'), 'private', 'payment', 'o', null))
            ->toThrow(ValidationFailed::class);

        expect(Storage::disk('private')->allFiles())->toBe([])->and(StorageObject::query()->count())->toBe(0);
    });
});

describe('failures leave no orphans (acceptance 16; test 11)', function () {
    it('removes what it wrote when the registry insert fails', function () {
        StorageObject::creating(fn () => throw new RuntimeException('db down'));

        expect(fn () => $this->storage->storeImage($this->jpegUpload(1500, 1000), 'public', 'product', 'p', null))->toThrow(RuntimeException::class);

        expect(Storage::disk('public')->allFiles())->toBe([]);
    });

    it('answers a generic 502 and removes partial files when the disk refuses a write', function () {
        $real = Storage::disk('public');
        $disk = Mockery::mock($real)->makePartial();
        $writes = 0;
        $disk->shouldReceive('put')->andReturnUsing(function ($path, $contents) use ($real, &$writes) {
            return ++$writes > 2 ? false : $real->put($path, $contents);
        });
        Storage::set('public', $disk);

        try {
            $this->storage->storeImage($this->jpegUpload(1500, 1000), 'public', 'product', 'p', null);
            $this->fail('Expected an Upstream exception.');
        } catch (Upstream $e) {
            expect($e->status())->toBe(502)->and($e->getMessage())->not->toContain('p/')->not->toContain(base_path());
        }

        expect($real->allFiles())->toBe([])->and(StorageObject::query()->count())->toBe(0);
    });

    it('keeps the registry row when the disk refuses a delete', function () {
        $object = $this->storage->storeImage($this->jpegUpload(), 'public', 'product', 'p', null);
        $real = Storage::disk('public');
        $disk = Mockery::mock($real)->makePartial();
        $disk->shouldReceive('delete')->andReturn(false);
        Storage::set('public', $disk);

        expect(fn () => $this->storage->delete($object))->toThrow(Upstream::class);

        expect($object->fresh()->deleted_at)->toBeNull()->and($real->exists($object->object_path))->toBeTrue();
    });

    it('deleteOwnedBy removes every live file of one owner and no one else\'s', function () {
        $a1 = $this->storage->storeImage($this->jpegUpload(), 'public', 'category', 'c-1', null);
        $a2 = $this->storage->storeImage($this->jpegUpload(), 'public', 'category', 'c-1', null);
        $b = $this->storage->storeImage($this->jpegUpload(), 'public', 'category', 'c-2', null);

        $this->storage->deleteOwnedBy('category', 'c-1');

        expect($a1->fresh()->deleted_at)->not->toBeNull()->and($a2->fresh()->deleted_at)->not->toBeNull()->and($b->fresh()->deleted_at)->toBeNull()
            ->and(Storage::disk('public')->exists($b->object_path))->toBeTrue()
            ->and(Storage::disk('public')->exists($a1->object_path))->toBeFalse();
    });

    it('treats deleting twice as done', function () {
        $object = $this->storage->storeImage($this->jpegUpload(), 'public', 'product', 'p', null);
        $this->storage->delete($object);
        $this->storage->delete($object->fresh());

        expect($object->fresh()->deleted_at)->not->toBeNull();
    });
});

describe('what the public disk can do (acceptance 20)', function () {
    it('ships an .htaccess that turns script execution off for every uploaded file', function () {
        $htaccess = file_get_contents(storage_path('app/public/.htaccess'));

        expect($htaccess)->toContain('RemoveHandler .php')->toContain('php_flag engine off')->toContain('-ExecCGI')->toContain('-Indexes')
            ->and($htaccess)->toContain('Require all denied');
    });

    it('only ever writes image extensions chosen by the server', function () {
        $this->storage->storeImage($this->jpegUpload(1500, 1000, 'run.php.jpg'), 'public', 'product', 'p', null);

        foreach (Storage::disk('public')->allFiles() as $file) {
            expect($file)->toMatch('#\.(webp|jpg)$#')->not->toContain('php');
        }
    });

    it('gives a public file a same-origin URL', function () {
        $object = $this->storage->storeImage($this->jpegUpload(), 'public', 'product', 'p', null);

        expect($this->storage->publicUrl($object))->toBe('/storage/'.$object->object_path);
    });
});

it('reads its limits from config', function () {
    expect(config('frabrilike.storage'))->toMatchArray(['max_upload_bytes' => 5 * 1024 * 1024, 'max_dimension' => 2000, 'max_images_per_product' => 10, 'responsive_widths' => [400, 800, 1200]])
        ->and(config('frabrilike.request.large_body_paths'))->toContain('admin/catalogue/products/*/images', 'admin/catalogue/categories/*/image');
});
