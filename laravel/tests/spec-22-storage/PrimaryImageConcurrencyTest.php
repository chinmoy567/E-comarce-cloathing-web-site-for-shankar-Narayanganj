<?php

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\StorageObject;
use App\Models\User;
use App\Services\Catalogue\ProductImageService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

use function Tests\Support\race;

require_once __DIR__.'/../Support/race.php';

/*
| Spec 06 test 9 (legacy "concurrent set-primary calls still leave exactly one primary"): separate
| processes call the real service at the same moment. The product row lock plus the one-primary
| unique key must leave exactly one primary. No RefreshDatabase (the workers cannot see its open
| transaction), so the file creates and removes its own rows.
*/

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);
    $this->admin = User::factory()->admin()->create();
    $this->product = Product::factory()->create();
    $this->ids = collect(range(0, 2))->map(fn ($i) => ProductImage::factory()->create([
        'product_id' => $this->product->id, 'display_order' => $i, 'is_primary' => $i === 0,
    ])->id)->all();
});

afterEach(function () {
    AuditLog::query()->where('entity_id', $this->product->id)->delete();
    $categoryId = $this->product->category_id;
    // Deleting the product removes its stored files (model event) and its image rows (ON DELETE CASCADE).
    Product::query()->whereKey($this->product->id)->get()->each->delete();
    StorageObject::query()->where('owner_entity_id', $this->product->id)->delete();
    Category::query()->whereKey($categoryId)->delete();
    User::query()->whereKey($this->admin->id)->delete();
});

it('leaves exactly one primary image when several set-primary calls run at once', function () {
    $adminId = $this->admin->id;
    $targets = [$this->ids[1], $this->ids[2], $this->ids[1], $this->ids[2]];
    $closures = [];
    foreach ($targets as $imageId) {
        $closures[] = function () use ($imageId, $adminId) {
            app(ProductImageService::class)->setPrimary($imageId, User::query()->findOrFail($adminId));

            return 'done';
        };
    }

    $results = race($closures);

    expect(collect($results)->where('ok', true))->toHaveCount(4)
        ->and(ProductImage::query()->where('product_id', $this->product->id)->where('is_primary', true)->count())->toBe(1);
})->group('serial');

it('admits only as many images as the limit allows when uploads race', function () {
    // Two images exist and the limit is three: of three simultaneous uploads exactly one may win.
    ProductImage::query()->whereKey($this->ids[2])->delete();
    $productId = $this->product->id;
    $adminId = $this->admin->id;
    $closure = function () use ($productId, $adminId) {
        config(['frabrilike.storage.max_images_per_product' => 3]);
        $path = tempnam(sys_get_temp_dir(), 'up');
        imagejpeg(imagecreatetruecolor(50, 50), $path);
        $file = new Illuminate\Http\UploadedFile($path, 'a.jpg', 'image/jpeg', null, true);

        return app(ProductImageService::class)->upload($productId, $file, null, User::query()->findOrFail($adminId))->id;
    };

    $results = race([$closure, $closure, $closure]);

    expect(collect($results)->where('ok', true))->toHaveCount(1)
        ->and(collect($results)->where('ok', false)->pluck('code')->unique()->all())->toBe(['IMAGE_LIMIT_REACHED'])
        ->and(ProductImage::query()->where('product_id', $this->product->id)->count())->toBe(3);
    // The two losers wrote files and removed them again: only the winner's files remain.
    expect(StorageObject::query()->where('owner_entity_id', $this->product->id)->count())->toBe(1);
})->group('serial');
