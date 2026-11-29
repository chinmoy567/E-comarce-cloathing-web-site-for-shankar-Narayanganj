<?php

use App\Models\AuditLog;
use App\Models\ProductImage;
use App\Models\StorageObject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImageHelpers;
use Tests\Support\StaffHelpers;

/*
| Spec 06 acceptance 2-12, 16-18 and tests 1-5, 9-12, 14 (port of legacy spec-22-storage/productImages.api.test.ts):
| product images through the real routes, middleware and database. Only the disks are faked.
*/

uses(RefreshDatabase::class, StaffHelpers::class, ImageHelpers::class);

beforeEach(function () {
    $this->fakeDisks();
    $this->admin = User::factory()->admin()->create(['is_system_admin' => true, 'must_change_password' => false]);
    $this->manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
    $this->product = $this->newProduct();
});

describe('upload', function () {
    it('stores a re-encoded WebP under a server path, registers it, and makes the first image primary (acceptance 2, 3, 7)', function () {
        $res = $this->postImage($this->admin, $this->product, $this->upload('../../Front View.jpg', $this->jpegBytes(3000, 1000)), ['alt_text' => 'Front view'])
            ->assertCreated();

        expect($res->json('data'))->toMatchArray(['altText' => 'Front view', 'isPrimary' => true, 'displayOrder' => 0])
            ->and($res->json('data.url'))->toMatch('#^/storage/product/'.$this->product->id.'/[0-9a-f-]{36}\.webp$#');

        $path = StorageObject::query()->firstOrFail()->object_path;
        $bytes = Storage::disk('public')->get($path);
        [$w, $h] = getimagesizefromstring($bytes);
        expect(substr($bytes, 0, 4).substr($bytes, 8, 4))->toBe('RIFFWEBP')
            ->and(max($w, $h))->toBeLessThanOrEqual(2000)
            ->and($path)->not->toContain('Front')->not->toContain('..');

        $object = StorageObject::query()->firstOrFail();
        expect($object->visibility->value)->toBe('PUBLIC')
            ->and([$object->bucket, $object->owner_entity_type, $object->owner_entity_id, $object->uploaded_by])->toBe(['public', 'product', $this->product->id, $this->admin->id])
            ->and($object->checksum_sha256)->toBe(hash('sha256', $bytes))
            ->and(ProductImage::query()->firstOrFail()->storage_path)->toBe($path);
    });

    it('writes responsive sizes and a JPEG copy for a large image and lists them in srcset', function () {
        $res = $this->postImage($this->admin, $this->product, $this->jpegUpload(1500, 1000))->assertCreated();
        $stem = preg_replace('/\.webp$/', '', StorageObject::query()->firstOrFail()->object_path);

        expect($this->diskFiles())->toContain("{$stem}.webp", "{$stem}-400.webp", "{$stem}-800.webp", "{$stem}-1200.webp", "{$stem}.jpg")
            ->and($res->json('data.srcset'))->toContain('400w')->toContain('1500w')
            ->and([$res->json('data.width'), $res->json('data.height')])->toBe([1500, 1000]);
    });

    it('does not make a bigger copy of a small image', function () {
        $this->postImage($this->admin, $this->product, $this->jpegUpload(300, 300))->assertCreated();

        expect($this->diskFiles())->toHaveCount(2); // the WebP and the JPEG copy only
    });

    it('strips EXIF data from what is stored (test 4)', function () {
        $this->postImage($this->admin, $this->product, $this->upload('geo.jpg', $this->jpegWithExif('secret-gps-note')))->assertCreated();

        foreach ($this->diskFiles() as $file) {
            $bytes = Storage::disk('public')->get($file);
            expect($bytes)->not->toContain('secret-gps-note')->not->toContain('Exif');
        }
    });

    it('caps the longest edge at 2000 px whatever the input size (acceptance 3)', function () {
        $this->postImage($this->admin, $this->product, $this->jpegUpload(2600, 3900))->assertCreated();

        [$w, $h] = getimagesizefromstring(Storage::disk('public')->get(StorageObject::query()->firstOrFail()->object_path));
        expect(max($w, $h))->toBe(2000);
    });

    it('accepts PNG and WebP uploads too', function () {
        $png = $this->upload('a.png', $this->pngBytes());
        $this->postImage($this->admin, $this->product, $png)->assertCreated();

        $im = imagecreatetruecolor(50, 50);
        ob_start();
        imagewebp($im);
        $webp = $this->upload('b.webp', (string) ob_get_clean());
        $this->forgetGuards();
        $this->postImage($this->admin, $this->product, $webp)->assertCreated();

        expect(ProductImage::query()->count())->toBe(2);
    });

    it('orders a second image after the first and does not make it primary', function () {
        $this->addImages($this->admin, $this->product, 2);

        expect($this->imageRows($this->product))->toMatchArray([
            0 => ['id' => $this->imageRows($this->product)[0]['id'], 'is_primary' => true, 'display_order' => 0],
            1 => ['id' => $this->imageRows($this->product)[1]['id'], 'is_primary' => false, 'display_order' => 1],
        ]);
    });

    it('rejects content that is not a real image, whatever the name or header says (acceptance 4, 5; tests 1, 2)', function (string $name, string $bytes, string $mime) {
        $this->postImage($this->admin, $this->product, $this->upload($name, $bytes, $mime))
            ->assertStatus(400)->assertJsonPath('error.code', 'UNSUPPORTED_FILE_TYPE');

        expect($this->diskFiles())->toBe([])
            ->and(StorageObject::query()->count())->toBe(0)
            ->and(ProductImage::query()->count())->toBe(0);
    })->with([
        'php script named .png' => ['evil.png', '<?php system($_GET["c"]); ?>', 'image/png'],
        'html named .jpg' => ['page.jpg', '<html><script>alert(1)</script></html>', 'image/jpeg'],
        'svg' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/svg+xml'],
        'svg named .png' => ['logo.png', '<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'image/png'],
        'plain text named .jpg' => ['notes.jpg', 'just some text', 'image/jpeg'],
    ]);

    it('rejects a real JPEG that claims to be a GIF (declared type disagrees)', function () {
        $this->postImage($this->admin, $this->product, $this->upload('x.jpg', $this->jpegBytes(), 'image/gif'))
            ->assertStatus(400)->assertJsonPath('error.code', 'UNSUPPORTED_FILE_TYPE');
    });

    it('rejects an image that passes the type check but cannot be decoded (INVALID_IMAGE)', function () {
        // A JPEG header and footer with garbage in between: sniffed as JPEG, not decodable.
        $broken = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00".str_repeat("\x00", 40)."\xFF\xD9";

        $this->postImage($this->admin, $this->product, $this->upload('broken.jpg', $broken))
            ->assertStatus(400)->assertJsonPath('error.code', 'INVALID_IMAGE');
        expect($this->diskFiles())->toBe([]);
    });

    it('answers FILE_REQUIRED when no file is sent (error table)', function () {
        $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])
            ->post(route('admin.catalogue.products.images.store', $this->product->id), [])
            ->assertStatus(400)->assertJsonPath('error.code', 'FILE_REQUIRED');
    });

    it('answers FILE_TOO_LARGE for a file over 5 MB (acceptance 6; test 3)', function () {
        $big = $this->upload('big.jpg', str_repeat('a', 5 * 1024 * 1024 + 1));

        $this->postImage($this->admin, $this->product, $big)->assertStatus(413)->assertJsonPath('error.code', 'FILE_TOO_LARGE');
        expect($this->diskFiles())->toBe([]);
    });

    it('lets only the upload routes take a large body; every other route keeps the 100 KB limit (acceptance 6; test 3)', function () {
        $ids = $this->addImages($this->admin, $this->product, 1);
        $this->forgetGuards();

        $this->asStaff($this->admin)->withServerVariables(['CONTENT_LENGTH' => 200 * 1024])->withHeaders(['Accept' => 'application/json'])
            ->patch(route('admin.catalogue.images.update', $ids[0]), ['alt_text' => 'x'])->assertStatus(413);
        $this->forgetGuards();

        // The upload route accepts a 200 KB body (it fails later, for a different reason)...
        $this->asStaff($this->admin)->withServerVariables(['CONTENT_LENGTH' => 200 * 1024])->withHeaders(['Accept' => 'application/json'])
            ->post(route('admin.catalogue.products.images.store', $this->product->id), [])->assertStatus(400);
        $this->forgetGuards();

        // ...but not an unbounded one.
        $this->asStaff($this->admin)->withServerVariables(['CONTENT_LENGTH' => 7 * 1024 * 1024])->withHeaders(['Accept' => 'application/json'])
            ->post(route('admin.catalogue.products.images.store', $this->product->id), [])->assertStatus(413);
    });

    it('refuses an 11th image with IMAGE_LIMIT_REACHED and writes nothing', function () {
        ProductImage::factory()->count(10)->sequence(fn ($s) => ['display_order' => $s->index, 'is_primary' => $s->index === 0, 'product_id' => $this->product->id])->create();

        $this->postImage($this->admin, $this->product, $this->jpegUpload())
            ->assertStatus(409)->assertJsonPath('error.code', 'IMAGE_LIMIT_REACHED');
        expect($this->diskFiles())->toBe([])->and(StorageObject::query()->count())->toBe(0);
    });

    it('answers 404 for an unknown product and writes nothing', function () {
        $this->postImage($this->admin, '00000000-0000-0000-0000-000000000000', $this->jpegUpload())->assertNotFound();

        expect($this->diskFiles())->toBe([]);
    });

    it('leaves no file and no registry row when the database write fails after the file was written (acceptance 16; test 11)', function () {
        ProductImage::creating(fn () => throw new RuntimeException('forced failure'));

        $this->withoutExceptionHandling();
        expect(fn () => $this->postImage($this->admin, $this->product, $this->jpegUpload(1500, 1000)))->toThrow(RuntimeException::class, 'forced failure');

        expect($this->diskFiles())->toBe([])
            ->and(StorageObject::query()->count())->toBe(0)
            ->and(ProductImage::query()->count())->toBe(0);
    });

    it('shows the upload page with the image on it (HTML)', function () {
        $this->addImages($this->admin, $this->product, 1);
        $this->forgetGuards();
        $this->flushHeaders(); // the uploads above asked for JSON

        $this->asStaff($this->admin)->get(route('admin.catalogue.products.images.manage', $this->product->id))
            ->assertOk()->assertSee('Tap to upload or take photo')->assertSee('Main image')->assertSee('fetchpriority="high"', false);
    });

    it('works as a plain form too: redirects back with a message', function () {
        $this->asStaff($this->admin)->post(route('admin.catalogue.products.images.store', $this->product->id), ['file' => $this->jpegUpload()])
            ->assertRedirect(route('admin.catalogue.products.images.manage', $this->product->id))->assertSessionHas('status', 'Image uploaded.');
    });
});

