<?php

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Catalogue\InventoryService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

use function Tests\Support\race;

require_once __DIR__.'/../Support/race.php';

/*
| Spec 05 tests 1 and 15 (acceptance 10): separate processes, each with its own MySQL connection,
| run the real service at the same moment. A mocked data layer cannot show a lost update or a
| deadlock. No RefreshDatabase: the workers cannot see its open transaction.
*/

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);
    $this->actor = User::factory()->admin()->create();
    $this->product = Product::factory()->create();
});

afterEach(function () {
    $variantIds = ProductVariant::query()->where('product_id', $this->product->id)->pluck('id');
    AuditLog::query()->whereIn('entity_id', $variantIds)->delete();
    $categoryId = $this->product->category_id;
    Product::query()->whereKey($this->product->id)->get()->each->delete();
    Category::query()->whereKey($categoryId)->delete();
    User::query()->whereKey($this->actor->id)->delete();
});

it('lets exactly one of several concurrent decrements take the last unit, and never goes negative (test 1, acceptance 10)', function () {
    $variant = ProductVariant::factory()->create(['product_id' => $this->product->id, 'stock_quantity' => 1]);
    $variantId = $variant->id;
    $actorId = $this->actor->id;

    $closures = [];
    foreach (range(1, 4) as $n) {
        $closures[] = function () use ($variantId, $actorId, $n) {
            return DB::transaction(fn () => app(InventoryService::class)
                ->decrementStock([['variant_id' => $variantId, 'quantity' => 1]], "order-{$n}", $actorId)->isOk() ? 'ok' : 'short');
        };
    }

    $outcomes = collect(race($closures));

    expect($outcomes->where('ok', true)->pluck('value')->countBy()->all())->toEqualCanonicalizing(['ok' => 1, 'short' => 3])
        ->and((int) DB::table('product_variants')->where('id', $variantId)->value('stock_quantity'))->toBe(0);
})->group('serial');

it('completes crossed multi-line decrements without a deadlock (test 15)', function () {
    $a = ProductVariant::factory()->create(['product_id' => $this->product->id, 'stock_quantity' => 100]);
    $b = ProductVariant::factory()->create(['product_id' => $this->product->id, 'stock_quantity' => 100]);
    [$aId, $bId, $actorId] = [$a->id, $b->id, $this->actor->id];

    $closures = [];
    foreach (range(1, 6) as $n) {
        $items = $n % 2 === 0
            ? [['variant_id' => $aId, 'quantity' => 1], ['variant_id' => $bId, 'quantity' => 1]]
            : [['variant_id' => $bId, 'quantity' => 1], ['variant_id' => $aId, 'quantity' => 1]]; // opposite order
        $closures[] = function () use ($items, $actorId, $n) {
            // attempts: 1, so a deadlock would surface instead of being retried away
            return DB::transaction(fn () => app(InventoryService::class)->decrementStock($items, "order-{$n}", $actorId)->isOk() ? 'ok' : 'short', 1);
        };
    }

    $outcomes = collect(race($closures));

    expect($outcomes->where('ok', false)->all())->toBe([])
        ->and($outcomes->pluck('value')->all())->each->toBe('ok')
        ->and((int) DB::table('product_variants')->where('id', $aId)->value('stock_quantity'))->toBe(94)
        ->and((int) DB::table('product_variants')->where('id', $bId)->value('stock_quantity'))->toBe(94);
})->group('serial');
