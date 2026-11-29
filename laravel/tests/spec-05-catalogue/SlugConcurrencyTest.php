<?php

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalogue\ProductService;
use Illuminate\Support\Facades\Artisan;

use function Tests\Support\race;

require_once __DIR__.'/../Support/race.php';

/*
| Spec 05 test 10: concurrent creates with the same name must end with distinct slugs. Separate
| processes call the real service together; the UNIQUE(slug) key settles the clash and the loser
| retries with -2, -3. No RefreshDatabase: the workers cannot see its open transaction.
*/

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);
    $this->admin = User::factory()->admin()->create();
    $this->category = Category::factory()->create();
});

afterEach(function () {
    $ids = Product::query()->where('category_id', $this->category->id)->pluck('id');
    AuditLog::query()->whereIn('entity_id', $ids)->delete();
    Product::query()->whereIn('id', $ids)->get()->each->delete();
    Category::query()->whereKey($this->category->id)->delete();
    User::query()->whereKey($this->admin->id)->delete();
});

it('gives every concurrent create of the same name its own slug', function () {
    $adminId = $this->admin->id;
    $categoryId = $this->category->id;

    $closures = [];
    foreach (range(1, 4) as $n) {
        $closures[] = function () use ($adminId, $categoryId) {
            return app(ProductService::class)->create(User::query()->findOrFail($adminId), [
                'category_id' => $categoryId,
                'name' => 'Race Shirt',
                'base_price' => '10.00',
                'variants' => [['stock_quantity' => 1, 'attribute_value_ids' => []]],
            ])->slug;
        };
    }

    $results = collect(race($closures));
    $slugs = $results->where('ok', true)->pluck('value')->sort()->values()->all();

    expect($results->where('ok', false)->all())->toBe([])
        ->and($slugs)->toBe(['race-shirt', 'race-shirt-2', 'race-shirt-3', 'race-shirt-4'])
        ->and(Product::query()->where('category_id', $categoryId)->count())->toBe(4);
})->group('serial');