describe('primary, order and alt text', function () {
    it('setting primary leaves exactly one primary (acceptance 9; test 9)', function () {
        $ids = $this->addImages($this->admin, $this->product, 3);
        $this->forgetGuards();

        $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])->post(route('admin.catalogue.images.primary', $ids[2]))->assertOk();

        $primaries = array_values(array_filter($this->imageRows($this->product), fn ($r) => $r['is_primary']));
        expect($primaries)->toHaveCount(1)->and($primaries[0]['id'])->toBe($ids[2]);
    });

    it('setting the same image primary twice changes nothing and still leaves one primary', function () {
        $ids = $this->addImages($this->admin, $this->product, 2);

        foreach ([1, 1] as $i) {
            $this->forgetGuards();
            $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])->post(route('admin.catalogue.images.primary', $ids[$i]))->assertOk();
        }

        expect(ProductImage::query()->where('product_id', $this->product->id)->where('is_primary', true)->count())->toBe(1);
    });

    it('applies a complete reorder list (acceptance 11; test 10)', function () {
        $ids = $this->addImages($this->admin, $this->product, 3);
        $this->forgetGuards();

        $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])
            ->patch(route('admin.catalogue.products.images.reorder', $this->product->id), ['image_ids' => [$ids[2], $ids[0], $ids[1]]])->assertOk();

        expect(array_column($this->imageRows($this->product), 'id'))->toBe([$ids[2], $ids[0], $ids[1]]);
    });

    it('rejects a partial, duplicated or foreign list and changes nothing (acceptance 11)', function (callable $bad) {
        $ids = $this->addImages($this->admin, $this->product, 3);
        $before = $this->imageRows($this->product);

        $this->forgetGuards();
        $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])
            ->patch(route('admin.catalogue.products.images.reorder', $this->product->id), ['image_ids' => $bad($ids)])
            ->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');

        expect($this->imageRows($this->product))->toBe($before);
    })->with([
        'missing one' => [fn ($ids) => [$ids[0], $ids[1]]],
        'duplicate' => [fn ($ids) => [$ids[0], $ids[0], $ids[1]]],
        'unknown id' => [fn ($ids) => [$ids[0], $ids[1], '00000000-0000-0000-0000-000000000000']],
        'not uuids' => [fn ($ids) => ['a', 'b', 'c']],
    ]);

    it('rejects another product\'s image in the list', function () {
        $ids = $this->addImages($this->admin, $this->product, 2);
        $other = $this->addImages($this->admin, $this->newProduct(), 1);
        $this->forgetGuards();

        $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])
            ->patch(route('admin.catalogue.products.images.reorder', $this->product->id), ['image_ids' => [$ids[0], $other[0]]])->assertStatus(400);
    });

    it('trims, sets and clears alt text, and caps its length', function () {
        $ids = $this->addImages($this->admin, $this->product, 1);
        $update = fn ($alt) => $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])->patch(route('admin.catalogue.images.update', $ids[0]), ['alt_text' => $alt]);

        $update('  Blue shirt  ')->assertOk()->assertJsonPath('data.altText', 'Blue shirt');
        $this->forgetGuards();
        $update('')->assertOk()->assertJsonPath('data.altText', null);
        $this->forgetGuards();
        $update(str_repeat('x', 256))->assertStatus(400);
        $this->forgetGuards();
        $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])->patch(route('admin.catalogue.images.update', $ids[0]), [])->assertStatus(400); // alt_text must be present
    });
});

describe('delete', function () {
    it('removes the files, marks the registry row deleted and promotes the next image (acceptance 10, 12)', function () {
        [$a, $b] = $this->addImages($this->admin, $this->product, 2);
        $first = StorageObject::query()->orderBy('created_at')->firstOrFail();
        $this->forgetGuards();

        $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])->delete(route('admin.catalogue.images.destroy', $a))->assertOk();

        expect($this->imageRows($this->product))->toBe([['id' => $b, 'is_primary' => true, 'display_order' => 1]])
            ->and(Storage::disk('public')->exists($first->object_path))->toBeFalse()
            ->and($first->fresh()->deleted_at)->not->toBeNull();

        $this->forgetGuards();
        $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])->delete(route('admin.catalogue.images.destroy', $b))->assertOk();
        expect($this->imageRows($this->product))->toBe([])->and($this->diskFiles())->toBe([]);
    });

    it('removes the responsive sizes and JPEG copy with the main file', function () {
        $id = $this->postImage($this->admin, $this->product, $this->jpegUpload(1500, 1000))->json('data.id');
        expect(count($this->diskFiles()))->toBe(5);
        $this->forgetGuards();

        $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])->delete(route('admin.catalogue.images.destroy', $id))->assertOk();

        expect($this->diskFiles())->toBe([]);
    });

    it('keeps the image and the registry row when the disk refuses to delete (no false "deleted"; test 11)', function () {
        $id = $this->addImages($this->admin, $this->product, 1)[0];
        $this->forgetGuards();

        $refusing = Mockery::mock(Storage::disk('public'))->makePartial();
        $refusing->shouldReceive('delete')->andReturn(false);
        Storage::set('public', $refusing);

        $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json'])->delete(route('admin.catalogue.images.destroy', $id))
            ->assertStatus(502)->assertJsonPath('error.code', 'UPSTREAM_ERROR');

        expect(ProductImage::query()->whereKey($id)->exists())->toBeTrue()
            ->and(StorageObject::query()->whereNotNull('deleted_at')->count())->toBe(0);
    });

    it('removes every image file when the product is deleted (acceptance 17; test 12)', function () {
        $this->addImages($this->admin, $this->product, 2);
        expect($this->diskFiles())->not->toBe([]);

        $this->product->delete();

        expect($this->diskFiles())->toBe([])
            ->and(StorageObject::query()->whereNull('deleted_at')->count())->toBe(0)
            ->and(ProductImage::query()->count())->toBe(0);
    });
});

describe('permissions (product.image.manage)', function () {
    it('refuses every route without a session', function () {
        $id = '00000000-0000-0000-0000-000000000000';
        foreach ([
            ['postJson', route('admin.catalogue.products.images.store', $id)],
            ['patchJson', route('admin.catalogue.products.images.reorder', $id)],
            ['patchJson', route('admin.catalogue.images.update', $id)],
            ['postJson', route('admin.catalogue.images.primary', $id)],
            ['deleteJson', route('admin.catalogue.images.destroy', $id)],
            ['getJson', route('admin.catalogue.products.images.manage', $id)],
        ] as [$method, $url]) {
            $this->{$method}($url)->assertUnauthorized();
        }
    });

    it('lets a Manager manage images by default, and refuses once that one key is revoked (acceptance 8; test 13)', function () {
        $this->postImage($this->manager, $this->product, $this->jpegUpload())->assertCreated();

        DB::table('permissions')->where('key', 'product.image.manage')->update(['manager_tier' => 'NO']);
        $this->forgetGuards();
        $id = ProductImage::query()->firstOrFail()->id;
        $json = ['Accept' => 'application/json'];

        $this->postImage($this->manager, $this->product, $this->jpegUpload())->assertForbidden();
        foreach ([
            ['post', route('admin.catalogue.images.primary', $id), []],
            ['delete', route('admin.catalogue.images.destroy', $id), []],
            ['patch', route('admin.catalogue.images.update', $id), ['alt_text' => 'x']],
            ['patch', route('admin.catalogue.products.images.reorder', $this->product->id), ['image_ids' => [$id]]],
        ] as [$method, $url, $body]) {
            $this->forgetGuards();
            $this->asStaff($this->manager)->withHeaders($json)->{$method}($url, $body)->assertForbidden();
        }
        // Viewing is a different key (product.update): still allowed.
        $this->forgetGuards();
        $this->asStaff($this->manager)->withHeaders($json)->get(route('admin.catalogue.products.images.manage', $this->product->id))->assertOk();
    });

    it('does not show the upload and edit controls to someone without the key', function () {
        $this->addImages($this->admin, $this->product, 1);
        DB::table('permissions')->where('key', 'product.image.manage')->update(['manager_tier' => 'NO']);
        $this->forgetGuards();
        $this->flushHeaders();

        $this->asStaff($this->manager)->get(route('admin.catalogue.products.images.manage', $this->product->id))
            ->assertOk()->assertDontSee('Tap to upload or take photo')->assertDontSee('Set as main');
    });
});

describe('audit (acceptance 18; test 14)', function () {
    it('writes one audit row naming the actor for each change', function () {
        $ids = $this->addImages($this->admin, $this->product, 2);
        $asAdmin = fn () => $this->asStaff($this->admin)->withHeaders(['Accept' => 'application/json']);

        $this->forgetGuards();
        $asAdmin()->post(route('admin.catalogue.images.primary', $ids[1]))->assertOk();
        $this->forgetGuards();
        $asAdmin()->patch(route('admin.catalogue.products.images.reorder', $this->product->id), ['image_ids' => [$ids[1], $ids[0]]])->assertOk();
        $this->forgetGuards();
        $asAdmin()->delete(route('admin.catalogue.images.destroy', $ids[0]))->assertOk();

        $actions = AuditLog::query()->where('entity_id', $this->product->id)->pluck('actor_user_id', 'action');
        expect($actions->keys()->sort()->values()->all())->toBe(['product_image_deleted', 'product_image_primary_set', 'product_image_uploaded', 'product_images_reordered'])
            ->and($actions->unique()->values()->all())->toBe([$this->admin->id]);
    });
});
